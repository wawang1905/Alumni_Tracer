<?php

namespace App\Controllers;

use App\Models\AlumniModel;
use App\Models\DepartmentModel;
use CodeIgniter\HTTP\ResponseInterface;

class CoordinatorController extends BaseController
{
    private AlumniModel $alumniModel;
    private DepartmentModel $departmentModel;

    public function __construct()
    {
        $this->alumniModel     = new AlumniModel();
        $this->departmentModel = new DepartmentModel();
    }

    public function dashboard(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Coordinator/Dashboard.html');
    }

    public function alumni(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Coordinator/Alumni.html');
    }

    public function reports(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Coordinator/Reports.html');
    }

    public function events(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Coordinator/Events.html');
    }

    public function surveyResponses(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Coordinator/SurveyResponses.html');
    }

    public function surveyResponseDetails(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Coordinator/SurveyResponseDetails.html');
    }

    // ── API: Get alumni scoped strictly to the coordinator's assigned department ──
    public function getAlumni(): ResponseInterface
    {
        if (! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if ($scope !== null && ($scope['valid'] ?? false) !== true) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($scope['message'] ?? 'Forbidden.'),
            ]);
        }

        $ctx = $this->resolveCoordinatorContext();
        $collegeName = trim((string) ($scope['college_name'] ?? $ctx['college']));
        $collegeId = (int) ($scope['college_id'] ?? $ctx['college_id']);
        $deptName = trim((string) ($scope['department_name'] ?? $ctx['department']));
        $deptId = isset($scope['department_id']) && $scope['department_id'] !== null
            ? (int) $scope['department_id']
            : ($ctx['department_id'] > 0 ? (int) $ctx['department_id'] : null);

        $sort = (string) ($this->request->getGet('sort') ?? 'last_name_asc');
        $search = mb_substr(trim((string) ($this->request->getGet('search') ?? '')), 0, 100);

        [$column, $direction] = $this->mapSort($sort);

        $suffixSelect = \App\Models\AlumniModel::hasSuffixColumn() ? 'alumni.suffix, ' : '';
        $builder = $this->alumniModel->builder()
            ->select('alumni.id, alumni.alumni_id, alumni."FirstName", alumni."LastName", ' . $suffixSelect . 'alumni."Email", alumni."GraduationYear", alumni."Status", alumni."Contact_Number", alumni."Province", alumni."Municipality", alumni."Barangay", c."College_Name" AS "College", d."Department_Name" AS "Course"')
            ->join('colleges c', 'c."College_ID" = alumni."College_ID"', 'left')
            ->join('departments d', 'd."Department_ID" = alumni."Department_ID"', 'left');

        // Enforce strict verified Campus -> College scope (ignoring any client overrides)
        if ($scope !== null) {
            $scopeService->applyAlumniScope($builder, $scope, 'alumni', 'c', 'd');
        }

        // Optional text search across name, email, alumni_id
        if ($search !== '') {
            $builder->groupStart()
                ->like('alumni."FirstName"', $search)
                ->orLike('alumni."LastName"', $search)
                ->orLike('alumni."Email"', $search)
                ->orLike('alumni.alumni_id', $search)
                ->groupEnd();
        }

        $records = $builder->orderBy($column, $direction)->limit(2000)->get()->getResultArray();

        return $this->response->setJSON([
            'success'       => true,
            'college'       => $collegeName,
            'college_id'    => $collegeId,
            'department'    => $deptName,
            'department_id' => $deptId,
            'total'         => count($records),
            'alumni'        => array_map([$this, 'formatAlumnus'], $records),
        ]);
    }

    // ── API: Get dashboard analytics strictly scoped to the coordinator's department ──
    public function dashboardData(): ResponseInterface
    {
        if (! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if ($scope !== null && ($scope['valid'] ?? false) !== true) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($scope['message'] ?? 'Forbidden.'),
            ]);
        }

        $ctx = $this->resolveCoordinatorContext();
        $collegeName = trim((string) ($scope['college_name'] ?? $ctx['college']));
        $collegeId = (int) ($scope['college_id'] ?? $ctx['college_id']);
        $deptName = trim((string) ($scope['department_name'] ?? $ctx['department']));
        $deptId = isset($scope['department_id']) && $scope['department_id'] !== null
            ? (int) $scope['department_id']
            : (int) $ctx['department_id'];
        $batchFilter = trim((string) ($this->request->getGet('batch') ?? 'all'));

        $db = \Config\Database::connect();

        $alumniBuilder = $db->table('alumni a')
            ->select('a.id, a.alumni_id, a."Email", a.sex, a."GraduationYear", a."Status", a."College_ID", a."Department_ID", d."Department_Name"')
            ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
            ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left');

        if ($scope !== null) {
            $scopeService->applyAlumniScope($alumniBuilder, $scope, 'a', 'c', 'd');
        }

        $allDeptAlumni = $alumniBuilder->get()->getResultArray();

        $batchSet = [];
        foreach ($allDeptAlumni as $row) {
            $yr = trim((string) ($row['GraduationYear'] ?? ''));
            if ($yr !== '') {
                $batchSet[$yr] = $yr;
            }
        }
        $batches = array_values($batchSet);
        rsort($batches);

        // Apply optional graduation batch filter (never department filter)
        $scopedAlumni = ($batchFilter !== '' && strtolower($batchFilter) !== 'all')
            ? array_values(array_filter($allDeptAlumni, static fn (array $r): bool => trim((string) ($r['GraduationYear'] ?? '')) === $batchFilter))
            : $allDeptAlumni;

        $emailToYear = [];
        $deptEmails = [];
        $deptAlumniIds = [];
        foreach ($scopedAlumni as $a) {
            $deptAlumniIds[] = (int) ($a['id'] ?? 0);
            $email = strtolower(trim((string) ($a['Email'] ?? '')));
            if ($email !== '') {
                $deptEmails[$email] = true;
                $emailToYear[$email] = trim((string) ($a['GraduationYear'] ?? 'Unlisted')) ?: 'Unlisted';
            }
        }

        // Map survey responses from alumni in this department
        $statusByEmail = [];
        $dimsByEmail = [];
        $totalResponses = 0;
        $reviewedCount = 0;
        $pendingReviewCount = 0;
        $needsRevisionCount = 0;

        if (! empty($deptEmails)) {
            $respRows = $db->table('responses sr')
                ->select('sr.id, sr.user_email, sr.review_status, sr.submitted_at')
                ->orderBy('sr.submitted_at', 'DESC')
                ->orderBy('sr.id', 'DESC')
                ->get()
                ->getResultArray();

            $latestRespIdByEmail = [];
            $matchingResponseIds = [];
            foreach ($respRows as $rr) {
                $em = strtolower(trim((string) ($rr['user_email'] ?? '')));
                if ($em !== '' && isset($deptEmails[$em])) {
                    $totalResponses++;
                    $rev = strtolower(trim((string) ($rr['review_status'] ?? 'pending')));
                    if (in_array($rev, ['approved', 'reviewed'], true)) {
                        $reviewedCount++;
                    } elseif (in_array($rev, ['needs_revision', 'rejected'], true)) {
                        $needsRevisionCount++;
                    } else {
                        $pendingReviewCount++;
                    }
                    if (! isset($latestRespIdByEmail[$em])) {
                        $latestRespIdByEmail[$em] = (int) $rr['id'];
                        $matchingResponseIds[] = (int) $rr['id'];
                    }
                }
            }

            $dimsByRespId = [];
            if (! empty($matchingResponseIds)) {
                $respIdSql = implode(',', array_map('intval', $matchingResponseIds));
                $ansRows = $db->table('answers a')
                    ->select('a.response_id, a.answer_text, c.choice_text, q.question_text, q.analytics_key')
                    ->join('choices c', 'c.id = a.choice_id', 'left')
                    ->join('questions q', 'q.id = a.question_id', 'left')
                    ->where("a.response_id = ANY(ARRAY[{$respIdSql}]::int[])", null, false)
                    ->get()
                    ->getResultArray();

                $ansByResp = [];
                foreach ($ansRows as $ans) {
                    $ansByResp[(int) $ans['response_id']][] = $ans;
                }
                foreach ($ansByResp as $rId => $respAnsList) {
                    $dimsByRespId[$rId] = \App\Services\AnalyticsService::classifyResponseDimensions($respAnsList);
                }
            }

            foreach ($latestRespIdByEmail as $em => $rId) {
                if (isset($dimsByRespId[$rId])) {
                    $dimsByEmail[$em] = $dimsByRespId[$rId];
                    if (($dimsByRespId[$rId]['employment'] ?? null) !== null) {
                        $statusByEmail[$em] = $dimsByRespId[$rId]['employment'];
                    }
                }
            }
        }

        $employedOnly = 0;
        $selfEmployedCount = 0;
        $unemployedCount = 0;
        $notTrackedCount = 0;
        $inactiveExcluded = 0;
        $cohortBuckets = [];
        $activeGenderRecords = [];
        $employmentByAlumniKey = [];
        $sectorCounts = [];
        $industryCounts = [];

        foreach ($scopedAlumni as $a) {
            if (! \App\Services\AnalyticsService::isActiveForCurrentAnalytics((string) ($a['Status'] ?? ''))) {
                $inactiveExcluded++;
                continue;
            }
            $yr = trim((string) ($a['GraduationYear'] ?? '')) ?: 'Unlisted';
            if (! isset($cohortBuckets[$yr])) {
                $cohortBuckets[$yr] = ['employed' => 0, 'unemployed' => 0, 'notTracked' => 0];
            }

            $alKey = 'id:' . (int) ($a['id'] ?? 0);
            $activeGenderRecords[] = [
                'key'    => $alKey,
                'sex'    => isset($a['sex']) ? (string) $a['sex'] : null,
                'status' => (string) ($a['Status'] ?? ''),
            ];

            $em = strtolower(trim((string) ($a['Email'] ?? '')));
            if ($em !== '' && isset($statusByEmail[$em])) {
                $employmentByAlumniKey[$alKey] = $statusByEmail[$em];
                if ($statusByEmail[$em] === 'unemployed') {
                    $unemployedCount++;
                    $cohortBuckets[$yr]['unemployed']++;
                } elseif ($statusByEmail[$em] === 'self_employed') {
                    $selfEmployedCount++;
                    $cohortBuckets[$yr]['employed']++;
                } else {
                    $employedOnly++;
                    $cohortBuckets[$yr]['employed']++;
                }
            } else {
                $notTrackedCount++;
                $cohortBuckets[$yr]['notTracked']++;
            }

            if ($em !== '' && isset($dimsByEmail[$em])) {
                $dims = $dimsByEmail[$em];
                if (($dims['employment'] ?? null) !== 'unemployed') {
                    if (is_array($dims['sector'] ?? null) && ! empty($dims['sector']['key'])) {
                        $sKey = (string) $dims['sector']['key'];
                        $sectorCounts[$sKey] = ($sectorCounts[$sKey] ?? 0) + 1;
                    }
                    if (is_string($dims['industry'] ?? null) && $dims['industry'] !== '') {
                        $indLabel = $dims['industry'];
                        $industryCounts[$indLabel] = ($industryCounts[$indLabel] ?? 0) + 1;
                    }
                }
            }
        }

        $genderAnalytics = \App\Services\AnalyticsService::buildGenderAnalytics($activeGenderRecords, $employmentByAlumniKey);
        $sectorAnalytics = \App\Services\AnalyticsService::buildSectorAnalytics($sectorCounts);
        $industryAnalytics = \App\Services\AnalyticsService::buildIndustryAnalytics($industryCounts, 10);

        ksort($cohortBuckets);
        $metrics = \App\Services\AnalyticsService::computeMetrics($employedOnly, $selfEmployedCount, $unemployedCount, $notTrackedCount, $inactiveExcluded);
        $employedCount = $metrics['gainfullyEmployed'];
        $totalGraduates = $metrics['totalActiveAlumni'];
        $tracedCount = $metrics['trackedCount'];
        $tracedRate = $metrics['trackingRate'];
        $employmentRate = $metrics['employmentRate'];
        $responseRate = $metrics['trackingRate'];

        $pctEmployed = $metrics['pctEmployed'];
        $pctUnemployed = $metrics['pctUnemployed'];
        $pctNotTracked = $metrics['pctNotTracked'];

        // Payments summary scoped to the coordinator's assigned college
        $paymentModel = new \App\Models\PaymentModel();
        $deptPayments = $paymentModel->getFilteredPayments([
            'coordinator_college_id'   => $collegeId > 0 ? $collegeId : null,
            'coordinator_college_name' => $collegeName !== '' ? $collegeName : null,
            'coordinator_user_id'      => $ctx['user_id'] > 0 ? $ctx['user_id'] : null,
        ]);
        $pendingPayCount = 0;
        $verifiedPayCount = 0;
        foreach ($deptPayments as $dp) {
            if (($dp['status'] ?? '') === 'pending') {
                $pendingPayCount++;
            } elseif (($dp['status'] ?? '') === 'verified') {
                $verifiedPayCount++;
            }
        }

        return $this->response->setJSON([
            'success'         => true,
            'college'         => $collegeName,
            'college_id'      => $collegeId,
            'department'      => $deptName,
            'batches'         => $batches,
            'totalGraduates'  => $totalGraduates,
            'tracedCount'     => $tracedCount,
            'tracedRate'      => $tracedRate,
            'employedCount'   => $employedCount,
            'unemployedCount' => $unemployedCount,
            'notTrackedCount' => $notTrackedCount,
            'employmentRate'  => $employmentRate,
            'yearCohorts'     => [
                'labels'     => array_keys($cohortBuckets),
                'employed'   => array_column($cohortBuckets, 'employed'),
                'unemployed' => array_column($cohortBuckets, 'unemployed'),
                'notTracked' => array_column($cohortBuckets, 'notTracked'),
            ],
            'statusBreakdown' => [
                'counts' => [$employedCount, $unemployedCount, $notTrackedCount],
                'pcts'   => [
                    number_format($pctEmployed, 1) . '%',
                    number_format($pctUnemployed, 1) . '%',
                    number_format($pctNotTracked, 1) . '%',
                ],
            ],
            'surveySummary'   => [
                'totalResponses'     => $totalResponses,
                'reviewedCount'      => $reviewedCount,
                'pendingCount'       => $pendingReviewCount,
                'needsRevisionCount' => $needsRevisionCount,
                'responseRate'       => $responseRate,
            ],
            'paymentSummary'  => [
                'totalTransactions' => count($deptPayments),
                'pendingCount'      => $pendingPayCount,
                'verifiedCount'     => $verifiedPayCount,
            ],
            'genderAnalytics'   => $genderAnalytics,
            'sectorAnalytics'   => $sectorAnalytics,
            'industryAnalytics' => $industryAnalytics,
        ]);
    }

    // ── API: Get coordinator session info ───────────────────────────────────
    public function sessionInfo(): ResponseInterface
    {
        if (! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $ctx = $this->resolveCoordinatorContext();
        $scopeService = new \App\Services\AssignmentScopeService();
        $verifiedScope = $scopeService->resolveCurrentUserScope();

        $campusId = (int) ($verifiedScope['campus_id'] ?? 0);
        $campusName = trim((string) ($verifiedScope['campus_name'] ?? ''));
        $collegeId = (int) ($ctx['college_id'] ?? 0);

        $departments = [];
        if ($collegeId > 0) {
            $deptQuery = $this->departmentModel->builder()
                ->select('"Department_ID" AS id, "Department_Name" AS name')
                ->where('"College_ID"', $collegeId);
            if ($campusId > 0) {
                $deptQuery->where('"Campus_ID"', $campusId);
            }
            $departments = $deptQuery->orderBy('"Department_Name"', 'ASC')->get()->getResultArray();
        }

        $batches = [];
        if ($collegeId > 0) {
            try {
                $db = \Config\Database::connect();
                $batchBuilder = $db->table('alumni a')
                    ->select('DISTINCT a."GraduationYear" AS batch', false)
                    ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
                    ->where('a."College_ID"', $collegeId)
                    ->where('a."GraduationYear" IS NOT NULL', null, false);
                if ($campusId > 0) {
                    $batchBuilder->where('c."Campus_ID"', $campusId);
                }
                $batchRows = $batchBuilder->orderBy('a."GraduationYear"', 'DESC')->get()->getResultArray();
                foreach ($batchRows as $br) {
                    $yr = trim((string) ($br['batch'] ?? ''));
                    if ($yr !== '') {
                        $batches[] = $yr;
                    }
                }
            } catch (\Throwable) {
                $batches = [];
            }
        }

        return $this->response->setJSON([
            'success'       => true,
            'user_id'       => (int) ($ctx['user_id'] ?? 0),
            'name'          => $ctx['name'],
            'email'         => $ctx['email'],
            'campus'        => $campusName,
            'campus_id'     => $campusId,
            'department'    => $ctx['department'],
            'department_id' => $ctx['department_id'],
            'departments'   => $departments,
            'batches'       => $batches,
            'college'       => $ctx['college'],
            'college_id'    => $ctx['college_id'],
            'role'          => $ctx['role'],
        ]);
    }

    public function commonCss(): ResponseInterface
    {
        $css = file_get_contents(APPPATH . 'Views/HTML/Coordinator/CoordinatorCommon.css');
        $skeletonCss = is_file(FCPATH . 'CSS/SkeletonLoader.css') ? (string) file_get_contents(FCPATH . 'CSS/SkeletonLoader.css') : '';

        return $this->response
            ->setHeader('Cache-Control', 'no-cache, must-revalidate')
            ->setHeader('Content-Type', 'text/css')
            ->setBody(($css === false ? '' : $css) . "\n" . $skeletonCss);
    }

    public function commonJs(): ResponseInterface
    {
        $csrf = is_file(FCPATH . 'JS/CsrfFetch.js') ? (string) file_get_contents(FCPATH . 'JS/CsrfFetch.js') : '';
        $cache = is_file(FCPATH . 'JS/AppCache.js') ? (string) file_get_contents(FCPATH . 'JS/AppCache.js') : '';
        $navGuard = is_file(FCPATH . 'JS/NavGuard.js') ? (string) file_get_contents(FCPATH . 'JS/NavGuard.js') : '';
        $textStd = is_file(FCPATH . 'JS/TextStandardizer.js') ? (string) file_get_contents(FCPATH . 'JS/TextStandardizer.js') : '';
        $skeleton = is_file(FCPATH . 'JS/SkeletonLoader.js') ? (string) file_get_contents(FCPATH . 'JS/SkeletonLoader.js') : '';
        $timeAgo = is_file(FCPATH . 'JS/TimeAgo.js') ? (string) file_get_contents(FCPATH . 'JS/TimeAgo.js') : '';
        $js = file_get_contents(APPPATH . 'Views/HTML/Coordinator/CoordinatorCommon.js');

        return $this->response
            ->setHeader('Cache-Control', 'no-cache, must-revalidate')
            ->setHeader('Content-Type', 'application/javascript')
            ->setBody($csrf . "\n" . $cache . "\n" . $navGuard . "\n" . $textStd . "\n" . $skeleton . "\n" . $timeAgo . "\n" . ($js === false ? '' : $js));
    }

    // ── Private helpers ─────────────────────────────────────────────────────

    private function resolveCoordinatorContext(): array
    {
        $sessionUser = session('auth_user') ?? [];
        $email = strtolower(trim((string) ($sessionUser['email'] ?? '')));
        $role = strtolower(trim((string) ($sessionUser['role'] ?? 'coordinator')));
        $userId = (int) ($sessionUser['id'] ?? $sessionUser['ID'] ?? 0);

        $accountModel = new \App\Models\UserAccountModel();
        $account = $email !== '' ? $accountModel->findByEmail($email) : null;

        $name = trim((string) ($sessionUser['name'] ?? ''));
        $department = trim((string) ($sessionUser['department'] ?? ''));
        $college = trim((string) ($sessionUser['college'] ?? ''));

        if (is_array($account)) {
            $accName = trim((string) ($account['First_Name'] ?? '') . ' ' . (string) ($account['Last_Name'] ?? ''));
            if ($accName !== '') {
                $name = $accName;
            }
            if (! empty($account['id'])) {
                $userId = (int) $account['id'];
            }
            $accDept = trim((string) ($account['Department'] ?? ''));
            if ($accDept !== '') {
                $department = $accDept;
            }
            $accCollege = trim((string) ($account['College'] ?? ''));
            if ($accCollege !== '') {
                $college = $accCollege;
            }
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $verifiedScope = $scopeService->resolveCurrentUserScope();
        if (is_array($verifiedScope) && ($verifiedScope['valid'] ?? false) === true && ($verifiedScope['role'] ?? '') === 'coordinator') {
            return [
                'user_id'       => $userId,
                'name'          => $name !== '' ? $name : ($email !== '' ? $email : 'Coordinator'),
                'email'         => $email,
                'role'          => $role,
                'department'    => trim((string) ($verifiedScope['department_name'] ?? '')),
                'department_id' => ! empty($verifiedScope['department_id']) ? (int) $verifiedScope['department_id'] : null,
                'college'       => trim((string) ($verifiedScope['college_name'] ?? $college)),
                'college_id'    => (int) ($verifiedScope['college_id'] ?? 0),
            ];
        }

        $departmentId = null;
        $collegeId = 0;
        $db = \Config\Database::connect();

        if ($college !== '') {
            $colQuery = $db->table('colleges');
            if (ctype_digit($college)) {
                $colQuery->where('"College_ID"', (int) $college);
            } else {
                $colQuery->where('LOWER("College_Name")', strtolower($college));
            }
            $colRow = $colQuery->get()->getRowArray();
            if (is_array($colRow)) {
                $collegeId = (int) ($colRow['College_ID'] ?? 0);
                $college = trim((string) ($colRow['College_Name'] ?? $college));
            }
        }

        if ($department !== '') {
            $deptQuery = $db->table('departments')
                ->where('LOWER("Department_Name")', strtolower($department));
            if ($collegeId > 0) {
                $deptQuery->where('"College_ID"', $collegeId);
            }
            $deptRow = $deptQuery->get()->getRowArray();
            if (is_array($deptRow)) {
                $departmentId = (int) ($deptRow['Department_ID'] ?? 0);
                if ($collegeId <= 0) {
                    $collegeId = (int) ($deptRow['College_ID'] ?? 0);
                }
                $department = trim((string) ($deptRow['Department_Name'] ?? $department));
            }
        }

        if ($collegeId > 0 && $college === '') {
            $colRow = $db->table('colleges')
                ->where('"College_ID"', $collegeId)
                ->get()
                ->getRowArray();
            if (is_array($colRow)) {
                $college = trim((string) ($colRow['College_Name'] ?? ''));
            }
        }

        return [
            'user_id'       => $userId,
            'name'          => $name !== '' ? $name : ($email !== '' ? $email : 'Coordinator'),
            'email'         => $email,
            'role'          => $role,
            'department'    => $department,
            'department_id' => $departmentId,
            'college'       => $college,
            'college_id'    => $collegeId,
        ];
    }

    private function isCoordinatorAuthorized(): bool
    {
        if (! session()->has('auth_user')) {
            return false;
        }

        $role = strtolower((string) (session('auth_user.role') ?? ''));
        return in_array($role, ['coordinator', 'head_admin'], true);
    }

    private function formatAlumnus(array $row): array
    {
        $firstName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($row['FirstName'] ?? ''));
        $lastName = \App\Services\TextStandardizer::toAlumniSurname((string) ($row['LastName'] ?? ''));
        $suffix = \App\Services\TextStandardizer::formatSuffix((string) ($row['suffix'] ?? '')) ?? '';

        return [
            'id'             => (int) ($row['id'] ?? 0),
            'alumni_id'      => (string) ($row['alumni_id'] ?? ''),
            'first_name'     => $firstName,
            'last_name'      => $lastName,
            'suffix'         => $suffix,
            'full_name'      => \App\Models\AlumniModel::formatFullName($firstName, $lastName, $suffix),
            'email'          => (string) ($row['Email'] ?? ''),
            'graduation_year'=> (string) ($row['GraduationYear'] ?? ''),
            'status'         => (string) ($row['Status'] ?? ''),
            'contact'        => (string) ($row['Contact_Number'] ?? ''),
            'province'       => (string) ($row['Province'] ?? ''),
            'municipality'   => (string) ($row['Municipality'] ?? ''),
            'barangay'       => (string) ($row['Barangay'] ?? ''),
            'college'        => (string) ($row['College'] ?? ''),
            'course'         => (string) ($row['Course'] ?? ''),
        ];
    }

    private function mapSort(string $sort): array
    {
        return match ($sort) {
            'first_name_asc'  => ['FirstName', 'ASC'],
            'first_name_desc' => ['FirstName', 'DESC'],
            'year_desc'       => ['GraduationYear', 'DESC'],
            'year_asc'        => ['GraduationYear', 'ASC'],
            'status_asc'      => ['Status', 'ASC'],
            default           => ['LastName', 'ASC'],
        };
    }

    // ── API: Return college-scoped alumni who have NOT responded to a given survey ──
    public function getSurveyNonRespondents(int $surveyId): ResponseInterface
    {
        if (! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        if ($surveyId <= 0) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'A valid survey ID is required.',
            ]);
        }

        try {
            $scopeService = new \App\Services\AssignmentScopeService();
            $verifiedScope = $scopeService->resolveCurrentUserScope();
            if ($verifiedScope === null || ($verifiedScope['valid'] ?? false) !== true) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => (string) ($verifiedScope['message'] ?? 'Forbidden.'),
                ]);
            }

            $db = \Config\Database::connect();

            // Verify survey belongs to coordinator's campus
            $surveyRow = $db->table('surveys')
                ->select('id, title, campus_id')
                ->where('id', $surveyId)
                ->get(1)
                ->getRowArray();

            if (! is_array($surveyRow)) {
                return $this->response->setStatusCode(404)->setJSON([
                    'success' => false,
                    'message' => 'Survey not found.',
                ]);
            }

            $scopeCampusId = (int) ($verifiedScope['campus_id'] ?? 0);
            $surveyCampusId = (int) ($surveyRow['campus_id'] ?? 0);
            if ($scopeCampusId > 0 && $surveyCampusId > 0 && $surveyCampusId !== $scopeCampusId) {
                \App\Models\Activity_Model::recordSecurity(
                    'Blocked Cross-Campus Non-Respondent Lookup',
                    'surveys',
                    "Coordinator attempted to view non-respondents for out-of-campus survey #{$surveyId}.",
                    ['affected_record_id' => (string) $surveyId, 'campus_id' => $scopeCampusId, 'college_id' => (int) ($verifiedScope['college_id'] ?? 0) ?: null, 'status' => 'blocked', 'http_status' => 403],
                    $this->request
                );
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'This survey is outside your campus scope.',
                ]);
            }

            // 1. Load all alumni strictly scoped to this coordinator's Campus + College
            $suffixSelect = \App\Models\AlumniModel::hasSuffixColumn() ? 'a.suffix, ' : '';
            $alumniBuilder = $db->table('alumni a')
                ->select('a.id, a.alumni_id, a."FirstName", a."LastName", ' . $suffixSelect . 'a."Email", a."Contact_Number", a."GraduationYear", c."College_Name", d."Department_Name", d."Abbreviation" AS dept_abbr')
                ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
                ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left');

            $scopeService->applyAlumniScope($alumniBuilder, $verifiedScope, 'a', 'c', 'd');

            $alumniRows = $alumniBuilder
                ->orderBy('a."GraduationYear"', 'DESC')
                ->orderBy('d."Department_Name"', 'ASC')
                ->orderBy('a."LastName"', 'ASC')
                ->orderBy('a."FirstName"', 'ASC')
                ->get()
                ->getResultArray();

            // 2. Load respondent identifiers (email & user_id/alumni_id) for this survey
            $respRows = $db->table('responses')
                ->select('user_email, user_id')
                ->where('survey_id', $surveyId)
                ->get()
                ->getResultArray();

            $respondedEmails = [];
            $respondedIds = [];
            foreach ($respRows as $rr) {
                $em = strtolower(trim((string) ($rr['user_email'] ?? '')));
                if ($em !== '') {
                    $respondedEmails[$em] = true;
                }
                $uid = strtolower(trim((string) ($rr['user_id'] ?? '')));
                if ($uid !== '') {
                    $respondedIds[$uid] = true;
                }
            }

            // 3. Filter alumni who have NOT responded
            $nonRespondents = [];
            $respondedCount = 0;

            foreach ($alumniRows as $al) {
                $emKey = strtolower(trim((string) ($al['Email'] ?? '')));
                $accKey = strtolower(trim((string) ($al['alumni_id'] ?? '')));

                $hasResponded = ($emKey !== '' && isset($respondedEmails[$emKey]))
                    || ($accKey !== '' && isset($respondedIds[$accKey]));

                if ($hasResponded) {
                    $respondedCount++;
                    continue;
                }

                $firstName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($al['FirstName'] ?? ''));
                $lastName = \App\Services\TextStandardizer::toAlumniSurname((string) ($al['LastName'] ?? ''));
                $suffix = \App\Services\TextStandardizer::formatSuffix((string) ($al['suffix'] ?? '')) ?? '';
                $fullName = \App\Models\AlumniModel::formatFullName($firstName, $lastName, $suffix)
                    ?: ($al['Email'] ?? 'Alumni');

                $deptName = trim((string) ($al['Department_Name'] ?? ''));
                $deptAbbr = trim((string) ($al['dept_abbr'] ?? ''));

                $nonRespondents[] = [
                    'id'              => (int) ($al['id'] ?? 0),
                    'alumniRecordId'  => trim((string) ($al['alumni_id'] ?? '')),
                    'firstName'       => $firstName,
                    'lastName'        => $lastName,
                    'fullName'        => $fullName,
                    'email'           => trim((string) ($al['Email'] ?? '')),
                    'contactNumber'   => trim((string) ($al['Contact_Number'] ?? '')),
                    'college'         => trim((string) ($al['College_Name'] ?? '')),
                    'department'      => $deptName,
                    'course'          => $deptName,
                    'departmentAbbr'  => $deptAbbr,
                    'graduationYear'  => trim((string) ($al['GraduationYear'] ?? '')),
                ];
            }

            $totalCollegeAlumni = count($alumniRows);

            \App\Models\Activity_Model::record(
                'Viewed Survey Non-Respondents',
                'surveys',
                sprintf('Reviewed follow-up list for survey "%s" (#%d): %d non-respondent(s) of %d alumni.', (string) ($surveyRow['title'] ?? 'Survey'), $surveyId, count($nonRespondents), $totalCollegeAlumni),
                [
                    'affected_record_id' => (string) $surveyId,
                    'campus_id'          => $scopeCampusId ?: null,
                    'college_id'         => (int) ($verifiedScope['college_id'] ?? 0) ?: null,
                    'total_alumni'       => $totalCollegeAlumni,
                    'responded_count'    => $respondedCount,
                    'not_responded'      => count($nonRespondents),
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response->setJSON([
                'success'            => true,
                'survey_id'          => $surveyId,
                'totalCollegeAlumni' => $totalCollegeAlumni,
                'respondedCount'     => $respondedCount,
                'notRespondedCount'  => count($nonRespondents),
                'nonRespondents'     => $nonRespondents,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'CoordinatorController::getSurveyNonRespondents failed: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to load non-respondent alumni right now.',
            ]);
        }
    }

    // ── API: Export styled USTP Excel (.xlsx) report for ONE Batch (includes non-respondents, grouped by College & Department) ──
    public function exportSurveyResponses(): ResponseInterface
    {
        if (! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $body = null;
        try {
            $body = $this->request->getJSON(true);
        } catch (\Throwable) {
            $body = null;
        }
        if (! is_array($body)) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Invalid export payload.',
            ]);
        }

        $surveyId = (int) ($body['surveyId'] ?? 0);
        $batch = trim((string) ($body['batch'] ?? ''));
        $format = strtolower(trim((string) ($body['format'] ?? 'xlsx')));
        if (! in_array($format, ['xlsx', 'pdf'], true)) {
            $format = 'xlsx';
        }
        if ($batch === '' || strtolower($batch) === 'all') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please select a single graduation batch to export (one batch per export).',
            ]);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $verifiedScope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isOrgScoped($verifiedScope) || (int) ($verifiedScope['campus_id'] ?? 0) <= 0) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($verifiedScope['message'] ?? 'Forbidden.'),
            ]);
        }
        $verifiedCampusId = (int) $verifiedScope['campus_id'];

        $ctx = $this->resolveCoordinatorContext();
        $campusName = trim((string) ($verifiedScope['campus_name'] ?? 'USTP'));
        $collegeName = trim((string) ($verifiedScope['college_name'] ?? $ctx['college'] ?? 'Assigned College'));
        $coordinatorName = trim((string) ($ctx['name'] ?? 'Coordinator'));

        $surveyTitle = trim((string) ($body['surveyTitle'] ?? 'Alumni Tracer Survey'));
        $deptFilter = trim((string) ($body['departmentFilter'] ?? 'All Departments'));
        $isDeptFiltered = $deptFilter !== '' && strtolower($deptFilter) !== 'all' && strtolower($deptFilter) !== 'all departments';

        $db = \Config\Database::connect();

        // 1. Fetch ALL alumni in the coordinator's verified Campus + College for the selected single Batch
        $suffixSelect = \App\Models\AlumniModel::hasSuffixColumn() ? 'a.suffix, ' : '';
        $middleCol = null;
        foreach (['MiddleName', 'middle_name', 'MiddleInitial', 'middle_initial'] as $candidateCol) {
            try {
                if ($db->fieldExists($candidateCol, 'alumni')) {
                    $middleCol = $candidateCol;
                    break;
                }
            } catch (\Throwable) {}
        }
        $middleSelect = $middleCol !== null ? 'a."' . $middleCol . '" AS middle_name, ' : '';

        $alumniBuilder = $db->table('alumni a')
            ->select('a.id, a.alumni_id, a."FirstName", a."LastName", ' . $middleSelect . $suffixSelect . 'a."Email", a."GraduationYear", c."College_Name", d."Department_Name"')
            ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
            ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left')
            ->where('CAST(a."GraduationYear" AS TEXT)', $batch);

        $scopeService->applyAlumniScope($alumniBuilder, $verifiedScope, 'a', 'c', 'd');

        if ($isDeptFiltered) {
            $alumniBuilder->where('LOWER(TRIM(COALESCE(d."Department_Name", \'\')))', strtolower($deptFilter));
        }

        $alumniRows = $alumniBuilder
            ->orderBy('c."College_Name"', 'ASC')
            ->orderBy('d."Department_Name"', 'ASC')
            ->orderBy('a."LastName"', 'ASC')
            ->orderBy('a."FirstName"', 'ASC')
            ->get()
            ->getResultArray();

        if ($alumniRows === []) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => "No alumni records found in {$collegeName} for Batch {$batch}.",
            ]);
        }

        // 2. Fetch survey title (if available) & responses for this survey
        $totalQuestions = 0;
        $responsesByEmail = [];
        $answerCountsByResponseId = [];

        if ($surveyId > 0) {
            $surveyRow = $db->table('surveys')->select('id, title, campus_id')->where('id', $surveyId)->get(1)->getRowArray();
            if (! is_array($surveyRow)) {
                return $this->response->setStatusCode(404)->setJSON([
                    'success' => false,
                    'message' => 'Selected survey was not found.',
                ]);
            }
            $surveyCampusId = isset($surveyRow['campus_id']) && $surveyRow['campus_id'] !== null ? (int) $surveyRow['campus_id'] : 0;
            if ($surveyCampusId > 0 && $surveyCampusId !== $verifiedCampusId) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'You do not have permission to export responses for this survey.',
                ]);
            }
            if (trim((string) ($surveyRow['title'] ?? '')) !== '') {
                $surveyTitle = trim((string) $surveyRow['title']);
            }

            try {
                $totalQuestions = (int) $db->table('questions')->where('survey_id', $surveyId)->countAllResults();
            } catch (\Throwable) {
                $totalQuestions = 0;
            }

            try {
                $respRows = $db->table('responses')
                    ->select('id, user_email, submitted_at')
                    ->where('survey_id', $surveyId)
                    ->orderBy('submitted_at', 'DESC')
                    ->get()
                    ->getResultArray();

                $respIds = [];
                foreach ($respRows as $rr) {
                    $em = strtolower(trim((string) ($rr['user_email'] ?? '')));
                    if ($em !== '' && ! isset($responsesByEmail[$em])) {
                        $responsesByEmail[$em] = $rr;
                        $respIds[] = (int) $rr['id'];
                    }
                }

                if ($respIds !== [] && $totalQuestions > 0) {
                    $ansRows = $db->table('answers')
                        ->select('response_id, COUNT(DISTINCT question_id) AS answered_count', false)
                        ->whereIn('response_id', $respIds)
                        ->groupBy('response_id')
                        ->get()
                        ->getResultArray();
                    foreach ($ansRows as $ar) {
                        $answerCountsByResponseId[(int) $ar['response_id']] = (int) $ar['answered_count'];
                    }
                }
            } catch (\Throwable) {
                $responsesByEmail = [];
            }
        }

        // 3. Merge alumni + responses, grouped by College -> Department
        $manilaTz = new \DateTimeZone('Asia/Manila');
        $utcTz = new \DateTimeZone('UTC');
        $generatedAt = (new \DateTimeImmutable('now', $manilaTz))->format('F j, Y · g:i A');

        $grouped = []; // [ "College||Department" => ['college' => ..., 'department' => ..., 'rows' => [...], 'total' => int, 'responded' => int, 'completed' => int, 'not_responded' => int] ]
        $totalAlumni = 0;
        $totalResponded = 0;
        $totalCompleted = 0;
        $totalNotResponded = 0;

        foreach ($alumniRows as $a) {
            $totalAlumni++;
            $col = trim((string) ($a['College_Name'] ?? '')) ?: $collegeName;
            $dept = trim((string) ($a['Department_Name'] ?? '')) ?: 'Unspecified Department';
            $groupKey = $col . '||' . $dept;

            if (! isset($grouped[$groupKey])) {
                $grouped[$groupKey] = [
                    'college'       => $col,
                    'department'    => $dept,
                    'rows'          => [],
                    'total'         => 0,
                    'responded'     => 0,
                    'completed'     => 0,
                    'not_responded' => 0,
                ];
            }

            $first = \App\Services\TextStandardizer::toPersonTitleCase((string) ($a['FirstName'] ?? ''));
            $last = \App\Services\TextStandardizer::toAlumniSurname((string) ($a['LastName'] ?? ''));
            $middleRaw = trim((string) ($a['middle_name'] ?? ''));
            $middleInitial = $middleRaw !== '' ? (strtoupper(mb_substr($middleRaw, 0, 1)) . '.') : '';
            $suffix = \App\Services\TextStandardizer::formatSuffix((string) ($a['suffix'] ?? '')) ?? '';
            $fullName = trim($first . ' ' . $last . ($suffix !== '' ? ' ' . $suffix : '')) ?: 'Unnamed Alumnus';
            $formalName = trim(
                ($last !== '' ? $last : '—')
                . ($first !== '' ? ', ' . $first : '')
                . ($middleInitial !== '' ? ' ' . $middleInitial : '')
                . ($suffix !== '' ? ' ' . $suffix : '')
            );
            $emailRaw = trim((string) ($a['Email'] ?? ''));
            $emailKey = strtolower($emailRaw);
            $alumniCode = trim((string) ($a['alumni_id'] ?? '')) ?: '—';

            $matchedResp = $emailKey !== '' ? ($responsesByEmail[$emailKey] ?? null) : null;

            $status = 'Not Responded';
            $completionRate = 0;
            $submittedFormatted = '—';

            if (is_array($matchedResp)) {
                $respId = (int) ($matchedResp['id'] ?? 0);
                if ($totalQuestions > 0 && isset($answerCountsByResponseId[$respId])) {
                    $completionRate = (int) min(100, round(($answerCountsByResponseId[$respId] / $totalQuestions) * 100));
                } else {
                    $completionRate = 100;
                }
                $status = $completionRate >= 100 ? 'Completed' : 'In Progress';

                $rawSub = trim((string) ($matchedResp['submitted_at'] ?? ''));
                if ($rawSub !== '') {
                    try {
                        $dt = new \DateTimeImmutable($rawSub, $utcTz);
                        $submittedFormatted = $dt->setTimezone($manilaTz)->format('M j, Y · g:i A');
                    } catch (\Throwable) {
                        $submittedFormatted = $rawSub;
                    }
                }

                $totalResponded++;
                $grouped[$groupKey]['responded']++;
                if ($status === 'Completed') {
                    $totalCompleted++;
                    $grouped[$groupKey]['completed']++;
                }
            } else {
                $totalNotResponded++;
                $grouped[$groupKey]['not_responded']++;
            }

            $grouped[$groupKey]['total']++;
            $grouped[$groupKey]['rows'][] = [
                'alumniId'       => $alumniCode,
                'fullName'       => $fullName,
                'formalName'     => $formalName,
                'lastName'       => $last,
                'firstName'      => $first,
                'email'          => $emailRaw !== '' ? $emailRaw : '—',
                'college'        => $col,
                'department'     => $dept,
                'graduationYear' => $batch,
                'status'         => $status,
                'pdfStatus'      => $status === 'Not Responded' ? 'Not Responded' : 'Completed',
                'completionRate' => $completionRate,
                'submittedAt'    => $submittedFormatted,
            ];
        }

        // Sort within each department: Responded first, then Not Responded (alphabetical inside each)
        foreach ($grouped as &$g) {
            usort($g['rows'], static function (array $x, array $y): int {
                $xRank = $x['status'] === 'Not Responded' ? 1 : 0;
                $yRank = $y['status'] === 'Not Responded' ? 1 : 0;
                if ($xRank !== $yRank) {
                    return $xRank <=> $yRank;
                }
                return strcasecmp($x['fullName'], $y['fullName']);
            });
        }
        unset($g);

        $responseRatePct = $totalAlumni > 0 ? round(($totalResponded / $totalAlumni) * 100, 1) : 0.0;
        $notRespondedPct = $totalAlumni > 0 ? round(($totalNotResponded / $totalAlumni) * 100, 1) : 0.0;

        if ($format === 'pdf') {
            return $this->renderBatchSurveyPdf([
                'campusName'        => $campusName,
                'collegeName'       => $collegeName,
                'coordinatorName'   => $coordinatorName,
                'surveyTitle'       => $surveyTitle,
                'batch'             => $batch,
                'isDeptFiltered'    => $isDeptFiltered,
                'deptFilter'        => $deptFilter,
                'generatedAt'       => $generatedAt,
                'grouped'           => $grouped,
                'totalAlumni'       => $totalAlumni,
                'totalResponded'    => $totalResponded,
                'totalNotResponded' => $totalNotResponded,
                'responseRatePct'   => $responseRatePct,
            ]);
        }

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator($coordinatorName)
            ->setTitle("{$surveyTitle} - Batch {$batch} Report")
            ->setSubject('USTP Alumni Tracer Survey Responses')
            ->setDescription("Official USTP Alumni Tracer Report for Batch {$batch}");

        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10.5);

        $navyDark = '0C1F3D';
        $navyMid = '1B365D';
        $gold = 'F4B41A';
        $borderColor = 'CBD5E1';

        // ════════════════════════════════════════════════════════════════════
        // SHEET 1: Batch Survey Responses (Grouped by College & Department)
        // ════════════════════════════════════════════════════════════════════
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle("Batch {$batch} Responses");
        $sheet->setShowGridlines(true);

        // Institutional Banner (Rows 1-3)
        $sheet->mergeCells('A1:I1');
        $sheet->setCellValue('A1', 'UNIVERSITY OF SCIENCE AND TECHNOLOGY OF SOUTHERN PHILIPPINES');
        $sheet->getStyle('A1:I1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyDark]],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(28);

        $sheet->mergeCells('A2:I2');
        $sheet->setCellValue('A2', "ALUMNI TRACER SURVEY REPORT — BATCH {$batch}");
        $sheet->getStyle('A2:I2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => $gold]],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyDark]],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(22);

        $sheet->mergeCells('A3:I3');
        $sheet->getStyle('A3:I3')->applyFromArray([
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $gold]],
        ]);
        $sheet->getRowDimension(3)->setRowHeight(5);
        $sheet->getRowDimension(4)->setRowHeight(8);

        // Report Metadata Block (Rows 5-7)
        $metaRows = [
            [5, 'Survey Title:', $surveyTitle, 'Generated By:', $coordinatorName . ' (College Coordinator)'],
            [6, 'Assigned College:', ($campusName !== '' ? $campusName . ' — ' : '') . $collegeName, 'Generated On:', $generatedAt],
            [7, 'Graduation Batch:', "Batch {$batch} (Single-Batch Export)", 'Department Scope:', $isDeptFiltered ? $deptFilter : 'All Departments in College'],
        ];
        foreach ($metaRows as [$rNum, $lLabel, $lVal, $rLabel, $rVal]) {
            $sheet->setCellValue("A{$rNum}", $lLabel);
            $sheet->mergeCells("A{$rNum}:B{$rNum}");
            $sheet->setCellValueExplicit("C{$rNum}", \App\Services\ExportSanitizer::neutralizeFormula((string) $lVal), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->mergeCells("C{$rNum}:E{$rNum}");
            $sheet->setCellValue("F{$rNum}", $rLabel);
            $sheet->setCellValueExplicit("G{$rNum}", \App\Services\ExportSanitizer::neutralizeFormula((string) $rVal), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->mergeCells("G{$rNum}:I{$rNum}");

            $sheet->getStyle("A{$rNum}:B{$rNum}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '475569']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
            ]);
            $sheet->getStyle("F{$rNum}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '475569']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
            ]);
            $sheet->getStyle("C{$rNum}:E{$rNum}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('0F172A'));
            $sheet->getStyle("G{$rNum}:I{$rNum}")->getFont()->setBold(false)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('0F172A'));
            $sheet->getStyle("A{$rNum}:I{$rNum}")->applyFromArray([
                'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
                'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
            ]);
            $sheet->getRowDimension($rNum)->setRowHeight(20);
        }

        $sheet->getRowDimension(8)->setRowHeight(10);

        // Executive KPI Strip (Rows 9-10)
        $kpiBlocks = [
            ['A', 'B', "TOTAL ALUMNI (BATCH {$batch})", (string) $totalAlumni, 'EFF6FF', '1B365D', 'BFDBFE'],
            ['C', 'E', 'RESPONDED', "{$totalResponded} ({$responseRatePct}%)", 'ECFDF5', '15803D', 'A7F3D0'],
            ['F', 'G', 'NOT RESPONDED', "{$totalNotResponded} ({$notRespondedPct}%)", 'FEF2F2', 'B91C1C', 'FECACA'],
            ['H', 'I', 'DEPARTMENTS', (string) count($grouped), 'FFFBEB', 'B45309', 'FDE68A'],
        ];
        foreach ($kpiBlocks as [$cStart, $cEnd, $label, $val, $bg, $fg, $bdr]) {
            $sheet->mergeCells("{$cStart}9:{$cEnd}9");
            $sheet->mergeCells("{$cStart}10:{$cEnd}10");
            $sheet->setCellValue("{$cStart}9", $label);
            $sheet->setCellValue("{$cStart}10", $val);

            $sheet->getStyle("{$cStart}9:{$cEnd}9")->applyFromArray([
                'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => '475569']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
                'alignment' => [
                    'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                    'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_BOTTOM,
                ],
            ]);
            $sheet->getStyle("{$cStart}10:{$cEnd}10")->applyFromArray([
                'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => $fg]],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
                'alignment' => [
                    'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                    'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
                ],
            ]);
            $sheet->getStyle("{$cStart}9:{$cEnd}10")->applyFromArray([
                'borders' => ['outline' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_MEDIUM, 'color' => ['rgb' => $bdr]]],
            ]);
        }
        $sheet->getRowDimension(9)->setRowHeight(18);
        $sheet->getRowDimension(10)->setRowHeight(28);
        $sheet->getRowDimension(11)->setRowHeight(10);

        // Table Header (Row 12)
        $headers = ['#', 'Alumni ID', 'Full Name', 'Email Address', 'College', 'Department / Program', 'Status', 'Completion', 'Submitted At'];
        $colLetters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'];
        foreach ($headers as $idx => $title) {
            $sheet->setCellValue($colLetters[$idx] . '12', $title);
        }
        $sheet->getStyle('A12:I12')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10.5, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyMid]],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
            ],
            'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => $navyDark]]],
        ]);
        $sheet->getRowDimension(12)->setRowHeight(26);

        // Grouped Data Rows (Row 13+)
        $rowIdx = 13;
        foreach ($grouped as $group) {
            $gRate = $group['total'] > 0 ? round(($group['responded'] / $group['total']) * 100, 1) : 0.0;
            $sheet->mergeCells("A{$rowIdx}:I{$rowIdx}");
            $sheet->setCellValueExplicit(
                "A{$rowIdx}",
                \App\Services\ExportSanitizer::neutralizeFormula(
                    strtoupper($group['college']) . '  —  ' . strtoupper($group['department'])
                    . "   |   Total Alumni: {$group['total']}   ·   Responded: {$group['responded']} ({$gRate}%)   ·   Not Responded: {$group['not_responded']}"
                ),
                \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING
            );
            $sheet->getStyle("A{$rowIdx}:I{$rowIdx}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => $navyDark]],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E0ECFF']],
                'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
                'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => '93C5FD']]],
            ]);
            $sheet->getRowDimension($rowIdx)->setRowHeight(23);
            $rowIdx++;

            foreach ($group['rows'] as $i => $r) {
                $sheet->setCellValue("A{$rowIdx}", $i + 1);
                $sheet->setCellValueExplicit("B{$rowIdx}", \App\Services\ExportSanitizer::neutralizeFormula($r['alumniId']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("C{$rowIdx}", \App\Services\ExportSanitizer::neutralizeFormula($r['fullName']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("D{$rowIdx}", \App\Services\ExportSanitizer::neutralizeFormula($r['email']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("E{$rowIdx}", \App\Services\ExportSanitizer::neutralizeFormula($r['college']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("F{$rowIdx}", \App\Services\ExportSanitizer::neutralizeFormula($r['department']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("G{$rowIdx}", \App\Services\ExportSanitizer::neutralizeFormula($r['status']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("H{$rowIdx}", \App\Services\ExportSanitizer::neutralizeFormula($r['completionRate'] . '%'), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->setCellValueExplicit("I{$rowIdx}", \App\Services\ExportSanitizer::neutralizeFormula($r['submittedAt']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);

                $rowBg = ($i % 2 === 1) ? 'F8FAFC' : 'FFFFFF';
                $sheet->getStyle("A{$rowIdx}:I{$rowIdx}")->applyFromArray([
                    'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $rowBg]],
                    'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER, 'wrapText' => true],
                    'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => $borderColor]]],
                ]);

                $sheet->getStyle("A{$rowIdx}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("B{$rowIdx}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("C{$rowIdx}")->getFont()->setBold(true);
                $sheet->getStyle("H{$rowIdx}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("I{$rowIdx}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);

                $stLower = strtolower($r['status']);
                if ($stLower === 'completed') {
                    $stFg = '15803D';
                    $stBg = 'DCFCE7';
                } elseif ($stLower === 'in progress') {
                    $stFg = 'B45309';
                    $stBg = 'FEF3C7';
                } else {
                    $stFg = 'B91C1C';
                    $stBg = 'FEE2E2';
                }
                $sheet->getStyle("G{$rowIdx}")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => $stFg]],
                    'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $stBg]],
                    'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER],
                ]);

                $sheet->getRowDimension($rowIdx)->setRowHeight(22);
                $rowIdx++;
            }
        }

        $sheet->freezePane('A13');

        // Footer Note
        $footerRow = $rowIdx + 1;
        $sheet->mergeCells("A{$footerRow}:I{$footerRow}");
        $sheet->setCellValue(
            "A{$footerRow}",
            "Official System-Generated Report · USTP Alumni Tracer System · Batch {$batch} · Total Alumni: {$totalAlumni} (Responded: {$totalResponded} | Not Responded: {$totalNotResponded})"
        );
        $sheet->getStyle("A{$footerRow}:I{$footerRow}")->applyFromArray([
            'font' => ['italic' => true, 'size' => 9.5, 'color' => ['rgb' => '64748B']],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT],
        ]);

        // Column Widths
        $widths = ['A' => 6, 'B' => 15, 'C' => 25, 'D' => 28, 'E' => 26, 'F' => 28, 'G' => 16, 'H' => 12, 'I' => 22];
        foreach ($widths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        // Print Setup (Landscape, Fit to 1 page wide)
        $sheet->getPageSetup()
            ->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(12, 12);

        // ════════════════════════════════════════════════════════════════════
        // SHEET 2: Summary Breakdown (with Total Alumni, Responded, Not Responded)
        // ════════════════════════════════════════════════════════════════════
        $summarySheet = $spreadsheet->createSheet();
        $summarySheet->setTitle('Summary Breakdown');

        $summarySheet->mergeCells('A1:F1');
        $summarySheet->setCellValue('A1', "BATCH {$batch} — COLLEGE & DEPARTMENT SUMMARY BREAKDOWN");
        $summarySheet->getStyle('A1:F1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyDark]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $summarySheet->getRowDimension(1)->setRowHeight(26);

        $summarySheet->mergeCells('A2:F2');
        $summarySheet->setCellValueExplicit('A2', \App\Services\ExportSanitizer::neutralizeFormula($surveyTitle . ' · ' . $collegeName), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $summarySheet->getStyle('A2:F2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => $gold]],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyDark]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $summarySheet->getRowDimension(2)->setRowHeight(20);

        // Overall Batch Totals Table (Rows 4-6)
        $summarySheet->mergeCells('A4:F4');
        $summarySheet->setCellValue('A4', "Overall Batch {$batch} Summary");
        $summarySheet->getStyle('A4:F4')->getFont()->setBold(true)->setSize(11)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color($navyDark));
        $summarySheet->getRowDimension(4)->setRowHeight(22);

        $ovHeaders = ['Batch Year', 'Total Alumni', 'Responded', 'Completed', 'Not Responded', 'Response Rate (%)'];
        foreach ($ovHeaders as $idx => $hTitle) {
            $summarySheet->setCellValue($colLetters[$idx] . '5', $hTitle);
        }
        $summarySheet->getStyle('A5:F5')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyMid]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $summarySheet->getRowDimension(5)->setRowHeight(24);

        $summarySheet->setCellValueExplicit('A6', "Batch {$batch}", \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $summarySheet->setCellValue('B6', $totalAlumni);
        $summarySheet->setCellValue('C6', $totalResponded);
        $summarySheet->setCellValue('D6', $totalCompleted);
        $summarySheet->setCellValue('E6', $totalNotResponded);
        $summarySheet->setCellValue('F6', $responseRatePct . '%');
        $summarySheet->getStyle('A6:F6')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => $navyDark]],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EFF6FF']],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => '93C5FD']]],
        ]);
        $summarySheet->getRowDimension(6)->setRowHeight(24);

        // College & Department Breakdown Table (Row 8+)
        $summarySheet->mergeCells('A8:F8');
        $summarySheet->setCellValue('A8', 'Breakdown by College & Department');
        $summarySheet->getStyle('A8:F8')->getFont()->setBold(true)->setSize(11)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color($navyDark));
        $summarySheet->getRowDimension(8)->setRowHeight(22);

        $bdHeaders = ['College', 'Department / Program', 'Total Alumni', 'Responded', 'Not Responded', 'Response Rate (%)'];
        foreach ($bdHeaders as $idx => $hTitle) {
            $summarySheet->setCellValue($colLetters[$idx] . '9', $hTitle);
        }
        $summarySheet->getStyle('A9:F9')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyMid]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $summarySheet->getRowDimension(9)->setRowHeight(24);

        $sr = 10;
        $gIdx = 0;
        foreach ($grouped as $group) {
            $gRate = $group['total'] > 0 ? round(($group['responded'] / $group['total']) * 100, 1) . '%' : '0%';
            $summarySheet->setCellValueExplicit('A' . $sr, \App\Services\ExportSanitizer::neutralizeFormula((string) $group['college']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $summarySheet->setCellValueExplicit('B' . $sr, \App\Services\ExportSanitizer::neutralizeFormula((string) $group['department']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $summarySheet->setCellValue('C' . $sr, $group['total']);
            $summarySheet->setCellValue('D' . $sr, $group['responded']);
            $summarySheet->setCellValue('E' . $sr, $group['not_responded']);
            $summarySheet->setCellValue('F' . $sr, $gRate);

            $bg = ($gIdx % 2 === 1) ? 'F8FAFC' : 'FFFFFF';
            $summarySheet->getStyle("A{$sr}:F{$sr}")->applyFromArray([
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
                'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => $borderColor]]],
                'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            ]);
            $summarySheet->getStyle("C{$sr}:F{$sr}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            $summarySheet->getStyle("D{$sr}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('15803D'));
            $summarySheet->getStyle("E{$sr}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('B91C1C'));
            $summarySheet->getRowDimension($sr)->setRowHeight(22);
            $sr++;
            $gIdx++;
        }

        // Grand Total Row
        $summarySheet->setCellValue('A' . $sr, 'TOTAL');
        $summarySheet->setCellValue('B' . $sr, count($grouped) . ' Department(s)');
        $summarySheet->setCellValue('C' . $sr, $totalAlumni);
        $summarySheet->setCellValue('D' . $sr, $totalResponded);
        $summarySheet->setCellValue('E' . $sr, $totalNotResponded);
        $summarySheet->setCellValue('F' . $sr, $responseRatePct . '%');
        $summarySheet->getStyle("A{$sr}:F{$sr}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => $navyDark]],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EFF6FF']],
            'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => '93C5FD']]],
            'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $summarySheet->getStyle("C{$sr}:F{$sr}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        $summarySheet->getRowDimension($sr)->setRowHeight(24);

        $summarySheet->getColumnDimension('A')->setWidth(30);
        $summarySheet->getColumnDimension('B')->setWidth(34);
        $summarySheet->getColumnDimension('C')->setWidth(15);
        $summarySheet->getColumnDimension('D')->setWidth(14);
        $summarySheet->getColumnDimension('E')->setWidth(16);
        $summarySheet->getColumnDimension('F')->setWidth(18);

        $spreadsheet->setActiveSheetIndex(0);

        $slug = preg_replace('/[^a-z0-9]+/i', '_', $surveyTitle);
        $slug = trim((string) $slug, '_') ?: 'survey_responses';
        $filename = strtolower($slug) . "_batch_{$batch}_report_" . date('Ymd') . '.xlsx';

        $tempFile = tempnam(sys_get_temp_dir(), 'ustp_sr_');
        $xlsxPath = $tempFile . '.xlsx';
        @unlink($tempFile);

        try {
            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save($xlsxPath);
            $binary = (string) file_get_contents($xlsxPath);
            @unlink($xlsxPath);

            \App\Models\Activity_Model::record(
                'Exported Survey Responses (XLSX)',
                'reports',
                sprintf('Exported Excel survey report for "%s" Batch %s (%d alumni, %d responded).', $surveyTitle, $batch, $totalAlumni, $totalResponded),
                [
                    'affected_record_id' => $surveyId > 0 ? (string) $surveyId : null,
                    'campus_id'          => $verifiedCampusId ?: null,
                    'college_id'         => (int) ($verifiedScope['college_id'] ?? 0) ?: null,
                    'format'             => 'xlsx',
                    'batch'              => $batch,
                    'records_processed'  => $totalAlumni,
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response
                ->setHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
                ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
                ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
                ->setBody($binary);
        } catch (\Throwable $e) {
            @unlink($xlsxPath);
            \App\Models\Activity_Model::record(
                'Export Survey Responses Failed',
                'reports',
                sprintf('Failed to export Excel survey report for "%s" Batch %s.', $surveyTitle, $batch),
                ['campus_id' => $verifiedCampusId ?: null, 'college_id' => (int) ($verifiedScope['college_id'] ?? 0) ?: null, 'status' => 'failed', 'error_message' => $e->getMessage()],
                $this->request
            );
            log_message('error', 'CoordinatorController::exportSurveyResponses error: ' . $e->getMessage());
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Failed to generate Excel report.',
            ]);
        }
    }

    private function renderBatchSurveyPdf(array $data): ResponseInterface
    {
        $esc = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $batch = (string) $data['batch'];
        $surveyTitle = (string) $data['surveyTitle'];
        $campusName = (string) $data['campusName'];
        $collegeName = (string) $data['collegeName'];
        $coordinatorName = (string) $data['coordinatorName'];
        $generatedAt = (string) $data['generatedAt'];
        $totalAlumni = (int) $data['totalAlumni'];
        $totalResponded = (int) $data['totalResponded'];
        $totalNotResponded = (int) $data['totalNotResponded'];
        $responseRatePct = $data['responseRatePct'];
        $grouped = is_array($data['grouped']) ? $data['grouped'] : [];

        $groupsHtml = '';
        foreach ($grouped as $group) {
            $gTotal = (int) $group['total'];
            $gResp = (int) $group['responded'];
            $gNot = (int) $group['not_responded'];
            $gRate = $gTotal > 0 ? round(($gResp / $gTotal) * 100, 1) : 0.0;

            // Sort alphabetically by formal name (LastName, FirstName M.I.) for clean checklist printing
            $rows = $group['rows'];
            usort($rows, static fn (array $a, array $b): int => strcasecmp((string) $a['formalName'], (string) $b['formalName']));

            $rowsHtml = '';
            foreach ($rows as $idx => $r) {
                $isCompleted = ($r['pdfStatus'] ?? '') === 'Completed';
                $badgeClass = $isCompleted ? 'status-completed' : 'status-not';
                $rowClass = ($idx % 2 === 1) ? ' class="alt"' : '';
                $rowsHtml .= '<tr' . $rowClass . '>'
                    . '<td class="c-num">' . ($idx + 1) . '</td>'
                    . '<td class="c-id">' . $esc($r['alumniId']) . '</td>'
                    . '<td class="c-name">' . $esc($r['formalName']) . '</td>'
                    . '<td class="c-status"><span class="badge ' . $badgeClass . '">' . $esc($r['pdfStatus']) . '</span></td>'
                    . '</tr>';
            }

            $groupsHtml .= '
                <div class="dept-block">
                    <div class="dept-header">
                        <div class="dept-title">' . $esc(strtoupper($group['college'])) . ' &mdash; ' . $esc(strtoupper($group['department'])) . '</div>
                        <div class="dept-meta">Total: ' . $gTotal . ' &nbsp;|&nbsp; Completed: ' . $gResp . ' (' . $gRate . '%) &nbsp;|&nbsp; Not Responded: ' . $gNot . '</div>
                    </div>
                    <table class="roster-table">
                        <thead>
                            <tr>
                                <th class="c-num">#</th>
                                <th class="c-id">Alumni ID</th>
                                <th class="c-name">Name (Last Name, First Name M.I.)</th>
                                <th class="c-status">Status</th>
                            </tr>
                        </thead>
                        <tbody>' . $rowsHtml . '</tbody>
                    </table>
                </div>';
        }

        $html = '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<style>
    @page { margin: 16mm 14mm 16mm 14mm; }
    body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; color: #0f172a; font-size: 9.5pt; margin: 0; }
    .banner { background: #0c1f3d; color: #ffffff; padding: 14px 18px; border-bottom: 4px solid #f4b41a; text-align: center; }
    .banner-uni { font-size: 11pt; font-weight: bold; letter-spacing: 0.4px; }
    .banner-sub { font-size: 9.5pt; font-weight: bold; color: #f4b41a; margin-top: 3px; letter-spacing: 0.5px; }
    .meta-table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 8.5pt; }
    .meta-table td { padding: 4px 8px; border: 1px solid #cbd5e1; }
    .meta-lbl { background: #f8fafc; color: #475569; font-weight: bold; width: 17%; }
    .meta-val { color: #0f172a; font-weight: bold; width: 33%; }
    .summary-strip { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 10px -6px 12px; }
    .kpi-box { border: 1px solid #cbd5e1; border-radius: 5px; padding: 7px 8px; text-align: center; }
    .kpi-navy { background: #eff6ff; border-color: #bfdbfe; }
    .kpi-green { background: #ecfdf5; border-color: #a7f3d0; }
    .kpi-red { background: #fef2f2; border-color: #fecaca; }
    .kpi-lbl { font-size: 7.5pt; font-weight: bold; color: #475569; text-transform: uppercase; }
    .kpi-val { font-size: 12.5pt; font-weight: bold; margin-top: 2px; }
    .kpi-navy .kpi-val { color: #1b365d; }
    .kpi-green .kpi-val { color: #15803d; }
    .kpi-red .kpi-val { color: #b91c1c; }
    .dept-block { margin-bottom: 14px; }
    .dept-header { background: #e0ecff; border: 1px solid #93c5fd; border-left: 4px solid #1b365d; padding: 6px 10px; }
    .dept-title { font-size: 9pt; font-weight: bold; color: #0c1f3d; }
    .dept-meta { font-size: 8pt; color: #334155; margin-top: 2px; }
    .roster-table { width: 100%; border-collapse: collapse; font-size: 8.8pt; }
    .roster-table th { background: #1b365d; color: #ffffff; font-weight: bold; padding: 6px 8px; border: 1px solid #0c1f3d; text-align: left; }
    .roster-table td { padding: 5px 8px; border: 1px solid #cbd5e1; vertical-align: middle; }
    .roster-table tr.alt td { background: #f8fafc; }
    .c-num { width: 7%; text-align: center !important; color: #64748b; }
    .c-id { width: 20%; text-align: center !important; font-family: DejaVu Sans Mono, monospace; font-size: 8.3pt; }
    .c-name { width: 53%; font-weight: bold; }
    .c-status { width: 20%; text-align: center !important; }
    .badge { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 8pt; font-weight: bold; }
    .status-completed { background: #dcfce7; color: #15803d; }
    .status-not { background: #fee2e2; color: #b91c1c; }
    .doc-footer { margin-top: 10px; font-size: 7.8pt; color: #64748b; text-align: right; border-top: 1px solid #e2e8f0; padding-top: 6px; }
</style>
</head>
<body>
    <div class="banner">
        <div class="banner-uni">UNIVERSITY OF SCIENCE AND TECHNOLOGY OF SOUTHERN PHILIPPINES</div>
        <div class="banner-sub">ALUMNI TRACER SURVEY RESPONSE LIST &mdash; BATCH ' . $esc($batch) . '</div>
    </div>

    <table class="meta-table">
        <tr>
            <td class="meta-lbl">Survey</td>
            <td class="meta-val">' . $esc($surveyTitle) . '</td>
            <td class="meta-lbl">Generated By</td>
            <td class="meta-val">' . $esc($coordinatorName) . '</td>
        </tr>
        <tr>
            <td class="meta-lbl">College</td>
            <td class="meta-val">' . $esc(($campusName !== '' ? $campusName . ' — ' : '') . $collegeName) . '</td>
            <td class="meta-lbl">Generated On</td>
            <td class="meta-val">' . $esc($generatedAt) . '</td>
        </tr>
    </table>

    <table class="summary-strip">
        <tr>
            <td class="kpi-box kpi-navy"><div class="kpi-lbl">Total Alumni (Batch ' . $esc($batch) . ')</div><div class="kpi-val">' . $totalAlumni . '</div></td>
            <td class="kpi-box kpi-green"><div class="kpi-lbl">Completed</div><div class="kpi-val">' . $totalResponded . ' (' . $responseRatePct . '%)</div></td>
            <td class="kpi-box kpi-red"><div class="kpi-lbl">Not Responded</div><div class="kpi-val">' . $totalNotResponded . '</div></td>
        </tr>
    </table>

    ' . $groupsHtml . '

    <div class="doc-footer">Official System-Generated Roster &middot; USTP Alumni Tracer System &middot; Batch ' . $esc($batch) . '</div>
</body>
</html>';

        try {
            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'DejaVu Sans');
            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();
            $pdfBinary = $dompdf->output();

            $slug = preg_replace('/[^a-z0-9]+/i', '_', $surveyTitle);
            $slug = trim((string) $slug, '_') ?: 'survey_responses';
            $filename = strtolower($slug) . "_batch_{$batch}_list_" . date('Ymd') . '.pdf';

            \App\Models\Activity_Model::record(
                'Exported Survey Responses (PDF)',
                'surveys',
                "{$coordinatorName} exported Batch {$batch} survey response roster PDF for \"{$surveyTitle}\" ({$totalAlumni} alumni).",
                [
                    'affected_record_id' => (string) $surveyId,
                    'campus_id'          => (int) ($ctx['campusId'] ?? 0) ?: null,
                    'college_id'         => (int) ($ctx['collegeId'] ?? 0) ?: null,
                    'format'             => 'pdf',
                    'batch'              => $batch,
                    'filename'           => $filename,
                    'records_processed'  => $totalAlumni,
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response
                ->setHeader('Content-Type', 'application/pdf')
                ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
                ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
                ->setBody($pdfBinary);
        } catch (\Throwable $e) {
            log_message('error', 'CoordinatorController::renderBatchSurveyPdf error: ' . $e->getMessage());
            \App\Models\Activity_Model::record(
                'Exported Survey Responses (PDF)',
                'surveys',
                "Failed to export Batch {$batch} survey response roster PDF for \"{$surveyTitle}\".",
                [
                    'affected_record_id' => (string) $surveyId,
                    'campus_id'          => (int) ($ctx['campusId'] ?? 0) ?: null,
                    'college_id'         => (int) ($ctx['collegeId'] ?? 0) ?: null,
                    'format'             => 'pdf',
                    'batch'              => $batch,
                    'error_message'      => $e->getMessage(),
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Failed to generate PDF list.',
            ]);
        }
    }

    // ── API: Export 1-page USTP Navy & Gold PDF Executive Summary for Coordinator Dashboard ──
    public function exportDashboardSummary(): ResponseInterface
    {
        if (! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $body = null;
        try {
            $body = $this->request->getJSON(true);
        } catch (\Throwable) {
            $body = null;
        }
        if (! is_array($body)) {
            $body = [];
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $verifiedScope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isOrgScoped($verifiedScope)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($verifiedScope['message'] ?? 'Forbidden.'),
            ]);
        }
        $ctx = $this->resolveCoordinatorContext();

        $campusId = (int) ($verifiedScope['campus_id'] ?? 0);
        $campusName = trim((string) ($verifiedScope['campus_name'] ?? 'USTP'));
        $collegeName = trim((string) ($verifiedScope['college_name'] ?? $ctx['college'] ?? 'Assigned College'));
        $coordinatorName = trim((string) ($ctx['name'] ?? 'College Coordinator'));

        $batchLabel = trim((string) ($body['batch'] ?? $body['batchFilter'] ?? 'all'));
        $isAllBatches = ($batchLabel === '' || strtolower($batchLabel) === 'all');
        $batchDisplay = $isAllBatches ? 'All Graduation Batches' : "Batch {$batchLabel}";

        $db = \Config\Database::connect();

        // 1. Identify the LATEST survey strictly within coordinator's campus or global surveys (never cross-campus)
        $latestSurvey = null;
        try {
            $surveyBuilder = $db->table('surveys')->select('id, title, campus_id, status');
            if ($campusId > 0) {
                $surveyBuilder->groupStart()
                    ->where('campus_id', $campusId)
                    ->orWhere('campus_id IS NULL', null, false)
                    ->groupEnd();
            } else {
                $surveyBuilder->where('1 = 0', null, false);
            }
            $latestSurvey = $surveyBuilder->orderBy('id', 'DESC')->get(1)->getRowArray();
        } catch (\Throwable) {
            $latestSurvey = null;
        }

        $latestSurveyId = is_array($latestSurvey) ? (int) ($latestSurvey['id'] ?? 0) : 0;
        $latestSurveyTitle = is_array($latestSurvey) && trim((string) ($latestSurvey['title'] ?? '')) !== ''
            ? trim((string) $latestSurvey['title'])
            : 'No Survey Available';

        // 2. Fetch alumni strictly within verified Campus -> College scope (and optional selected batch)
        $alumniBuilder = $db->table('alumni a')
            ->select('a.id, a.alumni_id, a."Email", a.sex, a."GraduationYear", a."Status"')
            ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
            ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left');

        $scopeService->applyAlumniScope($alumniBuilder, $verifiedScope, 'a', 'c', 'd');
        if (! $isAllBatches) {
            $alumniBuilder->where('CAST(a."GraduationYear" AS TEXT)', $batchLabel);
        }

        $scopedAlumni = $alumniBuilder->get()->getResultArray();

        if ($scopedAlumni === [] && ! $isAllBatches) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => "No alumni records found in {$collegeName} for Batch {$batchLabel}.",
            ]);
        }

        $scopedEmails = [];
        foreach ($scopedAlumni as $al) {
            $em = strtolower(trim((string) ($al['Email'] ?? '')));
            if ($em !== '') {
                $scopedEmails[$em] = true;
            }
        }

        // 3. Map responses strictly from the LATEST survey for these alumni
        $statusByEmail = []; // email => 'employed' | 'self_employed' | 'unemployed'
        $dimsByEmail = [];
        $totalResponses = 0;
        $reviewedCount = 0;
        $pendingCount = 0;
        $needsRevisionCount = 0;

        if ($latestSurveyId > 0 && $scopedEmails !== []) {
            $respRows = $db->table('responses sr')
                ->select('sr.id, sr.user_email, sr.review_status, sr.submitted_at')
                ->where('sr.survey_id', $latestSurveyId)
                ->orderBy('sr.submitted_at', 'DESC')
                ->orderBy('sr.id', 'DESC')
                ->get()
                ->getResultArray();

            $latestRespIdByEmail = [];
            $matchingResponseIds = [];
            foreach ($respRows as $rr) {
                $em = strtolower(trim((string) ($rr['user_email'] ?? '')));
                if ($em !== '' && isset($scopedEmails[$em]) && ! isset($latestRespIdByEmail[$em])) {
                    $rId = (int) ($rr['id'] ?? 0);
                    $latestRespIdByEmail[$em] = $rId;
                    $matchingResponseIds[] = $rId;
                    $totalResponses++;

                    $rev = strtolower(trim((string) ($rr['review_status'] ?? 'pending')));
                    if (in_array($rev, ['approved', 'reviewed'], true)) {
                        $reviewedCount++;
                    } elseif (in_array($rev, ['needs_revision', 'rejected'], true)) {
                        $needsRevisionCount++;
                    } else {
                        $pendingCount++;
                    }
                }
            }

            $dimsByRespId = [];
            if ($matchingResponseIds !== []) {
                $respIdSql = implode(',', array_map('intval', $matchingResponseIds));
                $ansRows = $db->table('answers a')
                    ->select('a.response_id, a.answer_text, c.choice_text, q.question_text, q.analytics_key')
                    ->join('choices c', 'c.id = a.choice_id', 'left')
                    ->join('questions q', 'q.id = a.question_id', 'left')
                    ->where("a.response_id = ANY(ARRAY[{$respIdSql}]::int[])", null, false)
                    ->get()
                    ->getResultArray();

                $ansByResp = [];
                foreach ($ansRows as $ans) {
                    $ansByResp[(int) $ans['response_id']][] = $ans;
                }
                foreach ($ansByResp as $rId => $respAnsList) {
                    $dimsByRespId[$rId] = \App\Services\AnalyticsService::classifyResponseDimensions($respAnsList);
                }
            }

            foreach ($latestRespIdByEmail as $em => $rId) {
                if (isset($dimsByRespId[$rId])) {
                    $dimsByEmail[$em] = $dimsByRespId[$rId];
                    if (($dimsByRespId[$rId]['employment'] ?? null) !== null) {
                        $statusByEmail[$em] = $dimsByRespId[$rId]['employment'];
                    }
                }
            }
        }

        // 4. Aggregate totals & Graduation Cohort Breakdown by Batch (unified AnalyticsService formula)
        $employedOnly = 0;
        $selfEmployedCount = 0;
        $unemployedCount = 0;
        $notTrackedCount = 0;
        $inactiveExcluded = 0;
        $cohortBuckets = [];
        $pdfGenderRecords = [];
        $pdfEmploymentByKey = [];
        $pdfSectorCounts = [];
        $pdfIndustryCounts = [];

        foreach ($scopedAlumni as $al) {
            if (! \App\Services\AnalyticsService::isActiveForCurrentAnalytics((string) ($al['Status'] ?? ''))) {
                $inactiveExcluded++;
                continue;
            }
            $yr = trim((string) ($al['GraduationYear'] ?? '')) ?: 'Unlisted';
            if (! isset($cohortBuckets[$yr])) {
                $cohortBuckets[$yr] = ['total' => 0, 'employed' => 0, 'unemployed' => 0, 'notTracked' => 0];
            }
            $cohortBuckets[$yr]['total']++;

            $alKey = 'id:' . (int) ($al['id'] ?? 0);
            $pdfGenderRecords[] = [
                'key'    => $alKey,
                'sex'    => isset($al['sex']) ? (string) $al['sex'] : null,
                'status' => (string) ($al['Status'] ?? ''),
            ];

            $em = strtolower(trim((string) ($al['Email'] ?? '')));
            if ($em !== '' && isset($statusByEmail[$em])) {
                $pdfEmploymentByKey[$alKey] = $statusByEmail[$em];
                if ($statusByEmail[$em] === 'unemployed') {
                    $unemployedCount++;
                    $cohortBuckets[$yr]['unemployed']++;
                } elseif ($statusByEmail[$em] === 'self_employed') {
                    $selfEmployedCount++;
                    $cohortBuckets[$yr]['employed']++;
                } else {
                    $employedOnly++;
                    $cohortBuckets[$yr]['employed']++;
                }
            } else {
                $notTrackedCount++;
                $cohortBuckets[$yr]['notTracked']++;
            }

            if ($em !== '' && isset($dimsByEmail[$em])) {
                $dims = $dimsByEmail[$em];
                if (($dims['employment'] ?? null) !== 'unemployed') {
                    if (is_array($dims['sector'] ?? null) && ! empty($dims['sector']['key'])) {
                        $sKey = (string) $dims['sector']['key'];
                        $pdfSectorCounts[$sKey] = ($pdfSectorCounts[$sKey] ?? 0) + 1;
                    }
                    if (is_string($dims['industry'] ?? null) && $dims['industry'] !== '') {
                        $indLabel = $dims['industry'];
                        $pdfIndustryCounts[$indLabel] = ($pdfIndustryCounts[$indLabel] ?? 0) + 1;
                    }
                }
            }
        }

        $pdfGenderAnalytics = \App\Services\AnalyticsService::buildGenderAnalytics($pdfGenderRecords, $pdfEmploymentByKey);
        $pdfSectorAnalytics = \App\Services\AnalyticsService::buildSectorAnalytics($pdfSectorCounts);
        $pdfIndustryAnalytics = \App\Services\AnalyticsService::buildIndustryAnalytics($pdfIndustryCounts, 8);

        ksort($cohortBuckets);

        $metrics = \App\Services\AnalyticsService::computeMetrics($employedOnly, $selfEmployedCount, $unemployedCount, $notTrackedCount, $inactiveExcluded);
        $employedCount = $metrics['gainfullyEmployed'];
        $totalGraduates = $metrics['totalActiveAlumni'];
        $tracedCount = $metrics['trackedCount'];
        $employmentRate = $metrics['employmentRate'];
        $responseRate = $metrics['trackingRate'];

        $pctEmp = $metrics['pctEmployed'];
        $pctUnemp = $metrics['pctUnemployed'];
        $pctNot = $metrics['pctNotTracked'];

        $generatedAt = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('F j, Y · g:i A');
        $esc = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $cohortRowsHtml = '';
        $rowIndex = 0;
        foreach ($cohortBuckets as $yrLabel => $bucket) {
            $tot = (int) $bucket['total'];
            $e = (int) $bucket['employed'];
            $u = (int) $bucket['unemployed'];
            $n = (int) $bucket['notTracked'];
            $eRate = $tot > 0 ? round(($e / $tot) * 100, 1) : 0.0;
            $cls = ($rowIndex % 2 === 1) ? ' class="alt"' : '';
            $cohortRowsHtml .= '<tr' . $cls . '>'
                . '<td class="c-center bold">' . $esc($yrLabel) . '</td>'
                . '<td class="c-center bold">' . number_format($tot) . '</td>'
                . '<td class="c-center green bold">' . number_format($e) . '</td>'
                . '<td class="c-center amber bold">' . number_format($u) . '</td>'
                . '<td class="c-center rose">' . number_format($n) . '</td>'
                . '<td class="c-right navy bold">' . number_format($eRate, 1) . '%</td>'
                . '</tr>';
            $rowIndex++;
        }
        if (count($cohortBuckets) > 1) {
            $cohortRowsHtml .= '<tr class="tot-row">'
                . '<td class="c-center">TOTAL</td>'
                . '<td class="c-center">' . number_format($totalGraduates) . '</td>'
                . '<td class="c-center">' . number_format($employedCount) . '</td>'
                . '<td class="c-center">' . number_format($unemployedCount) . '</td>'
                . '<td class="c-center">' . number_format($notTrackedCount) . '</td>'
                . '<td class="c-right">' . number_format($employmentRate, 1) . '%</td>'
                . '</tr>';
        }
        if ($cohortRowsHtml === '') {
            $cohortRowsHtml = '<tr><td colspan="6" class="c-center muted">No graduation cohort data available for this selection.</td></tr>';
        }

        // Build compact Workforce Sector, Industry & Gender Summary HTML rows
        $genderRowsHtml = '';
        foreach (($pdfGenderAnalytics['groups'] ?? []) as $gIdx => $grp) {
            $gCls = ($gIdx % 2 === 1) ? ' class="alt"' : '';
            $genderRowsHtml .= '<tr' . $gCls . '>'
                . '<td class="bold navy">' . $esc($grp['label'] ?? '') . '</td>'
                . '<td class="c-center bold">' . number_format((int) ($grp['total'] ?? 0)) . ' (' . number_format((float) ($grp['sharePct'] ?? 0), 1) . '%)</td>'
                . '<td class="c-center green bold">' . number_format((int) ($grp['employed'] ?? 0)) . '</td>'
                . '<td class="c-center amber bold">' . number_format((int) ($grp['unemployed'] ?? 0)) . '</td>'
                . '<td class="c-center rose">' . number_format((int) ($grp['notTracked'] ?? 0)) . '</td>'
                . '<td class="c-right navy bold">' . number_format((float) ($grp['employmentRate'] ?? 0), 1) . '%</td>'
                . '</tr>';
        }
        if ($genderRowsHtml === '') {
            $genderRowsHtml = '<tr><td colspan="6" class="c-center muted">No demographic gender records available for this selection.</td></tr>';
        }

        $sectorRowsHtml = '';
        foreach (($pdfSectorAnalytics['items'] ?? []) as $sIdx => $sItem) {
            $sCls = ($sIdx % 2 === 1) ? ' class="alt"' : '';
            $sPct = (float) ($sItem['pct'] ?? 0);
            $sBarColor = match ((string) ($sItem['key'] ?? '')) {
                'public'        => '#1b365d',
                'private'       => '#2563eb',
                'self_employed' => '#059669',
                'ngo'           => '#d97706',
                default         => '#64748b',
            };
            $sectorRowsHtml .= '<tr' . $sCls . '>'
                . '<td class="bold">' . $esc($sItem['label'] ?? '') . '</td>'
                . '<td><div class="bar-track"><div class="bar-fill" style="width:' . min(100, $sPct) . '%; background:' . $sBarColor . ';"></div></div></td>'
                . '<td class="c-center bold">' . number_format((int) ($sItem['count'] ?? 0)) . '</td>'
                . '<td class="c-right bold">' . number_format($sPct, 1) . '%</td>'
                . '</tr>';
        }
        if ($sectorRowsHtml === '') {
            $sectorRowsHtml = '<tr><td colspan="4" class="c-center muted">No public/private sector responses recorded yet.</td></tr>';
        }

        $industryRowsHtml = '';
        foreach (($pdfIndustryAnalytics['items'] ?? []) as $iIdx => $iItem) {
            $iCls = ($iIdx % 2 === 1) ? ' class="alt"' : '';
            $iPct = (float) ($iItem['pct'] ?? 0);
            $industryRowsHtml .= '<tr' . $iCls . '>'
                . '<td class="bold">' . $esc($iItem['label'] ?? '') . '</td>'
                . '<td><div class="bar-track"><div class="bar-fill" style="width:' . min(100, $iPct) . '%; background:#1d4ed8;"></div></div></td>'
                . '<td class="c-center bold">' . number_format((int) ($iItem['count'] ?? 0)) . '</td>'
                . '<td class="c-right bold">' . number_format($iPct, 1) . '%</td>'
                . '</tr>';
        }
        if ($industryRowsHtml === '') {
            $industryRowsHtml = '<tr><td colspan="4" class="c-center muted">No industry sector responses recorded yet.</td></tr>';
        }

        $html = '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<style>
    @page { margin: 14mm 13mm; }
    body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; color: #0f172a; font-size: 9pt; margin: 0; line-height: 1.38; }
    .banner { background: #0c1f3d; color: #ffffff; padding: 14px 18px; border-bottom: 4px solid #f4b41a; text-align: center; }
    .banner-uni { font-size: 11pt; font-weight: bold; letter-spacing: 0.4px; }
    .banner-title { font-size: 10pt; font-weight: bold; color: #f4b41a; margin-top: 3px; letter-spacing: 0.4px; }
    .banner-sub { font-size: 8.6pt; color: #e2e8f0; margin-top: 3px; }
    .meta-table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 8.3pt; }
    .meta-table td { padding: 5px 8px; border: 1px solid #cbd5e1; }
    .meta-lbl { background: #f8fafc; color: #475569; font-weight: bold; width: 18%; }
    .meta-val { color: #0f172a; font-weight: bold; width: 32%; }
    .kpi-grid { width: 100%; border-collapse: separate; border-spacing: 7px 0; margin: 12px -7px 14px; }
    .kpi-card { width: 25%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 9px 8px; text-align: center; }
    .kpi-navy { background: #eff6ff; border-color: #bfdbfe; }
    .kpi-green { background: #ecfdf5; border-color: #a7f3d0; }
    .kpi-gold { background: #fffbeb; border-color: #fde68a; }
    .kpi-rose { background: #fef2f2; border-color: #fecaca; }
    .kpi-lbl { font-size: 7pt; font-weight: bold; color: #475569; text-transform: uppercase; }
    .kpi-val { font-size: 14pt; font-weight: bold; margin: 2px 0; }
    .kpi-sub { font-size: 7.3pt; color: #64748b; }
    .kpi-navy .kpi-val { color: #0c1f3d; }
    .kpi-green .kpi-val { color: #15803d; }
    .kpi-gold .kpi-val { color: #b45309; }
    .kpi-rose .kpi-val { color: #b91c1c; }
    .sec-head { background: #1b365d; color: #ffffff; font-size: 8.8pt; font-weight: bold; text-transform: uppercase; padding: 6px 10px; border-left: 4px solid #f4b41a; margin: 12px 0 6px; letter-spacing: 0.3px; }
    .data-table { width: 100%; border-collapse: collapse; font-size: 8.5pt; }
    .data-table th { background: #f1f5f9; color: #334155; font-size: 7.5pt; font-weight: bold; text-transform: uppercase; padding: 6px 8px; border: 1px solid #cbd5e1; text-align: left; }
    .data-table td { padding: 6px 8px; border: 1px solid #cbd5e1; vertical-align: middle; }
    .data-table tr.alt td { background: #f8fafc; }
    .data-table tr.tot-row td { background: #eff6ff; font-weight: bold; border-top: 1.5px solid #1b365d; color: #0c1f3d; }
    .bar-track { width: 100%; height: 8px; background: #e2e8f0; border-radius: 4px; overflow: hidden; }
    .bar-fill { height: 8px; border-radius: 4px; }
    .c-center { text-align: center !important; }
    .c-right { text-align: right !important; }
    .bold { font-weight: bold; }
    .navy { color: #0c1f3d; }
    .green { color: #15803d; }
    .amber { color: #b45309; }
    .rose { color: #b91c1c; }
    .muted { color: #64748b; font-style: italic; }
    .review-grid { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 6px -6px 0; }
    .rev-box { width: 25%; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 5px; padding: 7px; text-align: center; }
    .rev-num { font-size: 12pt; font-weight: bold; color: #0c1f3d; }
    .rev-lbl { font-size: 7pt; font-weight: bold; color: #64748b; text-transform: uppercase; margin-top: 2px; }
    .doc-footer { margin-top: 16px; padding-top: 6px; border-top: 1px solid #cbd5e1; font-size: 7.5pt; color: #64748b; text-align: right; }
</style>
</head>
<body>
    <div class="banner">
        <div class="banner-uni">UNIVERSITY OF SCIENCE AND TECHNOLOGY OF SOUTHERN PHILIPPINES</div>
        <div class="banner-title">COLLEGE ALUMNI TRACER EXECUTIVE SUMMARY</div>
        <div class="banner-sub">' . $esc(($campusName !== '' ? $campusName . ' Campus — ' : '') . $collegeName) . '</div>
    </div>

    <table class="meta-table">
        <tr>
            <td class="meta-lbl">Assigned College</td>
            <td class="meta-val">' . $esc($collegeName) . '</td>
            <td class="meta-lbl">Batch Scope</td>
            <td class="meta-val">' . $esc($batchDisplay) . '</td>
        </tr>
        <tr>
            <td class="meta-lbl">Latest Survey Basis</td>
            <td class="meta-val">' . $esc($latestSurveyTitle) . '</td>
            <td class="meta-lbl">Generated On</td>
            <td class="meta-val">' . $esc($generatedAt) . '</td>
        </tr>
        <tr>
            <td class="meta-lbl">Prepared By</td>
            <td class="meta-val" colspan="3">' . $esc($coordinatorName) . ' (College Coordinator)</td>
        </tr>
    </table>

    <table class="kpi-grid">
        <tr>
            <td class="kpi-card kpi-navy"><div class="kpi-lbl">Total Alumni</div><div class="kpi-val">' . number_format($totalGraduates) . '</div><div class="kpi-sub">' . $esc($batchDisplay) . '</div></td>
            <td class="kpi-card kpi-green"><div class="kpi-lbl">Employment Rate</div><div class="kpi-val">' . number_format($employmentRate, 1) . '%</div><div class="kpi-sub">' . number_format($employedCount) . ' of ' . number_format($totalGraduates) . ' alumni</div></td>
            <td class="kpi-card kpi-gold"><div class="kpi-lbl">Response Rate</div><div class="kpi-val">' . number_format($responseRate, 1) . '%</div><div class="kpi-sub">' . number_format($totalResponses) . ' latest survey responses</div></td>
            <td class="kpi-card kpi-rose"><div class="kpi-lbl">Not Tracked</div><div class="kpi-val">' . number_format($notTrackedCount) . '</div><div class="kpi-sub">' . number_format($pctNot, 1) . '% of cohort</div></td>
        </tr>
    </table>

    <div class="sec-head">Employment &amp; Tracking Breakdown</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width:26%;">Status</th>
                <th style="width:42%;">Distribution</th>
                <th class="c-center" style="width:16%;">Alumni Count</th>
                <th class="c-right" style="width:16%;">Share (%)</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td class="bold green">Employed</td>
                <td><div class="bar-track"><div class="bar-fill" style="width:' . min(100, $pctEmp) . '%; background:#15803d;"></div></div></td>
                <td class="c-center bold green">' . number_format($employedCount) . '</td>
                <td class="c-right bold">' . number_format($pctEmp, 1) . '%</td>
            </tr>
            <tr class="alt">
                <td class="bold amber">Unemployed</td>
                <td><div class="bar-track"><div class="bar-fill" style="width:' . min(100, $pctUnemp) . '%; background:#d97706;"></div></div></td>
                <td class="c-center bold amber">' . number_format($unemployedCount) . '</td>
                <td class="c-right bold">' . number_format($pctUnemp, 1) . '%</td>
            </tr>
            <tr>
                <td class="bold rose">Not Tracked</td>
                <td><div class="bar-track"><div class="bar-fill" style="width:' . min(100, $pctNot) . '%; background:#dc2626;"></div></div></td>
                <td class="c-center bold rose">' . number_format($notTrackedCount) . '</td>
                <td class="c-right bold">' . number_format($pctNot, 1) . '%</td>
            </tr>
            <tr class="tot-row">
                <td colspan="2">TOTAL COLLEGE GRADUATES</td>
                <td class="c-center">' . number_format($totalGraduates) . '</td>
                <td class="c-right">100.0%</td>
            </tr>
        </tbody>
    </table>

    <div class="sec-head">Graduation Cohort Breakdown &mdash; Latest Survey Basis</div>
    <table class="data-table">
        <thead>
            <tr>
                <th class="c-center" style="width:16%;">Batch</th>
                <th class="c-center" style="width:16%;">Total Alumni</th>
                <th class="c-center" style="width:16%;">Employed</th>
                <th class="c-center" style="width:16%;">Unemployed</th>
                <th class="c-center" style="width:16%;">Not Tracked</th>
                <th class="c-right" style="width:20%;">Employment Rate (%)</th>
            </tr>
        </thead>
        <tbody>' . $cohortRowsHtml . '</tbody>
    </table>
    <div style="font-size:7.4pt; color:#64748b; margin-top:4px;"><em>Note: Counts reflect responses from the latest survey (' . $esc($latestSurveyTitle) . '). Employment Rate is calculated as Employed &divide; Total Alumni in Batch.</em></div>

    <div class="sec-head">Gender Distribution &amp; Employment Parity</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width:18%;">Sex</th>
                <th class="c-center" style="width:18%;">Graduates (Share)</th>
                <th class="c-center" style="width:15%;">Employed</th>
                <th class="c-center" style="width:15%;">Unemployed</th>
                <th class="c-center" style="width:16%;">Not Tracked</th>
                <th class="c-right" style="width:18%;">Employment Rate</th>
            </tr>
        </thead>
        <tbody>' . $genderRowsHtml . '</tbody>
    </table>

    <div class="sec-head">Public vs. Private Sector Distribution</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width:32%;">Organization Sector</th>
                <th style="width:40%;">Share</th>
                <th class="c-center" style="width:14%;">Respondents</th>
                <th class="c-right" style="width:14%;">Share (%)</th>
            </tr>
        </thead>
        <tbody>' . $sectorRowsHtml . '</tbody>
    </table>

    <div class="sec-head">Industry Sector Distribution</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width:38%;">Industry Sector</th>
                <th style="width:34%;">Share</th>
                <th class="c-center" style="width:14%;">Respondents</th>
                <th class="c-right" style="width:14%;">Share (%)</th>
            </tr>
        </thead>
        <tbody>' . $industryRowsHtml . '</tbody>
    </table>

    <div class="sec-head">Survey Review Status</div>
    <table class="review-grid">
        <tr>
            <td class="rev-box"><div class="rev-num">' . number_format($totalResponses) . '</div><div class="rev-lbl">Total Submitted</div></td>
            <td class="rev-box"><div class="rev-num green">' . number_format($reviewedCount) . '</div><div class="rev-lbl">Reviewed</div></td>
            <td class="rev-box"><div class="rev-num amber">' . number_format($pendingCount) . '</div><div class="rev-lbl">Pending Review</div></td>
            <td class="rev-box"><div class="rev-num rose">' . number_format($needsRevisionCount) . '</div><div class="rev-lbl">Needs Revision</div></td>
        </tr>
    </table>

    <div class="doc-footer">Official System-Generated Executive Summary &middot; USTP Alumni Tracer System &middot; ' . $esc($generatedAt) . '</div>
</body>
</html>';

        try {
            $options = new \Dompdf\Options();
            $options->set('isRemoteEnabled', false);
            $options->set('defaultFont', 'DejaVu Sans');
            $dompdf = new \Dompdf\Dompdf($options);
            $dompdf->loadHtml($html, 'UTF-8');
            $dompdf->setPaper('A4', 'portrait');
            $dompdf->render();
            $pdfBinary = $dompdf->output();

            $slug = preg_replace('/[^a-z0-9]+/i', '_', $collegeName);
            $slug = trim((string) $slug, '_') ?: 'college';
            $batchSlug = ($batchLabel === '' || strtolower($batchLabel) === 'all') ? 'all_batches' : 'batch_' . preg_replace('/[^a-z0-9]+/i', '', $batchLabel);
            $filename = strtolower($slug) . "_executive_summary_{$batchSlug}_" . date('Ymd') . '.pdf';

            \App\Models\Activity_Model::record(
                'Exported Coordinator Dashboard Summary (PDF)',
                'reports',
                sprintf('Exported PDF executive summary for %s (%s).', $collegeName, $batchDisplay),
                [
                    'campus_id'         => $campusId ?: null,
                    'college_id'        => (int) ($verifiedScope['college_id'] ?? 0) ?: null,
                    'format'            => 'pdf',
                    'batch'             => $batchDisplay,
                    'records_processed' => count($scopedAlumni),
                    'status'            => 'success',
                ],
                $this->request
            );

            return $this->response
                ->setHeader('Content-Type', 'application/pdf')
                ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
                ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
                ->setBody($pdfBinary);
        } catch (\Throwable $e) {
            \App\Models\Activity_Model::record(
                'Export Coordinator Dashboard Summary Failed',
                'reports',
                sprintf('Failed to generate PDF executive summary for %s (%s).', $collegeName, $batchDisplay),
                ['campus_id' => $campusId ?: null, 'college_id' => (int) ($verifiedScope['college_id'] ?? 0) ?: null, 'status' => 'failed', 'error_message' => $e->getMessage()],
                $this->request
            );
            log_message('error', 'CoordinatorController::exportDashboardSummary error: ' . $e->getMessage());
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Failed to generate executive summary PDF.',
            ]);
        }
    }

    private function renderProtectedView(string $view): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return redirect()->to(base_url('/'));
        }

        $role = strtolower((string) (session('auth_user.role') ?? ''));
        if (! in_array($role, ['coordinator', 'head_admin'], true)) {
            helper('role');
            return redirect()->to(login_redirect_for_role($role));
        }

        return $this->response
            ->setContentType('text/html', 'UTF-8')
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->setHeader('Pragma', 'no-cache')
            ->setBody(view($view));
    }
}
