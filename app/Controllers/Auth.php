<?php

namespace App\Controllers;

use App\Models\Activity_Model;
use App\Models\AlumniModel;
use App\Models\UserAccountModel;
use App\Services\AuthEmailService;
use App\Services\SupabaseAuthService;
use CodeIgniter\HTTP\ResponseInterface;

class Auth extends BaseController
{
    private const LOGIN_MAX_ATTEMPTS = 5;
    private const LOGIN_WINDOW_SECONDS = 300;
    private const LOGIN_LOCKOUT_SECONDS = 60;

    private const REGISTER_MAX_ATTEMPTS = 5;
    private const REGISTER_WINDOW_SECONDS = 300;
    private const REGISTER_LOCKOUT_SECONDS = 60;

    private UserAccountModel $userAccounts;
    private Activity_Model $activityModel;
    private AlumniModel $alumniModel;
    private SupabaseAuthService $supabaseAuth;
    private AuthEmailService $authEmail;

    public function __construct()
    {
        helper('role');
        $this->userAccounts = new UserAccountModel();
        $this->activityModel = new Activity_Model();
        $this->alumniModel = new AlumniModel();
        $this->supabaseAuth = new SupabaseAuthService();
        $this->authEmail = new AuthEmailService($this->userAccounts, $this->alumniModel);
    }


    public function login(): ResponseInterface
    {
        $identifier = trim((string) $this->request->getPost('identifier'));
        $password = (string) $this->request->getPost('password');

        $rateScope = 'login:' . strtolower($identifier ?: 'blank');
        $lockoutRemaining = max(
            $this->getRateLimitLockoutRemaining('login_device'),
            $this->getRateLimitLockoutRemaining('login_last'),
            $this->getRateLimitLockoutRemaining($rateScope)
        );
        if ($lockoutRemaining > 0) {
            return $this->buildRateLimitResponse(
                "Too many failed login attempts. Please wait {$lockoutRemaining} seconds before trying again.",
                $lockoutRemaining
            );
        }

        if ($identifier === '' || $password === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please enter your email and password.',
            ]);
        }

        $user = null;

        // Auto-detect if identifier is email or account_id
        if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            $user = $this->userAccounts->findByEmail($identifier);
        } else {
            $user = $this->userAccounts->findByAccountId($identifier);

            // If account_id was not yet backfilled in user_accounts, resolve via alumni.alumni_id
            if ($user === null) {
                $alumniByAccountId = $this->alumniModel->builder()
                    ->select('alumni_id, Email')
                    ->where('alumni_id', $identifier)
                    ->get()
                    ->getRowArray();

                if (is_array($alumniByAccountId) && ! empty($alumniByAccountId['Email'])) {
                    $user = $this->userAccounts->findByEmail((string) $alumniByAccountId['Email']);
                }
            }
        }

        if ($user === null) {
            return $this->handleFailedLoginAttempt($rateScope, 'Invalid credentials.');
        }

        $localPasswordMatches = $this->passwordMatches($password, (string) ($user['Password'] ?? ''));

        // Authenticate via Supabase Auth (with automatic provisioning/sync for existing MySQL accounts)
        $authResult = $this->supabaseAuth->authenticateHybrid($user, $password, $localPasswordMatches);
        if (! $authResult['success']) {
            return $this->handleFailedLoginAttempt($rateScope, 'Invalid credentials.');
        }

        // Extra account_id validation for alumni logins.
        // Requirement: for role=alumni, ensure the user is linked to a real alumni row
        // by matching user_accounts.account_id with alumni.alumni_id.
        $role = strtolower((string) ($user['Role'] ?? 'alumni'));
        if ($role === 'alumni') {
            $emailKey = (string) ($user['Email'] ?? $identifier);
            $expectedAlumni = $this->alumniModel->builder()
                ->select('alumni_id, Email')
                ->where('LOWER("Email")', strtolower($emailKey))
                ->get()
                ->getRowArray();

            // If there is no corresponding alumni record, deny login.
            if (! is_array($expectedAlumni) || empty($expectedAlumni)) {
                return $this->handleFailedLoginAttempt($rateScope, 'Invalid account (alumni record not found).');
            }

            $expectedAccountId = (string) ($expectedAlumni['alumni_id'] ?? '');
            $providedAccountId = (string) ($user['account_id'] ?? '');

            // Back-compat: older alumni accounts might have NULL account_id.
            // If so, set it automatically from the alumni row.
            if ($providedAccountId === '' && $expectedAccountId !== '') {
                $this->userAccounts->set('account_id', $expectedAccountId)->where('LOWER("Email")', strtolower($emailKey))->update();
                $user['account_id'] = $expectedAccountId;
                $providedAccountId = $expectedAccountId;
            }

            if ($expectedAccountId !== '' && $providedAccountId !== $expectedAccountId) {
                return $this->handleFailedLoginAttempt($rateScope, 'Invalid account linkage.');
            }
        }

        // Clear login rate limit counters on successful authentication
        $this->clearRateLimit('login_device');
        $this->clearRateLimit('login_last');
        $this->clearRateLimit($rateScope);

        $supabaseUser = is_array($authResult['user'] ?? null) ? $authResult['user'] : [];
        $supabaseSession = is_array($authResult['session'] ?? null) ? $authResult['session'] : null;

        // Authorization role is resolved from app_metadata (if set in Supabase) or local DB — never user_metadata
        $resolvedRole = $this->supabaseAuth->extractAuthorizedRole($supabaseUser) ?? $role;
        $normalizedResolvedRole = normalize_role($resolvedRole);

        // Block login for locked or deactivated accounts
        $accountStatus = strtolower(trim((string) ($user['status'] ?? $user['Status'] ?? 'active')));
        if (in_array($accountStatus, ['inactive', 'deactivated', 'disabled', 'locked', 'suspended'], true)) {
            $isLockedAccount = in_array($accountStatus, ['locked', 'suspended'], true);
            $this->activityModel->logActivity(
                [
                    'name' => trim(($user['First_Name'] ?? '') . ' ' . ($user['Last_Name'] ?? '')),
                    'role' => $normalizedResolvedRole,
                ],
                $isLockedAccount ? 'Blocked login for locked account' : 'Blocked login for inactive account',
                'auth',
                [
                    'email'  => $user['Email'] ?? '',
                    'status' => 'blocked',
                    'reason' => $isLockedAccount ? 'Account is locked' : 'Account is inactive',
                ],
                activity_user_type_for_role($resolvedRole),
                (string) $this->request->getIPAddress(),
                (string) $this->request->getUserAgent()
            );
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => $isLockedAccount
                    ? 'Your account has been locked. Please contact the system administrator.'
                    : 'Your account has been deactivated. Please contact your Head Admin.',
            ]);
        }

        // Enforce Campus / College / Department assignment validation for Head Admins and Coordinators
        $verifiedScope = null;
        if ($normalizedResolvedRole === 'coordinator') {
            $scopeService = new \App\Services\AssignmentScopeService();
            $verifiedScope = $scopeService->validateCoordinatorAssignment($user);
            if (($verifiedScope['valid'] ?? false) !== true) {
                $msg = (string) ($verifiedScope['message'] ?? 'Your coordinator assignment is incomplete or invalid. Please contact your Head Admin.');
                $this->activityModel->logActivity(
                    [
                        'id'   => $user['id'] ?? 0,
                        'name' => trim(($user['First_Name'] ?? '') . ' ' . ($user['Last_Name'] ?? '')),
                        'role' => $normalizedResolvedRole,
                        'email' => $user['Email'] ?? '',
                    ],
                    'Blocked login (Invalid Coordinator Assignment)',
                    'authentication',
                    [
                        'email'      => $user['Email'] ?? '',
                        'event_type' => 'security',
                        'status'     => 'blocked',
                        'reason'     => $msg,
                    ],
                    activity_user_type_for_role($resolvedRole),
                    (string) $this->request->getIPAddress(),
                    (string) $this->request->getUserAgent()
                );
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => $msg,
                ]);
            }
        } elseif (is_staff_role($normalizedResolvedRole)) {
            $scopeService = new \App\Services\AssignmentScopeService();
            $verifiedScope = $scopeService->validateHeadAdminAssignment($user);
            if (($verifiedScope['valid'] ?? false) !== true) {
                $msg = (string) ($verifiedScope['message'] ?? 'Your account has not been assigned to a campus. Please contact the Developer.');
                $this->activityModel->logActivity(
                    [
                        'id'    => $user['id'] ?? 0,
                        'name'  => trim(($user['First_Name'] ?? '') . ' ' . ($user['Last_Name'] ?? '')),
                        'role'  => $normalizedResolvedRole,
                        'email' => $user['Email'] ?? '',
                    ],
                    'Blocked login (Unassigned Campus)',
                    'authentication',
                    [
                        'email'      => $user['Email'] ?? '',
                        'event_type' => 'security',
                        'status'     => 'blocked',
                        'reason'     => $msg,
                    ],
                    activity_user_type_for_role($resolvedRole),
                    (string) $this->request->getIPAddress(),
                    (string) $this->request->getUserAgent()
                );
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => $msg,
                ]);
            }
        }

        // Prevent session fixation by regenerating session ID on successful authentication
        session()->regenerate(true);

        $mustChangePassword = ! is_developer_role($normalizedResolvedRole)
            && ($normalizedResolvedRole === 'coordinator' || is_staff_role($normalizedResolvedRole))
            && UserAccountModel::requiresPasswordChange($user);

        $sessionFirstName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($user['First_Name'] ?? ''));
        $sessionLastName = $normalizedResolvedRole === 'alumni'
            ? \App\Services\TextStandardizer::toAlumniSurname((string) ($user['Last_Name'] ?? ''))
            : \App\Services\TextStandardizer::toPersonTitleCase((string) ($user['Last_Name'] ?? ''));

        session()->set('auth_user', [
            'id'                   => $user['id'] ?? ($supabaseUser['id'] ?? null),
            'supabase_user_id'     => $supabaseUser['id'] ?? ($supabaseSession['supabase_user_id'] ?? null),
            'first_name'           => $sessionFirstName,
            'last_name'            => $sessionLastName,
            'email'                => $user['Email'] ?? '',
            'role'                 => $normalizedResolvedRole,
            'department'           => $verifiedScope['department_name'] ?? ($user['Department'] ?? ''),
            'department_id'        => $verifiedScope['department_id'] ?? null,
            'college'              => $verifiedScope['college_name'] ?? ($user['College'] ?? ''),
            'college_id'           => $verifiedScope['college_id'] ?? null,
            'campus'               => isset($verifiedScope['campus_id']) ? (string) $verifiedScope['campus_id'] : ($user['Campus'] ?? ''),
            'campus_id'            => $verifiedScope['campus_id'] ?? null,
            'campus_name'          => $verifiedScope['campus_name'] ?? '',
            'account_id'           => $user['account_id'] ?? null,
            'name'                 => trim($sessionFirstName . ' ' . $sessionLastName),
            'auth_provider'        => $authResult['provider'] ?? 'supabase',
            'authenticated_at'     => time(),
            'must_change_password' => $mustChangePassword,
        ]);

        if ($supabaseSession !== null) {
            session()->set('supabase_session', $supabaseSession);
        } else {
            session()->remove('supabase_session');
        }

        $redirect = login_redirect_for_role($resolvedRole);

        $this->activityModel->logActivity(
            session('auth_user'),
            'User logged in',
            'auth',
            [
                'email'         => $user['Email'] ?? '',
                'auth_provider' => $authResult['provider'] ?? 'supabase',
            ],
            activity_user_type_for_role($resolvedRole),
            (string) $this->request->getIPAddress(),
            (string) $this->request->getUserAgent()
        );

        $profileIncomplete = false;
        $alumniPersonalInfo = null;
        if ($normalizedResolvedRole === 'alumni') {
            $alumniRow = $this->alumniModel->findByEmail((string) ($user['Email'] ?? ''));
            if (! is_array($alumniRow) && ! empty($user['account_id'])) {
                $alumniRow = $this->alumniModel->where('alumni_id', (string) $user['account_id'])->first();
            }

            if (is_array($alumniRow)) {
                $alumniSuffix = trim((string) ($alumniRow['suffix'] ?? ''));
                if ($alumniSuffix !== '') {
                    $sessionUser = session('auth_user') ?? [];
                    $sessionUser['suffix'] = $alumniSuffix;
                    $sessionUser['name'] = \App\Models\AlumniModel::formatFullName(
                        (string) ($user['First_Name'] ?? ($alumniRow['FirstName'] ?? '')),
                        (string) ($user['Last_Name'] ?? ($alumniRow['LastName'] ?? '')),
                        $alumniSuffix
                    );
                    session()->set('auth_user', $sessionUser);
                }
                $sex = trim((string) ($alumniRow['sex'] ?? ''));
                $birthMonth = (int) ($alumniRow['birth_month'] ?? 0);
                $birthDate = (int) ($alumniRow['birth_date'] ?? 0);
                $birthYear = (int) ($alumniRow['birth_year'] ?? 0);
                $emContact = trim((string) ($alumniRow['emergency_contact'] ?? ''));
                $emName = trim((string) ($alumniRow['emergency_contact_name'] ?? ''));

                $alumniDbId = (int) ($alumniRow['id'] ?? 0);
                $alumniFilesModel = new \App\Models\AlumniFilesModel();
                $activePhoto = $alumniDbId > 0 ? $alumniFilesModel->getActiveProfilePicture($alumniDbId) : null;
                $hasProfilePicture = is_array($activePhoto);
                $profilePictureUrl = $hasProfilePicture ? base_url('alumni/profile-picture') : null;

                $validDob = $birthMonth >= 1 && $birthMonth <= 12
                    && $birthDate >= 1 && $birthDate <= 31
                    && $birthYear >= 1920
                    && checkdate($birthMonth, $birthDate, $birthYear);

                // Digital ID–only fields (DOB, emergency contact) remain optional until the alumnus requests a Digital Alumni ID card.
                $digitalIdIncomplete = (
                    $sex === ''
                    || ! $validDob
                    || $emContact === ''
                    || $emName === ''
                );
                $profileIncomplete = false;

                $alumniPersonalInfo = [
                    'sex'                    => $sex,
                    'birth_month'            => $birthMonth > 0 ? $birthMonth : null,
                    'birth_date'             => $birthDate > 0 ? $birthDate : null,
                    'birth_year'             => $birthYear > 0 ? $birthYear : null,
                    'emergency_contact'      => $emContact,
                    'emergency_contact_name' => $emName,
                    'has_profile_picture'    => $hasProfilePicture,
                    'profile_picture_url'    => $profilePictureUrl,
                    'digital_id_incomplete'  => $digitalIdIncomplete,
                ];
            }
        }

        return $this->response->setJSON([
            'success'              => true,
            'message'              => $mustChangePassword
                ? 'Please create a new password to complete your first-time sign-in.'
                : 'Login successful.',
            'redirect'             => $redirect,
            'must_change_password' => $mustChangePassword,
            'profile_incomplete'   => $profileIncomplete,
            'alumni_personal_info' => $alumniPersonalInfo,
            'user'                 => session('auth_user'),
            'supabase'             => [
                'authenticated' => $supabaseSession !== null,
                'provider'      => $authResult['provider'] ?? 'supabase',
                'expires_at'    => $supabaseSession['expires_at'] ?? null,
            ],
        ]);
    }

    private function logRegistrationAttempt(string $stage, string $status, string $reason, array $context = []): void
    {
        $firstName = trim((string) ($context['first_name'] ?? ''));
        $lastName = trim((string) ($context['last_name'] ?? ''));
        $email = strtolower(trim((string) ($context['email'] ?? '')));
        $campusId = (int) ($context['campus_id'] ?? 0);
        $fullName = trim($firstName . ' ' . $lastName);

        $actionLabel = match ($stage) {
            'record_lookup' => match ($status) {
                'success' => 'Alumni registration lookup verified',
                'blocked' => 'Alumni registration lookup blocked',
                default   => 'Alumni registration lookup failed',
            },
            default => match ($status) {
                'success' => 'Alumni registration completed',
                'blocked' => 'Alumni registration attempt blocked',
                default   => 'Alumni registration attempt failed',
            },
        };

        $actor = [
            'name'      => $fullName !== '' ? $fullName : ($email !== '' ? $email : 'Registration Applicant'),
            'role'      => 'alumni',
            'campus_id' => $campusId > 0 ? $campusId : null,
        ];

        $details = array_merge([
            'stage'  => $stage,
            'status' => $status,
            'reason' => $reason,
        ], $context);

        if ($campusId > 0) {
            $details['campus_id'] = $campusId;
        } else {
            unset($details['campus_id']);
        }

        try {
            $this->activityModel->logActivity(
                $actor,
                $actionLabel,
                'auth',
                $details,
                'alumni',
                (string) $this->request->getIPAddress(),
                (string) $this->request->getUserAgent()
            );
        } catch (\Throwable $e) {
            log_message('warning', 'Auth::logRegistrationAttempt failed: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    public function signup(): ResponseInterface
    {
        $firstName = \App\Services\TextStandardizer::toPersonTitleCase((string) $this->request->getPost('first_name'));
        $lastName = \App\Services\TextStandardizer::toAlumniSurname((string) $this->request->getPost('last_name'));
        $rawSuffix = (string) $this->request->getPost('suffix');
        $rawCustomSuffix = (string) $this->request->getPost('custom_suffix');
        $campusId = (int) $this->request->getPost('campus_id');
        $campusName = trim((string) $this->request->getPost('campus_name'));
        $college = trim((string) $this->request->getPost('college'));
        $course = trim((string) $this->request->getPost('course'));
        $graduationYear = trim((string) $this->request->getPost('graduation_year'));
        $province = \App\Services\TextStandardizer::toTitleCase((string) $this->request->getPost('province'), true);
        $municipality = \App\Services\TextStandardizer::toTitleCase((string) $this->request->getPost('municipality'), true);
        $barangay = \App\Services\TextStandardizer::toTitleCase((string) $this->request->getPost('barangay'), true);
        $contactNumber = trim((string) $this->request->getPost('contact_number'));
        $email = strtolower(trim((string) $this->request->getPost('email')));
        $rawSex = trim((string) ($this->request->getPost('sex') ?? ''));
        $normalizedSex = \App\Services\AnalyticsService::normalizeOptionalSexInput($rawSex);
        $password = (string) $this->request->getPost('password');
        $confirmPassword = (string) $this->request->getPost('confirm_password');
        $privacyConsentRaw = strtolower(trim((string) $this->request->getPost('privacy_consent')));
        $privacyConsentAccepted = in_array($privacyConsentRaw, ['1', 'true', 'yes', 'on'], true);

        $attemptContext = [
            'first_name'      => $firstName,
            'last_name'       => $lastName,
            'email'           => $email,
            'campus_id'       => $campusId,
            'campus_name'     => $campusName,
            'college'         => $college,
            'course'          => $course,
            'graduation_year' => $graduationYear,
        ];

        $signupLockout = $this->getRateLimitLockoutRemaining('register_submit');
        if ($signupLockout > 0) {
            $this->logRegistrationAttempt('signup_submit', 'blocked', "Rate limited ({$signupLockout}s remaining)", $attemptContext);
            return $this->buildRateLimitResponse(
                "Too many registration attempts. Please wait {$signupLockout} seconds before trying again.",
                $signupLockout
            );
        }

        if (
            $firstName === ''
            || $lastName === ''
            || $campusId <= 0
            || $college === ''
            || $course === ''
            || $graduationYear === ''
            || $province === ''
            || $municipality === ''
            || $barangay === ''
            || $contactNumber === ''
            || $email === ''
            || $password === ''
            || $confirmPassword === ''
        ) {
            $this->logRegistrationAttempt('signup_submit', 'failed', 'Incomplete registration fields', $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please complete all sign up fields.',
            ]);
        }

        $suffixCheck = \App\Models\AlumniModel::normalizeSuffix($rawSuffix, $rawCustomSuffix);
        if (! $suffixCheck['ok']) {
            $this->logRegistrationAttempt('signup_submit', 'failed', (string) ($suffixCheck['error'] ?? 'Invalid suffix'), $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => (string) ($suffixCheck['error'] ?? 'Please provide a valid suffix.'),
            ]);
        }
        $normalizedSuffix = $suffixCheck['value'];

        if ($rawSex !== '' && $normalizedSex === null) {
            $this->logRegistrationAttempt('signup_submit', 'failed', 'Invalid sex option', $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Sex must be Male or Female (or leave blank).',
            ]);
        }

        if (! preg_match('/^\d{4}$/', $graduationYear)) {
            $this->logRegistrationAttempt('signup_submit', 'failed', 'Invalid graduation year', $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please provide a valid graduation year.',
            ]);
        }

        if (! preg_match('/^09\d{9}$/', $contactNumber)) {
            $this->logRegistrationAttempt('signup_submit', 'failed', 'Invalid contact number', $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please provide a valid contact number.',
            ]);
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->logRegistrationAttempt('signup_submit', 'failed', 'Invalid email address', $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please provide a valid email address.',
            ]);
        }

        if ($password !== $confirmPassword) {
            $this->logRegistrationAttempt('signup_submit', 'failed', 'Passwords do not match', $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Passwords do not match.',
            ]);
        }

        $passwordPolicyError = \App\Models\UserAccountModel::validatePasswordStrength($password);
        if ($passwordPolicyError !== null) {
            $this->logRegistrationAttempt('signup_submit', 'failed', 'Weak password', $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $passwordPolicyError,
            ]);
        }

        $verifiedEmail = (string) (session('email_verified_email') ?? '');
        if ($verifiedEmail === '' || strtolower($verifiedEmail) !== $email) {
            $this->logRegistrationAttempt('signup_submit', 'failed', 'Email OTP not verified', $attemptContext);
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Please verify your email address with the 6-digit OTP code before proceeding.',
            ]);
        }

        if (! $privacyConsentAccepted) {
            $this->logRegistrationAttempt('signup_submit', 'failed', 'RA 10173 data privacy consent not accepted', $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'You must read and accept the RA 10173 Data Privacy Notice & Informed Consent before creating an account.',
            ]);
        }

        $alumni = $this->alumniModel->builder()
            ->select('alumni.id, alumni.alumni_id, alumni."FirstName", alumni."LastName", alumni."Email", alumni."GraduationYear", c."Campus_ID", cam."Campus" AS CampusName, c."College_Name" AS College, d."Department_Name" AS Course')
            ->join('colleges c', 'c."College_ID" = alumni."College_ID"', 'inner')
            ->join('campuses cam', 'cam."Campus_ID" = c."Campus_ID"', 'left')
            ->join('departments d', 'd."Department_ID" = alumni."Department_ID"', 'inner')
            ->where('c."Campus_ID"', $campusId)
            ->where('LOWER(alumni."FirstName")', strtolower($firstName))
            ->where('LOWER(alumni."LastName")', strtolower($lastName))
            ->where('LOWER(c."College_Name")', strtolower($college))
            ->where('LOWER(d."Department_Name")', strtolower($course))
            ->where('alumni."GraduationYear"', $graduationYear)
            ->get()
            ->getRowArray();

        if (! is_array($alumni) || empty($alumni)) {
            $state = $this->recordRateLimitAttempt('register_submit', self::REGISTER_MAX_ATTEMPTS, self::REGISTER_WINDOW_SECONDS, self::REGISTER_LOCKOUT_SECONDS);
            if ($state['locked_remaining'] > 0) {
                $this->logRegistrationAttempt('signup_submit', 'blocked', "No matching alumni record; locked for {$state['locked_remaining']}s", $attemptContext);
                return $this->buildRateLimitResponse(
                    "Too many failed registration attempts. Please wait {$state['locked_remaining']} seconds before trying again.",
                    $state['locked_remaining']
                );
            }
            $this->logRegistrationAttempt('signup_submit', 'failed', 'No matching alumni record found', $attemptContext);
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'No matching alumni record was found for the provided signup details.',
            ]);
        }

        if ($campusName === '' && ! empty($alumni['CampusName'])) {
            $attemptContext['campus_name'] = (string) $alumni['CampusName'];
        }

        $existingByEmail = $this->userAccounts->findByEmail($email);
        $currentAlumniId = (int) ($alumni['id'] ?? 0);
        $currentAlumniEmail = strtolower(trim((string) ($alumni['Email'] ?? '')));
        $currentAlumniAccountId = trim((string) ($alumni['alumni_id'] ?? ''));

        if ($currentAlumniEmail !== '') {
            $this->logRegistrationAttempt('signup_submit', 'failed', 'Alumni record already has an email on file', array_merge($attemptContext, ['alumni_record_id' => $currentAlumniId]));
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'This alumni record already has an email on file. Please use that account to log in.',
            ]);
        }

        if (is_array($existingByEmail)) {
            $existingByEmailAccountId = trim((string) ($existingByEmail['account_id'] ?? ''));
            $sameMatchedAccount = $currentAlumniAccountId !== '' && $existingByEmailAccountId === $currentAlumniAccountId;

            if (! $sameMatchedAccount && strtolower(trim((string) ($existingByEmail['Email'] ?? ''))) !== $currentAlumniEmail) {
                $this->logRegistrationAttempt('signup_submit', 'failed', 'Email already exists in user accounts', array_merge($attemptContext, ['alumni_record_id' => $currentAlumniId]));
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false,
                    'message' => 'An account with this email already exists.',
                ]);
            }
        }

        $existingAlumniByEmail = $this->alumniModel->findByEmail($email);
        if (is_array($existingAlumniByEmail) && (int) ($existingAlumniByEmail['id'] ?? 0) !== $currentAlumniId) {
            $this->logRegistrationAttempt('signup_submit', 'failed', 'Email already exists on another alumni record', array_merge($attemptContext, ['alumni_record_id' => $currentAlumniId]));
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'An account with this email already exists.',
            ]);
        }

        // Claim alumni record and create/update user account inside a row-locked DB transaction
        $db = \Config\Database::connect();
        $db->transBegin();
        try {
            $lockedRow = $db->query(
                'SELECT id, alumni_id, "Email" FROM alumni WHERE id = ? FOR UPDATE',
                [$currentAlumniId]
            )->getRowArray();

            if (! is_array($lockedRow)) {
                $db->transRollback();
                return $this->response->setStatusCode(404)->setJSON([
                    'success' => false,
                    'message' => 'No matching alumni record was found.',
                ]);
            }

            if (trim((string) ($lockedRow['Email'] ?? '')) !== '') {
                $db->transRollback();
                $this->logRegistrationAttempt('signup_submit', 'failed', 'Alumni record already claimed (concurrent signup)', array_merge($attemptContext, ['alumni_record_id' => $currentAlumniId]));
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false,
                    'message' => 'This alumni record has already been claimed. Please sign in.',
                ]);
            }

            $standardizedFirst = \App\Services\TextStandardizer::toPersonTitleCase((string) ($alumni['FirstName'] ?? $firstName));
            $standardizedLast = \App\Services\TextStandardizer::toAlumniSurname((string) ($alumni['LastName'] ?? $lastName));

            $alumniUpdatePayload = [
                'FirstName'      => $standardizedFirst,
                'LastName'       => $standardizedLast,
                'Email'          => $email,
                'Province'       => $province,
                'Municipality'   => $municipality,
                'Barangay'       => $barangay,
                'Contact_Number' => $contactNumber,
            ];
            if (\App\Models\AlumniModel::hasSuffixColumn()) {
                $alumniUpdatePayload['suffix'] = $normalizedSuffix;
            }
            if ($normalizedSex !== null) {
                $alumniUpdatePayload['sex'] = $normalizedSex;
            }
            if ($db->fieldExists('consent_accepted_at', 'alumni')) {
                $alumniUpdatePayload['consent_accepted_at'] = date('Y-m-d H:i:s');
            }
            $this->alumniModel->update($currentAlumniId, $alumniUpdatePayload);

            $existingAccount = null;
            if ($currentAlumniAccountId !== '') {
                $existingAccount = $this->userAccounts->findByAccountId($currentAlumniAccountId);
            }
            if (! is_array($existingAccount) && is_array($existingByEmail)) {
                $existingAccount = $existingByEmail;
            }

            $accountPayload = [
                'First_Name' => $standardizedFirst,
                'Last_Name'  => $standardizedLast,
                'Role'       => 'alumni',
                'Email'      => $email,
                'College'    => \App\Services\TextStandardizer::toTitleCase((string) ($alumni['College'] ?? ''), true),
                'Department' => \App\Services\TextStandardizer::toTitleCase((string) ($alumni['Course'] ?? ''), true),
                'account_id' => $currentAlumniAccountId !== '' ? $currentAlumniAccountId : null,
                'Password'   => password_hash($password, PASSWORD_DEFAULT),
            ];

            $saved = false;
            if (is_array($existingAccount)) {
                $existingAccountEmail = (string) ($existingAccount['Email'] ?? '');
                $saved = $this->userAccounts
                    ->where('Email', $existingAccountEmail)
                    ->set($accountPayload)
                    ->update();
            } else {
                $saved = $this->userAccounts->insert($accountPayload) !== false;
            }

            if ($saved === false || $db->transStatus() === false) {
                $db->transRollback();
                $this->logRegistrationAttempt('signup_submit', 'failed', 'Failed to save user account record', array_merge($attemptContext, ['alumni_record_id' => $currentAlumniId]));
                return $this->response->setStatusCode(500)->setJSON([
                    'success' => false,
                    'message' => 'Unable to update your account right now.',
                ]);
            }

            $db->transCommit();
        } catch (\Throwable $txErr) {
            $db->transRollback();
            log_message('error', 'Auth::signup transaction failed: {msg}', ['msg' => $txErr->getMessage()]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to complete registration right now. Please try again.',
            ]);
        }

        // Provision/sync the newly registered alumni account in Supabase Auth (with app_metadata role & account_id)
        $syncResult = $this->supabaseAuth->syncLocalUserToSupabase($accountPayload, $password);
        if (! ($syncResult['success'] ?? false)) {
            log_message('warning', 'Signup Supabase sync notice: ' . ($syncResult['error'] ?? 'unknown'));
        }

        $this->clearRateLimit('register_submit');
        $this->clearRateLimit('register_lookup');
        $this->clearRateLimit('register_otp_send');
        $this->clearRateLimit('register_otp_verify');
        session()->remove(['email_otp_data', 'email_verified_email']);

        $this->logRegistrationAttempt('signup_submit', 'success', 'Alumni account registered successfully', array_merge($attemptContext, [
            'alumni_record_id' => $currentAlumniId,
            'alumni_id'        => $currentAlumniAccountId,
        ]));

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Account updated successfully. You can log in now.',
        ]);
    }

    public function checkSignupRecord(): ResponseInterface
    {
        $firstName = trim((string) $this->request->getPost('first_name'));
        $lastName = trim((string) $this->request->getPost('last_name'));
        $rawSuffix = (string) $this->request->getPost('suffix');
        $rawCustomSuffix = (string) $this->request->getPost('custom_suffix');
        $campusId = (int) $this->request->getPost('campus_id');
        $campusName = trim((string) $this->request->getPost('campus_name'));
        $college = trim((string) $this->request->getPost('college'));
        $course = trim((string) $this->request->getPost('course'));
        $graduationYear = trim((string) $this->request->getPost('graduation_year'));

        $attemptContext = [
            'first_name'      => $firstName,
            'last_name'       => $lastName,
            'campus_id'       => $campusId,
            'campus_name'     => $campusName,
            'college'         => $college,
            'course'          => $course,
            'graduation_year' => $graduationYear,
        ];

        $lookupLockout = $this->getRateLimitLockoutRemaining('register_lookup');
        if ($lookupLockout > 0) {
            $this->logRegistrationAttempt('record_lookup', 'blocked', "Rate limited ({$lookupLockout}s remaining)", $attemptContext);
            return $this->buildRateLimitResponse(
                "Too many record verification attempts. Please wait {$lookupLockout} seconds before trying again.",
                $lookupLockout
            );
        }

        if (
            $firstName === ''
            || $lastName === ''
            || $campusId <= 0
            || $college === ''
            || $course === ''
            || $graduationYear === ''
        ) {
            $this->logRegistrationAttempt('record_lookup', 'failed', 'Incomplete basic information fields', $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $campusId <= 0
                    ? 'Please select your campus before proceeding.'
                    : 'Please complete all basic information fields.',
            ]);
        }

        $suffixCheck = \App\Models\AlumniModel::normalizeSuffix($rawSuffix, $rawCustomSuffix);
        if (! $suffixCheck['ok']) {
            $this->logRegistrationAttempt('record_lookup', 'failed', (string) ($suffixCheck['error'] ?? 'Invalid suffix'), $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => (string) ($suffixCheck['error'] ?? 'Please provide a valid suffix.'),
            ]);
        }

        if (! preg_match('/^\d{4}$/', $graduationYear)) {
            $this->logRegistrationAttempt('record_lookup', 'failed', 'Invalid graduation year', $attemptContext);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please provide a valid graduation year.',
            ]);
        }

        $alumni = $this->alumniModel->builder()
            ->select('alumni.id, alumni."Email", cam."Campus" AS CampusName')
            ->join('colleges c', 'c."College_ID" = alumni."College_ID"', 'inner')
            ->join('campuses cam', 'cam."Campus_ID" = c."Campus_ID"', 'left')
            ->join('departments d', 'd."Department_ID" = alumni."Department_ID"', 'inner')
            ->where('c."Campus_ID"', $campusId)
            ->where('LOWER(alumni."FirstName")', strtolower($firstName))
            ->where('LOWER(alumni."LastName")', strtolower($lastName))
            ->where('LOWER(c."College_Name")', strtolower($college))
            ->where('LOWER(d."Department_Name")', strtolower($course))
            ->where('alumni."GraduationYear"', $graduationYear)
            ->get()
            ->getRowArray();

        if (! is_array($alumni) || empty($alumni)) {
            $state = $this->recordRateLimitAttempt('register_lookup', self::REGISTER_MAX_ATTEMPTS, self::REGISTER_WINDOW_SECONDS, self::REGISTER_LOCKOUT_SECONDS);
            if ($state['locked_remaining'] > 0) {
                $this->logRegistrationAttempt('record_lookup', 'blocked', "No matching alumni record; locked for {$state['locked_remaining']}s", $attemptContext);
                return $this->buildRateLimitResponse(
                    "Too many failed record lookup attempts. Please wait {$state['locked_remaining']} seconds before trying again.",
                    $state['locked_remaining']
                );
            }
            $this->logRegistrationAttempt('record_lookup', 'failed', 'No matching alumni record found', array_merge($attemptContext, [
                'remaining_attempts' => $state['remaining_attempts'],
            ]));
            return $this->response->setStatusCode(404)->setJSON([
                'success'            => false,
                'remaining_attempts' => $state['remaining_attempts'],
                'message'            => "No matching alumni record was found for the provided basic information. ({$state['remaining_attempts']} attempt(s) remaining)",
            ]);
        }

        if ($campusName === '' && ! empty($alumni['CampusName'])) {
            $attemptContext['campus_name'] = (string) $alumni['CampusName'];
        }

        if (trim((string) ($alumni['Email'] ?? '')) !== '') {
            $state = $this->recordRateLimitAttempt('register_lookup', self::REGISTER_MAX_ATTEMPTS, self::REGISTER_WINDOW_SECONDS, self::REGISTER_LOCKOUT_SECONDS);
            if ($state['locked_remaining'] > 0) {
                $this->logRegistrationAttempt('record_lookup', 'blocked', "Alumni already registered; locked for {$state['locked_remaining']}s", $attemptContext);
                return $this->buildRateLimitResponse(
                    "Too many record lookup attempts. Please wait {$state['locked_remaining']} seconds before trying again.",
                    $state['locked_remaining']
                );
            }
            $this->logRegistrationAttempt('record_lookup', 'failed', 'Alumni record already has an email on file', array_merge($attemptContext, [
                'alumni_record_id' => (int) ($alumni['id'] ?? 0),
            ]));
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'This alumni record already has an email on file. Please use that account to log in.',
            ]);
        }

        $this->clearRateLimit('register_lookup');
        $this->logRegistrationAttempt('record_lookup', 'success', 'Matching alumni record verified for registration', array_merge($attemptContext, [
            'alumni_record_id' => (int) ($alumni['id'] ?? 0),
        ]));

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Matching alumni record found.',
        ]);
    }

    public function logout(): ResponseInterface
    {
        $user = session('auth_user');
        $supabaseSession = session('supabase_session');

        if (is_array($supabaseSession) && ! empty($supabaseSession['access_token'])) {
            try {
                $this->supabaseAuth->signOut((string) $supabaseSession['access_token']);
            } catch (\Throwable $e) {
                log_message('warning', 'Auth::logout Supabase signOut skipped: {msg}', ['msg' => $e->getMessage()]);
            }
        }

        if (is_array($user)) {
            try {
                $this->activityModel->logActivity(
                    $user,
                    'User logged out',
                    'auth',
                    ['email' => $user['email'] ?? ''],
                    activity_user_type_for_role($user['role'] ?? ''),
                    (string) $this->request->getIPAddress(),
                    (string) $this->request->getUserAgent()
                );
            } catch (\Throwable $e) {
                log_message('warning', 'Auth::logout activity logging skipped: {msg}', ['msg' => $e->getMessage()]);
            }
        }

        session()->remove(['auth_user', 'supabase_session']);
        session()->destroy();

        $sessionCookieName = (string) (config('Session')->cookieName ?? 'ci_session');
        $this->response->deleteCookie($sessionCookieName);

        return $this->response->setJSON([
            'success'  => true,
            'redirect' => base_url('/'),
        ]);
    }

    public function sendEmailOtp(): ResponseInterface
    {
        $otpSendLockout = $this->getRateLimitLockoutRemaining('register_otp_send');
        if ($otpSendLockout > 0) {
            Activity_Model::recordSecurity(
                'OTP Request Rate Limited',
                'authentication',
                "Blocked OTP send request due to rate-limit lockout ({$otpSendLockout}s remaining).",
                ['status' => 'blocked', 'retry_after' => $otpSendLockout],
                $this->request
            );
            return $this->buildRateLimitResponse(
                "Too many verification code requests. Please wait {$otpSendLockout} seconds before trying again.",
                $otpSendLockout
            );
        }

        $email = strtolower(trim((string) $this->request->getPost('email')));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please provide a valid email address.',
            ]);
        }

        // Allow all valid email domains (including @ustp.edu.ph, @gmail.com, etc.)

        // Check if email already registered in user_accounts
        $existingAccount = $this->userAccounts->findByEmail($email);
        if (is_array($existingAccount)) {
            Activity_Model::record(
                'Registration OTP Rejected (Duplicate Email)',
                'authentication',
                "Rejected OTP request for already-registered email {$email}.",
                ['user' => ['id' => 0, 'name' => $email, 'role' => 'guest', 'email' => $email], 'event_type' => 'auth', 'status' => 'failed', 'email' => $email],
                $this->request
            );
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'An account with this email already exists. Please sign in.',
            ]);
        }

        // Check if email already assigned in alumni records
        $existingAlumni = $this->alumniModel->findByEmail($email);
        if (is_array($existingAlumni)) {
            Activity_Model::record(
                'Registration OTP Rejected (Duplicate Alumni Email)',
                'authentication',
                "Rejected OTP request for email already linked to an alumni record ({$email}).",
                ['user' => ['id' => 0, 'name' => $email, 'role' => 'guest', 'email' => $email], 'event_type' => 'auth', 'status' => 'failed', 'email' => $email],
                $this->request
            );
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'This email is already associated with an alumni record. Please sign in.',
            ]);
        }

        // Check cooldown (60 seconds)
        $otpData = session('email_otp_data');
        $now = time();
        if (is_array($otpData) && isset($otpData['last_sent']) && ($now - (int) $otpData['last_sent']) < 60) {
            $remaining = 60 - ($now - (int) $otpData['last_sent']);
            return $this->response->setStatusCode(429)->setJSON([
                'success'            => false,
                'message'            => "Please wait {$remaining} seconds before requesting a new code.",
                'cooldown_remaining' => $remaining,
            ]);
        }

        // Track OTP send requests against brute-force / mail flooding (max 5 sends per 10 minutes)
        $otpSendState = $this->recordRateLimitAttempt('register_otp_send', self::REGISTER_MAX_ATTEMPTS, 600, self::REGISTER_LOCKOUT_SECONDS);
        if ($otpSendState['locked_remaining'] > 0) {
            return $this->buildRateLimitResponse(
                "Too many verification code requests. Please wait {$otpSendState['locked_remaining']} seconds before requesting another code.",
                $otpSendState['locked_remaining']
            );
        }

        $otp = (string) random_int(100000, 999999);

        session()->set('email_otp_data', [
            'email'      => $email,
            'otp_hash'   => password_hash($otp, PASSWORD_DEFAULT),
            'expires_at' => $now + 600, // 10 minutes
            'attempts'   => 0,
            'last_sent'  => $now,
        ]);

        // If email was previously marked verified with a different address, remove it
        if (session('email_verified_email') !== $email) {
            session()->remove('email_verified_email');
        }

        $mailSent = false;
        try {
            $emailConfig = config('Email');

            $fromEmail = ! empty($emailConfig->fromEmail) ? $emailConfig->fromEmail : 'noreply@alumni-tracer.edu.ph';
            $fromName = ! empty($emailConfig->fromName) ? $emailConfig->fromName : 'Alumni Tracer Portal';
            $subject = 'Alumni Tracer Portal - Email Verification Code';

            $htmlMessage = '
            <div style="max-width: 560px; margin: 0 auto; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; background: #ffffff; border-radius: 12px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 12px rgba(0,0,0,0.06);">
                <div style="background: linear-gradient(135deg, #2563eb 0%, #1e40af 100%); padding: 28px 24px; text-align: center; color: #ffffff;">
                    <h1 style="margin: 0; font-size: 22px; font-weight: 700; letter-spacing: -0.3px;">Alumni Tracer Portal</h1>
                    <p style="margin: 6px 0 0; font-size: 14px; opacity: 0.85;">Official Graduate Verification</p>
                </div>
                <div style="padding: 32px 24px; color: #1e293b;">
                    <p style="font-size: 15px; line-height: 1.6; margin: 0 0 20px;">Hello,</p>
                    <p style="font-size: 15px; line-height: 1.6; margin: 0 0 24px;">Thank you for registering with the Alumni Tracer Portal. To verify that this email belongs to you, please enter the following 6-digit verification code:</p>
                    <div style="background: #f8fafc; border: 1.5px dashed #3b82f6; border-radius: 10px; padding: 20px; text-align: center; margin: 0 0 24px;">
                        <span style="font-size: 36px; font-weight: 800; letter-spacing: 8px; color: #1d4ed8; font-family: monospace;">' . $otp . '</span>
                    </div>
                    <p style="font-size: 13px; color: #64748b; line-height: 1.5; margin: 0 0 16px;">This code is valid for <strong>10 minutes</strong>. If you did not request this verification code, you can safely ignore this email.</p>
                </div>
                <div style="background: #f8fafc; padding: 16px 24px; border-top: 1px solid #e2e8f0; text-align: center; font-size: 12px; color: #94a3b8;">
                    &copy; ' . date('Y') . ' Alumni Tracer Portal. All rights reserved.
                </div>
            </div>';

            $mailSent = $this->authEmail->sendEmail(
                $fromEmail,
                $fromName,
                $email,
                $subject,
                $htmlMessage,
                '',
                $emailConfig
            );
        } catch (\Throwable $e) {
            log_message('error', 'OTP Email Send Error: ' . $e->getMessage());
        }

        if (! $mailSent) {
            session()->remove('email_otp_data');
            log_message('error', "Sign-up OTP email delivery failed for {$email}.");
            Activity_Model::record(
                'Registration OTP Send Failed',
                'authentication',
                "Failed to deliver registration OTP email to {$email}.",
                ['user' => ['id' => 0, 'name' => $email, 'role' => 'guest', 'email' => $email], 'event_type' => 'auth', 'status' => 'failed', 'email' => $email],
                $this->request
            );

            return $this->response->setStatusCode(503)->setJSON([
                'success'   => false,
                'mail_sent' => false,
                'message'   => 'Unable to send the verification code email right now. Please verify your email address and try again in a moment.',
            ]);
        }

        log_message('info', "Sign-up OTP email delivered successfully to {$email}.");
        Activity_Model::record(
            'Registration OTP Sent',
            'authentication',
            "Sent 6-digit registration verification OTP to {$email}.",
            ['user' => ['id' => 0, 'name' => $email, 'role' => 'guest', 'email' => $email], 'event_type' => 'auth', 'status' => 'success', 'email' => $email],
            $this->request
        );

        return $this->response->setJSON([
            'success'    => true,
            'message'    => "A 6-digit verification code has been sent to {$email}.",
            'expires_in' => 600,
            'cooldown'   => 60,
            'mail_sent'  => true,
        ]);
    }

    public function verifyEmailOtp(): ResponseInterface
    {
        $otpVerifyLockout = $this->getRateLimitLockoutRemaining('register_otp_verify');
        if ($otpVerifyLockout > 0) {
            Activity_Model::recordSecurity(
                'OTP Verification Rate Limited',
                'authentication',
                "Blocked OTP verification attempt due to rate-limit lockout ({$otpVerifyLockout}s remaining).",
                ['status' => 'blocked', 'retry_after' => $otpVerifyLockout],
                $this->request
            );
            return $this->buildRateLimitResponse(
                "Too many invalid OTP attempts. Please wait {$otpVerifyLockout} seconds before trying again.",
                $otpVerifyLockout
            );
        }

        $email = strtolower(trim((string) $this->request->getPost('email')));
        $otp = trim((string) $this->request->getPost('otp'));

        if ($email === '' || $otp === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please enter both your email and the 6-digit verification code.',
            ]);
        }

        if (! preg_match('/^\d{6}$/', $otp)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'The verification code must be exactly 6 digits.',
            ]);
        }

        $otpData = session('email_otp_data');

        if (! is_array($otpData) || empty($otpData['email'])) {
            Activity_Model::record(
                'OTP Verification Failed (No Active Code)',
                'authentication',
                "OTP verification attempted for {$email} without an active verification code.",
                ['user' => ['id' => 0, 'name' => $email, 'role' => 'guest', 'email' => $email], 'event_type' => 'auth', 'status' => 'failed', 'email' => $email],
                $this->request
            );
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'No active verification code found. Please click "Send Code" first.',
            ]);
        }

        if (strtolower((string) $otpData['email']) !== $email) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'The email address does not match the active verification request.',
            ]);
        }

        if (time() > (int) ($otpData['expires_at'] ?? 0)) {
            Activity_Model::record(
                'OTP Verification Failed (Expired)',
                'authentication',
                "Expired registration OTP attempt for {$email}.",
                ['user' => ['id' => 0, 'name' => $email, 'role' => 'guest', 'email' => $email], 'event_type' => 'auth', 'status' => 'failed', 'email' => $email],
                $this->request
            );
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'The verification code has expired. Please click "Resend Code".',
            ]);
        }

        $attempts = (int) ($otpData['attempts'] ?? 0);
        if ($attempts >= 5) {
            Activity_Model::recordSecurity(
                'OTP Verification Blocked (Too Many Attempts)',
                'authentication',
                "Blocked registration OTP verification for {$email} after repeated invalid codes.",
                ['user' => ['id' => 0, 'name' => $email, 'role' => 'guest', 'email' => $email], 'status' => 'blocked', 'email' => $email],
                $this->request
            );
            return $this->response->setStatusCode(429)->setJSON([
                'success' => false,
                'message' => 'Too many invalid attempts. Please click "Resend Code" for a new code.',
            ]);
        }

        if (! password_verify($otp, (string) ($otpData['otp_hash'] ?? ''))) {
            $otpData['attempts'] = $attempts + 1;
            session()->set('email_otp_data', $otpData);
            $state = $this->recordRateLimitAttempt('register_otp_verify', self::REGISTER_MAX_ATTEMPTS, self::REGISTER_WINDOW_SECONDS, self::REGISTER_LOCKOUT_SECONDS);
            Activity_Model::record(
                'OTP Verification Failed (Invalid Code)',
                'authentication',
                "Invalid registration OTP entered for {$email} (attempt {$otpData['attempts']}).",
                [
                    'user'       => ['id' => 0, 'name' => $email, 'role' => 'guest', 'email' => $email],
                    'event_type' => $state['locked_remaining'] > 0 ? 'security' : 'auth',
                    'status'     => $state['locked_remaining'] > 0 ? 'blocked' : 'failed',
                    'email'      => $email,
                    'attempts'   => $otpData['attempts'],
                ],
                $this->request
            );
            if ($state['locked_remaining'] > 0) {
                return $this->buildRateLimitResponse(
                    "Too many invalid verification attempts. Please wait {$state['locked_remaining']} seconds before trying again.",
                    $state['locked_remaining']
                );
            }
            $remaining = min(max(0, 5 - $otpData['attempts']), $state['remaining_attempts']);

            return $this->response->setStatusCode(422)->setJSON([
                'success'            => false,
                'remaining_attempts' => $remaining,
                'message'            => "Invalid verification code. {$remaining} attempt(s) remaining.",
            ]);
        }

        // Verification successful
        $this->clearRateLimit('register_otp_verify');
        session()->set('email_verified_email', $email);
        Activity_Model::record(
            'Registration Email OTP Verified',
            'authentication',
            "Verified email ownership via 6-digit OTP for {$email}.",
            ['user' => ['id' => 0, 'name' => $email, 'role' => 'guest', 'email' => $email], 'event_type' => 'auth', 'status' => 'success', 'email' => $email],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Email address verified successfully!',
            'email'   => $email,
        ]);
    }

    public function getOtpStatus(): ResponseInterface
    {
        $verifiedEmail = (string) (session('email_verified_email') ?? '');
        $otpData = session('email_otp_data');
        $now = time();

        $cooldownRemaining = 0;
        $expiresRemaining = 0;
        $pendingEmail = null;

        if (is_array($otpData) && ! empty($otpData['email'])) {
            $pendingEmail = (string) $otpData['email'];
            $lastSent = (int) ($otpData['last_sent'] ?? 0);
            $expiresAt = (int) ($otpData['expires_at'] ?? 0);

            $cooldownRemaining = max(0, 60 - ($now - $lastSent));
            $expiresRemaining = max(0, $expiresAt - $now);
        }

        $loginLockoutRemaining = max(
            $this->getRateLimitLockoutRemaining('login_device'),
            $this->getRateLimitLockoutRemaining('login_last')
        );
        $registerLockoutRemaining = max(
            $this->getRateLimitLockoutRemaining('register_lookup'),
            $this->getRateLimitLockoutRemaining('register_otp_send', 600),
            $this->getRateLimitLockoutRemaining('register_otp_verify'),
            $this->getRateLimitLockoutRemaining('register_submit')
        );

        return $this->response->setJSON([
            'verified_email'             => $verifiedEmail !== '' ? $verifiedEmail : null,
            'pending_email'              => $pendingEmail,
            'has_pending_otp'            => $pendingEmail !== null && $expiresRemaining > 0,
            'cooldown_remaining'         => $cooldownRemaining,
            'expires_remaining'          => $expiresRemaining,
            'login_lockout_remaining'    => $loginLockoutRemaining,
            'login_locked_until'         => $loginLockoutRemaining > 0 ? ($now + $loginLockoutRemaining) : 0,
            'register_lockout_remaining' => $registerLockoutRemaining,
            'register_locked_until'      => $registerLockoutRemaining > 0 ? ($now + $registerLockoutRemaining) : 0,
        ]);
    }

    public function sessionStatus(): ResponseInterface
    {
        $user = session('auth_user');
        $supabaseSession = session('supabase_session');

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return $this->response->setJSON([
            'loggedIn' => $user !== null,
            'user'     => $user,
            'supabase' => [
                'authenticated' => is_array($supabaseSession) && ! empty($supabaseSession['access_token']),
                'provider'      => is_array($user) ? ($user['auth_provider'] ?? 'supabase') : null,
                'expires_at'    => is_array($supabaseSession) ? ($supabaseSession['expires_at'] ?? null) : null,
            ],
        ]);
    }

    public function refreshSession(): ResponseInterface
    {
        $authUser = session('auth_user');
        if (! is_array($authUser) || empty($authUser['email'])) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized. An active authenticated session is required.',
            ]);
        }

        $supabaseSession = session('supabase_session');
        $refreshToken = is_array($supabaseSession) ? trim((string) ($supabaseSession['refresh_token'] ?? '')) : '';

        if ($refreshToken === '') {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'No active refresh token available.',
            ]);
        }

        $result = $this->supabaseAuth->refreshSession($refreshToken);
        if (! $result['success'] || empty($result['session'])) {
            Activity_Model::record(
                'Session Refresh Failed',
                'authentication',
                'Failed to refresh active Supabase session token.',
                ['user' => $authUser, 'event_type' => 'auth', 'status' => 'failed', 'error_message' => (string) ($result['error'] ?? 'Refresh failed')],
                $this->request
            );
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => $result['error'] ?? 'Failed to refresh Supabase session.',
            ]);
        }

        session()->set('supabase_session', $result['session']);

        return $this->response->setJSON([
            'success'  => true,
            'message'  => 'Session refreshed.',
            'supabase' => [
                'authenticated' => true,
                'expires_at'    => $result['session']['expires_at'] ?? null,
            ],
        ]);
    }

    public function me(): ResponseInterface
    {
        $user = session('auth_user');
        if (! is_array($user)) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'user'    => $user,
        ]);
    }

    private function passwordMatches(string $plainPassword, string $storedPassword): bool
    {
        if ($storedPassword === '') {
            return false;
        }
        // Strictly verify hashed passwords via password_verify only — never allow pass-the-hash fallback
        if (\App\Models\UserAccountModel::isHashedPassword($storedPassword)) {
            return password_verify($plainPassword, $storedPassword);
        }

        return hash_equals($storedPassword, $plainPassword);
    }

    private function handleFailedLoginAttempt(string $identifierScope, string $reason): ResponseInterface
    {
        try {
            $this->activityModel->logActivity(
                ['id' => 0, 'name' => $identifierScope !== '' ? $identifierScope : 'Unknown User', 'role' => 'guest'],
                'Failed Login',
                'authentication',
                [
                    'module' => 'authentication',
                    'status' => 'failed',
                    'reason' => $reason,
                ],
                'guest',
                $this->request->getIPAddress(),
                (string) $this->request->getUserAgent()
            );
        } catch (\Throwable) {
            // Never block login error response
        }

        $deviceState = $this->recordRateLimitAttempt(
            'login_device',
            self::LOGIN_MAX_ATTEMPTS,
            self::LOGIN_WINDOW_SECONDS,
            self::LOGIN_LOCKOUT_SECONDS
        );
        $lastState = $this->recordRateLimitAttempt(
            'login_last',
            self::LOGIN_MAX_ATTEMPTS,
            self::LOGIN_WINDOW_SECONDS,
            self::LOGIN_LOCKOUT_SECONDS
        );
        $idState = $this->recordRateLimitAttempt(
            $identifierScope,
            self::LOGIN_MAX_ATTEMPTS,
            self::LOGIN_WINDOW_SECONDS,
            self::LOGIN_LOCKOUT_SECONDS
        );

        $lockedRemaining = max($deviceState['locked_remaining'], $lastState['locked_remaining'], $idState['locked_remaining']);
        if ($lockedRemaining > 0) {
            Activity_Model::recordSecurity(
                'Login Rate Limit Lockout',
                'authentication',
                "Locked login attempts for {$identifierScope} ({$lockedRemaining}s remaining).",
                [
                    'user'        => ['id' => 0, 'name' => $identifierScope !== '' ? $identifierScope : 'Unknown User', 'role' => 'guest'],
                    'status'      => 'blocked',
                    'retry_after' => $lockedRemaining,
                    'reason'      => $reason,
                ],
                $this->request
            );
            return $this->buildRateLimitResponse(
                "Too many failed login attempts. Please wait {$lockedRemaining} seconds before trying again.",
                $lockedRemaining
            );
        }

        $remaining = min($deviceState['remaining_attempts'], $lastState['remaining_attempts'], $idState['remaining_attempts']);

        return $this->response->setStatusCode(401)->setJSON([
            'success'            => false,
            'remaining_attempts' => $remaining,
            'message'            => "{$reason} Please try again. ({$remaining} attempt(s) remaining)",
        ]);
    }

    private function buildRateLimitResponse(string $message, int $retryAfter): ResponseInterface
    {
        $retryAfter = max(1, $retryAfter);
        $lockedUntil = time() + $retryAfter;

        return $this->response
            ->setStatusCode(429)
            ->setHeader('Retry-After', (string) $retryAfter)
            ->setJSON([
                'success'            => false,
                'rate_limited'       => true,
                'retry_after'        => $retryAfter,
                'cooldown_remaining' => $retryAfter,
                'locked_until'       => $lockedUntil,
                'remaining_attempts' => 0,
                'message'            => $message,
            ]);
    }

    /**
     * Resolves a server-side client throttling key derived strictly from the verified
     * remote IP address (never client-controlled X-Device-Id / X-Device-Fingerprint headers).
     */
    private function getClientDeviceKey(): string
    {
        $ip = trim((string) $this->request->getIPAddress());
        if ($ip === '') {
            $ip = 'unknown';
        }

        return 'ip|' . $ip;
    }

    /**
     * @return array{attempts: int, window_started_at: int, locked_until: int}
     */
    private function readRateLimitBucket(string $scope, int $windowSeconds): array
    {
        $now = time();
        $deviceHash = substr(hash('sha256', $this->getClientDeviceKey() . '|' . $scope), 0, 32);
        $cacheKey = 'auth_rl_dev_' . $deviceHash;
        $sessionKey = 'auth_rl_dev_' . md5($scope);

        $default = [
            'attempts'          => 0,
            'window_started_at' => $now,
            'locked_until'      => 0,
        ];

        $cacheBucket = null;
        try {
            $cacheBucket = cache()->get($cacheKey);
        } catch (\Throwable $e) {
            $cacheBucket = null;
        }

        $sessionBucket = session($sessionKey);
        $bucket = is_array($cacheBucket) ? $cacheBucket : (is_array($sessionBucket) ? $sessionBucket : $default);

        // Take the stricter state if both exist
        if (is_array($cacheBucket) && is_array($sessionBucket)) {
            $bucket['attempts'] = max((int) ($cacheBucket['attempts'] ?? 0), (int) ($sessionBucket['attempts'] ?? 0));
            $bucket['locked_until'] = max((int) ($cacheBucket['locked_until'] ?? 0), (int) ($sessionBucket['locked_until'] ?? 0));
            $bucket['window_started_at'] = min(
                (int) ($cacheBucket['window_started_at'] ?? $now),
                (int) ($sessionBucket['window_started_at'] ?? $now)
            );
        }

        $lockedUntil = (int) ($bucket['locked_until'] ?? 0);
        $windowStart = (int) ($bucket['window_started_at'] ?? $now);

        if ($lockedUntil > 0 && $now >= $lockedUntil) {
            $this->clearRateLimit($scope);
            return $default;
        }
        if ($lockedUntil === 0 && ($now - $windowStart) >= $windowSeconds) {
            $this->clearRateLimit($scope);
            return $default;
        }

        return [
            'attempts'          => (int) ($bucket['attempts'] ?? 0),
            'window_started_at' => $windowStart,
            'locked_until'      => $lockedUntil,
        ];
    }

    private function writeRateLimitBucket(string $scope, array $bucket, int $ttlSeconds): void
    {
        $deviceHash = substr(hash('sha256', $this->getClientDeviceKey() . '|' . $scope), 0, 32);
        $cacheKey = 'auth_rl_dev_' . $deviceHash;
        $sessionKey = 'auth_rl_dev_' . md5($scope);

        session()->set($sessionKey, $bucket);
        try {
            cache()->save($cacheKey, $bucket, max(60, $ttlSeconds));
        } catch (\Throwable $e) {
            // Non-blocking if cache driver is unavailable
        }
    }

    private function getRateLimitLockoutRemaining(string $scope, int $windowSeconds = 300): int
    {
        $bucket = $this->readRateLimitBucket($scope, $windowSeconds);
        $lockedUntil = (int) ($bucket['locked_until'] ?? 0);
        $now = time();

        return $lockedUntil > $now ? ($lockedUntil - $now) : 0;
    }

    /**
     * @return array{attempts: int, remaining_attempts: int, locked_remaining: int}
     */
    private function recordRateLimitAttempt(
        string $scope,
        int $maxAttempts,
        int $windowSeconds,
        int $lockoutSeconds
    ): array {
        $now = time();
        $bucket = $this->readRateLimitBucket($scope, $windowSeconds);

        if ($bucket['locked_until'] > $now) {
            return [
                'attempts'           => $bucket['attempts'],
                'remaining_attempts' => 0,
                'locked_remaining'   => $bucket['locked_until'] - $now,
            ];
        }

        $bucket['attempts']++;
        $lockedRemaining = 0;

        if ($bucket['attempts'] >= $maxAttempts) {
            $bucket['locked_until'] = $now + $lockoutSeconds;
            $lockedRemaining = $lockoutSeconds;
        }

        $ttl = $lockedRemaining > 0 ? $lockoutSeconds : $windowSeconds;
        $this->writeRateLimitBucket($scope, $bucket, $ttl);

        return [
            'attempts'           => $bucket['attempts'],
            'remaining_attempts' => max(0, $maxAttempts - $bucket['attempts']),
            'locked_remaining'   => $lockedRemaining,
        ];
    }

    /**
     * Initiate a password reset email without enumerating valid accounts.
     *
     * Generates a Supabase Auth recovery link via the Admin API and sends the reset email
     * through the app's configured mail account (named dynamically from that sending account),
     * falling back to Supabase Auth's built-in mailer only if the Admin API or app mailer fails.
     */
    public function forgotPassword(): ResponseInterface
    {
        $lockout = $this->getRateLimitLockoutRemaining('forgot_password');
        if ($lockout > 0) {
            Activity_Model::recordSecurity(
                'Password Recovery Rate Limited',
                'authentication',
                "Blocked password recovery request due to rate-limit lockout ({$lockout}s remaining).",
                ['status' => 'blocked', 'retry_after' => $lockout],
                $this->request
            );
            return $this->buildRateLimitResponse(
                "Too many password reset requests. Please wait {$lockout} seconds before trying again.",
                $lockout
            );
        }

        $json = $this->getJsonPayloadSafe();
        $email = strtolower(trim((string) ($this->request->getPost('email') ?? ($json['email'] ?? ''))));
        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please enter a valid email address.',
            ]);
        }

        $rl = $this->recordRateLimitAttempt('forgot_password', 5, 600, 300);
        if ($rl['locked_remaining'] > 0) {
            Activity_Model::recordSecurity(
                'Password Recovery Rate Limited',
                'authentication',
                "Rate-limited password recovery requests for {$email} ({$rl['locked_remaining']}s remaining).",
                ['user' => ['id' => 0, 'name' => $email, 'role' => 'guest', 'email' => $email], 'status' => 'blocked', 'email' => $email],
                $this->request
            );
            return $this->buildRateLimitResponse(
                "Too many password reset requests. Please wait {$rl['locked_remaining']} seconds before trying again.",
                $rl['locked_remaining']
            );
        }

        $redirectTo = base_url('/');
        $localAccount = null;
        try {
            $localAccount = $this->userAccounts->findByEmail($email);
        } catch (\Throwable $e) {
            log_message('warning', 'Auth::forgotPassword local lookup notice: {msg}', ['msg' => $e->getMessage()]);
        }

        $accountStatus = is_array($localAccount)
            ? strtolower(trim((string) ($localAccount['status'] ?? $localAccount['Status'] ?? 'active')))
            : 'active';
        $isRestrictedAccount = is_array($localAccount)
            && in_array($accountStatus, ['inactive', 'deactivated', 'disabled', 'locked', 'suspended'], true);

        if (! $isRestrictedAccount) {
            $linkResult = $this->supabaseAuth->generatePasswordRecoveryLink($email, $redirectTo);

            // If an active local account has not yet been provisioned in Supabase Auth, sync it first
            if (
                ! ($linkResult['success'] ?? false)
                && ! empty($linkResult['not_found'])
                && is_array($localAccount)
            ) {
                $syncResult = $this->supabaseAuth->syncLocalUserToSupabase($localAccount);
                if ($syncResult['success'] ?? false) {
                    $linkResult = $this->supabaseAuth->generatePasswordRecoveryLink($email, $redirectTo);
                }
            }

            if (($linkResult['success'] ?? false) && ! empty($linkResult['action_link'])) {
                $mailResult = $this->authEmail->sendPasswordResetEmail(
                    $email,
                    (string) $linkResult['action_link'],
                    $localAccount,
                    is_array($linkResult['user'] ?? null) ? $linkResult['user'] : null
                );

                if ($mailResult['sent']) {
                    log_message('info', 'Password reset email delivered to {email} as "{sender}" <{from}>.', [
                        'email'  => $email,
                        'sender' => $mailResult['from_name'],
                        'from'   => $mailResult['from_email'],
                    ]);
                } else {
                    log_message('warning', 'Auth::forgotPassword custom email delivery failed for {email}; falling back to Supabase Auth recovery email.', [
                        'email' => $email,
                    ]);
                    $fallback = $this->supabaseAuth->sendPasswordRecovery($email, $redirectTo);
                    if (! ($fallback['success'] ?? false)) {
                        log_message('warning', 'Auth::forgotPassword Supabase fallback notice: {msg}', [
                            'msg' => $fallback['error'] ?? 'unknown',
                        ]);
                    }
                }
            } elseif (! empty($linkResult['not_found'])) {
                log_message('debug', 'Auth::forgotPassword ignored non-existent account request for {email}.', [
                    'email' => $email,
                ]);
            } else {
                log_message('warning', 'Auth::forgotPassword generatePasswordRecoveryLink notice: {msg}', [
                    'msg' => $linkResult['error'] ?? 'unknown',
                ]);
                if ($this->supabaseAuth->isConfigured()) {
                    $fallback = $this->supabaseAuth->sendPasswordRecovery($email, $redirectTo);
                    if (! ($fallback['success'] ?? false)) {
                        log_message('warning', 'Auth::forgotPassword Supabase fallback notice: {msg}', [
                            'msg' => $fallback['error'] ?? 'unknown',
                        ]);
                    }
                }
            }
        } else {
            log_message('info', 'Auth::forgotPassword skipped recovery email for restricted account {email} ({status}).', [
                'email'  => $email,
                'status' => $accountStatus,
            ]);
        }

        // Record password recovery request internally (never leaking link/token or account existence to client)
        $recoveryActor = is_array($localAccount)
            ? [
                'id'        => (int) ($localAccount['id'] ?? 0),
                'name'      => trim((string) (($localAccount['First_Name'] ?? '') . ' ' . ($localAccount['Last_Name'] ?? ''))) ?: $email,
                'role'      => normalize_role((string) ($localAccount['Role'] ?? 'alumni')),
                'email'     => $email,
                'campus_id' => isset($localAccount['Campus']) && is_numeric($localAccount['Campus']) ? (int) $localAccount['Campus'] : null,
            ]
            : ['id' => 0, 'name' => $email, 'role' => 'guest', 'email' => $email];

        Activity_Model::record(
            $isRestrictedAccount ? 'Password Recovery Blocked (Restricted Account)' : 'Password Recovery Requested',
            'authentication',
            $isRestrictedAccount
                ? "Skipped password recovery for restricted account {$email} ({$accountStatus})."
                : "Password recovery requested for {$email}.",
            [
                'user'       => $recoveryActor,
                'event_type' => $isRestrictedAccount ? 'security' : 'auth',
                'status'     => $isRestrictedAccount ? 'blocked' : 'success',
                'email'      => $email,
            ],
            $this->request
        );

        // Always return the same neutral message to prevent email enumeration
        return $this->response->setJSON([
            'success' => true,
            'message' => 'If an account with that email exists, a password reset link has been sent. Please check your inbox and spam folder.',
        ]);
    }

    /**
     * Complete password reset using a Supabase Auth recovery JWT from the emailed link.
     */
    public function resetPassword(): ResponseInterface
    {
        $lockout = $this->getRateLimitLockoutRemaining('reset_password');
        if ($lockout > 0) {
            Activity_Model::recordSecurity(
                'Password Reset Rate Limited',
                'authentication',
                "Blocked password reset submission due to rate-limit lockout ({$lockout}s remaining).",
                ['status' => 'blocked', 'retry_after' => $lockout],
                $this->request
            );
            return $this->buildRateLimitResponse(
                "Too many reset attempts. Please wait {$lockout} seconds before trying again.",
                $lockout
            );
        }

        $json = $this->getJsonPayloadSafe();
        $accessToken = trim((string) ($this->request->getPost('access_token') ?? ($json['access_token'] ?? '')));
        $newPassword = (string) ($this->request->getPost('password') ?? ($json['password'] ?? ''));
        $confirmPassword = (string) ($this->request->getPost('confirm_password') ?? ($json['confirm_password'] ?? ''));

        if ($accessToken === '') {
            Activity_Model::record(
                'Password Reset Failed',
                'authentication',
                'Password reset failed: missing recovery token.',
                ['user' => ['id' => 0, 'name' => 'Guest', 'role' => 'guest'], 'event_type' => 'auth', 'status' => 'failed', 'error_message' => 'Missing password reset token.'],
                $this->request
            );
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Missing or expired password reset token. Please request a new reset link.',
            ]);
        }

        if ($newPassword !== $confirmPassword) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Passwords do not match.',
            ]);
        }

        $policyErr = \App\Models\UserAccountModel::validatePasswordStrength($newPassword);
        if ($policyErr !== null) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $policyErr,
            ]);
        }

        $result = $this->supabaseAuth->updatePasswordWithRecoveryToken($accessToken, $newPassword);
        if (! ($result['success'] ?? false)) {
            $errMsg = (string) ($result['error'] ?? 'Reset link is invalid or has expired. Please request a new one.');
            log_message('warning', 'Auth::resetPassword Supabase update failed (HTTP {status}): {msg}', [
                'status' => (int) ($result['status'] ?? 0),
                'msg'    => $errMsg,
            ]);
            Activity_Model::record(
                'Password Reset Failed',
                'authentication',
                'Password reset failed during recovery verification.',
                ['user' => ['id' => 0, 'name' => 'Guest', 'role' => 'guest'], 'event_type' => 'auth', 'status' => 'failed', 'error_message' => $errMsg],
                $this->request
            );
            $this->recordRateLimitAttempt('reset_password', 5, 600, 300);
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => $errMsg,
            ]);
        }

        $verifiedEmail = strtolower(trim((string) ($result['email'] ?? '')));
        if ($verifiedEmail !== '') {
            try {
                $localRow = $this->userAccounts->findByEmail($verifiedEmail);
                $this->userAccounts
                    ->where('LOWER(TRIM("Email"))', $verifiedEmail)
                    ->set([
                        'Password'             => password_hash($newPassword, PASSWORD_DEFAULT),
                        'must_change_password' => false,
                    ])
                    ->update();
                $this->supabaseAuth->revokeLocalSessionsForEmail($verifiedEmail);
                $resolvedResetRole = is_array($localRow) ? normalize_role((string) ($localRow['Role'] ?? 'alumni')) : 'alumni';
                $resolvedResetName = is_array($localRow)
                    ? (trim((string) (($localRow['First_Name'] ?? '') . ' ' . ($localRow['Last_Name'] ?? ''))) ?: $verifiedEmail)
                    : $verifiedEmail;
                $this->activityModel->logActivity(
                    [
                        'id'        => is_array($localRow) ? (int) ($localRow['id'] ?? 0) : 0,
                        'name'      => $resolvedResetName,
                        'email'     => $verifiedEmail,
                        'role'      => $resolvedResetRole,
                        'campus_id' => (is_array($localRow) && is_numeric($localRow['Campus'] ?? null)) ? (int) $localRow['Campus'] : null,
                    ],
                    'Password reset completed',
                    'authentication',
                    ['email' => $verifiedEmail, 'event_type' => 'auth', 'status' => 'success'],
                    activity_user_type_for_role($resolvedResetRole),
                    (string) $this->request->getIPAddress(),
                    (string) $this->request->getUserAgent()
                );
            } catch (\Throwable $e) {
                log_message('warning', 'Auth::resetPassword local sync notice: {msg}', ['msg' => $e->getMessage()]);
            }
        }

        $this->clearRateLimit('reset_password');
        return $this->response->setJSON([
            'success' => true,
            'message' => 'Your password has been updated. You can now sign in with your new password.',
        ]);
    }

    /**
     * Mandatory first-login password change for newly created Head Admin and Coordinator accounts.
     */
    public function completeFirstLoginPasswordChange(): ResponseInterface
    {
        $authUser = session('auth_user');
        if (! is_array($authUser) || empty($authUser['email'])) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized. Please sign in again.',
            ]);
        }

        $role = normalize_role((string) ($authUser['role'] ?? ''));
        if (is_developer_role($role) || (! is_staff_role($role) && $role !== 'coordinator')) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'This action is only available for Head Admin and Coordinator accounts.',
            ]);
        }

        $email = strtolower(trim((string) $authUser['email']));
        $user = $this->userAccounts->findByEmail($email);
        if (! is_array($user)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Account record not found.',
            ]);
        }

        if (! UserAccountModel::requiresPasswordChange($user) && empty($authUser['must_change_password'])) {
            return $this->response->setJSON([
                'success'  => true,
                'message'  => 'Password setup is already complete.',
                'redirect' => login_redirect_for_role($role),
            ]);
        }

        $json = $this->getJsonPayloadSafe();
        $newPassword = (string) ($this->request->getPost('new_password') ?? ($json['new_password'] ?? ''));
        $confirmPassword = (string) ($this->request->getPost('confirm_password') ?? ($json['confirm_password'] ?? ''));

        if ($newPassword === '' || $confirmPassword === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please enter and confirm your new password.',
            ]);
        }

        if ($newPassword !== $confirmPassword) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Passwords do not match.',
            ]);
        }

        $policyErr = UserAccountModel::validatePasswordStrength($newPassword);
        if ($policyErr !== null) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $policyErr,
            ]);
        }

        if ($this->passwordMatches($newPassword, (string) ($user['Password'] ?? ''))) {
            Activity_Model::record(
                'First-Login Password Setup Failed',
                'authentication',
                "Rejected first-login password setup for {$email}: attempted to reuse temporary password.",
                ['user' => $authUser, 'event_type' => 'auth', 'status' => 'failed', 'error_message' => 'Reused temporary password'],
                $this->request
            );
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Your new password must be different from your temporary password.',
            ]);
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);

        // If Supabase Auth is configured, update Supabase Auth first so both stores stay in sync
        if ($this->supabaseAuth->isConfigured()) {
            $syncRow = array_merge($user, ['Password' => $newHash]);
            $syncResult = $this->supabaseAuth->syncLocalUserToSupabase($syncRow, $newPassword);
            if (! ($syncResult['success'] ?? false) && ! $this->supabaseAuth->isFallbackAllowed()) {
                Activity_Model::record(
                    'First-Login Password Setup Failed',
                    'authentication',
                    "Failed to sync first-login password setup to Supabase Auth for {$email}.",
                    ['user' => $authUser, 'event_type' => 'auth', 'status' => 'failed', 'error_message' => 'Supabase Auth sync failed'],
                    $this->request
                );
                return $this->response->setStatusCode(502)->setJSON([
                    'success' => false,
                    'message' => 'Unable to sync your new password with the authentication service. Please try again.',
                ]);
            }

            // Refresh Supabase JWT session with the new password so subsequent filter checks stay valid
            $reSignIn = $this->supabaseAuth->signInWithPassword($email, $newPassword);
            if (($reSignIn['success'] ?? false) && ! empty($reSignIn['session'])) {
                session()->set('supabase_session', $reSignIn['session']);
            }
        }

        try {
            $this->userAccounts
                ->where('LOWER("Email")', $email)
                ->set([
                    'Password'             => $newHash,
                    'must_change_password' => false,
                ])
                ->update();
        } catch (\Throwable $e) {
            log_message('error', 'Auth::completeFirstLoginPasswordChange failed for {email}: {msg}', [
                'email' => $email,
                'msg'   => $e->getMessage(),
            ]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to save your new password right now. Please try again.',
            ]);
        }

        session()->regenerate(true);
        $authUser['must_change_password'] = false;
        $authUser['authenticated_at'] = time();
        session()->set('auth_user', $authUser);

        $this->activityModel->logActivity(
            $authUser,
            'Completed first-login password setup',
            'auth',
            ['email' => $email, 'role' => $role],
            activity_user_type_for_role($role),
            (string) $this->request->getIPAddress(),
            (string) $this->request->getUserAgent()
        );

        return $this->response->setJSON([
            'success'  => true,
            'message'  => 'New password saved! Redirecting to your portal...',
            'redirect' => login_redirect_for_role($role),
        ]);
    }

    /**
     * Safely decode a JSON request body without throwing CodeIgniter's HTTPException::forInvalidJSON()
     * on `multipart/form-data` (where CI4 leaves `$body === 'php://input'`) or form-urlencoded POSTs.
     *
     * @return array<string, mixed>
     */
    private function getJsonPayloadSafe(): array
    {
        $contentType = strtolower(trim($this->request->getHeaderLine('Content-Type')));
        if (
            str_contains($contentType, 'multipart/form-data')
            || str_contains($contentType, 'application/x-www-form-urlencoded')
        ) {
            return [];
        }

        $rawBody = $this->request->getBody();
        if (! is_string($rawBody)) {
            return [];
        }

        $trimmed = trim($rawBody);
        if ($trimmed === '' || $trimmed === 'php://input') {
            return [];
        }

        $decoded = json_decode($trimmed, true);

        return (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) ? $decoded : [];
    }

    private function clearRateLimit(string $scope): void
    {
        $deviceHash = substr(hash('sha256', $this->getClientDeviceKey() . '|' . $scope), 0, 32);
        $cacheKey = 'auth_rl_dev_' . $deviceHash;
        $sessionKey = 'auth_rl_dev_' . md5($scope);

        session()->remove($sessionKey);
        try {
            cache()->delete($cacheKey);
        } catch (\Throwable $e) {
            // Non-blocking
        }
    }
}
