<?php

namespace App\Controllers;

use App\Models\Activity_Model;
use App\Models\UserAccountModel;
use App\Models\CampusModel;
use App\Services\SupabaseAuthService;
use CodeIgniter\HTTP\ResponseInterface;

class DeveloperController extends BaseController
{
    private UserAccountModel $userAccountModel;
    private CampusModel $campusModel;
    private Activity_Model $activityModel;
    private SupabaseAuthService $supabaseAuth;

    public function __construct()
    {
        $this->userAccountModel = new UserAccountModel();
        $this->campusModel = new CampusModel();
        $this->activityModel = new Activity_Model();
        $this->supabaseAuth = new SupabaseAuthService();
    }

    public function dashboard(): ResponseInterface
    {
        return redirect()->to(base_url('developer/Overview.html'));
    }

    public function overview(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Developer/Overview.html');
    }

    public function userManagement(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Developer/UserManagement.html');
    }

    public function schoolInfo(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Developer/SchoolInfo.html');
    }

    public function backupRestore(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Developer/BackupRestore.html');
    }

    public function commonCss(): ResponseInterface
    {
        $css = file_get_contents(APPPATH . 'Views/HTML/Developer/DeveloperCommon.css');
        $skeletonCss = is_file(FCPATH . 'CSS/SkeletonLoader.css') ? (string) file_get_contents(FCPATH . 'CSS/SkeletonLoader.css') : '';
        $themePath = APPPATH . 'Views/HTML/Developer/DeveloperTheme.css';
        $theme = is_file($themePath) ? (string) file_get_contents($themePath) : '';

        return $this->response
            ->setHeader('Cache-Control', 'no-cache, must-revalidate')
            ->setContentType('text/css')
            ->setBody(($css === false ? '' : $css) . "\n" . $skeletonCss . "\n" . $theme);
    }

    public function commonJs(): ResponseInterface
    {
        $csrf = is_file(FCPATH . 'JS/CsrfFetch.js') ? (string) file_get_contents(FCPATH . 'JS/CsrfFetch.js') : '';
        $cache = is_file(FCPATH . 'JS/AppCache.js') ? (string) file_get_contents(FCPATH . 'JS/AppCache.js') : '';
        $navGuard = is_file(FCPATH . 'JS/NavGuard.js') ? (string) file_get_contents(FCPATH . 'JS/NavGuard.js') : '';
        $textStd = is_file(FCPATH . 'JS/TextStandardizer.js') ? (string) file_get_contents(FCPATH . 'JS/TextStandardizer.js') : '';
        $skeleton = is_file(FCPATH . 'JS/SkeletonLoader.js') ? (string) file_get_contents(FCPATH . 'JS/SkeletonLoader.js') : '';
        $js = file_get_contents(APPPATH . 'Views/HTML/Developer/DeveloperCommon.js');
        $uxPath = APPPATH . 'Views/HTML/Developer/DeveloperUX.js';
        $ux = is_file($uxPath) ? (string) file_get_contents($uxPath) : '';
        $rolesJson = json_encode(developer_roles(), JSON_UNESCAPED_SLASHES);
        $roleOptionsJson = json_encode(developer_user_role_options(), JSON_UNESCAPED_SLASHES);
        $prefix = $csrf . "\n" . $cache . "\n" . $navGuard . "\n" . $textStd . "\n" . $skeleton . "\nconst DEVELOPER_ROLES = {$rolesJson};\nconst DEVELOPER_ROLE_OPTIONS = {$roleOptionsJson};\n";

        return $this->response
            ->setHeader('Cache-Control', 'no-cache, must-revalidate')
            ->setContentType('application/javascript')
            ->setBody(($js === false ? '' : $prefix . $js) . "\n" . $ux);
    }

    public function overviewData(): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        $db = \Config\Database::connect();
        $pingStart = microtime(true);

        $allAccounts = $this->userAccountModel->findAll();
        $pingMs = round((microtime(true) - $pingStart) * 1000, 1);

        $roleCounts = [
            'head_admin'  => 0,
            'coordinator' => 0,
            'alumni'      => 0,
            'developer'   => 0,
            'staff'       => 0,
        ];
        $assignedHeadAdmins = 0;
        $linkedAlumniAccounts = 0;

        foreach ($allAccounts as $acct) {
            $normRole = normalize_role((string) ($acct['Role'] ?? 'alumni'));
            if ($normRole === 'system_admin') {
                $normRole = 'developer';
            }
            if (isset($roleCounts[$normRole])) {
                $roleCounts[$normRole]++;
            }
            if ($normRole === 'head_admin' && ! empty($acct['Campus'])) {
                $assignedHeadAdmins++;
            }
            if ($normRole === 'alumni' && trim((string) ($acct['account_id'] ?? '')) !== '') {
                $linkedAlumniAccounts++;
            }
        }

        // Alumni Directory
        $alumniRows = $db->tableExists('alumni')
            ? $db->table('alumni')->select('Status')->get()->getResultArray()
            : [];
        $totalAlumni = count($alumniRows);
        $activeAlumni = 0;
        $pendingAlumni = 0;
        foreach ($alumniRows as $al) {
            $st = strtolower(trim((string) ($al['Status'] ?? '')));
            if ($st === 'active') {
                $activeAlumni++;
            } else {
                $pendingAlumni++;
            }
        }

        // Campuses, Colleges, Departments
        $campuses = $this->campusModel->orderBy('Campus', 'ASC')->findAll();
        $totalCampuses = count($campuses);
        $assignedCampuses = 0;
        foreach ($campuses as $camp) {
            if (trim((string) ($camp['Alumni_Head_Email'] ?? '')) !== '') {
                $assignedCampuses++;
            }
        }

        $totalColleges = $db->tableExists('colleges') ? (int) $db->table('colleges')->countAllResults() : 0;
        $deptRows = $db->tableExists('departments')
            ? $db->table('departments')->select('Coordinator_Name')->get()->getResultArray()
            : [];
        $totalDepartments = count($deptRows);
        $assignedDepartments = 0;
        foreach ($deptRows as $dept) {
            if (trim((string) ($dept['Coordinator_Name'] ?? '')) !== '') {
                $assignedDepartments++;
            }
        }

        // Surveys & Responses
        $surveyRows = $db->tableExists('surveys')
            ? $db->table('surveys')->select('status, survey_state')->get()->getResultArray()
            : [];
        $totalSurveys = count($surveyRows);
        $activeSurveys = 0;
        foreach ($surveyRows as $sv) {
            $st = strtolower(trim((string) ($sv['status'] ?? '')));
            $state = strtolower(trim((string) ($sv['survey_state'] ?? '')));
            if ($st === 'published' || $st === 'active' || $state === 'open') {
                $activeSurveys++;
            }
        }

        $responseRows = $db->tableExists('responses')
            ? $db->table('responses')->select('review_status')->get()->getResultArray()
            : [];
        $totalResponses = count($responseRows);
        $pendingResponses = 0;
        foreach ($responseRows as $rsp) {
            if (strtolower(trim((string) ($rsp['review_status'] ?? 'pending'))) === 'pending') {
                $pendingResponses++;
            }
        }

        // Events, News, Payments
        $totalEvents = $db->tableExists('events') ? (int) $db->table('events')->countAllResults() : 0;
        $totalNews = $db->tableExists('news_posts') ? (int) $db->table('news_posts')->countAllResults() : 0;
        $totalPayments = $db->tableExists('payments') ? (int) $db->table('payments')->countAllResults() : 0;

        // Recent System Activities
        $recentActivities = [];
        if ($db->tableExists('activities')) {
            $actRows = $db->table('activities')
                ->orderBy('id', 'DESC')
                ->limit(8)
                ->get()
                ->getResultArray();
            foreach ($actRows as $act) {
                $recentActivities[] = [
                    'id'          => (int) ($act['id'] ?? 0),
                    'userType'    => (string) ($act['user_type'] ?? 'system'),
                    'action'      => (string) ($act['action'] ?? 'System event'),
                    'category'    => (string) ($act['category'] ?? 'general'),
                    'description' => (string) ($act['description'] ?? ''),
                    'ipAddress'   => (string) ($act['ip_address'] ?? ''),
                    'createdAt'   => (string) ($act['created_at'] ?? ($act['created_date'] ?? '')),
                ];
            }
        }

        // Chronological alumni trend by graduation batch (real DB counts)
        $trendLabels = [];
        $trendTotals = [];
        $trendActive = [];
        if ($db->tableExists('alumni')) {
            $trendRows = $db->table('alumni')
                ->select('"GraduationYear" AS grad_year, COUNT(*) AS total_count, SUM(CASE WHEN LOWER("Status"::text) = \'active\' THEN 1 ELSE 0 END) AS active_count', false)
                ->where('"GraduationYear" IS NOT NULL', null, false)
                ->groupBy('"GraduationYear"')
                ->orderBy('"GraduationYear"', 'ASC')
                ->get()
                ->getResultArray();

            foreach ($trendRows as $tr) {
                $yr = trim((string) ($tr['grad_year'] ?? ''));
                if ($yr === '') {
                    continue;
                }
                $trendLabels[] = $yr;
                $trendTotals[] = (int) ($tr['total_count'] ?? 0);
                $trendActive[] = (int) ($tr['active_count'] ?? 0);
            }
        }

        return $this->response->setJSON([
            'success' => true,
            'telemetry' => [
                'alumniTrends' => [
                    'labels' => $trendLabels,
                    'total'  => $trendTotals,
                    'active' => $trendActive,
                ],
                'accounts' => [
                    'total'                => count($allAccounts),
                    'headAdmins'           => $roleCounts['head_admin'],
                    'assignedHeadAdmins'   => $assignedHeadAdmins,
                    'unassignedHeadAdmins' => max(0, $roleCounts['head_admin'] - $assignedHeadAdmins),
                    'coordinators'         => $roleCounts['coordinator'],
                    'alumniAccounts'       => $roleCounts['alumni'],
                    'linkedAlumniAccounts' => $linkedAlumniAccounts,
                    'developers'           => $roleCounts['developer'],
                ],
                'alumniDirectory' => [
                    'total'   => $totalAlumni,
                    'active'  => $activeAlumni,
                    'pending' => $pendingAlumni,
                ],
                'academicUnits' => [
                    'totalCampuses'       => $totalCampuses,
                    'assignedCampuses'    => $assignedCampuses,
                    'unassignedCampuses'  => max(0, $totalCampuses - $assignedCampuses),
                    'totalColleges'       => $totalColleges,
                    'totalDepartments'    => $totalDepartments,
                    'assignedDepartments' => $assignedDepartments,
                ],
                'modules' => [
                    'totalSurveys'     => $totalSurveys,
                    'activeSurveys'    => $activeSurveys,
                    'totalResponses'   => $totalResponses,
                    'pendingResponses' => $pendingResponses,
                    'totalEvents'      => $totalEvents,
                    'totalNews'        => $totalNews,
                    'totalPayments'    => $totalPayments,
                ],
                'system' => [
                    'dbConnected'    => true,
                    'dbPingMs'       => $pingMs,
                    'phpVersion'     => PHP_VERSION,
                    'environment'    => ENVIRONMENT,
                    'writableStatus' => is_writable(WRITEPATH),
                    'serverTime'     => date('M d, Y h:i:s A'),
                ],
                'recentActivities' => $recentActivities,
            ],
        ]);
    }

    public function users(): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        $users = $this->userAccountModel
            ->orderBy('First_Name', 'ASC')
            ->findAll();

        $headAdminUsers = array_values(array_filter(
            $users,
            static fn (array $user): bool => normalize_role((string) ($user['Role'] ?? '')) === 'head_admin'
        ));

        return $this->response->setJSON([
            'success' => true,
            'users' => array_map(fn (array $user): array => $this->formatUserAccountForResponse($user), $headAdminUsers),
            'roles' => developer_user_role_options(),
        ]);
    }

    public function saveUser(): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        $payload = $this->request->getJSON(true);
        if (! is_array($payload)) {
            $payload = $this->request->getPost();
        }

        $firstName = \App\Services\TextStandardizer::toPersonTitleCase(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) ($payload['firstName'] ?? $payload['first_name'] ?? '')) ?? '');
        $lastName = \App\Services\TextStandardizer::toPersonTitleCase(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) ($payload['lastName'] ?? $payload['last_name'] ?? '')) ?? '');
        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $roleValue = $this->normalizeRoleValue((string) ($payload['role'] ?? ''));
        $existingEmail = strtolower(trim((string) ($payload['existingEmail'] ?? '')));
        $passwordInput = trim((string) ($payload['password'] ?? ''));
        $resetPassword = isset($payload['resetPassword']) && (bool) $payload['resetPassword'];

        if ($firstName === '' || $lastName === '' || $email === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please complete the required fields.',
            ]);
        }

        if (mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'First name and last name must not exceed 100 characters.',
            ]);
        }

        if (strlen($email) > 255 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please enter a valid email address.',
            ]);
        }

        $isEdit = $existingEmail !== '';
        $existingUser = $isEdit ? $this->userAccountModel->findByEmail($existingEmail) : null;

        if ($isEdit && $existingUser === null) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Head Admin account not found.',
            ]);
        }

        if ($existingUser !== null && normalize_role((string) ($existingUser['Role'] ?? '')) !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Only Head Admin accounts can be managed here.',
            ]);
        }

        // Prevent duplicate accounts on creation or email rename
        $emailOwner = $this->userAccountModel->findByEmail($email);
        if (! $isEdit && $emailOwner !== null) {
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'An account with this email address already exists.',
            ]);
        }
        if ($isEdit && $existingEmail !== $email && $emailOwner !== null) {
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'Another account with this email address already exists.',
            ]);
        }

        $supabasePlainPassword = null;
        $serverGeneratedPassword = null;

        if (! $isEdit) {
            if ($passwordInput === '') {
                $plainPassword = $this->generateSecureRandomPassword();
                $serverGeneratedPassword = $plainPassword;
            } else {
                $pwdPolicyErr = UserAccountModel::validatePasswordStrength($passwordInput);
                if ($pwdPolicyErr !== null) {
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false,
                        'message' => $pwdPolicyErr,
                    ]);
                }
                $plainPassword = $passwordInput;
            }
            $storedPassword = password_hash($plainPassword, PASSWORD_DEFAULT);
            $supabasePlainPassword = $plainPassword;
        } elseif ($resetPassword) {
            $plainPassword = $this->generateSecureRandomPassword();
            $serverGeneratedPassword = $plainPassword;
            $storedPassword = password_hash($plainPassword, PASSWORD_DEFAULT);
            $supabasePlainPassword = $plainPassword;
        } elseif ($passwordInput !== '') {
            $pwdPolicyErr = UserAccountModel::validatePasswordStrength($passwordInput);
            if ($pwdPolicyErr !== null) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => $pwdPolicyErr,
                ]);
            }
            $storedPassword = password_hash($passwordInput, PASSWORD_DEFAULT);
            $supabasePlainPassword = $passwordInput;
        } else {
            $existingPassword = (string) ($existingUser['Password'] ?? '');
            if ($existingPassword !== '' && ! str_starts_with($existingPassword, '$2y$') && ! str_starts_with($existingPassword, '$argon2')) {
                $storedPassword = password_hash($existingPassword, PASSWORD_DEFAULT);
            } else {
                $storedPassword = $existingPassword;
            }
        }

        $hasCampusField = array_key_exists('campusId', $payload) || array_key_exists('campus_id', $payload);
        $campusId = null;
        $campusName = '';
        if ($hasCampusField) {
            $rawCampus = $payload['campusId'] ?? $payload['campus_id'] ?? null;
            if ($rawCampus !== null && $rawCampus !== '' && (int) $rawCampus > 0) {
                $campusRecord = $this->campusModel->where('Campus_ID', (int) $rawCampus)->first();
                if (! is_array($campusRecord)) {
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false,
                        'message' => 'Selected campus does not exist.',
                    ]);
                }
                $campusId = (int) $rawCampus;
                $campusName = (string) ($campusRecord['Campus'] ?? '');
            }
        } elseif ($existingUser !== null && isset($existingUser['Campus']) && (int) $existingUser['Campus'] > 0) {
            $campusId = (int) $existingUser['Campus'];
            $campusRecord = $this->campusModel->where('Campus_ID', $campusId)->first();
            $campusName = is_array($campusRecord) ? (string) ($campusRecord['Campus'] ?? '') : '';
        }

        $hasStatusField = array_key_exists('status', $payload);
        $rawRequestedStatus = strtolower(trim((string) ($payload['status'] ?? '')));
        $previousStatus = $this->normalizeAccountStatus((string) ($existingUser['status'] ?? 'Active'));
        if ($hasStatusField && $rawRequestedStatus !== '') {
            if (! in_array($rawRequestedStatus, ['active', 'locked', 'inactive', 'deactivated', 'disabled', 'suspended'], true)) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Invalid account status value.',
                ]);
            }
            $accountStatus = $this->normalizeAccountStatus($rawRequestedStatus);
        } else {
            $accountStatus = $isEdit ? $previousStatus : 'Active';
        }
        $statusChanged = $isEdit && $accountStatus !== $previousStatus;

        $mustChangePassword = (! $isEdit || $resetPassword || $passwordInput !== '')
            ? true
            : ($existingUser !== null ? UserAccountModel::requiresPasswordChange($existingUser) : false);

        $userData = [
            'First_Name'           => $firstName,
            'Last_Name'            => $lastName,
            'Role'                 => $roleValue,
            'Email'                => $email,
            'Department'           => '',
            'Campus'               => $campusId,
            'Password'             => $storedPassword,
            'status'               => $accountStatus,
            'must_change_password' => $mustChangePassword,
        ];

        $db = \Config\Database::connect();
        try {
            $db->transBegin();

            if ($existingUser !== null && $existingEmail !== '' && $existingEmail !== $email) {
                $this->userAccountModel->where('LOWER("Email")', $existingEmail)->delete();
                $this->userAccountModel->insert($userData);
            } elseif ($existingUser !== null) {
                $this->userAccountModel->set($userData)->where('LOWER("Email")', $existingEmail)->update();
            } else {
                $this->userAccountModel->insert($userData);
            }

            // Keep campuses.Alumni_Head_Email in sync with Head Admin campus assignment
            if ($hasCampusField || ($existingEmail !== '' && $existingEmail !== $email)) {
                $this->syncHeadAdminCampusAssignment($email, $campusId, $existingEmail);
            }

            // Keep public.staffs synchronized with Head Admin account & campus assignment
            (new \App\Services\StaffSyncService())->syncFromUserAccount(
                array_merge($existingUser ?? [], $userData),
                $existingEmail !== '' ? $existingEmail : null
            );

            if ($db->transStatus() === false) {
                $db->transRollback();
                throw new \RuntimeException('Database transaction failed while saving Head Admin account.');
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            if ($db->transStatus() === false) {
                $db->transRollback();
            }
            log_message('error', 'DeveloperController::saveUser failed for email {email}: {msg}', [
                'email' => $email,
                'msg'   => $e->getMessage(),
            ]);

            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Failed to save Head Admin account. Please try again.',
            ]);
        }

        if ($existingUser !== null && $existingEmail !== '' && $existingEmail !== $email) {
            $this->supabaseAuth->adminDeleteUserByEmail($existingEmail);
        }

        // Sync user and app_metadata role to Supabase Auth (never pass password hash as plaintext)
        $this->supabaseAuth->syncLocalUserToSupabase($userData, $supabasePlainPassword);

        // Sync lock/ban state to Supabase Auth whenever status changes or a locked account is saved
        if ($statusChanged || $accountStatus === 'Locked') {
            $this->supabaseAuth->adminSetUserBanStatus($email, $accountStatus === 'Locked');
            if ($accountStatus === 'Locked') {
                $this->supabaseAuth->revokeLocalSessionsForEmail($email);
            }
        }

        // Record activity log (never include password or password hash)
        $activityAction = ! $isEdit
            ? 'Created Head Admin Account'
            : ($resetPassword
                ? 'Reset Head Admin Password'
                : ($statusChanged
                    ? ($accountStatus === 'Locked' ? 'Locked Head Admin Account' : 'Unlocked Head Admin Account')
                    : 'Updated Head Admin Account'));

        $this->recordHeadAdminActivity(
            $activityAction,
            [
                'name'        => trim($firstName . ' ' . $lastName),
                'email'       => $email,
                'target_role' => $roleValue,
                'campus_id'   => $campusId,
                'campus_name' => $campusName !== '' ? $campusName : 'Unassigned',
                'status'      => $accountStatus,
            ]
        );

        $responseMessage = ! $isEdit
            ? 'Head Admin account created successfully.'
            : ($resetPassword
                ? 'Head Admin password reset successfully.'
                : ($statusChanged
                    ? ($accountStatus === 'Locked' ? 'Head Admin account locked successfully.' : 'Head Admin account unlocked successfully.')
                    : 'Head Admin account updated successfully.'));

        $responsePayload = [
            'success' => true,
            'status'  => $accountStatus,
            'message' => $responseMessage,
        ];

        if ($serverGeneratedPassword !== null) {
            $responsePayload['generatedPassword'] = $serverGeneratedPassword;
        }

        return $this->response
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->setHeader('Pragma', 'no-cache')
            ->setJSON($responsePayload);
    }

    private function generateSecureRandomPassword(): string
    {
        $words = [
            'Trailblazer', 'Claveria', 'Alumni', 'Tracer', 'Scholar', 'Graduate',
            'Campus', 'College', 'Faculty', 'Academy', 'Science', 'Technology',
            'Diploma', 'Mentor', 'Pioneer', 'Portal', 'Career', 'Chapter',
            'Registry', 'Analytics', 'Survey', 'Directory', 'Milestone', 'Achiever',
            'Innovator', 'Visionary', 'Fellow', 'Horizon', 'Legacy', 'Beacon',
            'Summit', 'Progress',
        ];

        $word = $words[random_int(0, count($words) - 1)];
        $num = random_int(1000, 9999);

        return "{$word}{$num}";
    }

    private function recordHeadAdminActivity(string $action, array $details): void
    {
        try {
            $authUser = session('auth_user');
            $actor = is_array($authUser) ? $authUser : [];

            // Explicitly strip any sensitive keys if ever passed
            unset($details['password'], $details['Password'], $details['password_hash'], $details['generatedPassword']);

            $this->activityModel->logActivity(
                $actor,
                $action,
                'user_management',
                $details,
                'developer',
                (string) $this->request->getIPAddress(),
                (string) $this->request->getUserAgent()
            );
        } catch (\Throwable $e) {
            log_message('warning', 'Failed to record Head Admin activity log ({action}): {msg}', [
                'action' => $action,
                'msg'    => $e->getMessage(),
            ]);
        }
    }

    private function syncHeadAdminCampusAssignment(string $email, ?int $campusId, string $previousEmail = ''): void
    {
        $normalizedEmail = strtolower(trim($email));
        $normalizedPrev = strtolower(trim($previousEmail));

        // Clear any previous campus pointing to this admin (or their previous email)
        if ($normalizedPrev !== '') {
            $this->campusModel->set(['Alumni_Head_Email' => null])
                ->where('LOWER("Alumni_Head_Email")', $normalizedPrev)
                ->update();
        }
        $this->campusModel->set(['Alumni_Head_Email' => null])
            ->where('LOWER("Alumni_Head_Email")', $normalizedEmail)
            ->update();

        if ($campusId === null || $campusId <= 0) {
            return;
        }

        // If another Head Admin was previously assigned to this campus, unassign them
        $targetCampus = $this->campusModel->where('Campus_ID', $campusId)->first();
        if (is_array($targetCampus)) {
            $oldHeadEmail = strtolower(trim((string) ($targetCampus['Alumni_Head_Email'] ?? '')));
            if ($oldHeadEmail !== '' && $oldHeadEmail !== $normalizedEmail) {
                $this->userAccountModel->set(['Campus' => null])
                    ->where('LOWER("Email")', $oldHeadEmail)
                    ->update();
                (new \App\Services\StaffSyncService())->removeOrDeactivateByEmail($oldHeadEmail);
            }
        }

        $this->campusModel->set(['Alumni_Head_Email' => $normalizedEmail])
            ->where('Campus_ID', $campusId)
            ->update();
    }

    public function deleteUser(string $email): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        $normalizedEmail = strtolower(trim(urldecode($email)));
        if ($normalizedEmail !== '') {
            $existingUser = $this->userAccountModel->findByEmail($normalizedEmail);
            if ($existingUser === null) {
                return $this->response->setStatusCode(404)->setJSON([
                    'success' => false,
                    'message' => 'Head Admin account not found.',
                ]);
            }

            if (normalize_role((string) ($existingUser['Role'] ?? '')) !== 'head_admin') {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Only Head Admin accounts can be deleted here.',
                ]);
            }

            $this->userAccountModel->where('LOWER("Email")', $normalizedEmail)->delete();
            $this->campusModel->set(['Alumni_Head_Email' => null])
                ->where('LOWER("Alumni_Head_Email")', $normalizedEmail)
                ->update();
            (new \App\Services\StaffSyncService())->removeOrDeactivateByEmail($normalizedEmail);
            $this->supabaseAuth->adminDeleteUserByEmail($normalizedEmail);

            $this->recordHeadAdminActivity('Deleted Head Admin Account', [
                'name'  => trim((string) ($existingUser['First_Name'] ?? '') . ' ' . (string) ($existingUser['Last_Name'] ?? '')),
                'email' => $normalizedEmail,
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => 'User account deleted.',
        ]);
    }

    public function campuses(): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        $campuses = $this->campusModel
            ->orderBy('Campus', 'ASC')
            ->findAll();

        return $this->response->setJSON([
            'success' => true,
            'campuses' => array_map(fn (array $campus): array => $this->formatCampusForResponse($campus), $campuses),
        ]);
    }

    public function saveCampus(): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        $payload = $this->request->getJSON(true);
        if (! is_array($payload)) {
            $payload = $this->request->getPost();
        }

        $schoolName = \App\Services\TextStandardizer::toTitleCase((string) ($payload['schoolName'] ?? ''), true);
        $abbreviation = \App\Services\TextStandardizer::toUppercaseCode((string) ($payload['abbreviation'] ?? ''));
        $campus = \App\Services\TextStandardizer::toTitleCase((string) ($payload['campus'] ?? ''), true);
        $address = \App\Services\TextStandardizer::toTitleCase((string) ($payload['address'] ?? ''), true);
        $alumniHeadEmail = trim((string) ($payload['alumniHeadEmail'] ?? ''));
        $existingId = (int) ($payload['existingId'] ?? 0);

        if ($schoolName === '' || $abbreviation === '' || $campus === '' || $address === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please complete the required fields.',
            ]);
        }

        $campusData = [
            'School_Name' => $schoolName,
            'Abbreviation' => $abbreviation,
            'Campus' => $campus,
            'Address' => $address,
            'Alumni_Head_Email' => $alumniHeadEmail !== '' ? $alumniHeadEmail : null,
        ];

        $previousAlumniHeadEmail = '';
        $existingCampus = null;
        if ($existingId > 0) {
            $existingCampus = $this->campusModel->where('Campus_ID', $existingId)->first();
            $previousAlumniHeadEmail = strtolower(trim((string) ($existingCampus['Alumni_Head_Email'] ?? '')));
            $this->campusModel->set($campusData)->where('Campus_ID', $existingId)->update();
            $campusId = $existingId;
        } else {
            $campusId = (int) $this->campusModel->insert($campusData);
        }

        if ($campusId > 0) {
            $this->syncCampusAssignment($alumniHeadEmail, $campusId, $previousAlumniHeadEmail);
        }

        $isCampusEdit = $existingId > 0 && is_array($existingCampus);
        $diff = $isCampusEdit
            ? \App\Models\Activity_Model::buildDiff($existingCampus, $campusData, ['School_Name', 'Abbreviation', 'Campus', 'Address', 'Alumni_Head_Email'])
            : ['before' => [], 'after' => $campusData, 'changed_fields' => array_keys($campusData)];
        \App\Models\Activity_Model::record(
            $isCampusEdit ? 'Updated Campus' : 'Created Campus',
            'campuses',
            sprintf('%s campus "%s" (%s)', $isCampusEdit ? 'Updated' : 'Created', $campus, $abbreviation),
            [
                'affected_record_id' => (string) $campusId,
                'campus_id'          => $campusId > 0 ? $campusId : null,
                'before'             => $diff['before'],
                'after'              => $diff['after'],
                'changed_fields'     => $diff['changed_fields'],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Campus saved.',
        ]);
    }

    private function syncCampusAssignment(string $alumniHeadEmail, int $campusId, string $previousAlumniHeadEmail = ''): void
    {
        $normalizedEmail = strtolower(trim($alumniHeadEmail));
        $previousEmail = strtolower(trim($previousAlumniHeadEmail));
        $staffSync = new \App\Services\StaffSyncService();

        if ($previousEmail !== '' && $previousEmail !== $normalizedEmail) {
            $this->userAccountModel->set(['Campus' => null])
                ->where('LOWER("Email")', $previousEmail)
                ->update();
            $staffSync->removeOrDeactivateByEmail($previousEmail);
        }

        if ($normalizedEmail === '') {
            return;
        }

        $this->userAccountModel->set(['Campus' => $campusId])
            ->where('LOWER("Email")', $normalizedEmail)
            ->update();
        $staffSync->syncByEmail($normalizedEmail);
    }

    public function deleteCampus(int $id): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        $existingCampus = $id > 0 ? $this->campusModel->where('Campus_ID', $id)->first() : null;
        if ($id > 0) {
            $staffSync = new \App\Services\StaffSyncService();
            if (! $staffSync->cleanupForCampusDeletion($id)) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Cannot delete this campus because staff members assigned to it have recorded survey reviews.',
                ]);
            }
            $this->userAccountModel->set(['Campus' => null])->where('Campus', $id)->update();
            $this->campusModel->where('Campus_ID', $id)->delete();
            \App\Models\Activity_Model::record(
                'Deleted Campus',
                'campuses',
                sprintf('Deleted campus "%s" (#%d)', (string) ($existingCampus['Campus'] ?? 'Unknown'), $id),
                [
                    'affected_record_id' => (string) $id,
                    'before'             => is_array($existingCampus) ? [
                        'School_Name'       => (string) ($existingCampus['School_Name'] ?? ''),
                        'Abbreviation'      => (string) ($existingCampus['Abbreviation'] ?? ''),
                        'Campus'            => (string) ($existingCampus['Campus'] ?? ''),
                        'Alumni_Head_Email' => (string) ($existingCampus['Alumni_Head_Email'] ?? ''),
                    ] : [],
                    'status'             => 'success',
                ],
                $this->request
            );
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Campus deleted.',
        ]);
    }

    public function listBackups(): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'backups' => $this->getStoredBackupsList(),
        ]);
    }

    public function createBackup(): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        $backupDir = WRITEPATH . 'backups';
        if (! is_dir($backupDir)) {
            mkdir($backupDir, 0775, true);
        }

        $filename = 'supabase_backup_' . date('Y_m_d_His') . '.sql';
        $filepath = $backupDir . DIRECTORY_SEPARATOR . $filename;

        try {
            $dumpResult = $this->generateSupabaseSqlDump();
            file_put_contents($filepath, $dumpResult['sql']);
            file_put_contents(
                $filepath . '.sha256',
                hash_hmac('sha256', $dumpResult['sql'], $this->getBackupSigningKey())
            );
            $bytes = filesize($filepath) ?: strlen($dumpResult['sql']);

            $backupEntry = [
                'name'        => $filename,
                'date'        => date('M d, Y h:i A'),
                'size'        => $this->formatBackupBytes((int) $bytes),
                'tablesCount' => $dumpResult['tablesCount'],
                'rowsCount'   => $dumpResult['rowsCount'],
                'format'      => 'Supabase PostgreSQL (.sql)',
                'status'      => 'Completed',
                'createdBy'   => (string) (session('auth_user.email') ?: 'Developer'),
                'downloadUrl' => '../developer/backups/download/' . rawurlencode($filename),
            ];

            \App\Models\Activity_Model::record(
                'Created Database Backup',
                'backups',
                sprintf('Created PostgreSQL backup %s (%d tables, %d rows, %s).', $filename, $dumpResult['tablesCount'], $dumpResult['rowsCount'], $backupEntry['size']),
                [
                    'affected_record_id' => $filename,
                    'tables_count'       => $dumpResult['tablesCount'],
                    'rows_count'         => $dumpResult['rowsCount'],
                    'size'               => $backupEntry['size'],
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Supabase-compatible PostgreSQL backup created.',
                'backup'  => $backupEntry,
                'backups' => $this->getStoredBackupsList(),
            ]);
        } catch (\Throwable $e) {
            \App\Models\Activity_Model::record(
                'Database Backup Failed',
                'backups',
                "Failed to create database backup {$filename}.",
                ['affected_record_id' => $filename, 'status' => 'failed', 'error_message' => $e->getMessage()],
                $this->request
            );
            log_message('error', 'Failed to generate Supabase backup: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Failed to generate Supabase backup. Please check server logs.',
            ]);
        }
    }

    public function downloadBackup(string $filename): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        $safeName = basename(rawurldecode($filename));
        if ($safeName === '' || ! str_ends_with(strtolower($safeName), '.sql')) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Invalid backup filename.',
            ]);
        }

        $filepath = WRITEPATH . 'backups' . DIRECTORY_SEPARATOR . $safeName;
        if (! is_file($filepath)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Backup file not found.',
            ]);
        }

        $sqlContent = (string) file_get_contents($filepath);

        \App\Models\Activity_Model::record(
            'Downloaded Database Backup',
            'backups',
            sprintf('Downloaded database backup %s (%d bytes).', $safeName, strlen($sqlContent)),
            ['affected_record_id' => $safeName, 'size_bytes' => strlen($sqlContent), 'status' => 'success'],
            $this->request
        );

        return $this->response
            ->setHeader('Content-Type', 'application/sql; charset=UTF-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $safeName . '"')
            ->setHeader('Content-Length', (string) strlen($sqlContent))
            ->setBody($sqlContent);
    }

    public function deleteBackup(string $filename): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        $safeName = basename(rawurldecode($filename));
        $filepath = WRITEPATH . 'backups' . DIRECTORY_SEPARATOR . $safeName;
        if ($safeName !== '' && str_ends_with(strtolower($safeName), '.sql') && is_file($filepath)) {
            @unlink($filepath);
            if (is_file($filepath . '.sha256')) {
                @unlink($filepath . '.sha256');
            }
            \App\Models\Activity_Model::record(
                'Deleted Database Backup',
                'backups',
                sprintf('Deleted backup file %s.', $safeName),
                ['affected_record_id' => $safeName, 'status' => 'success'],
                $this->request
            );
        }

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Backup deleted.',
            'backups' => $this->getStoredBackupsList(),
        ]);
    }

    public function restoreBackup(): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden',
            ]);
        }

        $payload = $this->request->getJSON(true);
        if (! is_array($payload)) {
            $payload = $this->request->getPost();
        }

        $safeName = basename(trim((string) ($payload['filename'] ?? $payload['backup'] ?? '')));
        if ($safeName === '' || ! preg_match('/^supabase_backup_\d{4}_\d{2}_\d{2}_\d{6}\.sql$/', $safeName)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please select a valid .sql backup snapshot to restore.',
            ]);
        }

        $filepath = WRITEPATH . 'backups' . DIRECTORY_SEPARATOR . $safeName;
        if (! is_file($filepath)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Selected backup snapshot does not exist on the server.',
            ]);
        }

        $fileSize = @filesize($filepath);
        if ($fileSize === false || $fileSize > 50 * 1024 * 1024) {
            return $this->response->setStatusCode(413)->setJSON([
                'success' => false,
                'message' => 'Backup snapshot exceeds the 50 MB restore limit.',
            ]);
        }

        $db = null;
        try {
            $sql = (string) file_get_contents($filepath);
            $sigPath = $filepath . '.sha256';
            $expectedSig = is_file($sigPath) ? trim((string) file_get_contents($sigPath)) : '';
            $actualSig = hash_hmac('sha256', $sql, $this->getBackupSigningKey());

            if ($expectedSig === '' || ! hash_equals($expectedSig, $actualSig)) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Backup integrity verification failed. Please create a fresh signed backup before restoring.',
                ]);
            }

            $db = \Config\Database::connect();
            $db->initialize();

            if (is_object($db->connID) || is_resource($db->connID)) {
                $ok = @pg_query($db->connID, $sql);
                if ($ok === false) {
                    $err = pg_last_error($db->connID);
                    @pg_query($db->connID, 'ROLLBACK');
                    throw new \RuntimeException($err ?: 'PostgreSQL restore query execution failed.');
                }
            } else {
                $db->query($sql);
            }

            \App\Models\Activity_Model::record(
                'Restored Database Backup',
                'system_backup',
                'Developer restored database snapshot ' . $safeName . '.',
                [
                    'affected_record_id' => $safeName,
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => "Backup snapshot {$safeName} restored to Supabase PostgreSQL.",
            ]);
        } catch (\Throwable $e) {
            if ($db !== null && (is_object($db->connID) || is_resource($db->connID))) {
                @pg_query($db->connID, 'ROLLBACK');
            }
            \App\Models\Activity_Model::record(
                'Database Backup Restore Failed',
                'system_backup',
                'Failed to restore snapshot ' . $safeName . '.',
                [
                    'affected_record_id' => $safeName,
                    'status'             => 'failed',
                ],
                $this->request
            );
            log_message('error', 'Backup restore failed ({file}): {msg}', [
                'file' => $safeName,
                'msg'  => $e->getMessage(),
            ]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Restore failed. Please check server logs for details.',
            ]);
        }
    }

    /**
     * Generates a complete Supabase SQL Editor & psql compatible PostgreSQL dump
     * for the public schema, including CREATE TABLE IF NOT EXISTS, UPSERT/INSERT statements,
     * identity/sequence synchronization (setval), and RLS flags.
     *
     * @return array{sql:string, tablesCount:int, rowsCount:int}
     */
    private function generateSupabaseSqlDump(): array
    {
        $db = \Config\Database::connect();
        $db->initialize();
        $existingTables = $db->listTables();

        // Preferred dependency order so parent tables precede child tables
        $preferredOrder = [
            'campuses',
            'colleges',
            'departments',
            'user_accounts',
            'staffs',
            'alumni',
            'alumni_files',
            'alumni_batches',
            'alumni_batch_departments',
            'surveys',
            'categories',
            'questions',
            'choices',
            'question_logic',
            'responses',
            'answers',
            'response_reviews',
            'payment_purposes',
            'payments',
            'events',
            'news_posts',
            'activities',
        ];

        $orderedTables = [];
        foreach ($preferredOrder as $tbl) {
            if (in_array($tbl, $existingTables, true)) {
                $orderedTables[] = $tbl;
            }
        }
        foreach ($existingTables as $tbl) {
            if (! in_array($tbl, $orderedTables, true)) {
                $orderedTables[] = $tbl;
            }
        }

        // Introspect columns in public schema
        $colRows = $db->query("
            SELECT table_name, column_name, data_type, udt_name, is_nullable,
                   column_default, character_maximum_length, numeric_precision, numeric_scale,
                   is_identity, identity_generation
            FROM information_schema.columns
            WHERE table_schema = 'public'
            ORDER BY table_name, ordinal_position
        ")->getResultArray();

        $columnsByTable = [];
        foreach ($colRows as $col) {
            $columnsByTable[$col['table_name']][] = $col;
        }

        // Introspect primary keys in public schema
        $pkRows = $db->query("
            SELECT tc.table_name, kcu.column_name
            FROM information_schema.table_constraints tc
            JOIN information_schema.key_column_usage kcu
              ON tc.constraint_name = kcu.constraint_name
             AND tc.table_schema = kcu.table_schema
            WHERE tc.constraint_type = 'PRIMARY KEY'
              AND tc.table_schema = 'public'
            ORDER BY tc.table_name, kcu.ordinal_position
        ")->getResultArray();

        $pkByTable = [];
        foreach ($pkRows as $pk) {
            $pkByTable[$pk['table_name']][] = $pk['column_name'];
        }

        // Introspect RLS enabled tables in public schema
        $rlsRows = $db->query("
            SELECT c.relname AS table_name, c.relrowsecurity
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind = 'r'
        ")->getResultArray();
        $rlsByTable = [];
        foreach ($rlsRows as $rls) {
            $rlsByTable[$rls['table_name']] = ($rls['relrowsecurity'] === 't' || $rls['relrowsecurity'] === true);
        }

        $lines = [];
        $lines[] = '-- ============================================================================';
        $lines[] = '-- USTP Alumni Tracer - Supabase PostgreSQL Database Backup (.sql)';
        $lines[] = '-- Generated At: ' . date('Y-m-d H:i:s P');
        $lines[] = '-- Target Schema: public (Supabase Postgres 15+ compatible)';
        $lines[] = '-- How to Import in Supabase:';
        $lines[] = '--   Option 1: Open Supabase Dashboard -> SQL Editor -> New Query, paste or';
        $lines[] = '--             upload this .sql file, and click "Run".';
        $lines[] = '--   Option 2: Run via CLI: psql "$SUPABASE_DB_URL" -f ' . 'supabase_backup.sql';
        $lines[] = '-- ============================================================================';
        $lines[] = '';
        $lines[] = 'BEGIN;';
        $lines[] = 'SET statement_timeout = 0;';
        $lines[] = 'SET lock_timeout = 0;';
        $lines[] = 'SET client_encoding = \'UTF8\';';
        $lines[] = 'SET standard_conforming_strings = on;';
        $lines[] = 'SET check_function_bodies = false;';
        $lines[] = 'SET client_min_messages = warning;';
        $lines[] = 'SET search_path = public, pg_catalog;';
        $lines[] = '';

        // Export custom ENUM types in public schema (idempotent)
        $enumRows = $db->query("
            SELECT t.typname AS enum_name,
                   ARRAY_AGG(e.enumlabel ORDER BY e.enumsortorder) AS labels
            FROM pg_type t
            JOIN pg_enum e ON e.enumtypid = t.oid
            JOIN pg_namespace n ON n.oid = t.typnamespace
            WHERE n.nspname = 'public'
            GROUP BY t.typname
            ORDER BY t.typname
        ")->getResultArray();

        if (! empty($enumRows)) {
            $lines[] = '-- Custom ENUM types';
            foreach ($enumRows as $er) {
                $enumName = (string) ($er['enum_name'] ?? '');
                $rawLabels = trim((string) ($er['labels'] ?? ''), '{}');
                if ($enumName === '' || $rawLabels === '') {
                    continue;
                }
                $parts = str_getcsv($rawLabels, ',', '"', '');
                $quotedLabels = implode(', ', array_map(fn (string $l): string => $this->quotePostgresLiteral($db, $l), $parts));
                $quotedEnum = $this->quotePostgresIdentifier($db, $enumName);
                $lines[] = "DO \$\$ BEGIN CREATE TYPE \"public\".{$quotedEnum} AS ENUM ({$quotedLabels}); EXCEPTION WHEN duplicate_object THEN NULL; END \$\$;";
            }
            $lines[] = '';
        }

        // Collect constraints (UNIQUE, CHECK, FK), indexes, triggers, and RLS policies
        $constraintRows = $db->query("
            SELECT t.relname AS table_name, c.conname, c.contype, pg_get_constraintdef(c.oid) AS condef
            FROM pg_constraint c
            JOIN pg_class t ON t.oid = c.conrelid
            JOIN pg_namespace n ON n.oid = t.relnamespace
            WHERE n.nspname = 'public' AND c.contype IN ('u', 'c', 'f')
            ORDER BY c.contype DESC, t.relname, c.conname
        ")->getResultArray();

        $indexRows = $db->query("
            SELECT indexname, indexdef
            FROM pg_indexes
            WHERE schemaname = 'public'
              AND indexname NOT IN (
                  SELECT c.conname FROM pg_constraint c
                  JOIN pg_class t ON t.oid = c.conrelid
                  JOIN pg_namespace n ON n.oid = t.relnamespace
                  WHERE n.nspname = 'public'
              )
            ORDER BY tablename, indexname
        ")->getResultArray();

        $triggerRows = $db->query("
            SELECT tg.tgname, c.relname AS table_name, pg_get_triggerdef(tg.oid) AS tgdef
            FROM pg_trigger tg
            JOIN pg_class c ON c.oid = tg.tgrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND NOT tg.tgisinternal
            ORDER BY c.relname, tg.tgname
        ")->getResultArray();

        $policyRows = $db->query("
            SELECT schemaname, tablename, policyname, permissive, roles, cmd, qual, with_check
            FROM pg_policies
            WHERE schemaname = 'public'
            ORDER BY tablename, policyname
        ")->getResultArray();

        $totalRowsExported = 0;

        foreach ($orderedTables as $table) {
            $cols = $columnsByTable[$table] ?? [];
            if (empty($cols)) {
                continue;
            }

            $quotedTable = $this->quotePostgresIdentifier($db, $table);
            $pkCols = $pkByTable[$table] ?? [];
            $lines[] = '-- ----------------------------------------------------------------------------';
            $lines[] = '-- Table: "public".' . $quotedTable;
            $lines[] = '-- ----------------------------------------------------------------------------';

            $colDefs = [];
            $sequenceCols = [];
            $hasAlwaysIdentity = false;

            foreach ($cols as $c) {
                $colName = (string) $c['column_name'];
                $quotedColName = $this->quotePostgresIdentifier($db, $colName);
                $sqlType = $this->mapPostgresColumnType($c);
                $nullable = ($c['is_nullable'] === 'NO') ? ' NOT NULL' : '';
                $defaultClause = '';

                if (($c['is_identity'] ?? 'NO') === 'YES') {
                    $genType = strtoupper((string) ($c['identity_generation'] ?? 'BY DEFAULT'));
                    if ($genType === 'ALWAYS') {
                        $hasAlwaysIdentity = true;
                    }
                    $defaultClause = " GENERATED {$genType} AS IDENTITY";
                    $sequenceCols[] = $colName;
                } elseif (! empty($c['column_default'])) {
                    $defVal = (string) $c['column_default'];
                    if (str_starts_with($defVal, 'nextval(')) {
                        $defaultClause = ' GENERATED BY DEFAULT AS IDENTITY';
                        $sequenceCols[] = $colName;
                    } else {
                        $defaultClause = ' DEFAULT ' . $defVal;
                    }
                }

                $colDefs[] = '    ' . $quotedColName . ' ' . $sqlType . $defaultClause . $nullable;
            }

            if (! empty($pkCols)) {
                $quotedPks = array_map(fn (string $k): string => $this->quotePostgresIdentifier($db, $k), $pkCols);
                $colDefs[] = '    PRIMARY KEY (' . implode(', ', $quotedPks) . ')';
            }

            $lines[] = 'CREATE TABLE IF NOT EXISTS "public".' . $quotedTable . ' (';
            $lines[] = implode(",\n", $colDefs);
            $lines[] = ');';

            if (! empty($rlsByTable[$table])) {
                $lines[] = 'ALTER TABLE "public".' . $quotedTable . ' ENABLE ROW LEVEL SECURITY;';
            }
            $lines[] = '';

            // Export rows
            $rows = $db->table($table)->get()->getResultArray();
            if (! empty($rows)) {
                $colNames = array_map(static fn (array $c): string => (string) $c['column_name'], $cols);
                $quotedColList = implode(', ', array_map(fn (string $n): string => $this->quotePostgresIdentifier($db, $n), $colNames));
                $overrideClause = $hasAlwaysIdentity ? ' OVERRIDING SYSTEM VALUE' : '';

                // Build ON CONFLICT clause for idempotent Supabase imports
                $conflictClause = '';
                if (! empty($pkCols)) {
                    $quotedPks = implode(', ', array_map(fn (string $k): string => $this->quotePostgresIdentifier($db, $k), $pkCols));
                    $nonPkCols = array_values(array_diff($colNames, $pkCols));
                    if (! empty($nonPkCols)) {
                        $updateAssignments = array_map(
                            fn (string $col): string => $this->quotePostgresIdentifier($db, $col) . ' = EXCLUDED.' . $this->quotePostgresIdentifier($db, $col),
                            $nonPkCols
                        );
                        $conflictClause = ' ON CONFLICT (' . $quotedPks . ') DO UPDATE SET ' . implode(', ', $updateAssignments);
                    } else {
                        $conflictClause = ' ON CONFLICT (' . $quotedPks . ') DO NOTHING';
                    }
                }

                foreach ($rows as $row) {
                    $formattedValues = [];
                    foreach ($cols as $c) {
                        $cName = (string) $c['column_name'];
                        $val = $row[$cName] ?? null;
                        $formattedValues[] = $this->formatPostgresSqlLiteral($val, $c, $db);
                    }

                    $lines[] = 'INSERT INTO "public".' . $quotedTable . ' (' . $quotedColList . ')'
                        . $overrideClause
                        . ' VALUES (' . implode(', ', $formattedValues) . ')'
                        . $conflictClause . ';';
                    $totalRowsExported++;
                }
                $lines[] = '';
            }

            // Synchronize identity / sequence counters
            foreach ($sequenceCols as $seqCol) {
                $quotedSeqCol = $this->quotePostgresIdentifier($db, $seqCol);
                $seqTableArg = $this->quotePostgresLiteral($db, '"public".' . $quotedTable);
                $seqColArg = $this->quotePostgresLiteral($db, $seqCol);
                $lines[] = "SELECT setval(pg_get_serial_sequence({$seqTableArg}, {$seqColArg}), COALESCE((SELECT MAX({$quotedSeqCol}) FROM \"public\".{$quotedTable}), 1), (SELECT MAX({$quotedSeqCol}) IS NOT NULL FROM \"public\".{$quotedTable}));";
            }
            if (! empty($sequenceCols)) {
                $lines[] = '';
            }
        }

        // Post-data constraints (UNIQUE, CHECK, FOREIGN KEY)
        if (! empty($constraintRows)) {
            $lines[] = '-- Constraints (UNIQUE, CHECK, FOREIGN KEY)';
            foreach ($constraintRows as $cr) {
                $tbl = $this->quotePostgresIdentifier($db, (string) $cr['table_name']);
                $con = $this->quotePostgresIdentifier($db, (string) $cr['conname']);
                $def = (string) $cr['condef'];
                $lines[] = "DO \$\$ BEGIN ALTER TABLE \"public\".{$tbl} ADD CONSTRAINT {$con} {$def}; EXCEPTION WHEN duplicate_object THEN NULL; END \$\$;";
            }
            $lines[] = '';
        }

        // Secondary & partial indexes
        if (! empty($indexRows)) {
            $lines[] = '-- Indexes';
            foreach ($indexRows as $ir) {
                $def = (string) ($ir['indexdef'] ?? '');
                if ($def !== '') {
                    $def = preg_replace('/^CREATE (UNIQUE )?INDEX /i', 'CREATE $1INDEX IF NOT EXISTS ', $def) ?? $def;
                    $lines[] = $def . ';';
                }
            }
            $lines[] = '';
        }

        // Triggers
        if (! empty($triggerRows)) {
            $lines[] = '-- Triggers';
            foreach ($triggerRows as $tr) {
                $tbl = $this->quotePostgresIdentifier($db, (string) $tr['table_name']);
                $tg = $this->quotePostgresIdentifier($db, (string) $tr['tgname']);
                $def = (string) ($tr['tgdef'] ?? '');
                if ($def !== '') {
                    $lines[] = "DROP TRIGGER IF EXISTS {$tg} ON \"public\".{$tbl};";
                    $lines[] = $def . ';';
                }
            }
            $lines[] = '';
        }

        // Row-Level Security (RLS) policies
        if (! empty($policyRows)) {
            $lines[] = '-- Row-Level Security (RLS) Policies';
            foreach ($policyRows as $pr) {
                $tbl = $this->quotePostgresIdentifier($db, (string) $pr['tablename']);
                $pol = $this->quotePostgresIdentifier($db, (string) $pr['policyname']);
                $perm = strtoupper((string) ($pr['permissive'] ?? 'PERMISSIVE'));
                $cmd = strtoupper((string) ($pr['cmd'] ?? 'ALL'));
                $rolesRaw = trim((string) ($pr['roles'] ?? '{public}'), '{}');
                $rolesList = $rolesRaw !== '' ? implode(', ', array_map('trim', explode(',', $rolesRaw))) : 'PUBLIC';
                $using = ! empty($pr['qual']) ? ' USING (' . $pr['qual'] . ')' : '';
                $withCheck = ! empty($pr['with_check']) ? ' WITH CHECK (' . $pr['with_check'] . ')' : '';
                $lines[] = "DROP POLICY IF EXISTS {$pol} ON \"public\".{$tbl};";
                $lines[] = "CREATE POLICY {$pol} ON \"public\".{$tbl} AS {$perm} FOR {$cmd} TO {$rolesList}{$using}{$withCheck};";
            }
            $lines[] = '';
        }

        $lines[] = 'COMMIT;';
        $lines[] = '';

        return [
            'sql'         => implode("\n", $lines),
            'tablesCount' => count($orderedTables),
            'rowsCount'   => $totalRowsExported,
        ];
    }

    private function mapPostgresColumnType(array $col): string
    {
        $dataType = strtolower((string) ($col['data_type'] ?? 'text'));
        $udtName = strtolower((string) ($col['udt_name'] ?? 'text'));
        $maxLen = $col['character_maximum_length'] ?? null;
        $numPrec = $col['numeric_precision'] ?? null;
        $numScale = $col['numeric_scale'] ?? null;

        return match ($dataType) {
            'character varying' => $maxLen !== null ? "varchar({$maxLen})" : 'varchar',
            'character'         => $maxLen !== null ? "char({$maxLen})" : 'char',
            'numeric', 'decimal'=> ($numPrec !== null && $numScale !== null) ? "numeric({$numPrec}, {$numScale})" : 'numeric',
            'integer'           => 'integer',
            'bigint'            => 'bigint',
            'smallint'          => 'smallint',
            'boolean'           => 'boolean',
            'text'              => 'text',
            'date'              => 'date',
            'time without time zone' => 'time',
            'time with time zone'    => 'timetz',
            'timestamp without time zone' => 'timestamp',
            'timestamp with time zone'    => 'timestamptz',
            'json'              => 'json',
            'jsonb'             => 'jsonb',
            'uuid'              => 'uuid',
            'bytea'             => 'bytea',
            'double precision'  => 'double precision',
            'real'              => 'real',
            default             => $udtName !== '' ? $udtName : 'text',
        };
    }

    private function getBackupSigningKey(): string
    {
        $encKey = trim((string) (
            config('Encryption')->key
            ?: env('encryption.key')
            ?: env('encryption_key')
            ?: env('ENCRYPTION_KEY')
            ?: ''
        ));
        if ($encKey === '') {
            throw new \RuntimeException('Application encryption.key is not configured. Refusing to sign or verify backups with a fallback key.');
        }

        return $encKey;
    }

    private function quotePostgresIdentifier($db, string $identifier): string
    {
        $clean = str_replace("\0", '', $identifier);
        if ((is_object($db->connID) || is_resource($db->connID)) && function_exists('pg_escape_identifier')) {
            $quoted = @pg_escape_identifier($db->connID, $clean);
            if (is_string($quoted) && $quoted !== '') {
                return $quoted;
            }
        }

        return '"' . str_replace('"', '""', $clean) . '"';
    }

    private function quotePostgresLiteral($db, string $value): string
    {
        $clean = str_replace("\0", '', $value);
        if ((is_object($db->connID) || is_resource($db->connID)) && function_exists('pg_escape_literal')) {
            $quoted = @pg_escape_literal($db->connID, $clean);
            if (is_string($quoted) && $quoted !== '') {
                return $quoted;
            }
        }

        return (string) $db->escape($clean);
    }

    private function formatPostgresSqlLiteral(mixed $value, array $col, $db = null): string
    {
        if ($value === null) {
            return 'NULL';
        }

        $dataType = strtolower((string) ($col['data_type'] ?? 'text'));

        if ($dataType === 'boolean') {
            if (is_bool($value)) {
                return $value ? 'TRUE' : 'FALSE';
            }
            $strVal = strtolower(trim((string) $value));
            return in_array($strVal, ['t', 'true', '1', 'yes'], true) ? 'TRUE' : 'FALSE';
        }

        if (in_array($dataType, ['integer', 'bigint', 'smallint', 'numeric', 'decimal', 'real', 'double precision'], true)) {
            $strVal = trim((string) $value);
            if ($strVal === '') {
                return 'NULL';
            }
            if (preg_match('/^-?\d+(\.\d+)?$/', $strVal)) {
                return $strVal;
            }
        }

        $dbConn = $db ?? \Config\Database::connect();
        return $this->quotePostgresLiteral($dbConn, (string) $value);
    }

    private function getStoredBackupsList(): array
    {
        $backupDir = WRITEPATH . 'backups';
        if (! is_dir($backupDir)) {
            return [];
        }

        $files = glob($backupDir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        usort($files, static fn (string $a, string $b): int => (int) filemtime($b) - (int) filemtime($a));

        $result = [];
        foreach ($files as $file) {
            $name = basename($file);
            $bytes = (int) (filesize($file) ?: 0);
            $mtime = (int) (filemtime($file) ?: time());

            $result[] = [
                'name'        => $name,
                'date'        => date('M d, Y h:i A', $mtime),
                'size'        => $this->formatBackupBytes($bytes),
                'format'      => 'Supabase PostgreSQL (.sql)',
                'status'      => 'Completed',
                'createdBy'   => 'Developer',
                'downloadUrl' => '../developer/backups/download/' . rawurlencode($name),
            ];
        }

        return $result;
    }

    private function formatBackupBytes(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }

    private function formatCampusForResponse(array $campus): array
    {
        return [
            'id' => (int) ($campus['Campus_ID'] ?? 0),
            'schoolName' => (string) ($campus['School_Name'] ?? ''),
            'abbreviation' => (string) ($campus['Abbreviation'] ?? ''),
            'campus' => (string) ($campus['Campus'] ?? ''),
            'address' => (string) ($campus['Address'] ?? ''),
            'alumniHeadEmail' => (string) ($campus['Alumni_Head_Email'] ?? ''),
            'createdAt' => (string) ($campus['Created_At'] ?? ''),
            'updatedAt' => (string) ($campus['Updated_At'] ?? ''),
        ];
    }

    private function formatUserAccountForResponse(array $user): array
    {
        $role = normalize_role((string) ($user['Role'] ?? 'head_admin'));

        $campusId = $user['Campus'] ?? null;
        $campusName = '';
        if ($campusId !== null && $campusId !== '' && (int) $campusId > 0) {
            $campusRecord = $this->campusModel->where('Campus_ID', (int) $campusId)->first();
            if (is_array($campusRecord)) {
                $campusName = (string) ($campusRecord['Campus'] ?? '');
            }
        }

        return [
            'id' => (string) ($user['Email'] ?? ''),
            'firstName' => (string) ($user['First_Name'] ?? ''),
            'lastName' => (string) ($user['Last_Name'] ?? ''),
            'email' => (string) ($user['Email'] ?? ''),
            'department' => (string) ($user['Department'] ?? ''),
            'role' => format_user_role_label($role),
            'roleValue' => $role,
            'campusId' => ($campusId !== null && $campusId !== '' && (int) $campusId > 0) ? (int) $campusId : null,
            'campus' => $campusName,
            'status' => $this->normalizeAccountStatus((string) ($user['status'] ?? 'Active')),
            'lastActive' => 'Database synced',
        ];
    }

    private function normalizeAccountStatus(string $status): string
    {
        $clean = strtolower(trim($status));

        return in_array($clean, ['locked', 'inactive', 'deactivated', 'disabled', 'suspended'], true)
            ? 'Locked'
            : 'Active';
    }

    private function normalizeRoleValue(string $role): string
    {
        $normalizedRole = normalize_role($role);

        return match ($normalizedRole) {
            'head_admin' => 'head_admin',
            default => 'head_admin',
        };
    }

    public function systemMonitoring(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Developer/SystemMonitoring.html');
    }

    private function requireDeveloperApi(): ?ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            \App\Models\Activity_Model::recordSecurity(
                'Blocked Developer Monitoring Access',
                'monitoring',
                "Role '{$role}' attempted to access Developer monitoring endpoint.",
                [],
                $this->request
            );
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden. Developer access required.',
            ]);
        }

        return null;
    }

    public function monitoringOverview(): ResponseInterface
    {
        if ($denied = $this->requireDeveloperApi()) {
            return $denied;
        }

        $service = new \App\Services\SystemMonitoringService();
        $datePreset = (string) ($this->request->getGet('datePreset') ?? '30d');
        $dateFrom = $this->request->getGet('dateFrom') ? (string) $this->request->getGet('dateFrom') : null;
        $dateTo = $this->request->getGet('dateTo') ? (string) $this->request->getGet('dateTo') : null;

        return $this->response->setJSON([
            'success' => true,
            'data'    => $service->getOverviewMetrics($datePreset, $dateFrom, $dateTo),
        ]);
    }

    public function monitoringActivities(): ResponseInterface
    {
        if ($denied = $this->requireDeveloperApi()) {
            return $denied;
        }

        $service = new \App\Services\SystemMonitoringService();
        $filters = [
            'tab'          => $this->request->getGet('tab') ?? 'all',
            'search'       => $this->request->getGet('search') ?? '',
            'userId'       => $this->request->getGet('userId') ?? '',
            'role'         => $this->request->getGet('role') ?? 'all',
            'eventType'    => $this->request->getGet('eventType') ?? $this->request->getGet('activityType') ?? 'all',
            'ipAddress'    => $this->request->getGet('ipAddress') ?? '',
            'campusId'     => $this->request->getGet('campusId') ?? '',
            'collegeId'    => $this->request->getGet('collegeId') ?? '',
            'departmentId' => $this->request->getGet('departmentId') ?? '',
            'module'       => $this->request->getGet('module') ?? 'all',
            'action'       => $this->request->getGet('action') ?? 'all',
            'status'       => $this->request->getGet('status') ?? 'all',
            'datePreset'   => $this->request->getGet('datePreset') ?? '',
            'dateFrom'     => $this->request->getGet('dateFrom') ?? '',
            'dateTo'       => $this->request->getGet('dateTo') ?? '',
            'sort'         => $this->request->getGet('sort') ?? 'newest',
            'page'         => $this->request->getGet('page') ?? 1,
            'perPage'      => min(100, max(5, (int) ($this->request->getGet('perPage') ?? 20))),
        ];

        return $this->response->setJSON([
            'success' => true,
            'data'    => $service->queryActivities($filters, false),
        ]);
    }

    public function monitoringErrors(): ResponseInterface
    {
        if ($denied = $this->requireDeveloperApi()) {
            return $denied;
        }

        $service = new \App\Services\SystemMonitoringService();
        $filters = [
            'tab'              => $this->request->getGet('tab') ?? 'all',
            'grouped'          => $this->request->getGet('grouped') ?? '1',
            'severity'         => $this->request->getGet('severity') ?? 'all',
            'errorType'        => $this->request->getGet('errorType') ?? 'all',
            'resolutionStatus' => $this->request->getGet('resolutionStatus') ?? 'all',
            'module'           => $this->request->getGet('module') ?? 'all',
            'campusId'         => $this->request->getGet('campusId') ?? '',
            'search'           => $this->request->getGet('search') ?? '',
            'datePreset'       => $this->request->getGet('datePreset') ?? '',
            'dateFrom'         => $this->request->getGet('dateFrom') ?? '',
            'dateTo'           => $this->request->getGet('dateTo') ?? '',
            'sort'             => $this->request->getGet('sort') ?? 'newest',
            'page'             => $this->request->getGet('page') ?? 1,
            'perPage'          => min(100, max(5, (int) ($this->request->getGet('perPage') ?? 20))),
        ];

        return $this->response->setJSON([
            'success' => true,
            'data'    => $service->queryErrors($filters, false),
        ]);
    }

    public function monitoringErrorDetail(int $errorId): ResponseInterface
    {
        if ($denied = $this->requireDeveloperApi()) {
            return $denied;
        }

        $service = new \App\Services\SystemMonitoringService();
        $detail = $service->getErrorDetail($errorId);
        if ($detail === null) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Error record not found.',
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'data'    => $detail,
        ]);
    }

    public function monitoringResolveError(int $errorId): ResponseInterface
    {
        if ($denied = $this->requireDeveloperApi()) {
            return $denied;
        }

        $input = null;
        try {
            $input = $this->request->getJSON(true);
        } catch (\Throwable) {
            $input = null;
        }
        if (! is_array($input)) {
            $input = $this->request->getPost();
        }
        $newStatus = (string) ($input['status'] ?? '');
        $note = (string) ($input['note'] ?? '');
        $applyToGroup = filter_var($input['applyToGroup'] ?? true, FILTER_VALIDATE_BOOLEAN);

        $service = new \App\Services\SystemMonitoringService();
        $ok = $service->updateErrorResolution($errorId, $newStatus, $note, session('auth_user') ?? [], $applyToGroup);
        if (! $ok) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Unable to update error resolution status.',
            ]);
        }

        \App\Models\Activity_Model::record(
            'Updated System Error Resolution',
            'monitoring',
            sprintf('Updated system error #%d resolution status to "%s".', $errorId, strtolower(trim($newStatus))),
            [
                'affected_record_id' => (string) $errorId,
                'new_status'         => strtolower(trim($newStatus)),
                'apply_to_group'     => $applyToGroup,
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Resolution status updated.',
            'data'    => $service->getErrorDetail($errorId),
        ]);
    }

    public function exportMonitoringActivities(): ResponseInterface
    {
        if ($denied = $this->requireDeveloperApi()) {
            return $denied;
        }

        $service = new \App\Services\SystemMonitoringService();
        $result = $service->queryActivities([
            'tab'          => $this->request->getGet('tab') ?? 'all',
            'search'       => $this->request->getGet('search') ?? '',
            'userId'       => $this->request->getGet('userId') ?? '',
            'role'         => $this->request->getGet('role') ?? 'all',
            'eventType'    => $this->request->getGet('eventType') ?? $this->request->getGet('activityType') ?? 'all',
            'ipAddress'    => $this->request->getGet('ipAddress') ?? '',
            'campusId'     => $this->request->getGet('campusId') ?? '',
            'collegeId'    => $this->request->getGet('collegeId') ?? '',
            'departmentId' => $this->request->getGet('departmentId') ?? '',
            'module'       => $this->request->getGet('module') ?? 'all',
            'action'       => $this->request->getGet('action') ?? 'all',
            'status'       => $this->request->getGet('status') ?? 'all',
            'datePreset'   => $this->request->getGet('datePreset') ?? '',
            'dateFrom'     => $this->request->getGet('dateFrom') ?? '',
            'dateTo'       => $this->request->getGet('dateTo') ?? '',
            'sort'         => $this->request->getGet('sort') ?? 'newest',
        ], true);

        $headers = ['ID', 'Timestamp', 'User ID', 'User Name', 'Email', 'Role', 'Event Type', 'Campus', 'College', 'Department', 'Module', 'Page', 'Action', 'HTTP Method', 'Route', 'Status', 'Affected Record', 'Description', 'IP Address', 'User Agent', 'Correlation ID'];
        $rows = array_map(static fn (array $r): array => [
            $r['id'] ?? '',
            $r['created_at'] ?? '',
            $r['user_id'] ?? '',
            $r['user_name'] ?? '',
            $r['user_email'] ?? '',
            $r['user_role'] ?? '',
            $r['event_type'] ?? 'action',
            $r['campus_name'] ?? '',
            $r['college_name'] ?? '',
            $r['department_name'] ?? '',
            $r['module'] ?? '',
            $r['page'] ?? '',
            $r['action'] ?? '',
            $r['http_method'] ?? '',
            $r['route'] ?? '',
            $r['status'] ?? '',
            $r['affected_record_id'] ?? '',
            $r['description'] ?? '',
            $r['ip_address'] ?? '',
            $r['user_agent'] ?? '',
            $r['correlation_id'] ?? '',
        ], $result['rows']);

        $csv = \App\Services\SystemMonitoringService::buildSafeCsv($headers, $rows);
        $filename = 'account_activity_logs_' . date('Y-m-d_His') . '.csv';

        \App\Models\Activity_Model::record(
            'Exported Activity Logs (CSV)',
            'monitoring',
            sprintf('Exported %d activity log record(s) to CSV.', count($rows)),
            ['records_processed' => count($rows), 'format' => 'csv', 'status' => 'success'],
            $this->request
        );

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->setBody($csv);
    }

    public function exportMonitoringErrors(): ResponseInterface
    {
        if ($denied = $this->requireDeveloperApi()) {
            return $denied;
        }

        $service = new \App\Services\SystemMonitoringService();
        $result = $service->queryErrors([
            'tab'              => $this->request->getGet('tab') ?? 'all',
            'grouped'          => '0',
            'severity'         => $this->request->getGet('severity') ?? 'all',
            'errorType'        => $this->request->getGet('errorType') ?? 'all',
            'resolutionStatus' => $this->request->getGet('resolutionStatus') ?? 'all',
            'module'           => $this->request->getGet('module') ?? 'all',
            'campusId'         => $this->request->getGet('campusId') ?? '',
            'search'           => $this->request->getGet('search') ?? '',
            'datePreset'       => $this->request->getGet('datePreset') ?? '',
            'dateFrom'         => $this->request->getGet('dateFrom') ?? '',
            'dateTo'           => $this->request->getGet('dateTo') ?? '',
            'sort'             => $this->request->getGet('sort') ?? 'newest',
        ], true);

        $headers = ['Error ID', 'Timestamp', 'Severity', 'Error Type', 'Module', 'Endpoint', 'HTTP Status', 'User Role', 'Campus', 'Resolution Status', 'Message', 'Correlation ID', 'Fingerprint'];
        $rows = array_map(static fn (array $r): array => [
            $r['id'] ?? '',
            $r['created_at'] ?? '',
            $r['severity'] ?? '',
            $r['error_type'] ?? '',
            $r['module'] ?? '',
            $r['endpoint'] ?? '',
            $r['http_status'] ?? '',
            $r['user_role'] ?? '',
            $r['campus_name'] ?? '',
            $r['resolution_status'] ?? '',
            $r['error_message'] ?? '',
            $r['correlation_id'] ?? '',
            $r['fingerprint'] ?? '',
        ], $result['rows']);

        $csv = \App\Services\SystemMonitoringService::buildSafeCsv($headers, $rows);
        $filename = 'system_error_logs_' . date('Y-m-d_His') . '.csv';

        \App\Models\Activity_Model::record(
            'Exported System Error Logs (CSV)',
            'monitoring',
            sprintf('Exported %d system error log record(s) to CSV.', count($rows)),
            ['records_processed' => count($rows), 'format' => 'csv', 'status' => 'success'],
            $this->request
        );

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->setBody($csv);
    }

    private function renderProtectedView(string $view): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return redirect()->to(base_url('/'));
        }

        $role = normalize_role(session('auth_user.role') ?? '');
        if (! is_developer_role($role)) {
            if ($role === 'head_admin') {
                return redirect()->to(base_url('staff/Dashboard.html'));
            }
            if ($role === 'coordinator') {
                return redirect()->to(base_url('coordinator/Dashboard.html'));
            }

            return redirect()->to(base_url('alumni/Main.html'));
        }

        return $this->response
            ->setContentType('text/html', 'UTF-8')
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->setHeader('Pragma', 'no-cache')
            ->setBody(view($view));
    }
}
