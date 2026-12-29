<?php

namespace App\Controllers;

use App\Models\AlumniFilesModel;
use App\Models\AlumniModel;
use App\Models\NewsModel;
use App\Models\UserAccountModel;
use App\Services\SupabaseStorageService;
use CodeIgniter\HTTP\ResponseInterface;

class AlumniController extends BaseController
{
    private AlumniModel $alumniModel;
    private NewsModel $newsModel;
    private UserAccountModel $userAccountModel;
    private AlumniFilesModel $alumniFilesModel;
    private SupabaseStorageService $storage;

    public function __construct()
    {
        $this->alumniModel      = new AlumniModel();
        $this->newsModel        = new NewsModel();
        $this->userAccountModel = new UserAccountModel();
        $this->alumniFilesModel = new AlumniFilesModel();
        $this->storage          = new SupabaseStorageService();
    }

    public function main(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Alumni/Main.html');
    }

    public function eventsPage(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Alumni/Events.html');
    }

    public function newsPage(): ResponseInterface
    {
        return redirect()->to(base_url('alumni/Main.html'));
    }

    public function surveysPage(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Alumni/Surveys.html');
    }

    public function surveyRespondPage(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Alumni/SurveyRespond.html');
    }

    public function commonCss(): ResponseInterface
    {
        $css = file_get_contents(APPPATH . 'Views/HTML/Alumni/AlumniCommon.css');
        $skeletonCss = is_file(FCPATH . 'CSS/SkeletonLoader.css') ? (string) file_get_contents(FCPATH . 'CSS/SkeletonLoader.css') : '';

        return $this->response
            ->setHeader('Cache-Control', 'no-cache, must-revalidate')
            ->setContentType('text/css')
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
        $js = file_get_contents(APPPATH . 'Views/HTML/Alumni/AlumniCommon.js');

        return $this->response
            ->setHeader('Cache-Control', 'no-cache, must-revalidate')
            ->setContentType('application/javascript')
            ->setBody($csrf . "\n" . $cache . "\n" . $navGuard . "\n" . $textStd . "\n" . $skeleton . "\n" . $timeAgo . "\n" . ($js === false ? '' : $js));
    }

    public function news(): ResponseInterface
    {
        if (! $this->isAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        // Resolve real campus name for the current user's campus as fallback
        $defaultCampus = '';
        $currentUser = session('auth_user');
        $campusId = (int) ($currentUser['campus_id'] ?? 0);
        try {
            $db = \Config\Database::connect();
            if ($campusId > 0) {
                $camRow = $db->table('campuses')
                    ->select('Campus, School_Name')
                    ->where('Campus_ID', $campusId)
                    ->get()
                    ->getRowArray();
                if (is_array($camRow)) {
                    $cName = trim((string) ($camRow['Campus'] ?? ''));
                    $sName = trim((string) ($camRow['School_Name'] ?? ''));
                    $defaultCampus = $sName !== '' && $cName !== '' && stripos($sName, $cName) === false
                        ? "{$sName} - {$cName}"
                        : ($cName !== '' ? $cName : $sName);
                }
            }
            if ($defaultCampus === '') {
                $firstCam = $db->table('campuses')->select('Campus, School_Name')->limit(1)->get()->getRowArray();
                if (is_array($firstCam)) {
                    $cName = trim((string) ($firstCam['Campus'] ?? ''));
                    $sName = trim((string) ($firstCam['School_Name'] ?? ''));
                    $defaultCampus = $cName !== '' ? $cName : $sName;
                }
            }
        } catch (\Throwable $e) {
            log_message('debug', 'AlumniController::news campus lookup skipped: {msg}', ['msg' => $e->getMessage()]);
        }

        $formatNewsItem = function (array $item) use ($defaultCampus): array {
            $storedPaths = \App\Models\NewsModel::extractImagePaths($item);
            $imageUrls = array_values(array_filter(array_map(
                fn (string $p): ?string => $this->storage->resolvePublicUrl($p),
                $storedPaths
            )));
            $rawLinkUrl = trim((string) ($item['link_url'] ?? ''));
            $safeLinkUrl = ($rawLinkUrl !== '' && preg_match('#^https?://#i', $rawLinkUrl) === 1 && filter_var($rawLinkUrl, FILTER_VALIDATE_URL) !== false)
                ? $rawLinkUrl
                : '';
            return [
                'id' => (int) ($item['id'] ?? 0),
                'title' => (string) ($item['title'] ?? 'Update'),
                'content' => (string) ($item['content'] ?? ''),
                'description' => (string) ($item['content'] ?? ''),
                'link_url' => $safeLinkUrl,
                'created_at' => (string) ($item['created_at'] ?? ''),
                'author' => (string) ($item['author_name'] ?? 'Staff Office'),
                'author_role' => (string) ($item['author_role'] ?? 'staff'),
                'campus' => (string) ($item['campus_name'] ?? $defaultCampus),
                'image_url' => $imageUrls[0] ?? null,
                'image_urls' => $imageUrls,
                'category' => 'campus news',
            ];
        };

        $rawLimit = $this->request->getGet('limit');
        $cursorCreatedAt = trim((string) ($this->request->getGet('cursor_created_at') ?? ''));
        $cursorId = (int) ($this->request->getGet('cursor_id') ?? 0);

        if ($rawLimit !== null || $cursorCreatedAt !== '' || $cursorId > 0) {
            $limit = is_numeric($rawLimit) ? max(1, min(20, (int) $rawLimit)) : 5;
            $page = $this->newsModel->getPublishedPage(
                $limit,
                $cursorCreatedAt !== '' ? $cursorCreatedAt : null,
                $cursorId > 0 ? $cursorId : null
            );

            $newsItems = array_map($formatNewsItem, $page['items']);

            return $this->response->setJSON([
                'success' => true,
                'news' => $newsItems,
                'pagination' => [
                    'limit' => $limit,
                    'has_more' => (bool) $page['has_more'],
                    'next_cursor' => $page['next_cursor'],
                    'total_count' => $page['total_count'],
                ],
            ]);
        }

        $newsItems = array_map($formatNewsItem, $this->newsModel->getAllPublished());

        return $this->response->setJSON([
            'success' => true,
            'news' => $newsItems,
        ]);
    }

    public function list(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope !== null && ($scope['valid'] ?? false) !== true) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($scope['message'] ?? 'Forbidden.'),
            ]);
        }

        $sort = (string) ($this->request->getGet('sort') ?? 'last_name_asc');
        $filters = [
            'year'           => $this->request->getGet('year'),
            'graduationYear' => $this->request->getGet('graduationYear'),
            'college'        => $this->request->getGet('college'),
            'course'         => $this->request->getGet('course'),
            'status'         => $this->request->getGet('status'),
        ];
        $records = $this->alumniModel->getSortedList($sort, $filters, $scope);
        $total = count($records);
        $rawPage = $this->request->getGet('page');
        $rawPerPage = $this->request->getGet('per_page');
        if ($rawPage !== null || $rawPerPage !== null) {
            $perPage = max(1, min(200, (int) ($rawPerPage ?: 50)));
            $page = max(1, (int) ($rawPage ?: 1));
            $offset = ($page - 1) * $perPage;
            $records = array_slice($records, $offset, $perPage);
            return $this->response->setJSON([
                'success'    => true,
                'alumni'     => array_map([$this, 'formatAlumnus'], $records),
                'pagination' => [
                    'page'        => $page,
                    'per_page'    => $perPage,
                    'total'       => $total,
                    'total_pages' => max(1, (int) ceil($total / $perPage)),
                ],
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'alumni'  => array_map([$this, 'formatAlumnus'], $records),
            'total'   => $total,
        ]);
    }

    public function batches(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope !== null && ($scope['valid'] ?? false) !== true) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($scope['message'] ?? 'Forbidden.'),
            ]);
        }

        $batchMap = [];
        foreach ($this->alumniModel->getBatchSummaries($scope) as $batch) {
            $year = trim((string) ($batch['GraduationYear'] ?? ''));
            if ($year === '') {
                continue;
            }

            $batchMap[$year] = [
                'graduationYear' => $year,
                'alumniCount' => (int) ($batch['alumni_count'] ?? 0),
                'activeCount' => (int) ($batch['active_count'] ?? 0),
                'colleges' => [],
                'departments' => [],
                'departmentSelections' => [],
            ];
        }

        $db = \Config\Database::connect();
        $yearColumn = $this->getBatchRegistryYearColumn();
        $campusId = $scope !== null ? (int) ($scope['campus_id'] ?? 0) : 0;

        $this->ensureMultiCampusBatchSchema();

        try {
            $regBuilder = $db->table('alumni_batches')
                ->select($yearColumn)
                ->orderBy($yearColumn, 'DESC');
            if ($campusId > 0) {
                $regBuilder->groupStart()
                    ->where('"Campus_ID"', $campusId)
                    ->orWhere('"Campus_ID" IS NULL', null, false)
                    ->groupEnd();
            }
            $registered = $regBuilder->get()->getResultArray();
        } catch (\Throwable) {
            $registered = [];
        }

        foreach ($registered as $row) {
            $year = trim((string) ($row[$yearColumn] ?? ''));
            if ($year === '' || isset($batchMap[$year])) {
                continue;
            }

            $batchMap[$year] = [
                'graduationYear' => $year,
                'alumniCount' => 0,
                'activeCount' => 0,
                'colleges' => [],
                'departments' => [],
                'departmentSelections' => [],
            ];
        }

        try {
            $this->attachBatchDepartmentSelections($batchMap, $campusId);
        } catch (\Throwable) {
            $this->ensureMultiCampusBatchSchema();
        }

        $batches = array_values($batchMap);
        usort($batches, static function (array $a, array $b): int {
            return strcmp((string) ($b['graduationYear'] ?? ''), (string) ($a['graduationYear'] ?? ''));
        });

        $summary = $this->alumniModel->getOverallCounts($scope);
        $summary['totalBatches'] = count($batches);

        return $this->response->setJSON([
            'success' => true,
            'batches' => $batches,
            'summary' => $summary,
        ]);
    }

    public function createBatch(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Your account does not have a valid campus assignment.',
            ]);
        }

        $campusId = (int) $scope['campus_id'];
        $graduationYear = trim((string) ($this->request->getPost('graduationYear') ?? $this->request->getJSON(true)['graduationYear'] ?? ''));
        if (! preg_match('/^\d{4}$/', $graduationYear) || (int) $graduationYear < 1900 || (int) $graduationYear > 2100) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please enter a valid 4-digit graduation year (1900–2100).',
            ]);
        }

        $this->ensureMultiCampusBatchSchema();
        $db = \Config\Database::connect();
        $yearColumn = $this->getBatchRegistryYearColumn();

        try {
            // Prevent duplicate batch creation within the Head Admin's campus only
            $existing = $db->table('alumni_batches')
                ->select('id')
                ->where($yearColumn, (int) $graduationYear)
                ->where('"Campus_ID"', $campusId)
                ->get()
                ->getRowArray();

            if (is_array($existing)) {
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false,
                    'message' => "Batch {$graduationYear} already exists in your campus.",
                ]);
            }

            $db->table('alumni_batches')->insert([
                'Campus_ID' => $campusId,
                $yearColumn => (int) $graduationYear,
            ]);

            $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
            \App\Models\Activity_Model::record(
                'Created Graduation Batch',
                'batches',
                "{$actorName} created Graduation Batch {$graduationYear}.",
                [
                    'affected_record_id' => $graduationYear,
                    'campus_id'          => $campusId,
                    'graduation_year'    => $graduationYear,
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => "Batch {$graduationYear} created successfully.",
                'batch' => [
                    'graduationYear' => $graduationYear,
                    'alumniCount' => 0,
                    'activeCount' => 0,
                    'colleges' => [],
                    'departments' => [],
                    'departmentSelections' => [],
                ],
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'AlumniController::createBatch failed: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to create batch right now. Please try again.',
            ]);
        }
    }

    public function batchStructure(int $graduationYear): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Unauthorized.']);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Forbidden.']);
        }

        $campusId = (int) $scope['campus_id'];
        $yearStr = (string) $graduationYear;
        if (! preg_match('/^\d{4}$/', $yearStr)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Invalid batch year.']);
        }

        $this->ensureMultiCampusBatchSchema();
        $db = \Config\Database::connect();

        // Collect all campus colleges linked to this batch (via alumni_batch_colleges, alumni_batch_departments, or alumni rows)
        $collegesById = [];

        $bcRows = $db->table('alumni_batch_colleges abc')
            ->select('c."College_ID", c."College_Name", c."Abbreviation"')
            ->join('colleges c', 'c."College_ID" = abc."College_ID"', 'inner')
            ->where('abc."Campus_ID"', $campusId)
            ->where('abc."GraduationYear"', $graduationYear)
            ->where('c."Campus_ID"', $campusId)
            ->orderBy('c."College_Name"', 'ASC')
            ->get()
            ->getResultArray();

        foreach ($bcRows as $r) {
            $cid = (int) $r['College_ID'];
            $collegesById[$cid] = [
                'college_id'   => $cid,
                'college'      => (string) $r['College_Name'],
                'abbreviation' => (string) ($r['Abbreviation'] ?? ''),
                'departments'  => [],
                'alumniCount'  => 0,
            ];
        }

        $bdRows = $db->table('alumni_batch_departments abd')
            ->select('c."College_ID", c."College_Name", c."Abbreviation" AS college_abbr, d."Department_ID", d."Department_Name", d."Abbreviation" AS dept_abbr')
            ->join('colleges c', 'c."College_ID" = abd."College_ID"', 'inner')
            ->join('departments d', 'd."Department_ID" = abd."Department_ID"', 'inner')
            ->where('abd."GraduationYear"', $graduationYear)
            ->where('c."Campus_ID"', $campusId)
            ->where('d."Campus_ID"', $campusId)
            ->orderBy('c."College_Name"', 'ASC')
            ->orderBy('d."Department_Name"', 'ASC')
            ->get()
            ->getResultArray();

        foreach ($bdRows as $r) {
            $cid = (int) $r['College_ID'];
            $did = (int) $r['Department_ID'];
            if (! isset($collegesById[$cid])) {
                $collegesById[$cid] = [
                    'college_id'   => $cid,
                    'college'      => (string) $r['College_Name'],
                    'abbreviation' => (string) ($r['college_abbr'] ?? ''),
                    'departments'  => [],
                    'alumniCount'  => 0,
                ];
            }
            $collegesById[$cid]['departments'][$did] = [
                'department_id' => $did,
                'department'    => (string) $r['Department_Name'],
                'abbreviation'  => (string) ($r['dept_abbr'] ?? ''),
                'alumniCount'   => 0,
            ];
        }

        // Also include colleges/departments inferred from existing alumni records in this campus & batch
        $alRows = $db->table('alumni a')
            ->select('c."College_ID", c."College_Name", c."Abbreviation" AS college_abbr, d."Department_ID", d."Department_Name", d."Abbreviation" AS dept_abbr, COUNT(a.id) AS alumni_count')
            ->join('colleges c', 'c."College_ID" = a."College_ID"', 'inner')
            ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left')
            ->where('a."GraduationYear"', $yearStr)
            ->where('c."Campus_ID"', $campusId)
            ->groupBy('c."College_ID", c."College_Name", c."Abbreviation", d."Department_ID", d."Department_Name", d."Abbreviation"')
            ->get()
            ->getResultArray();

        $totalAlumni = 0;
        foreach ($alRows as $r) {
            $cid = (int) $r['College_ID'];
            $did = (int) ($r['Department_ID'] ?? 0);
            $cnt = (int) ($r['alumni_count'] ?? 0);
            $totalAlumni += $cnt;

            if (! isset($collegesById[$cid])) {
                $collegesById[$cid] = [
                    'college_id'   => $cid,
                    'college'      => (string) $r['College_Name'],
                    'abbreviation' => (string) ($r['college_abbr'] ?? ''),
                    'departments'  => [],
                    'alumniCount'  => 0,
                ];
            }
            $collegesById[$cid]['alumniCount'] += $cnt;

            if ($did > 0) {
                if (! isset($collegesById[$cid]['departments'][$did])) {
                    $collegesById[$cid]['departments'][$did] = [
                        'department_id' => $did,
                        'department'    => (string) ($r['Department_Name'] ?? ''),
                        'abbreviation'  => (string) ($r['dept_abbr'] ?? ''),
                        'alumniCount'   => 0,
                    ];
                }
                $collegesById[$cid]['departments'][$did]['alumniCount'] += $cnt;
            }
        }

        $collegesList = [];
        $totalDepartments = 0;
        foreach ($collegesById as $c) {
            $depts = array_values($c['departments']);
            usort($depts, static fn (array $a, array $b): int => strcasecmp($a['department'], $b['department']));
            $c['departments'] = $depts;
            $c['departmentCount'] = count($depts);
            $totalDepartments += count($depts);
            $collegesList[] = $c;
        }
        usort($collegesList, static fn (array $a, array $b): int => strcasecmp($a['college'], $b['college']));

        return $this->response->setJSON([
            'success' => true,
            'graduationYear' => $yearStr,
            'colleges' => $collegesList,
            'counts' => [
                'colleges'    => count($collegesList),
                'departments' => $totalDepartments,
                'alumni'      => $totalAlumni,
            ],
        ]);
    }

    public function batchCatalog(int $graduationYear): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Unauthorized.']);
        }

        $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Forbidden.']);
        }

        $campusId = (int) $scope['campus_id'];
        $this->ensureMultiCampusBatchSchema();
        $db = \Config\Database::connect();

        try {
            $collegeRows = $db->table('colleges')
                ->select('"College_ID", "College_Name", "Abbreviation"')
                ->where('"Campus_ID"', $campusId)
                ->orderBy('"College_Name"', 'ASC')
                ->get()
                ->getResultArray();

            $deptRows = $db->table('departments')
                ->select('"Department_ID", "College_ID", "Department_Name", "Abbreviation"')
                ->where('"Campus_ID"', $campusId)
                ->orderBy('"Department_Name"', 'ASC')
                ->get()
                ->getResultArray();

            $linkedCollegeIds = [];
            $bcRows = $db->table('alumni_batch_colleges')
                ->select('"College_ID"')
                ->where('"Campus_ID"', $campusId)
                ->where('"GraduationYear"', $graduationYear)
                ->get()
                ->getResultArray();
            foreach ($bcRows as $r) {
                $cid = (int) ($r['College_ID'] ?? 0);
                if ($cid > 0) {
                    $linkedCollegeIds[$cid] = true;
                }
            }

            $linkedDeptIds = [];
            $bdRows = $db->table('alumni_batch_departments abd')
                ->select('abd."College_ID", abd."Department_ID"')
                ->join('colleges c', 'c."College_ID" = abd."College_ID"', 'inner')
                ->where('c."Campus_ID"', $campusId)
                ->where('abd."GraduationYear"', $graduationYear)
                ->get()
                ->getResultArray();
            foreach ($bdRows as $r) {
                $cid = (int) ($r['College_ID'] ?? 0);
                $did = (int) ($r['Department_ID'] ?? 0);
                if ($cid > 0) {
                    $linkedCollegeIds[$cid] = true;
                }
                if ($did > 0) {
                    $linkedDeptIds[$did] = true;
                }
            }

            $alumniRows = $db->table('alumni a')
                ->select('DISTINCT a."College_ID", a."Department_ID"', false)
                ->join('colleges c', 'c."College_ID" = a."College_ID"', 'inner')
                ->where('c."Campus_ID"', $campusId)
                ->where('TRIM(a."GraduationYear"::text)', (string) $graduationYear)
                ->get()
                ->getResultArray();
            foreach ($alumniRows as $r) {
                $cid = (int) ($r['College_ID'] ?? 0);
                $did = (int) ($r['Department_ID'] ?? 0);
                if ($cid > 0) {
                    $linkedCollegeIds[$cid] = true;
                }
                if ($did > 0) {
                    $linkedDeptIds[$did] = true;
                }
            }

            $deptsByCollege = [];
            foreach ($deptRows as $d) {
                $cid = (int) ($d['College_ID'] ?? 0);
                $did = (int) ($d['Department_ID'] ?? 0);
                if ($cid <= 0 || $did <= 0) {
                    continue;
                }
                $deptsByCollege[$cid][] = [
                    'department_id'   => $did,
                    'department_name' => trim((string) ($d['Department_Name'] ?? '')),
                    'abbreviation'    => trim((string) ($d['Abbreviation'] ?? '')),
                    'in_batch'        => isset($linkedDeptIds[$did]),
                ];
            }

            $catalog = [];
            foreach ($collegeRows as $c) {
                $cid = (int) ($c['College_ID'] ?? 0);
                if ($cid <= 0) {
                    continue;
                }
                $catalog[] = [
                    'college_id'   => $cid,
                    'college_name' => trim((string) ($c['College_Name'] ?? '')),
                    'abbreviation' => trim((string) ($c['Abbreviation'] ?? '')),
                    'in_batch'     => isset($linkedCollegeIds[$cid]),
                    'departments'  => $deptsByCollege[$cid] ?? [],
                ];
            }

            return $this->response->setJSON([
                'success'         => true,
                'graduation_year' => $graduationYear,
                'colleges'        => $catalog,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'AlumniController::batchCatalog failed: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to load available colleges and departments.',
            ]);
        }
    }

    public function addBatchCollege(int $graduationYear): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Unauthorized.']);
        }

        $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Forbidden.']);
        }

        $campusId = (int) $scope['campus_id'];
        $payload = $this->request->getJSON(true);
        if (! is_array($payload)) {
            $payload = $this->request->getPost();
        }

        $collegeName = trim((string) ($payload['college_name'] ?? $payload['collegeName'] ?? ''));
        $abbreviation = trim((string) ($payload['abbreviation'] ?? ''));
        $rawDeptIds = $payload['department_ids'] ?? $payload['departmentIds'] ?? [];
        $requestedDeptIds = is_array($rawDeptIds)
            ? array_values(array_unique(array_filter(array_map('intval', $rawDeptIds), static fn (int $id): bool => $id > 0)))
            : [];

        if ($collegeName === '') {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'College name is required.']);
        }
        if (mb_strlen($collegeName) > 150 || mb_strlen($abbreviation) > 20) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'College name or abbreviation exceeds maximum length.']);
        }

        $this->ensureMultiCampusBatchSchema();
        $db = \Config\Database::connect();
        $collegeModel = new \App\Models\CollegeModel();
        $deptModel = new \App\Models\DepartmentModel();
        $importSvc = new \App\Services\BatchStructureImportService();

        $db->transBegin();
        try {
            $existing = $collegeModel
                ->where('Campus_ID', $campusId)
                ->where('LOWER("College_Name")', strtolower($collegeName))
                ->first();

            $linkedDeptCount = 0;
            if (is_array($existing)) {
                $collegeId = (int) $existing['College_ID'];
                $alreadyLinked = $db->table('alumni_batch_colleges')
                    ->where('"Campus_ID"', $campusId)
                    ->where('"GraduationYear"', $graduationYear)
                    ->where('"College_ID"', $collegeId)
                    ->countAllResults() > 0;

                // Validate requested existing departments strictly under this campus & college
                $validDeptIdsToLink = [];
                if ($requestedDeptIds !== []) {
                    $validDepts = $deptModel
                        ->where('Campus_ID', $campusId)
                        ->where('College_ID', $collegeId)
                        ->whereIn('Department_ID', $requestedDeptIds)
                        ->findAll();
                    foreach ($validDepts as $vd) {
                        $did = (int) ($vd['Department_ID'] ?? 0);
                        if ($did <= 0) {
                            continue;
                        }
                        $deptAlreadyLinked = $db->table('alumni_batch_departments')
                            ->where('"GraduationYear"', $graduationYear)
                            ->where('"Department_ID"', $did)
                            ->countAllResults() > 0;
                        if (! $deptAlreadyLinked) {
                            $validDeptIdsToLink[] = $did;
                        }
                    }
                }

                if ($alreadyLinked && $validDeptIdsToLink === []) {
                    $db->transRollback();
                    return $this->response->setStatusCode(409)->setJSON([
                        'success' => false,
                        'message' => 'This college is already added to Batch ' . $graduationYear . '.',
                    ]);
                }

                if (! $alreadyLinked) {
                    $importSvc->linkBatchCollege($db, $campusId, $graduationYear, $collegeId);
                }

                foreach ($validDeptIdsToLink as $did) {
                    $importSvc->linkBatchDepartment($db, $graduationYear, $collegeId, $did);
                    $linkedDeptCount++;
                }

                if ($alreadyLinked && $linkedDeptCount > 0) {
                    $message = $linkedDeptCount . ' department(s) linked to ' . $existing['College_Name'] . ' in Batch ' . $graduationYear . '.';
                } elseif ($linkedDeptCount > 0) {
                    $message = 'Existing campus college and ' . $linkedDeptCount . ' department(s) linked to Batch ' . $graduationYear . '.';
                } else {
                    $message = 'Existing campus college linked to Batch ' . $graduationYear . '.';
                }
            } else {
                $collegeId = (int) $collegeModel->insert([
                    'Campus_ID'    => $campusId,
                    'College_Name' => $collegeName,
                    'Abbreviation' => $abbreviation,
                ]);
                $importSvc->linkBatchCollege($db, $campusId, $graduationYear, $collegeId);
                $message = 'College created and added to Batch ' . $graduationYear . '.';
            }

            $db->transCommit();
            $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
            \App\Models\Activity_Model::record(
                'Added College to Batch',
                'batches',
                "{$actorName} added college \"{$collegeName}\" to Batch {$graduationYear}.",
                [
                    'affected_record_id'       => (string) $collegeId,
                    'campus_id'                => $campusId,
                    'college_id'               => $collegeId,
                    'graduation_year'          => (string) $graduationYear,
                    'linked_departments_count' => $linkedDeptCount,
                    'status'                   => 'success',
                ],
                $this->request
            );
            return $this->response->setJSON([
                'success'                  => true,
                'message'                  => $message,
                'college_id'               => $collegeId,
                'linked_departments_count' => $linkedDeptCount,
            ]);
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', 'AlumniController::addBatchCollege failed: {msg}', ['msg' => $e->getMessage()]);
            \App\Models\Activity_Model::record(
                'Added College to Batch',
                'batches',
                "Failed to add college \"{$collegeName}\" to Batch {$graduationYear}.",
                [
                    'affected_record_id' => (string) $graduationYear,
                    'campus_id'          => $campusId,
                    'graduation_year'    => (string) $graduationYear,
                    'error_message'      => $e->getMessage(),
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON(['success' => false, 'message' => 'Unable to add college right now.']);
        }
    }

    public function previewBatchCollegesImport(int $graduationYear): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Unauthorized.']);
        }
        $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Forbidden.']);
        }

        $importSvc = new \App\Services\BatchStructureImportService();
        $parsed = $importSvc->parseUploadedFile($this->request->getFile('file'));
        if (! ($parsed['ok'] ?? false)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => $parsed['error']]);
        }

        $analysis = $importSvc->analyzeCollegesAndDepartments($parsed['rows'], (int) $scope['campus_id']);
        if (! ($analysis['ok'] ?? false)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => $analysis['error']]);
        }

        return $this->response->setJSON([
            'success'  => true,
            'colleges' => $analysis['colleges'],
            'rows'     => $analysis['rows'],
            'counts'   => $analysis['counts'],
        ]);
    }

    public function importBatchColleges(int $graduationYear): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Unauthorized.']);
        }
        $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Forbidden.']);
        }

        $campusId = (int) $scope['campus_id'];
        $this->ensureMultiCampusBatchSchema();

        $importSvc = new \App\Services\BatchStructureImportService();
        $parsed = $importSvc->parseUploadedFile($this->request->getFile('file'));
        if (! ($parsed['ok'] ?? false)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => $parsed['error']]);
        }

        $analysis = $importSvc->analyzeCollegesAndDepartments($parsed['rows'], $campusId);
        if (! ($analysis['ok'] ?? false)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => $analysis['error']]);
        }

        if (($analysis['counts']['valid_rows'] ?? 0) === 0) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'No valid rows found to import. Please fix the validation errors and try again.',
                'rows'    => $analysis['rows'],
                'counts'  => $analysis['counts'],
            ]);
        }

        try {
            $summary = $importSvc->commitCollegesAndDepartments($analysis, $campusId, $graduationYear);
            $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
            $counts = is_array($analysis['counts'] ?? null) ? $analysis['counts'] : [];
            $alumniImportedCount = (int) ($summary['alumni_created'] ?? 0);
            $alumniNote = $alumniImportedCount > 0 ? " along with {$alumniImportedCount} alumni record(s)" : '';
            \App\Models\Activity_Model::record(
                'Imported Batch Colleges & Departments',
                'batches',
                "{$actorName} imported colleges and departments{$alumniNote} into Batch {$graduationYear}.",
                [
                    'affected_record_id' => (string) $graduationYear,
                    'campus_id'          => $campusId,
                    'graduation_year'    => (string) $graduationYear,
                    'batch_summary'      => array_merge($counts, is_array($summary) ? $summary : []),
                    'status'             => 'success',
                ],
                $this->request
            );
            return $this->response->setJSON([
                'success' => true,
                'message' => $alumniImportedCount > 0
                    ? "Colleges, departments, and {$alumniImportedCount} alumni record(s) imported successfully."
                    : 'Colleges and departments imported successfully.',
                'summary' => $summary,
                'rows'    => $analysis['rows'],
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'AlumniController::importBatchColleges failed: {msg}', ['msg' => $e->getMessage()]);
            \App\Models\Activity_Model::record(
                'Imported Batch Colleges & Departments',
                'batches',
                "Batch {$graduationYear} college/department import failed and was rolled back.",
                [
                    'affected_record_id' => (string) $graduationYear,
                    'campus_id'          => $campusId,
                    'graduation_year'    => (string) $graduationYear,
                    'error_message'      => $e->getMessage(),
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON(['success' => false, 'message' => 'Import failed and was rolled back. No partial records were saved.']);
        }
    }

    public function downloadBatchCollegesTemplate(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setBody('Unauthorized.');
        }

        $format = (string) ($this->request->getGet('format') ?? 'xlsx');
        $rows = [
            ['College Name', 'College Abbreviation', 'Department Name', 'Department Abbreviation', 'First Name', 'Last Name'],
            ['College of Engineering', 'COE', 'BS Information Technology', 'BSIT', 'Juan', 'Dela Cruz'],
            ['College of Engineering', 'COE', 'BS Computer Science', 'BSCS', 'Maria', 'Santos'],
            ['College of Agriculture', 'COA', 'BS Agriculture', 'BSA', 'Pedro', 'Reyes'],
        ];

        $tpl = (new \App\Services\BatchStructureImportService())->buildTemplate($rows, $format);
        return $this->response
            ->setHeader('Content-Type', $tpl['mime'])
            ->setHeader('Content-Disposition', 'attachment; filename="colleges_departments_template.' . $tpl['ext'] . '"')
            ->setBody($tpl['content']);
    }

    public function addBatchDepartment(int $graduationYear, int $collegeId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Unauthorized.']);
        }
        $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Forbidden.']);
        }

        $campusId = (int) $scope['campus_id'];
        $collegeModel = new \App\Models\CollegeModel();
        $college = $collegeModel->where('College_ID', $collegeId)->where('Campus_ID', $campusId)->first();
        if (! is_array($college)) {
            \App\Models\Activity_Model::recordSecurity(
                'Blocked Cross-Campus Batch Department Add',
                'batches',
                "Attempted to add a department under College #{$collegeId} outside assigned campus.",
                ['affected_record_id' => (string) $collegeId, 'campus_id' => $campusId, 'college_id' => $collegeId],
                $this->request
            );
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Selected college does not belong to your campus.']);
        }

        $payload = $this->request->getJSON(true);
        if (! is_array($payload)) {
            $payload = $this->request->getPost();
        }
        $deptName = trim((string) ($payload['department_name'] ?? $payload['departmentName'] ?? ''));
        $abbreviation = trim((string) ($payload['abbreviation'] ?? ''));

        if ($deptName === '') {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Department name is required.']);
        }
        if (mb_strlen($deptName) > 150 || mb_strlen($abbreviation) > 20) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Department name or abbreviation exceeds maximum length.']);
        }

        $this->ensureMultiCampusBatchSchema();
        $db = \Config\Database::connect();
        $deptModel = new \App\Models\DepartmentModel();
        $importSvc = new \App\Services\BatchStructureImportService();

        $db->transBegin();
        try {
            $existing = $deptModel
                ->where('Campus_ID', $campusId)
                ->where('College_ID', $collegeId)
                ->where('LOWER("Department_Name")', strtolower($deptName))
                ->first();

            if (is_array($existing)) {
                $deptId = (int) $existing['Department_ID'];
                $alreadyLinked = $db->table('alumni_batch_departments')
                    ->where('"GraduationYear"', $graduationYear)
                    ->where('"Department_ID"', $deptId)
                    ->countAllResults() > 0;
                if ($alreadyLinked) {
                    $db->transRollback();
                    return $this->response->setStatusCode(409)->setJSON([
                        'success' => false,
                        'message' => 'This department already exists under this college in Batch ' . $graduationYear . '.',
                    ]);
                }
                $importSvc->linkBatchCollege($db, $campusId, $graduationYear, $collegeId);
                $importSvc->linkBatchDepartment($db, $graduationYear, $collegeId, $deptId);
                $message = 'Existing department linked to Batch ' . $graduationYear . '.';
            } else {
                $deptId = (int) $deptModel->insert([
                    'Campus_ID'        => $campusId,
                    'College_ID'       => $collegeId,
                    'Department_Name'  => $deptName,
                    'Abbreviation'     => $abbreviation,
                    'Coordinator_Name' => '',
                ]);
                $importSvc->linkBatchCollege($db, $campusId, $graduationYear, $collegeId);
                $importSvc->linkBatchDepartment($db, $graduationYear, $collegeId, $deptId);
                $message = 'Department created and added to ' . $college['College_Name'] . '.';
            }

            $db->transCommit();
            $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
            \App\Models\Activity_Model::record(
                'Added Department to Batch',
                'batches',
                "{$actorName} added department \"{$deptName}\" to Batch {$graduationYear} ({$college['College_Name']}).",
                [
                    'affected_record_id' => (string) $deptId,
                    'campus_id'          => $campusId,
                    'college_id'         => $collegeId,
                    'department_id'      => $deptId,
                    'graduation_year'    => (string) $graduationYear,
                    'status'             => 'success',
                ],
                $this->request
            );
            return $this->response->setJSON([
                'success'       => true,
                'message'       => $message,
                'department_id' => $deptId,
            ]);
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', 'AlumniController::addBatchDepartment failed: {msg}', ['msg' => $e->getMessage()]);
            \App\Models\Activity_Model::record(
                'Added Department to Batch',
                'batches',
                "Failed to add department \"{$deptName}\" to Batch {$graduationYear}.",
                [
                    'affected_record_id' => (string) $graduationYear,
                    'campus_id'          => $campusId,
                    'college_id'         => $collegeId,
                    'graduation_year'    => (string) $graduationYear,
                    'error_message'      => $e->getMessage(),
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON(['success' => false, 'message' => 'Unable to add department right now.']);
        }
    }

    public function previewBatchDepartmentsImport(int $graduationYear, int $collegeId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Unauthorized.']);
        }
        $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Forbidden.']);
        }

        $campusId = (int) $scope['campus_id'];
        $college = (new \App\Models\CollegeModel())->where('College_ID', $collegeId)->where('Campus_ID', $campusId)->first();
        if (! is_array($college)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Selected college does not belong to your campus.']);
        }

        $importSvc = new \App\Services\BatchStructureImportService();
        $parsed = $importSvc->parseUploadedFile($this->request->getFile('file'));
        if (! ($parsed['ok'] ?? false)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => $parsed['error']]);
        }

        $analysis = $importSvc->analyzeDepartmentsForCollege($parsed['rows'], $campusId, $collegeId);
        if (! ($analysis['ok'] ?? false)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => $analysis['error']]);
        }

        return $this->response->setJSON([
            'success'     => true,
            'college'     => (string) $college['College_Name'],
            'departments' => $analysis['departments'],
            'rows'        => $analysis['rows'],
            'counts'      => $analysis['counts'],
        ]);
    }

    public function importBatchDepartments(int $graduationYear, int $collegeId): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Unauthorized.']);
        }
        $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Forbidden.']);
        }

        $campusId = (int) $scope['campus_id'];
        $college = (new \App\Models\CollegeModel())->where('College_ID', $collegeId)->where('Campus_ID', $campusId)->first();
        if (! is_array($college)) {
            \App\Models\Activity_Model::recordSecurity(
                'Blocked Cross-Campus Batch Department Import',
                'batches',
                "Attempted to import departments under College #{$collegeId} outside assigned campus.",
                ['affected_record_id' => (string) $collegeId, 'campus_id' => $campusId, 'college_id' => $collegeId],
                $this->request
            );
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Selected college does not belong to your campus.']);
        }

        $this->ensureMultiCampusBatchSchema();
        $importSvc = new \App\Services\BatchStructureImportService();
        $parsed = $importSvc->parseUploadedFile($this->request->getFile('file'));
        if (! ($parsed['ok'] ?? false)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => $parsed['error']]);
        }

        $analysis = $importSvc->analyzeDepartmentsForCollege($parsed['rows'], $campusId, $collegeId);
        if (! ($analysis['ok'] ?? false)) {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => $analysis['error']]);
        }

        if (($analysis['counts']['valid_rows'] ?? 0) === 0) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'No valid department rows found to import.',
                'rows'    => $analysis['rows'],
                'counts'  => $analysis['counts'],
            ]);
        }

        try {
            $summary = $importSvc->commitDepartmentsForCollege($analysis, $campusId, $graduationYear, $collegeId);
            $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
            $counts = is_array($analysis['counts'] ?? null) ? $analysis['counts'] : [];
            $alumniImportedCount = (int) ($summary['alumni_created'] ?? 0);
            $alumniNote = $alumniImportedCount > 0 ? " along with {$alumniImportedCount} alumni record(s)" : '';
            \App\Models\Activity_Model::record(
                'Imported Batch Departments',
                'batches',
                "{$actorName} imported departments{$alumniNote} under {$college['College_Name']} for Batch {$graduationYear}.",
                [
                    'affected_record_id' => (string) $graduationYear,
                    'campus_id'          => $campusId,
                    'college_id'         => $collegeId,
                    'graduation_year'    => (string) $graduationYear,
                    'batch_summary'      => array_merge($counts, is_array($summary) ? $summary : []),
                    'status'             => 'success',
                ],
                $this->request
            );
            return $this->response->setJSON([
                'success' => true,
                'message' => $alumniImportedCount > 0
                    ? "Departments and {$alumniImportedCount} alumni record(s) imported successfully under {$college['College_Name']}."
                    : 'Departments imported successfully under ' . $college['College_Name'] . '.',
                'summary' => $summary,
                'rows'    => $analysis['rows'],
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'AlumniController::importBatchDepartments failed: {msg}', ['msg' => $e->getMessage()]);
            \App\Models\Activity_Model::record(
                'Imported Batch Departments',
                'batches',
                "Batch {$graduationYear} department import failed and was rolled back.",
                [
                    'affected_record_id' => (string) $graduationYear,
                    'campus_id'          => $campusId,
                    'college_id'         => $collegeId,
                    'graduation_year'    => (string) $graduationYear,
                    'error_message'      => $e->getMessage(),
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON(['success' => false, 'message' => 'Import failed and was rolled back. No partial records were saved.']);
        }
    }

    public function downloadBatchDepartmentsTemplate(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setBody('Unauthorized.');
        }

        $format = (string) ($this->request->getGet('format') ?? 'xlsx');
        $rows = [
            ['Department Name', 'Department Abbreviation', 'First Name', 'Last Name'],
            ['BS Information Technology', 'BSIT', 'Juan', 'Dela Cruz'],
            ['BS Computer Science', 'BSCS', 'Maria', 'Santos'],
            ['BS Information Systems', 'BSIS', 'Pedro', 'Reyes'],
        ];

        $tpl = (new \App\Services\BatchStructureImportService())->buildTemplate($rows, $format);
        return $this->response
            ->setHeader('Content-Type', $tpl['mime'])
            ->setHeader('Content-Disposition', 'attachment; filename="departments_template.' . $tpl['ext'] . '"')
            ->setBody($tpl['content']);
    }

    public function deleteBatch(string $graduationYear): ResponseInterface
    {
        $service = new \App\Services\HighRiskDeleteService();
        $auth = $service->requireHeadAdmin();
        if (! $auth['ok']) {
            return $this->response->setStatusCode((int) $auth['status'])->setJSON([
                'success' => false,
                'message' => $auth['message'],
            ]);
        }

        $year = trim($graduationYear);
        if (! preg_match('/^\d{4}$/', $year)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please provide a valid 4-digit batch year.',
            ]);
        }

        $input = $this->request->getJSON(true) ?? $this->request->getPost();
        $verificationToken = (string) ($input['verificationToken'] ?? '');
        $confirmationText = (string) ($input['confirmationText'] ?? '');

        $check = $service->validateFinalConfirmation($auth['user'], $verificationToken, $confirmationText, 'batch', $year);
        if (! $check['ok']) {
            return $this->response->setStatusCode((int) $check['status'])->setJSON([
                'success' => false,
                'message' => $check['message'],
            ]);
        }

        $scope = $auth['scope'];
        $campusId = (int) $auth['campusId'];
        $this->ensureMultiCampusBatchSchema();

        $db = \Config\Database::connect();
        $yearColumn = $this->getBatchRegistryYearColumn();

        $existing = $db->table('alumni_batches')
            ->select('id, "Campus_ID"')
            ->where($yearColumn, (int) $year)
            ->groupStart()
                ->where('"Campus_ID"', $campusId)
                ->orWhere('"Campus_ID" IS NULL', null, false)
            ->groupEnd()
            ->get()
            ->getRowArray();

        if (! $existing) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Batch not found in your campus.',
            ]);
        }

        // Check if alumni records exist in this batch FOR THIS CAMPUS ONLY
        $alumniCount = $db->table('alumni a')
            ->join('colleges c', 'c."College_ID" = a."College_ID"', 'inner')
            ->where('a."GraduationYear"', $year)
            ->where('c."Campus_ID"', $campusId)
            ->countAllResults();

        if ($alumniCount > 0) {
            $msg = "Cannot delete Batch {$year} because {$alumniCount} alumni record(s) still belong to this batch. Please remove or reassign all alumni before deleting.";
            $service->logAttempt($auth['user'], 'batch', $year, "Batch {$year}", 'blocked_due_to_dependencies', $msg, $this->request);
            return $this->response->setStatusCode(422)->setJSON([
                'success'      => false,
                'blocked'      => true,
                'dependencies' => ["{$alumniCount} alumni record(s)"],
                'message'      => $msg,
            ]);
        }

        // Delete ONLY this campus's batch relationships inside a transaction (never affect other campuses)
        $db->transBegin();
        try {
            $campusCollegeIds = $scope['college_ids'] ?? [];
            if ($campusCollegeIds !== []) {
                $db->table('alumni_batch_departments')
                    ->where('"GraduationYear"', (int) $year)
                    ->whereIn('"College_ID"', $campusCollegeIds)
                    ->delete();
            }

            $db->table('alumni_batch_colleges')
                ->where('"Campus_ID"', $campusId)
                ->where('"GraduationYear"', (int) $year)
                ->delete();

            $existingCampusId = isset($existing['Campus_ID']) && $existing['Campus_ID'] !== null ? (int) $existing['Campus_ID'] : 0;
            if ($existingCampusId === $campusId) {
                $db->table('alumni_batches')
                    ->where('id', (int) $existing['id'])
                    ->delete();
            } elseif ($existingCampusId === 0) {
                // Only remove legacy shared (Campus_ID IS NULL) batch row if no other campus still has alumni in it
                $otherCampusAlumni = $db->table('alumni a')
                    ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
                    ->where('a."GraduationYear"', $year)
                    ->where('(c."Campus_ID" IS NULL OR c."Campus_ID" != ' . $campusId . ')', null, false)
                    ->countAllResults();
                if ($otherCampusAlumni === 0) {
                    $db->table('alumni_batches')
                        ->where('id', (int) $existing['id'])
                        ->delete();
                }
            }

            if ($db->transStatus() === false) {
                $db->transRollback();
                throw new \RuntimeException('Database transaction failed while deleting batch.');
            }
            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', 'AlumniController::deleteBatch failed: {msg}', ['msg' => $e->getMessage()]);
            $service->logAttempt($auth['user'], 'batch', $year, "Batch {$year}", 'failed', 'Unable to delete batch due to a database error.', $this->request);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to delete batch due to a database error.',
            ]);
        }

        $service->consumeGrant();
        $service->logAttempt($auth['user'], 'batch', $year, "Batch {$year}", 'successful_deletion', 'Graduation batch permanently deleted.', $this->request);

        return $this->response->setJSON([
            'success' => true,
            'message' => "Batch {$year} deleted successfully.",
        ]);
    }

    public function create(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $payload = [
            'LastName'       => \App\Services\TextStandardizer::toAlumniSurname((string) $this->request->getPost('lastName')),
            'FirstName'      => \App\Services\TextStandardizer::toPersonTitleCase((string) $this->request->getPost('firstName')),
            'Email'          => null,
            'GraduationYear' => trim((string) $this->request->getPost('graduationYear')),
            'Status'         => trim((string) $this->request->getPost('status')),
            'College'        => trim((string) $this->request->getPost('college')),
            'Course'         => trim((string) $this->request->getPost('course')),
        ];
        $rawSuffix = (string) $this->request->getPost('suffix');
        $rawCustomSuffix = (string) $this->request->getPost('custom_suffix');
        $rawSex = trim((string) ($this->request->getPost('sex') ?? $this->request->getPost('gender') ?? ''));
        $normalizedSex = \App\Services\AnalyticsService::normalizeOptionalSexInput($rawSex);
        if ($rawSex !== '' && $normalizedSex === null) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Sex must be Male or Female (or leave blank).',
            ]);
        }

        $suffixCheck = \App\Models\AlumniModel::normalizeSuffix($rawSuffix, $rawCustomSuffix);
        if (! $suffixCheck['ok']) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => (string) ($suffixCheck['error'] ?? 'Please provide a valid suffix.'),
            ]);
        }

        foreach ($payload as $field => $value) {
            if ($field === 'Email') {
                continue;
            }

            if ($value === '') {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Please fill in all alumni fields.',
                ]);
            }
        }

        if (! preg_match('/^\d{4}$/', $payload['GraduationYear'])) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Graduation Year must be a 4-digit year.',
            ]);
        }

        $allowedStatuses = ['active', 'pending', 'inactive'];
        if (! in_array(strtolower($payload['Status']), $allowedStatuses, true)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Status must be active, pending, or inactive.',
            ]);
        }

        $payload['Status'] = strtolower($payload['Status']);
        $validCollegeDepartments = $this->getValidCollegeDepartmentImportMap();
        $collegeKey = $this->normalizeImportName($payload['College']);
        $departmentKey = $this->normalizeImportName($payload['Course']);

        if (
            $collegeKey === ''
            || $departmentKey === ''
            || ! isset($validCollegeDepartments[$collegeKey])
            || ! isset($validCollegeDepartments[$collegeKey]['departments'][$departmentKey])
        ) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'College and Department must match the registered college/department list.',
            ]);
        }

        $college = $validCollegeDepartments[$collegeKey];
        $department = $college['departments'][$departmentKey];

        if ($this->alumniModel->findDuplicateProfile(
            $payload['FirstName'],
            $payload['LastName'],
            null,
            (int) $college['id'],
            (int) $department['id']
        )) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'A matching alumni record already exists.',
            ]);
        }

        $insertPayload = $payload;
        unset($insertPayload['College'], $insertPayload['Course']);
        $insertPayload['College_ID'] = (int) $college['id'];
        $insertPayload['Department_ID'] = (int) $department['id'];
        if (\App\Models\AlumniModel::hasSuffixColumn()) {
            $insertPayload['suffix'] = $suffixCheck['value'];
        }
        if ($normalizedSex !== null) {
            $insertPayload['sex'] = $normalizedSex;
        }

        $insertedAlumniId = $this->alumniModel->insert($insertPayload);
        if ($insertedAlumniId === false) {
            $validationErrors = $this->alumniModel->errors();
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $validationErrors !== []
                    ? implode(' ', $validationErrors)
                    : 'Unable to save alumni record.',
            ]);
        }

        $alumniId = (int) ($this->alumniModel->getInsertID() ?: $insertedAlumniId);
        $campusId = 0;

        // Ensure batch-college and batch-department registry links exist
        try {
            $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
            $campusId = (int) ($scope['campus_id'] ?? 0);
            if ($campusId > 0) {
                $db = \Config\Database::connect();
                $svc = new \App\Services\BatchStructureImportService();
                $svc->linkBatchCollege($db, $campusId, (int) $payload['GraduationYear'], (int) $college['id']);
                $svc->linkBatchDepartment($db, (int) $payload['GraduationYear'], (int) $college['id'], (int) $department['id']);
            }
        } catch (\Throwable $e) {
            log_message('debug', 'AlumniController::create batch link notice: {msg}', ['msg' => $e->getMessage()]);
        }

        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        $alumniFullName = trim($payload['FirstName'] . ' ' . $payload['LastName']);
        \App\Models\Activity_Model::record(
            'Created Alumni Record',
            'alumni',
            "{$actorName} added alumni record for {$alumniFullName} (Batch {$payload['GraduationYear']}).",
            [
                'affected_record_id' => (string) $alumniId,
                'campus_id'          => $campusId > 0 ? $campusId : null,
                'college_id'         => (int) $college['id'],
                'department_id'      => (int) $department['id'],
                'graduation_year'    => (string) $payload['GraduationYear'],
                'college'            => (string) $college['name'],
                'department'         => (string) $department['name'],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Alumni record added successfully.',
            'alumnus' => $this->formatAlumnus(array_merge($insertPayload, [
                'id' => (int) $alumniId,
                'College' => (string) $college['name'],
                'Course' => (string) $department['name'],
            ])),
        ]);
    }

    public function import(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $graduationYear = trim((string) $this->request->getPost('graduationYear'));
        if (! preg_match('/^\d{4}$/', $graduationYear)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please select a valid batch year before importing.',
            ]);
        }

        $file = $this->request->getFile('alumniFile');
        if (! $file || ! $file->isValid() || $file->hasMoved()) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please upload a valid Excel file.',
            ]);
        }

        $ext = strtolower((string) ($file->getClientExtension() ?: $file->getExtension()));
        if (! in_array($ext, ['xlsx', 'csv'], true)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Only .xlsx Excel or .csv files are supported for import.',
            ]);
        }

        if (($file->getSize() ?? 0) > 10 * 1024 * 1024) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Import file must be 10 MB or smaller.',
            ]);
        }

        try {
            if ($ext === 'csv') {
                $rows = [];
                $handle = fopen($file->getTempName(), 'rb');
                if ($handle === false) {
                    throw new \RuntimeException('Unable to open CSV file.');
                }
                while (($csvRow = fgetcsv($handle)) !== false) {
                    $rows[] = array_map(static fn ($cell): string => trim((string) ($cell ?? '')), $csvRow);
                }
                fclose($handle);
            } else {
                $rows = $this->readXlsxRows($file->getTempName());
            }
        } catch (\Throwable $exception) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Unable to read the uploaded file.',
            ]);
        }

        if ($rows === []) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'The uploaded file is empty.',
            ]);
        }

        $headers = array_map(static fn ($value) => strtolower(trim(preg_replace('/^\x{FEFF}/u', '', (string) $value) ?? (string) $value)), array_shift($rows));
        $normalizedHeaders = array_map(static function (string $header): string {
            return str_replace([' ', '_'], '', $header);
        }, $headers);
        $requiredHeaders = ['firstname', 'lastname', 'graduationyear', 'college'];
        $missingHeaders = array_values(array_diff($requiredHeaders, $normalizedHeaders));
        if (! in_array('department', $normalizedHeaders, true) && ! in_array('course', $normalizedHeaders, true)) {
            $missingHeaders[] = 'department';
        }

        if ($missingHeaders !== []) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Missing required Excel columns: ' . implode(', ', $missingHeaders),
            ]);
        }

        // If the Excel header contains duplicate columns (same name repeated),
        // `array_flip()` would keep only the last index and could make required
        // fields appear empty. So we store all indices per normalized header.
        $headerIndices = [];
        foreach ($normalizedHeaders as $i => $header) {
            $headerIndices[$header][] = $i;
        }

        $errors = [];
        $insertRows = [];
        $seenProfiles = [];
        $validCollegeDepartments = $this->getValidCollegeDepartmentImportMap();

        // Batch-preload existing profiles for this graduation year in a single query (eliminates N+1 lookups)
        $existingBatchRows = $this->alumniModel->builder()
            ->select('"FirstName", "LastName", "Email", "College_ID", "Department_ID"')
            ->where('TRIM("GraduationYear"::text)', $graduationYear)
            ->get()
            ->getResultArray();
        foreach ($existingBatchRows as $ex) {
            $exEmail = strtolower(trim((string) ($ex['Email'] ?? '')));
            $exKey = implode('|', [
                strtolower(trim((string) ($ex['FirstName'] ?? ''))),
                strtolower(trim((string) ($ex['LastName'] ?? ''))),
                $exEmail !== '' ? $exEmail : '<null>',
                (string) ($ex['College_ID'] ?? ''),
                (string) ($ex['Department_ID'] ?? ''),
            ]);
            $seenProfiles[$exKey] = true;
        }

        $getFirstNonEmpty = static function (array $row, array $indices): string {
            foreach ($indices as $idx) {
                $val = trim((string) ($row[$idx] ?? ''));
                if ($val !== '') {
                    return $val;
                }
            }
            return '';
        };

        foreach ($rows as $rowIndex => $row) {
            $isBlank = implode('', array_map(static fn ($value) => trim((string) $value), $row)) === '';
            if ($isBlank) {
                continue;
            }

            $firstName = \App\Services\TextStandardizer::toPersonTitleCase($getFirstNonEmpty($row, $headerIndices['firstname'] ?? []));
            $lastName = \App\Services\TextStandardizer::toAlumniSurname($getFirstNonEmpty($row, $headerIndices['lastname'] ?? []));
            $rowGraduationYear = $getFirstNonEmpty($row, $headerIndices['graduationyear'] ?? []);
            $college = $getFirstNonEmpty($row, $headerIndices['college'] ?? []);
            $department = $getFirstNonEmpty($row, array_merge($headerIndices['department'] ?? [], $headerIndices['course'] ?? []));
            $rawSex = $getFirstNonEmpty($row, array_merge($headerIndices['sex'] ?? [], $headerIndices['gender'] ?? []));
            $normalizedSex = \App\Services\AnalyticsService::normalizeOptionalSexInput($rawSex);
            $excelRowNumber = $rowIndex + 2;

            if ($firstName === '' || $lastName === '') {
                $errors[] = "Row {$excelRowNumber}: First Name and Last Name are required. (skipped)";
                continue;
            }

            if (mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
                $errors[] = "Row {$excelRowNumber}: First Name and Last Name must be 100 characters or fewer. (skipped)";
                continue;
            }

            // Graduation year is still required.
            if ($rowGraduationYear === '' || ! preg_match('/^\d{4}$/', $rowGraduationYear)) {
                $errors[] = "Row {$excelRowNumber}: Graduation Year must be a 4-digit year.";
                continue;
            }

            if ($rowGraduationYear !== $graduationYear) {
                $errors[] = "Row {$excelRowNumber}: Graduation Year must match the selected batch year {$graduationYear}.";
                continue;
            }

            $normalizedCollege = $this->normalizeImportName($college);
            $normalizedDepartment = $this->normalizeImportName($department);
            if (
                $normalizedCollege === ''
                || $normalizedDepartment === ''
                || ! isset($validCollegeDepartments[$normalizedCollege])
                || ! isset($validCollegeDepartments[$normalizedCollege]['departments'][$normalizedDepartment])
            ) {
                $errors[] = "Row {$excelRowNumber}: College and Department must match the registered college/department list. (skipped)";
                continue;
            }

            $college = $validCollegeDepartments[$normalizedCollege];
            $department = $college['departments'][$normalizedDepartment];
            $hasCompleteInfo = $firstName !== '' && $lastName !== '' && $college['name'] !== '' && $department['name'] !== '';

            // Skip email on import; alumni will provide their email during registration.
            $emailForDb = null;

            $profileKey = implode('|', [
                strtolower(trim($firstName)),
                strtolower(trim($lastName)),
                '<null>',
                (string) $college['id'],
                (string) $department['id'],
            ]);

            if (isset($seenProfiles[$profileKey])) {
                $errors[] = "Row {$excelRowNumber}: matching alumni record already exists. (skipped)";
                continue;
            }

            $seenProfiles[$profileKey] = true;

            $insertRows[] = [
                'alumni_id' => null,
                'FirstName' => $firstName,
                'LastName' => $lastName,
                'Email' => $emailForDb,
                'GraduationYear' => $graduationYear,
                'Status' => $hasCompleteInfo ? 'pending' : 'incomplete',
                'College_ID' => (int) $college['id'],
                'Department_ID' => (int) $department['id'],
                'sex' => $normalizedSex,
            ];
        }

        if ($insertRows === []) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'No alumni rows were found to import.',
                'errors' => $errors,
            ]);
        }

        $insertedBatch = $this->alumniModel->insertBatch($insertRows);
        if ($insertedBatch === false) {
            $validationErrors = $this->alumniModel->errors();
            log_message('error', 'AlumniController::import insertBatch failed: {err}', [
                'err' => json_encode($validationErrors),
            ]);
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $validationErrors !== []
                    ? 'Import failed validation: ' . implode(' ', $validationErrors)
                    : 'Unable to save imported alumni records.',
                'errors' => $errors,
            ]);
        }

        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        \App\Models\Activity_Model::record(
            'Imported Alumni Records',
            'alumni',
            "{$actorName} imported " . count($insertRows) . " alumni record(s) into Batch {$graduationYear}.",
            [
                'affected_record_id' => $graduationYear,
                'graduation_year'    => $graduationYear,
                'imported_count'     => count($insertRows),
                'skipped_count'      => count($errors),
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => count($insertRows) . ' alumni record(s) imported successfully.',
            'imported' => count($insertRows),
            'skipped' => count($errors),
            'errors' => $errors,
        ]);
    }

    public function export(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $graduationYear = trim((string) $this->request->getGet('graduationYear'));
        if (! preg_match('/^\d{4}$/', $graduationYear)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please provide a valid batch year.',
            ]);
        }

        $college = trim((string) $this->request->getGet('college'));
        $course = trim((string) $this->request->getGet('course'));
        if ($college === '') {
            $college = 'all';
        }
        if ($course === '') {
            $course = 'all';
        }

        $scope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope !== null && ($scope['valid'] ?? false) !== true) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($scope['message'] ?? 'Forbidden.'),
            ]);
        }

        $records = array_values(array_filter(
            $this->alumniModel->getSortedList('last_name_asc', [], $scope),
            static function (array $row) use ($graduationYear, $college, $course): bool {
                if ((string) ($row['GraduationYear'] ?? '') !== $graduationYear) {
                    return false;
                }

                if ($college !== 'all' && strcasecmp((string) ($row['College'] ?? ''), $college) !== 0) {
                    return false;
                }

                if ($course !== 'all' && strcasecmp((string) ($row['Course'] ?? ''), $course) !== 0) {
                    return false;
                }

                return true;
            }
        ));

        if ($records === []) {
            $hasCollegeFilter = $college !== 'all';
            $hasCourseFilter = $course !== 'all';
            $message = 'No alumni records found for this batch.';
            if ($hasCollegeFilter && $hasCourseFilter) {
                $message = 'No alumni records found for this batch and selected college/course.';
            } elseif ($hasCollegeFilter) {
                $message = 'No alumni records found for this batch and selected college.';
            } elseif ($hasCourseFilter) {
                $message = 'No alumni records found for this batch and selected course.';
            }
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => $message,
            ]);
        }

        $tempFile = tempnam(sys_get_temp_dir(), 'alumni_export_');
        if ($tempFile === false) {
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to prepare the export file.',
            ]);
        }

        $xlsxPath = $tempFile . '.xlsx';
        @unlink($tempFile);

        try {
            $this->writeAlumniExportXlsx($xlsxPath, $records);
            $binary = file_get_contents($xlsxPath);
            @unlink($xlsxPath);

            if ($binary === false) {
                throw new \RuntimeException('Unable to read export.');
            }

            $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
            \App\Models\Activity_Model::record(
                'Exported Alumni Records (XLSX)',
                'alumni',
                "{$actorName} exported " . count($records) . " alumni record(s) for Batch {$graduationYear}.",
                [
                    'affected_record_id' => $graduationYear,
                    'campus_id'          => (int) ($scope['campus_id'] ?? 0) ?: null,
                    'graduation_year'    => $graduationYear,
                    'college_filter'     => $college,
                    'course_filter'      => $course,
                    'records_processed'  => count($records),
                    'format'             => 'xlsx',
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response
                ->setHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
                ->setHeader('Content-Disposition', 'attachment; filename="alumni_batch_' . $graduationYear . '.xlsx"')
                ->setBody($binary);
        } catch (\Throwable $exception) {
            @unlink($xlsxPath);
            \App\Models\Activity_Model::record(
                'Exported Alumni Records (XLSX)',
                'alumni',
                "Failed to export alumni records for Batch {$graduationYear}.",
                [
                    'affected_record_id' => $graduationYear,
                    'campus_id'          => (int) ($scope['campus_id'] ?? 0) ?: null,
                    'graduation_year'    => $graduationYear,
                    'error_message'      => $exception->getMessage(),
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to export the Excel file right now.',
            ]);
        }
    }

    private function isAuthorized(): bool
    {
        return session()->has('auth_user');
    }

    private function isStaffAuthorized(): bool
    {
        if (! session()->has('auth_user')) {
            return false;
        }

        return strtolower((string) (session('auth_user.role') ?? '')) === 'head_admin';
    }

    private function renderProtectedView(string $view): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return redirect()->to(base_url('/'));
        }

        $role = strtolower((string) (session('auth_user.role') ?? ''));
        if ($role === 'head_admin') {
            return redirect()->to(base_url('staff/Dashboard.html'));
        }

        return $this->response
            ->setContentType('text/html', 'UTF-8')
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->setHeader('Pragma', 'no-cache')
            ->setBody(view($view));
    }

    private function formatAlumnus(array $record): array
    {
        $firstName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($record['FirstName'] ?? ''));
        $lastName = \App\Services\TextStandardizer::toAlumniSurname((string) ($record['LastName'] ?? ''));
        $suffix = \App\Services\TextStandardizer::formatSuffix((string) ($record['suffix'] ?? '')) ?? '';

        return [
            'id'             => (int) ($record['id'] ?? 0),
            'alumniId'       => (string) ($record['alumni_id'] ?? ''),
            'lastName'       => $lastName,
            'firstName'      => $firstName,
            'suffix'         => $suffix,
            'fullName'       => \App\Models\AlumniModel::formatFullName($firstName, $lastName, $suffix),
            'email'          => (string) ($record['Email'] ?? ''),
            'graduationYear' => (string) ($record['GraduationYear'] ?? ''),
            'status'         => (string) ($record['Status'] ?? ''),
            'college'        => (string) ($record['College'] ?? ''),
            'course'         => (string) ($record['Course'] ?? ''),
            'contactNumber'  => (string) ($record['Contact_Number'] ?? ''),
        ];
    }

    private function getValidCollegeDepartmentImportMap(): array
    {
        $collegeModel = new \App\Models\CollegeModel();
        $departmentModel = new \App\Models\DepartmentModel();

        // Always resolve verified campus from database via AssignmentScopeService (never trust unverified session/client)
        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            return [];
        }

        $campusId = (int) ($scope['campus_id'] ?? 0);

        $collegeQuery = $collegeModel->orderBy('College_Name', 'ASC');
        if ($campusId > 0) {
            $collegeQuery->where('Campus_ID', $campusId);
        } elseif ($scopeService->isOrgScoped($scope)) {
            return [];
        }

        $map = [];
        foreach ($collegeQuery->findAll() as $college) {
            $collegeId = (int) ($college['College_ID'] ?? 0);
            $collegeName = trim((string) ($college['College_Name'] ?? ''));
            $collegeKey = $this->normalizeImportName($collegeName);

            if ($collegeId <= 0 || $collegeKey === '') {
                continue;
            }

            $map[$collegeKey] = [
                'id' => $collegeId,
                'name' => $collegeName,
                'departments' => [],
            ];

            $departments = $departmentModel
                ->where('College_ID', $collegeId)
                ->orderBy('Department_Name', 'ASC')
                ->findAll();

            foreach ($departments as $department) {
                $departmentName = trim((string) ($department['Department_Name'] ?? ''));
                $departmentKey = $this->normalizeImportName($departmentName);

                if ($departmentKey !== '') {
                    $map[$collegeKey]['departments'][$departmentKey] = [
                        'id' => (int) ($department['Department_ID'] ?? 0),
                        'name' => $departmentName,
                    ];
                }
            }
        }

        return $map;
    }

    private function getDisplayNameForId(array $collegeDepartmentMap, string $type, int $id): string
    {
        foreach ($collegeDepartmentMap as $college) {
            if ($type === 'college' && (int) ($college['id'] ?? 0) === $id) {
                return (string) ($college['name'] ?? '');
            }

            foreach (($college['departments'] ?? []) as $department) {
                if ($type === 'department' && (int) ($department['id'] ?? 0) === $id) {
                    return (string) ($department['name'] ?? '');
                }
            }
        }

        return '';
    }

    private function normalizeImportName(string $value): string
    {
        return preg_replace('/\s+/', ' ', strtolower(trim($value))) ?? '';
    }

    /**
     * Schema managed via database/migrations/ — runtime DDL removed to prevent table locks.
     */
    private function ensureBatchRegistryTable(): void
    {
        // No-op: managed by PostgreSQL migrations.
    }

    private function ensureBatchDepartmentTable(): void
    {
        // No-op: managed by PostgreSQL migrations.
    }

    private function ensureMultiCampusBatchSchema(): void
    {
        // No-op: managed by PostgreSQL migrations.
    }

    private function attachBatchDepartmentSelections(array &$batchMap, int $campusId = 0): void
    {
        $db = \Config\Database::connect();
        $builder = $db->table('alumni_batch_departments abd')
            ->select('abd."GraduationYear", c."College_Name", d."Department_Name"')
            ->join('colleges c', 'c."College_ID" = abd."College_ID"', 'inner')
            ->join('departments d', 'd."Department_ID" = abd."Department_ID"', 'inner')
            ->orderBy('c."College_Name"', 'ASC')
            ->orderBy('d."Department_Name"', 'ASC');

        if ($campusId > 0) {
            $builder->where('c."Campus_ID"', $campusId);
        }

        $rows = $builder->get()->getResultArray();

        // Also attach colleges linked via alumni_batch_colleges (even if 0 departments yet)
        if ($campusId > 0) {
            try {
                $bcRows = $db->table('alumni_batch_colleges abc')
                    ->select('abc."GraduationYear", c."College_Name"')
                    ->join('colleges c', 'c."College_ID" = abc."College_ID"', 'inner')
                    ->where('abc."Campus_ID"', $campusId)
                    ->where('c."Campus_ID"', $campusId)
                    ->orderBy('c."College_Name"', 'ASC')
                    ->get()
                    ->getResultArray();
                foreach ($bcRows as $bcRow) {
                    $yr = (string) ($bcRow['GraduationYear'] ?? '');
                    $cName = trim((string) ($bcRow['College_Name'] ?? ''));
                    if ($yr === '' || $cName === '') {
                        continue;
                    }
                    if (! isset($batchMap[$yr])) {
                        $batchMap[$yr] = [
                            'graduationYear' => $yr,
                            'alumniCount' => 0,
                            'activeCount' => 0,
                            'colleges' => [],
                            'departments' => [],
                            'departmentSelections' => [],
                        ];
                    }
                    if (! in_array($cName, $batchMap[$yr]['colleges'], true)) {
                        $batchMap[$yr]['colleges'][] = $cName;
                    }
                }
            } catch (\Throwable) {
                // Table may not exist yet
            }
        }

        foreach ($rows as $row) {
            $year = (string) ($row['GraduationYear'] ?? '');
            if ($year === '') {
                continue;
            }

            if (! isset($batchMap[$year])) {
                $batchMap[$year] = [
                    'graduationYear' => $year,
                    'alumniCount' => 0,
                    'activeCount' => 0,
                    'colleges' => [],
                    'departments' => [],
                    'departmentSelections' => [],
                ];
            }

            $collegeName = trim((string) ($row['College_Name'] ?? ''));
            $departmentName = trim((string) ($row['Department_Name'] ?? ''));

            if ($collegeName !== '') {
                $batchMap[$year]['colleges'][] = $collegeName;
            }

            if ($departmentName !== '') {
                $batchMap[$year]['departments'][] = $departmentName;
                $batchMap[$year]['departmentSelections'][] = [
                    'college' => $collegeName,
                    'department' => $departmentName,
                ];
            }
        }

        foreach ($batchMap as &$batch) {
            $batch['colleges'] = array_values(array_unique($batch['colleges'] ?? []));
            $batch['departments'] = array_values(array_unique($batch['departments'] ?? []));
            $batch['departmentSelections'] = array_values($batch['departmentSelections'] ?? []);
        }
        unset($batch);
    }

    private function normalizeIdList($value): array
    {
        $values = is_array($value) ? $value : [$value];

        return array_values(array_unique(array_filter(array_map(static function ($item): int {
            return (int) $item;
        }, $values), static fn (int $id): bool => $id > 0)));
    }

    private function getBatchRegistryYearColumn(): string
    {
        return 'GraduationYear';
    }

    private function readXlsxRows(string $filePath): array
    {
        $sharedStrings = [];
        $sharedStringsXml = $this->getXlsxEntry($filePath, 'xl/sharedStrings.xml');
        if ($sharedStringsXml !== false) {
            $sharedStrings = $this->parseSharedStringsXml($sharedStringsXml);
        }

        $firstRows = [];
        for ($sheetNumber = 1; $sheetNumber <= 20; $sheetNumber++) {
            $sheetXml = $this->getXlsxEntry($filePath, "xl/worksheets/sheet{$sheetNumber}.xml");
            if ($sheetXml === false) {
                continue;
            }

            $rows = $this->parseWorksheetRowsXml($sheetXml, $sharedStrings);
            if ($firstRows === []) {
                $firstRows = $rows;
            }

            if ($this->rowsLookLikeAlumniImport($rows)) {
                return $rows;
            }
        }

        if ($firstRows === []) {
            throw new \RuntimeException('Worksheet not found.');
        }

        return $firstRows;
    }

    private function rowsLookLikeAlumniImport(array $rows): bool
    {
        if ($rows === []) {
            return false;
        }

        $headers = array_map(static fn ($value) => str_replace([' ', '_'], '', strtolower(trim((string) $value))), $rows[0]);

        return in_array('firstname', $headers, true)
            && in_array('lastname', $headers, true)
            && in_array('graduationyear', $headers, true)
            && in_array('college', $headers, true)
            && (in_array('department', $headers, true) || in_array('course', $headers, true));
    }

    private function getXlsxEntry(string $filePath, string $entryName): string|false
    {
        if (class_exists(\ZipArchive::class)) {
            $zip = new \ZipArchive();
            if ($zip->open($filePath) !== true) {
                throw new \RuntimeException('Unable to open file.');
            }

            $contents = $zip->getFromName($entryName);
            $zip->close();

            return $contents;
        }

        return $this->getZipEntryWithoutExtension($filePath, $entryName);
    }

    private function getZipEntryWithoutExtension(string $filePath, string $entryName): string|false
    {
        $data = file_get_contents($filePath);
        if ($data === false) {
            throw new \RuntimeException('Unable to read file.');
        }

        $eocdOffset = strrpos($data, "PK\x05\x06");
        if ($eocdOffset === false) {
            throw new \RuntimeException('Invalid Excel file.');
        }

        $eocd = unpack('vdisk/vstartDisk/ventriesDisk/ventries/VcentralSize/VcentralOffset/vcommentLength', substr($data, $eocdOffset + 4, 18));
        if (! is_array($eocd)) {
            throw new \RuntimeException('Invalid Excel directory.');
        }

        $offset = (int) $eocd['centralOffset'];
        $entries = (int) $eocd['entries'];

        for ($i = 0; $i < $entries; $i++) {
            if (substr($data, $offset, 4) !== "PK\x01\x02") {
                break;
            }

            $header = unpack(
                'vversionMade/vversionNeeded/vflags/vmethod/vmodTime/vmodDate/Vcrc/VcompressedSize/VuncompressedSize/vnameLength/vextraLength/vcommentLength/vdiskStart/vinternalAttrs/VexternalAttrs/VlocalOffset',
                substr($data, $offset + 4, 42)
            );
            if (! is_array($header)) {
                break;
            }

            $nameLength = (int) $header['nameLength'];
            $extraLength = (int) $header['extraLength'];
            $commentLength = (int) $header['commentLength'];
            $name = substr($data, $offset + 46, $nameLength);

            if ($name === $entryName) {
                $localOffset = (int) $header['localOffset'];
                if (substr($data, $localOffset, 4) !== "PK\x03\x04") {
                    throw new \RuntimeException('Invalid Excel local file header.');
                }

                $localHeader = unpack('vversion/vflags/vmethod/vmodTime/vmodDate/Vcrc/VcompressedSize/VuncompressedSize/vnameLength/vextraLength', substr($data, $localOffset + 4, 26));
                if (! is_array($localHeader)) {
                    throw new \RuntimeException('Invalid Excel local file metadata.');
                }

                $dataStart = $localOffset + 30 + (int) $localHeader['nameLength'] + (int) $localHeader['extraLength'];
                $compressed = substr($data, $dataStart, (int) $header['compressedSize']);
                $method = (int) $header['method'];

                if ($method === 0) {
                    return $compressed;
                }

                if ($method === 8) {
                    $inflated = gzinflate($compressed);
                    if ($inflated === false) {
                        throw new \RuntimeException('Unable to decompress Excel worksheet.');
                    }

                    return $inflated;
                }

                throw new \RuntimeException('Unsupported Excel compression method.');
            }

            $offset += 46 + $nameLength + $extraLength + $commentLength;
        }

        return false;
    }

    private function parseSharedStringsXml(string $xml): array
    {
        $document = new \DOMDocument();
        if (! @$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $xpath = new \DOMXPath($document);
        $items = $xpath->query('//*[local-name()="si"]');
        if ($items === false) {
            return [];
        }

        $values = [];
        foreach ($items as $item) {
            $textNodes = $xpath->query('.//*[local-name()="t"]', $item);
            if ($textNodes === false) {
                $values[] = '';
                continue;
            }

            $text = '';
            foreach ($textNodes as $textNode) {
                $text .= $textNode->textContent;
            }
            $values[] = $text;
        }

        return $values;
    }

    private function parseWorksheetRowsXml(string $xml, array $sharedStrings): array
    {
        $document = new \DOMDocument();
        if (! @$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $xpath = new \DOMXPath($document);
        $rowNodes = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]');
        if ($rowNodes === false) {
            return [];
        }

        $rows = [];
        foreach ($rowNodes as $rowNode) {
            $rowValues = [];
            $cellNodes = $xpath->query('./*[local-name()="c"]', $rowNode);
            if ($cellNodes === false) {
                continue;
            }

            foreach ($cellNodes as $cellNode) {
                if (! $cellNode instanceof \DOMElement) {
                    continue;
                }

                $reference = (string) $cellNode->getAttribute('r');
                preg_match('/[A-Z]+/', strtoupper($reference), $matches);
                $columnLetters = $matches[0] ?? 'A';
                $columnIndex = $this->columnLettersToIndex($columnLetters);
                $type = (string) $cellNode->getAttribute('t');

                if ($type === 's') {
                    $valueNode = $xpath->query('./*[local-name()="v"]', $cellNode);
                    $sharedIndex = $valueNode !== false && $valueNode->length > 0
                        ? (int) trim($valueNode->item(0)->textContent)
                        : -1;
                    $value = $sharedStrings[$sharedIndex] ?? '';
                } elseif ($type === 'inlineStr') {
                    $value = '';
                    $textNodes = $xpath->query('.//*[local-name()="is"]//*[local-name()="t"]', $cellNode);
                    if ($textNodes !== false) {
                        foreach ($textNodes as $textNode) {
                            $value .= $textNode->textContent;
                        }
                    }
                } else {
                    $valueNode = $xpath->query('./*[local-name()="v"]', $cellNode);
                    $value = $valueNode !== false && $valueNode->length > 0
                        ? trim($valueNode->item(0)->textContent)
                        : '';
                }

                $rowValues[$columnIndex] = $value;
            }

            if ($rowValues === []) {
                continue;
            }

            ksort($rowValues);
            $maxColumn = max(array_keys($rowValues));
            $normalized = [];
            for ($index = 0; $index <= $maxColumn; $index++) {
                $normalized[] = $rowValues[$index] ?? '';
            }
            $rows[] = $normalized;
        }

        return $rows;
    }

    private function columnLettersToIndex(string $letters): int
    {
        $letters = strtoupper($letters);
        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - 64);
        }

        return max(0, $index - 1);
    }

    private function writeAlumniExportXlsx(string $filePath, array $records): void
    {
        $rows = [[
            'FirstName',
            'LastName',
            'Email',
            'Graduation Year',
            'Status',
            'College',
            'Course',
        ]];

        foreach ($records as $record) {
            $rows[] = [
                \App\Services\ExportSanitizer::neutralizeFormula($record['FirstName'] ?? ''),
                \App\Services\ExportSanitizer::neutralizeFormula($record['LastName'] ?? ''),
                \App\Services\ExportSanitizer::neutralizeFormula($record['Email'] ?? ''),
                \App\Services\ExportSanitizer::neutralizeFormula($record['GraduationYear'] ?? ''),
                \App\Services\ExportSanitizer::neutralizeFormula($record['Status'] ?? ''),
                \App\Services\ExportSanitizer::neutralizeFormula($record['College'] ?? ''),
                \App\Services\ExportSanitizer::neutralizeFormula($record['Course'] ?? ''),
            ];
        }

        $sharedStrings = [];
        $sharedStringIndex = [];
        $sheetRowsXml = '';

        foreach ($rows as $rowNumber => $row) {
            $cellXml = '';
            foreach ($row as $columnIndex => $value) {
                $cellRef = $this->indexToColumnLetters($columnIndex) . ($rowNumber + 1);
                $stringValue = (string) $value;

                if (! array_key_exists($stringValue, $sharedStringIndex)) {
                    $sharedStringIndex[$stringValue] = count($sharedStrings);
                    $sharedStrings[] = $stringValue;
                }

                $cellXml .= '<c r="' . $cellRef . '" t="s"><v>' . $sharedStringIndex[$stringValue] . '</v></c>';
            }

            $sheetRowsXml .= '<row r="' . ($rowNumber + 1) . '">' . $cellXml . '</row>';
        }

        $sharedStringsXmlItems = '';
        foreach ($sharedStrings as $value) {
            $escaped = htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8');
            $sharedStringsXmlItems .= '<si><t>' . $escaped . '</t></si>';
        }

        $contentTypes = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
  <Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>
</Types>
XML;

        $rootRels = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>
XML;

        $workbook = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="Alumni Batch" sheetId="1" r:id="rId1"/>
  </sheets>
</workbook>
XML;

        $workbookRels = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
  <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>
</Relationships>
XML;

        $worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>' . $sheetRowsXml . '</sheetData>'
            . '</worksheet>';

        $styles = <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>
  <fills count="1"><fill><patternFill patternType="none"/></fill></fills>
  <borders count="1"><border/></borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs>
</styleSheet>
XML;

        $sharedStringsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($sharedStrings) . '" uniqueCount="' . count($sharedStrings) . '">'
            . $sharedStringsXmlItems
            . '</sst>';

        $zip = new \ZipArchive();
        if ($zip->open($filePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Unable to create zip archive.');
        }

        $zip->addFromString('[Content_Types].xml', $contentTypes);
        $zip->addFromString('_rels/.rels', $rootRels);
        $zip->addFromString('xl/workbook.xml', $workbook);
        $zip->addFromString('xl/_rels/workbook.xml.rels', $workbookRels);
        $zip->addFromString('xl/worksheets/sheet1.xml', $worksheet);
        $zip->addFromString('xl/styles.xml', $styles);
        $zip->addFromString('xl/sharedStrings.xml', $sharedStringsXml);
        $zip->close();
    }

    private function indexToColumnLetters(int $index): string
    {
        $index += 1;
        $letters = '';

        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letters = chr(65 + $mod) . $letters;
            $index = intdiv($index - $mod, 26);
            $index--;
        }

        return $letters;
    }

    public function profile(): ResponseInterface
    {
        try {
            log_message('info', 'Profile method called');
            
            if (! $this->isAlumniAuthorized()) {
                log_message('error', 'Unauthorized access to profile');
                return $this->response->setStatusCode(401)->setJSON([
                    'success' => false,
                    'message' => 'Unauthorized.',
                ]);
            }

            $currentUser = session('auth_user');
            if (!$currentUser) {
                log_message('error', 'No active session found in profile');
                return $this->response->setStatusCode(401)->setJSON([
                    'success' => false,
                    'message' => 'No active session found.',
                ]);
            }

            // Get alumni data with joined college and department display names.
            $alumniData = $this->alumniModel->findByEmail((string) ($currentUser['email'] ?? ''));
            
            if (!$alumniData) {
                log_message('warning', 'Alumni profile lookup returned no record for authenticated session.');
                return $this->response->setStatusCode(404)->setJSON([
                    'success' => false,
                    'message' => 'Alumni profile not found.',
                ]);
            }

            $alumniDbId = (int) ($alumniData['id'] ?? 0);
            $activePhoto = $alumniDbId > 0 ? $this->alumniFilesModel->getActiveProfilePicture($alumniDbId) : null;
            $hasProfilePicture = is_array($activePhoto);
            $profilePictureUrl = $hasProfilePicture ? base_url('alumni/profile-picture') : null;

            $birthMonth = ! empty($alumniData['birth_month']) ? (int) $alumniData['birth_month'] : null;
            $birthDate = ! empty($alumniData['birth_date']) ? (int) $alumniData['birth_date'] : null;
            $birthYear = ! empty($alumniData['birth_year']) ? (int) $alumniData['birth_year'] : null;
            $sexVal = trim((string) ($alumniData['sex'] ?? ''));
            $emContact = trim((string) ($alumniData['emergency_contact'] ?? ''));
            $emName = trim((string) ($alumniData['emergency_contact_name'] ?? ''));

            $validDob = $birthMonth !== null && $birthDate !== null && $birthYear !== null
                && $birthMonth >= 1 && $birthMonth <= 12
                && $birthDate >= 1 && $birthDate <= 31
                && $birthYear >= 1920
                && checkdate($birthMonth, $birthDate, $birthYear);

            $suffixVal = trim((string) ($alumniData['suffix'] ?? ''));
            $campusName = trim((string) ($alumniData['Campus'] ?? ''));
            if ($campusName === '') {
                $campusName = trim((string) ($alumniData['School_Name'] ?? ''));
            }
            $statusVal = trim((string) ($alumniData['Status'] ?? 'active'));

            // Fetch real uploaded documents belonging strictly to this authenticated alumnus
            $documents = [];
            if ($alumniDbId > 0) {
                try {
                    $fileRows = $this->alumniFilesModel->builder()
                        ->where('Alumni_ID', $alumniDbId)
                        ->orderBy('Uploaded_At', 'DESC')
                        ->get()
                        ->getResultArray();
                    foreach ($fileRows as $frow) {
                        $fPath = (string) ($frow['File_Path'] ?? '');
                        $fType = (string) ($frow['File_Type'] ?? '');
                        $docUrl = null;
                        if ($fPath !== '') {
                            if ($fType === 'profile_picture') {
                                $docUrl = base_url('alumni/profile-picture');
                            } elseif ($fType === 'alumni_id_photo') {
                                $docUrl = base_url('alumni/id-picture');
                            }
                        }
                        $documents[] = [
                            'file_id'       => (int) ($frow['File_ID'] ?? 0),
                            'file_type'     => $fType,
                            'original_name' => (string) ($frow['Original_Name'] ?? ''),
                            'mime_type'     => (string) ($frow['Mime_Type'] ?? ''),
                            'file_size'     => (int) ($frow['File_Size'] ?? 0),
                            'uploaded_at'   => $frow['Uploaded_At'] ?? null,
                            'url'           => $docUrl,
                        ];
                    }
                } catch (\Throwable $docErr) {
                    log_message('debug', 'AlumniController::profile documents lookup skipped: {msg}', ['msg' => $docErr->getMessage()]);
                }
            }

            // Fetch real survey submission history & latest employment answers for this alumnus
            $surveyHistory = [];
            $employmentInfo = [
                'status'               => '',
                'company'              => '',
                'position'             => '',
                'industry'             => '',
                'location'             => '',
                'date_employed'        => '',
                'curriculum_alignment' => '',
                'source_survey'        => '',
                'submitted_at'         => null,
            ];
            $lookupEmail = strtolower(trim((string) ($currentUser['email'] ?? $alumniData['Email'] ?? '')));
            $lookupAccountId = trim((string) ($alumniData['alumni_id'] ?? $currentUser['account_id'] ?? ''));
            if ($lookupEmail !== '' || $lookupAccountId !== '') {
                try {
                    $db = \Config\Database::connect();
                    $respBuilder = $db->table('responses r')
                        ->select('r.id AS response_id, r.survey_id, r.submitted_at, r.review_status, s.title AS survey_title')
                        ->join('surveys s', 's.id = r.survey_id', 'left');

                    $respBuilder->groupStart();
                    if ($lookupEmail !== '') {
                        $respBuilder->where('LOWER(r.user_email)', $lookupEmail);
                    }
                    if ($lookupAccountId !== '') {
                        if ($lookupEmail !== '') {
                            $respBuilder->orWhere('r.user_id', $lookupAccountId);
                        } else {
                            $respBuilder->where('r.user_id', $lookupAccountId);
                        }
                    }
                    $respBuilder->groupEnd();

                    $respRows = $respBuilder
                        ->orderBy('r.submitted_at', 'DESC')
                        ->orderBy('r.id', 'DESC')
                        ->get()
                        ->getResultArray();

                    foreach ($respRows as $rrow) {
                        $surveyHistory[] = [
                            'response_id'   => (int) ($rrow['response_id'] ?? 0),
                            'survey_id'     => (int) ($rrow['survey_id'] ?? 0),
                            'title'         => (string) ($rrow['survey_title'] ?? 'Alumni Tracer Survey'),
                            'submitted_at'  => $rrow['submitted_at'] ?? null,
                            'review_status' => (string) ($rrow['review_status'] ?? 'completed'),
                        ];
                    }

                    if (! empty($respRows)) {
                        $latestRespId = (int) ($respRows[0]['response_id'] ?? 0);
                        $employmentInfo['source_survey'] = (string) ($respRows[0]['survey_title'] ?? '');
                        $employmentInfo['submitted_at'] = $respRows[0]['submitted_at'] ?? null;

                        if ($latestRespId > 0) {
                            $ansRows = $db->table('answers a')
                                ->select('q.question_text, q.analytics_key, a.answer_text, ch.choice_text')
                                ->join('questions q', 'q.id = a.question_id', 'left')
                                ->join('choices ch', 'ch.id = a.choice_id', 'left')
                                ->where('a.response_id', $latestRespId)
                                ->get()
                                ->getResultArray();

                            foreach ($ansRows as $arow) {
                                $qText = strtolower(trim((string) ($arow['question_text'] ?? '')));
                                $aKey  = strtolower(trim((string) ($arow['analytics_key'] ?? '')));
                                $val   = trim((string) ($arow['answer_text'] ?? ''));
                                if ($val === '') {
                                    $val = trim((string) ($arow['choice_text'] ?? ''));
                                }
                                if (($qText === '' && $aKey === '') || $val === '') {
                                    continue;
                                }
                                if ($employmentInfo['status'] === '' && ($aKey === 'employment_status' || str_contains($qText, 'employment status') || str_contains($qText, 'currently employed') || str_contains($qText, 'presently employed') || str_contains($qText, 'are you employed'))) {
                                    $lowerVal = strtolower($val);
                                    if ($lowerVal === 'yes') {
                                        $employmentInfo['status'] = 'Employed';
                                    } elseif ($lowerVal === 'no') {
                                        $employmentInfo['status'] = 'Unemployed';
                                    } else {
                                        $employmentInfo['status'] = $val;
                                    }
                                } elseif ($employmentInfo['company'] === '' && ($aKey === 'company' || str_contains($qText, 'company') || str_contains($qText, 'employer') || str_contains($qText, 'organization'))) {
                                    $employmentInfo['company'] = $val;
                                } elseif ($employmentInfo['position'] === '' && ($aKey === 'position' || str_contains($qText, 'position') || str_contains($qText, 'job title') || str_contains($qText, 'occupation') || str_contains($qText, 'designation'))) {
                                    $employmentInfo['position'] = $val;
                                } elseif ($employmentInfo['industry'] === '' && ($aKey === 'industry' || str_contains($qText, 'industry') || str_contains($qText, 'sector') || str_contains($qText, 'line of business'))) {
                                    $employmentInfo['industry'] = $val;
                                } elseif ($employmentInfo['location'] === '' && (str_contains($qText, 'work location') || str_contains($qText, 'place of work') || str_contains($qText, 'employment location'))) {
                                    $employmentInfo['location'] = $val;
                                } elseif ($employmentInfo['date_employed'] === '' && (str_contains($qText, 'date employed') || str_contains($qText, 'when did you start') || str_contains($qText, 'year employed'))) {
                                    $employmentInfo['date_employed'] = $val;
                                } elseif ($employmentInfo['curriculum_alignment'] === '' && (str_contains($qText, 'relevant') || str_contains($qText, 'related to your') || str_contains($qText, 'curriculum') || str_contains($qText, 'aligned'))) {
                                    $employmentInfo['curriculum_alignment'] = $val;
                                }
                            }
                        }
                    }
                } catch (\Throwable $histErr) {
                    log_message('error', 'AlumniController::profile survey history lookup failed: {msg}', ['msg' => $histErr->getMessage()]);
                }
            }

            // Compute actual profile completeness from real fields
            $addressFilled = trim((string) ($alumniData['Province'] ?? '')) !== ''
                || trim((string) ($alumniData['Municipality'] ?? '')) !== ''
                || trim((string) ($alumniData['Barangay'] ?? '')) !== '';
            $completionChecks = [
                'First Name'             => trim((string) ($currentUser['first_name'] ?? '')) !== '',
                'Last Name'              => trim((string) ($currentUser['last_name'] ?? '')) !== '',
                'Email Address'          => trim((string) ($currentUser['email'] ?? '')) !== '',
                'Contact Number'         => trim((string) ($alumniData['Contact_Number'] ?? '')) !== '',
                'Sex'                    => $sexVal !== '',
                'Birth Date'             => $validDob,
                'Address'                => $addressFilled,
                'Emergency Contact Name' => $emName !== '',
                'Emergency Contact No.'  => $emContact !== '',
                'Profile Picture'        => $hasProfilePicture,
            ];
            $completedCount = 0;
            $missingFields = [];
            foreach ($completionChecks as $label => $isDone) {
                if ($isDone) {
                    $completedCount++;
                } else {
                    $missingFields[] = $label;
                }
            }
            $totalChecks = count($completionChecks);
            $completionPct = $totalChecks > 0 ? (int) round(($completedCount / $totalChecks) * 100) : 0;

            $profileData = [
                'alumni_id'              => $alumniData['alumni_id'] ?? '',
                'firstName'              => $currentUser['first_name'] ?? '',
                'lastName'               => $currentUser['last_name'] ?? '',
                'suffix'                 => $suffixVal,
                'fullName'               => \App\Models\AlumniModel::formatFullName(
                    (string) ($currentUser['first_name'] ?? ''),
                    (string) ($currentUser['last_name'] ?? ''),
                    $suffixVal
                ),
                'email'                  => $currentUser['email'] ?? '',
                'graduationYear'         => $alumniData['GraduationYear'] ?? '',
                'campus'                 => $campusName,
                'college'                => $alumniData['College'] ?? '',
                'course'                 => $alumniData['Course'] ?? '',
                'status'                 => $statusVal,
                'province'               => $alumniData['Province'] ?? '',
                'municipality'           => $alumniData['Municipality'] ?? '',
                'barangay'               => $alumniData['Barangay'] ?? '',
                'contactNumber'          => $alumniData['Contact_Number'] ?? '',
                'sex'                    => $sexVal,
                'birth_month'            => $birthMonth,
                'birth_date'             => $birthDate,
                'birth_year'             => $birthYear,
                'emergency_contact'      => $emContact,
                'emergency_contact_name' => $emName,
                'created_at'             => $alumniData['created_at'] ?? null,
                'updated_at'             => $alumniData['updated_at'] ?? null,
                'profile_incomplete'     => ($sexVal === '' || ! $validDob || $emContact === '' || $emName === ''),
                'has_profile_picture'    => $hasProfilePicture,
                'profile_picture_url'    => $profilePictureUrl,
                'documents'              => $documents,
                'survey_history'         => $surveyHistory,
                'employment'             => $employmentInfo,
                'completion'             => [
                    'percentage'      => $completionPct,
                    'completed_count' => $completedCount,
                    'total_count'     => $totalChecks,
                    'missing_fields'  => $missingFields,
                ],
            ];

            return $this->response->setJSON([
                'success' => true,
                'profile' => $profileData,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Exception in profile method: ' . $e->getMessage());
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Internal server error.',
            ]);
        }
    }

    public function update(): ResponseInterface
    {
        try {
            if (! $this->isAlumniAuthorized()) {
                return $this->response->setStatusCode(401)->setJSON([
                    'success' => false,
                    'message' => 'Unauthorized. Only authenticated alumni can update their own profile.',
                ]);
            }

            $jsonData = $this->request->getJSON(true);
            if (! is_array($jsonData)) {
                $rawBody = trim((string) $this->request->getBody());
                $decoded = $rawBody !== '' ? json_decode($rawBody, true) : null;
                $jsonData = is_array($decoded) ? $decoded : null;
            }
            if (! is_array($jsonData)) {
                $postData = $this->request->getPost();
                $jsonData = is_array($postData) && $postData !== [] ? $postData : null;
            }

            if ($jsonData === null) {
                return $this->response->setStatusCode(400)->setJSON([
                    'success' => false,
                    'message' => 'Invalid JSON data provided.',
                ]);
            }

            $currentUser = session('auth_user');
            if (! is_array($currentUser) || empty($currentUser['email'])) {
                return $this->response->setStatusCode(401)->setJSON([
                    'success' => false,
                    'message' => 'No active session found.',
                ]);
            }

            $sessionEmail = (string) $currentUser['email'];
            $existingAlumni = $this->alumniModel->findByEmail($sessionEmail);
            if (! is_array($existingAlumni) && ! empty($currentUser['account_id'])) {
                $existingAlumni = $this->alumniModel->where('alumni_id', (string) $currentUser['account_id'])->first();
            }

            if (! is_array($existingAlumni) || empty($existingAlumni['id'])) {
                return $this->response->setStatusCode(404)->setJSON([
                    'success' => false,
                    'message' => 'Alumni profile record not found.',
                ]);
            }

            $email = strtolower(trim((string) ($jsonData['email'] ?? $sessionEmail)));
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Please provide a valid email address.',
                ]);
            }

            // Lock self-service email edits so login identity (alumni, user_accounts, Supabase Auth) stays synchronized.
            if (strcasecmp($email, $sessionEmail) !== 0) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => 'Changing your login email address requires administrator verification to keep your account secure.',
                ]);
            }
            $email = $sessionEmail;

            $alumniUpdate = [
                'updated_at' => date('Y-m-d H:i:s'),
            ];
            if (array_key_exists('contact_number', $jsonData)) {
                $contactNum = trim((string) ($jsonData['contact_number'] ?? ''));
                if ($contactNum !== '') {
                    $cleanedPhone = preg_replace('/[\s\-().]+/', '', $contactNum) ?? '';
                    if (strlen($cleanedPhone) > 20 || ! preg_match('/^(\+?[0-9]{7,16})$/', $cleanedPhone)) {
                        return $this->response->setStatusCode(422)->setJSON([
                            'success' => false,
                            'message' => 'Please enter a valid contact number.',
                        ]);
                    }
                    $alumniUpdate['Contact_Number'] = $contactNum;
                }
            }
            foreach (['province' => 'Province', 'municipality' => 'Municipality', 'barangay' => 'Barangay'] as $inKey => $colName) {
                if (array_key_exists($inKey, $jsonData)) {
                    $addrVal = trim((string) ($jsonData[$inKey] ?? ''));
                    if ($addrVal !== '') {
                        if (mb_strlen($addrVal) > 100) {
                            return $this->response->setStatusCode(422)->setJSON([
                                'success' => false,
                                'message' => ucfirst($inKey) . ' must be 100 characters or fewer.',
                            ]);
                        }
                        $alumniUpdate[$colName] = \App\Services\TextStandardizer::toTitleCase($addrVal, true);
                    }
                }
            }
            $resolvedSuffix = trim((string) ($existingAlumni['suffix'] ?? ''));
            if (array_key_exists('suffix', $jsonData)) {
                $suffixCheck = \App\Models\AlumniModel::normalizeSuffix(
                    (string) ($jsonData['suffix'] ?? ''),
                    isset($jsonData['custom_suffix']) ? (string) $jsonData['custom_suffix'] : null
                );
                if (! $suffixCheck['ok']) {
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false,
                        'message' => (string) ($suffixCheck['error'] ?? 'Invalid suffix.'),
                    ]);
                }
                $resolvedSuffix = (string) ($suffixCheck['value'] ?? '');
                if (\App\Models\AlumniModel::hasSuffixColumn()) {
                    $alumniUpdate['suffix'] = $suffixCheck['value'];
                }
            }

            // Validate and merge personal & emergency contact fields if any were submitted
            $personalKeys = ['sex', 'birth_month', 'birth_date', 'birth_year', 'emergency_contact', 'emergency_contact_name'];
            $hasPersonalSubmission = false;
            foreach ($personalKeys as $key) {
                if (array_key_exists($key, $jsonData)) {
                    $hasPersonalSubmission = true;
                    break;
                }
            }

            if ($hasPersonalSubmission) {
                $validation = $this->validatePersonalEmergencyFields($jsonData, $existingAlumni, false);
                if (($validation['valid'] ?? false) !== true) {
                    return $this->response->setStatusCode(422)->setJSON([
                        'success' => false,
                        'message' => (string) ($validation['message'] ?? 'Invalid personal or emergency contact details.'),
                    ]);
                }
                $alumniUpdate = array_merge($alumniUpdate, $validation['fields']);
            }

            $currentFirstName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($currentUser['first_name'] ?? ($existingAlumni['FirstName'] ?? '')));
            $currentLastName = \App\Services\TextStandardizer::toAlumniSurname((string) ($currentUser['last_name'] ?? ($existingAlumni['LastName'] ?? '')));

            if (strcasecmp($email, $sessionEmail) !== 0) {
                $this->userAccountModel->builder()->where('Email', $sessionEmail)->update([
                    'Email' => $email,
                ]);
            }

            // Always update strictly by the session-verified alumni DB primary key (never trust client-sent IDs)
            $this->alumniModel->builder()
                ->where('id', (int) $existingAlumni['id'])
                ->update($alumniUpdate);

            $formattedFullName = \App\Models\AlumniModel::formatFullName($currentFirstName, $currentLastName, $resolvedSuffix);
            session()->set('auth_user', array_merge($currentUser, [
                'first_name' => $currentFirstName,
                'last_name'  => $currentLastName,
                'suffix'     => $resolvedSuffix,
                'email'      => $email,
                'name'       => $formattedFullName,
            ]));

            $fullActorName = $formattedFullName ?: 'Alumni User';
            $profileDiff = \App\Models\Activity_Model::buildDiff(
                $existingAlumni,
                $alumniUpdate,
                ['Contact_Number', 'Province', 'Municipality', 'Barangay', 'suffix', 'sex']
            );
            $updatedFieldNames = array_values(array_diff(array_keys($alumniUpdate), ['updated_at']));
            \App\Models\Activity_Model::record(
                'Updated Profile',
                'profile',
                "{$fullActorName} updated their personal and contact profile information.",
                [
                    'affected_record_id' => (string) ($existingAlumni['alumni_id'] ?? $existingAlumni['id'] ?? ''),
                    'college_id'         => (int) ($existingAlumni['College_ID'] ?? 0) ?: null,
                    'department_id'      => (int) ($existingAlumni['Department_ID'] ?? 0) ?: null,
                    'updated_fields'     => $updatedFieldNames,
                    'before'             => $profileDiff['before'],
                    'after'              => $profileDiff['after'],
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Profile updated successfully.',
                'user'    => [
                    'first_name' => $currentFirstName,
                    'last_name'  => $currentLastName,
                    'suffix'     => $resolvedSuffix,
                    'full_name'  => $formattedFullName,
                    'email'      => $email,
                    'name'       => trim($currentFirstName . ' ' . $currentLastName),
                ],
                'personal' => [
                    'sex'                    => $alumniUpdate['sex'] ?? ($existingAlumni['sex'] ?? ''),
                    'birth_month'            => $alumniUpdate['birth_month'] ?? ($existingAlumni['birth_month'] ?? null),
                    'birth_date'             => $alumniUpdate['birth_date'] ?? ($existingAlumni['birth_date'] ?? null),
                    'birth_year'             => $alumniUpdate['birth_year'] ?? ($existingAlumni['birth_year'] ?? null),
                    'emergency_contact'      => $alumniUpdate['emergency_contact'] ?? ($existingAlumni['emergency_contact'] ?? ''),
                    'emergency_contact_name' => $alumniUpdate['emergency_contact_name'] ?? ($existingAlumni['emergency_contact_name'] ?? ''),
                ],
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'AlumniController::update failed: {msg}', ['msg' => $e->getMessage()]);
            \App\Models\Activity_Model::record(
                'Updated Profile',
                'alumni',
                'Alumni profile update failed due to a server error.',
                ['status' => 'failed'],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to update profile right now. Please try again.',
            ]);
        }
    }

    /**
     * Save required personal and emergency contact details for the authenticated alumni
     * right after login (profile-completion step).
     */
    public function completePersonalInfo(): ResponseInterface
    {
        try {
            if (! $this->isAlumniAuthorized()) {
                return $this->response->setStatusCode(401)->setJSON([
                    'success' => false,
                    'message' => 'Unauthorized. Please log in as an alumni account.',
                ]);
            }

            $input = $this->request->getJSON(true);
            if (! is_array($input)) {
                $input = $this->request->getPost();
            }
            if (! is_array($input)) {
                return $this->response->setStatusCode(400)->setJSON([
                    'success' => false,
                    'message' => 'Invalid request payload.',
                ]);
            }

            $currentUser = session('auth_user');
            $sessionEmail = trim((string) ($currentUser['email'] ?? ''));
            $existingAlumni = $sessionEmail !== '' ? $this->alumniModel->findByEmail($sessionEmail) : null;
            if (! is_array($existingAlumni) && ! empty($currentUser['account_id'])) {
                $existingAlumni = $this->alumniModel->where('alumni_id', (string) $currentUser['account_id'])->first();
            }

            if (! is_array($existingAlumni) || empty($existingAlumni['id'])) {
                return $this->response->setStatusCode(404)->setJSON([
                    'success' => false,
                    'message' => 'Your alumni record could not be found. Please contact the administrator.',
                ]);
            }

            $validation = $this->validatePersonalEmergencyFields($input, $existingAlumni, true);
            if (($validation['valid'] ?? false) !== true) {
                return $this->response->setStatusCode(422)->setJSON([
                    'success' => false,
                    'message' => (string) ($validation['message'] ?? 'Please complete all required personal information fields.'),
                ]);
            }

            // Update existing authenticated alumni row only (never create a new record or trust client IDs)
            $this->alumniModel->builder()
                ->where('id', (int) $existingAlumni['id'])
                ->update($validation['fields']);

            $actorName = trim((string) ($currentUser['name'] ?? (($existingAlumni['FirstName'] ?? '') . ' ' . ($existingAlumni['LastName'] ?? '')))) ?: 'Alumni User';
            \App\Models\Activity_Model::record(
                'Completed Personal Information',
                'profile',
                "{$actorName} completed required personal and emergency contact information.",
                [
                    'affected_record_id' => (string) ($existingAlumni['alumni_id'] ?? $existingAlumni['id']),
                    'college_id'         => (int) ($existingAlumni['College_ID'] ?? 0) ?: null,
                    'department_id'      => (int) ($existingAlumni['Department_ID'] ?? 0) ?: null,
                    'updated_fields'     => array_keys($validation['fields']),
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response->setJSON([
                'success'  => true,
                'message'  => 'Personal information saved successfully.',
                'redirect' => base_url('alumni/Main.html'),
                'personal' => $validation['fields'],
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'AlumniController::completePersonalInfo failed: {msg}', ['msg' => $e->getMessage()]);
            \App\Models\Activity_Model::record(
                'Completed Personal Information',
                'profile',
                'Failed to save alumni personal information due to a server error.',
                [
                    'error_message' => $e->getMessage(),
                    'status'        => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to save personal information right now. Please try again.',
            ]);
        }
    }

    /**
     * Validates Sex, Birth Month/Date/Year (including leap years & no future dates),
     * Emergency Contact Name, and Emergency Contact Number (PH 09/+639 & international).
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $existing
     * @return array{valid: bool, message?: string, fields?: array<string, mixed>}
     */
    private function validatePersonalEmergencyFields(array $input, array $existing = [], bool $requireAll = true): array
    {
        $fields = [];

        // 1. Sex
        $hasSex = array_key_exists('sex', $input);
        $rawSex = $hasSex ? trim((string) ($input['sex'] ?? '')) : trim((string) ($existing['sex'] ?? ''));
        if ($requireAll || ($hasSex && $rawSex !== '')) {
            $sexMap = [
                'male'   => 'Male',
                'female' => 'Female',
            ];
            $normalizedSex = $sexMap[strtolower($rawSex)] ?? null;
            if ($normalizedSex === null) {
                return [
                    'valid'   => false,
                    'message' => 'Please select a valid Sex option (Male or Female).',
                ];
            }
            $fields['sex'] = $normalizedSex;
        }

        // 2. Birth Month, Birth Date, Birth Year (optional on general profile edits until Digital ID is requested)
        $hasBirthPart = array_key_exists('birth_month', $input)
            || array_key_exists('birth_date', $input)
            || array_key_exists('birth_year', $input);
        $inMonth = array_key_exists('birth_month', $input) ? trim((string) ($input['birth_month'] ?? '')) : '';
        $inDate = array_key_exists('birth_date', $input) ? trim((string) ($input['birth_date'] ?? '')) : '';
        $inYear = array_key_exists('birth_year', $input) ? trim((string) ($input['birth_year'] ?? '')) : '';
        $anyBirthSubmitted = ($inMonth !== '' && $inMonth !== '0')
            || ($inDate !== '' && $inDate !== '0')
            || ($inYear !== '' && $inYear !== '0');

        if ($requireAll || ($hasBirthPart && $anyBirthSubmitted)) {
            $rawMonth = array_key_exists('birth_month', $input) ? $input['birth_month'] : ($existing['birth_month'] ?? null);
            $rawDate = array_key_exists('birth_date', $input) ? $input['birth_date'] : ($existing['birth_date'] ?? null);
            $rawYear = array_key_exists('birth_year', $input) ? $input['birth_year'] : ($existing['birth_year'] ?? null);

            if (
                $rawMonth === null || $rawMonth === ''
                || $rawDate === null || $rawDate === ''
                || $rawYear === null || $rawYear === ''
                || ! ctype_digit((string) $rawMonth)
                || ! ctype_digit((string) $rawDate)
                || ! ctype_digit((string) $rawYear)
            ) {
                return [
                    'valid'   => false,
                    'message' => 'Please select a complete Birth Month, Birth Date, and Birth Year.',
                ];
            }

            $month = (int) $rawMonth;
            $day = (int) $rawDate;
            $year = (int) $rawYear;
            $currentYear = (int) date('Y');

            if ($month < 1 || $month > 12) {
                return [
                    'valid'   => false,
                    'message' => 'Birth Month must be between January (1) and December (12).',
                ];
            }

            if ($year < 1920 || $year > $currentYear) {
                return [
                    'valid'   => false,
                    'message' => "Birth Year must be between 1920 and {$currentYear}.",
                ];
            }

            if (! checkdate($month, $day, $year)) {
                return [
                    'valid'   => false,
                    'message' => 'The selected birthdate is not a valid calendar date.',
                ];
            }

            $dobIso = sprintf('%04d-%02d-%02d', $year, $month, $day);
            if ($dobIso > date('Y-m-d')) {
                return [
                    'valid'   => false,
                    'message' => 'Birthdate cannot be in the future.',
                ];
            }

            $fields['birth_month'] = $month;
            $fields['birth_date'] = $day;
            $fields['birth_year'] = $year;
        }

        // 3. Emergency Contact Name (optional until Digital ID is requested)
        $hasEmName = array_key_exists('emergency_contact_name', $input);
        $rawEmName = $hasEmName
            ? trim((string) ($input['emergency_contact_name'] ?? ''))
            : trim((string) ($existing['emergency_contact_name'] ?? ''));

        if ($requireAll || ($hasEmName && $rawEmName !== '')) {
            if ($rawEmName === '') {
                return [
                    'valid'   => false,
                    'message' => 'Please enter a valid Emergency Contact Name.',
                ];
            }
            if (mb_strlen($rawEmName) > 30) {
                return [
                    'valid'   => false,
                    'message' => 'Emergency Contact Name must be 30 characters or fewer.',
                ];
            }
            $fields['emergency_contact_name'] = \App\Services\TextStandardizer::toPersonTitleCase($rawEmName);
        }

        // 4. Emergency Contact Number (optional until Digital ID is requested; strictly 11-digit PH format when provided)
        $hasEmContact = array_key_exists('emergency_contact', $input);
        $rawEmContact = $hasEmContact
            ? trim((string) ($input['emergency_contact'] ?? ''))
            : trim((string) ($existing['emergency_contact'] ?? ''));

        if ($requireAll || ($hasEmContact && $rawEmContact !== '')) {
            if (! preg_match('/^09\d{9}$/', $rawEmContact)) {
                return [
                    'valid'   => false,
                    'message' => 'Emergency Contact Number must be exactly 11 digits starting with 09 (numbers only, e.g., 09171234567).',
                ];
            }

            $fields['emergency_contact'] = $rawEmContact;
        }

        return [
            'valid'  => true,
            'fields' => $fields,
        ];
    }

    private function isAlumniAuthorized(): bool
    {
        $user = session('auth_user');
        if (!$user) {
            return false;
        }

        $role = strtolower((string) ($user['role'] ?? ''));
        return $role === 'alumni';
    }

    public function profilePage(): ResponseInterface
    {
        if (! $this->isAlumniAuthorized()) {
            return redirect()->to(base_url('/'));
        }

        return $this->response
            ->setContentType('text/html', 'UTF-8')
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->setHeader('Pragma', 'no-cache')
            ->setBody(view('HTML/Alumni/Profile.html'));
    }

    // ── Profile Picture Upload ────────────────────────────────────────────────

    public function uploadProfilePicture(): ResponseInterface
    {
        if (! $this->isAlumniAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $file = $this->request->getFile('profile_picture');

        if (! $file || ! $file->isValid() || $file->hasMoved()) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please select a valid image file.',
            ]);
        }

        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        if (! in_array($file->getMimeType(), $allowedMimes, true)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Only JPG, PNG, WEBP, and GIF images are allowed.',
            ]);
        }

        $maxBytes = 5 * 1024 * 1024; // 5 MB
        if ($file->getSize() > $maxBytes) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'File size must not exceed 5 MB.',
            ]);
        }

        $currentUser = session('auth_user');
        $alumniData  = $this->alumniModel->findByEmail((string) ($currentUser['email'] ?? ''));

        if (! is_array($alumniData)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Alumni record not found.',
            ]);
        }

        $alumniDbId = (int) ($alumniData['id'] ?? 0);

        $storedName   = $file->getRandomName();
        $originalName = $file->getClientName();
        $mimeType     = $file->getMimeType();
        $fileSize     = $file->getSize();

        if ($this->storage->isConfigured()) {
            $uploadedRef = $this->storage->uploadUploadedFile($file, 'profile_pictures/' . $storedName, false, true);
            if ($uploadedRef === null) {
                return $this->response->setStatusCode(500)->setJSON([
                    'success' => false,
                    'message' => 'Unable to upload profile picture to Supabase Storage. Please try again.',
                ]);
            }
            $storedPath = $uploadedRef;
        } else {
            $uploadDir = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . 'profile_pictures';
            if (! is_dir($uploadDir)) {
                mkdir($uploadDir, 0750, true);
            }
            $file->move($uploadDir, $storedName);
            $storedPath = 'uploads/profile_pictures/' . $storedName;
        }

        // Delete previous profile picture file (if any)
        $previous = $this->alumniFilesModel->getActiveProfilePicture($alumniDbId);
        if (is_array($previous) && ! empty($previous['File_Path'])) {
            $oldPath = (string) $previous['File_Path'];
            if ($this->storage->isSupabaseReference($oldPath)) {
                $this->storage->deleteReference($oldPath);
            } else {
                $oldFile = $this->storage->resolveSafeLocalPath(WRITEPATH . 'uploads', $oldPath);
                if ($oldFile !== null && is_file($oldFile)) {
                    @unlink($oldFile);
                }
            }
            if (! empty($previous['File_ID'])) {
                $this->alumniFilesModel->delete((int) $previous['File_ID']);
            }
        }

        // Insert metadata row
        $this->alumniFilesModel->insert([
            'Alumni_ID'     => $alumniDbId,
            'File_Type'     => 'profile_picture',
            'Original_Name' => $originalName,
            'Stored_Name'   => $storedName,
            'File_Path'     => $storedPath,
            'Mime_Type'     => $mimeType,
            'File_Size'     => $fileSize,
        ]);

        $responseUrl = base_url('alumni/profile-picture');

        $actorName = trim((string) (session('auth_user.name') ?? 'Alumni User'));
        \App\Models\Activity_Model::record(
            'Uploaded Profile Picture',
            'alumni',
            "{$actorName} uploaded a new profile picture.",
            [
                'affected_record_id' => (string) $alumniDbId,
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setStatusCode(201)->setJSON([
            'success'             => true,
            'message'             => 'Profile picture uploaded successfully.',
            'profile_picture_url' => $responseUrl,
        ]);
    }

    public function serveProfilePicture(): ResponseInterface
    {
        if (! $this->isAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        // Resolve alumni DB id: from query param or own session
        $requestedId = (int) ($this->request->getGet('alumni_id') ?? 0);

        if ($requestedId > 0) {
            $currentRole = normalize_role((string) (session('auth_user.role') ?? ''));
            if ($currentRole === 'alumni') {
                $ownAlumni = $this->alumniModel->findByEmail((string) (session('auth_user.email') ?? ''));
                if ((int) ($ownAlumni['id'] ?? 0) !== $requestedId) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'Forbidden.',
                    ]);
                }
            } elseif (! is_developer_role($currentRole)) {
                $scopeService = new \App\Services\AssignmentScopeService();
                $scope = $scopeService->resolveCurrentUserScope();
                if (! $scopeService->isAdminOrGlobalScope($scope)) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'Forbidden.',
                    ]);
                }
                if ($scopeService->isOrgScoped($scope)) {
                    $targetAlumni = $this->alumniModel->find($requestedId);
                    if (! is_array($targetAlumni) || ! $scopeService->isAlumniInScope($targetAlumni, $scope)) {
                        return $this->response->setStatusCode(403)->setJSON([
                            'success' => false,
                            'message' => 'Forbidden.',
                        ]);
                    }
                }
            }
            $alumniDbId = $requestedId;
        } else {
            $currentUser = session('auth_user');
            $alumniData  = $this->alumniModel->findByEmail((string) ($currentUser['email'] ?? ''));
            $alumniDbId  = (int) ($alumniData['id'] ?? 0);
        }

        if ($alumniDbId <= 0) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Profile picture not found.',
            ]);
        }

        $row = $this->alumniFilesModel->getActiveProfilePicture($alumniDbId);
        if (! is_array($row)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Profile picture not found.',
            ]);
        }

        $storedPath = (string) ($row['File_Path'] ?? '');
        $currentRoleForAudit = normalize_role((string) (session('auth_user.role') ?? ''));
        if ($requestedId > 0 && $currentRoleForAudit !== 'alumni') {
            \App\Models\Activity_Model::record(
                'Accessed Alumni Profile Picture',
                'privacy_audit',
                "Accessed private profile picture for alumni record #{$alumniDbId}.",
                [
                    'affected_record_id' => (string) $alumniDbId,
                    'status'             => 'success',
                ],
                $this->request
            );
        }

        if ($this->storage->isSupabaseReference($storedPath)) {
            $downloaded = $this->storage->downloadObject($storedPath);
            if (is_array($downloaded) && $downloaded['body'] !== '') {
                $mimeType = (string) ($row['Mime_Type'] ?? $downloaded['contentType'] ?? 'image/jpeg');
                return $this->response
                    ->setHeader('Content-Type', $mimeType)
                    ->setHeader('Cache-Control', 'private, no-store, max-age=0')
                    ->setHeader('X-Content-Type-Options', 'nosniff')
                    ->setHeader('Content-Disposition', 'inline')
                    ->setBody($downloaded['body']);
            }
            $signedUrl = $this->storage->createSignedUrl($storedPath, 120);
            if ($signedUrl !== null) {
                return $this->response
                    ->setHeader('Cache-Control', 'private, no-store')
                    ->redirect($signedUrl);
            }
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Profile picture file is unavailable.',
            ]);
        }

        $filePath = $this->storage->resolveSafeLocalPath(WRITEPATH . 'uploads', $storedPath);
        if ($filePath === null || ! is_file($filePath)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Profile picture file is missing.',
            ]);
        }

        $mimeType = (string) ($row['Mime_Type'] ?? 'image/jpeg');

        return $this->response
            ->setHeader('Content-Type', $mimeType)
            ->setHeader('Cache-Control', 'private, no-store, max-age=0')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Content-Disposition', 'inline')
            ->setBody((string) file_get_contents($filePath));
    }

    // ── Dedicated Alumni ID Card Picture Upload (Supabase folder: AlumniCardPicture/) ──

    public function uploadAlumniIdPicture(): ResponseInterface
    {
        if (! $this->isAlumniAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $file = $this->request->getFile('alumni_id_picture');

        if (! $file || ! $file->isValid() || $file->hasMoved()) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please select a valid image file for your Alumni ID.',
            ]);
        }

        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp'];
        if (! in_array($file->getMimeType(), $allowedMimes, true)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Only JPG, PNG, and WEBP images are allowed for your Alumni ID photo.',
            ]);
        }

        $maxBytes = 5 * 1024 * 1024; // 5 MB
        if ($file->getSize() > $maxBytes) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'File size must not exceed 5 MB.',
            ]);
        }

        // Run local resolution/aspect checks + Gemini Vision formal ID photo verification
        $validator = new \App\Services\AlumniIdPhotoValidatorService();
        $photoCheck = $validator->validate($file);
        if (($photoCheck['approved'] ?? false) !== true) {
            return $this->response->setStatusCode(422)->setJSON([
                'success'    => false,
                'ai_checked' => (bool) ($photoCheck['ai_checked'] ?? false),
                'message'    => (string) ($photoCheck['message'] ?? 'This photo does not meet the formal Alumni ID requirements.'),
                'issues'     => $photoCheck['issues'] ?? [],
            ]);
        }

        $currentUser = session('auth_user');
        $alumniData  = $this->alumniModel->findByEmail((string) ($currentUser['email'] ?? ''));

        if (! is_array($alumniData)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Alumni record not found.',
            ]);
        }

        $alumniDbId = (int) ($alumniData['id'] ?? 0);

        // Auto-detect person's face and center/crop into standard Alumni ID portrait framing (600x625)
        $centeredPhoto = $validator->autoCenterIdPhoto($file, $photoCheck['face_box'] ?? null, 600, 625);

        $originalName = $file->getClientName();
        if (is_array($centeredPhoto) && ! empty($centeredPhoto['bytes'])) {
            $storedName = pathinfo($file->getRandomName(), PATHINFO_FILENAME) . '.' . $centeredPhoto['ext'];
            $mimeType   = $centeredPhoto['mime'];
            $fileSize   = (int) $centeredPhoto['size'];

            if ($this->storage->isConfigured()) {
                $uploadedRef = $this->storage->uploadBinary(
                    $centeredPhoto['bytes'],
                    'AlumniCardPicture/' . $storedName,
                    $mimeType,
                    false,
                    true
                );
                if ($uploadedRef === null) {
                    return $this->response->setStatusCode(500)->setJSON([
                        'success' => false,
                        'message' => 'Unable to upload Alumni ID photo to Supabase Storage. Please try again.',
                    ]);
                }
                $storedPath = $uploadedRef;
            } else {
                $uploadDir = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . 'AlumniCardPicture';
                if (! is_dir($uploadDir)) {
                    mkdir($uploadDir, 0750, true);
                }
                file_put_contents($uploadDir . DIRECTORY_SEPARATOR . $storedName, $centeredPhoto['bytes']);
                $storedPath = 'uploads/AlumniCardPicture/' . $storedName;
            }
        } else {
            $storedName = $file->getRandomName();
            $mimeType   = $file->getMimeType();
            $fileSize   = $file->getSize();

            if ($this->storage->isConfigured()) {
                // Upload into the dedicated AlumniCardPicture folder inside the private Supabase bucket
                $uploadedRef = $this->storage->uploadUploadedFile($file, 'AlumniCardPicture/' . $storedName, false, true);
                if ($uploadedRef === null) {
                    return $this->response->setStatusCode(500)->setJSON([
                        'success' => false,
                        'message' => 'Unable to upload Alumni ID photo to Supabase Storage. Please try again.',
                    ]);
                }
                $storedPath = $uploadedRef;
            } else {
                $uploadDir = WRITEPATH . 'uploads' . DIRECTORY_SEPARATOR . 'AlumniCardPicture';
                if (! is_dir($uploadDir)) {
                    mkdir($uploadDir, 0750, true);
                }
                $file->move($uploadDir, $storedName);
                $storedPath = 'uploads/AlumniCardPicture/' . $storedName;
            }
        }

        // Delete ONLY previous Alumni ID card photo (never touches regular profile_picture)
        $previous = $this->alumniFilesModel->getActiveAlumniIdPhoto($alumniDbId);
        if (is_array($previous) && ! empty($previous['File_Path'])) {
            $oldPath = (string) $previous['File_Path'];
            if ($this->storage->isSupabaseReference($oldPath)) {
                $this->storage->deleteReference($oldPath);
            } else {
                $oldFile = $this->storage->resolveSafeLocalPath(WRITEPATH . 'uploads', $oldPath);
                if ($oldFile !== null && is_file($oldFile)) {
                    @unlink($oldFile);
                }
            }
            $this->alumniFilesModel->delete($previous['File_ID']);
        }

        $this->alumniFilesModel->insert([
            'Alumni_ID'     => $alumniDbId,
            'File_Type'     => 'alumni_id_photo',
            'Original_Name' => $originalName,
            'Stored_Name'   => $storedName,
            'File_Path'     => $storedPath,
            'Mime_Type'     => $mimeType,
            'File_Size'     => $fileSize,
        ]);

        $publicUrl = base_url('alumni/id-picture');

        $actorName = \App\Models\AlumniModel::formatFullName(
            (string) ($alumniData['FirstName'] ?? ''),
            (string) ($alumniData['LastName'] ?? ''),
            (string) ($alumniData['suffix'] ?? '')
        ) ?: 'Alumni User';

        \App\Models\Activity_Model::record(
            'Uploaded Alumni ID Photo',
            'digital_alumni_id',
            "{$actorName} uploaded a professional photo for their Digital Alumni ID.",
            [
                'affected_record_id' => (string) ($alumniData['alumni_id'] ?? $alumniDbId),
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success'               => true,
            'ai_checked'            => (bool) ($photoCheck['ai_checked'] ?? false),
            'message'               => (string) ($photoCheck['message'] ?? 'Alumni ID photo uploaded successfully.'),
            'alumni_id_picture_url' => $publicUrl,
        ]);
    }

    public function serveAlumniIdPicture(): ResponseInterface
    {
        if (! $this->isAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        helper('role');

        $currentUser = session('auth_user');
        $role = normalize_role((string) ($currentUser['role'] ?? ''));
        $requestedAlumniId = (int) ($this->request->getGet('alumni_id') ?? 0);

        $alumniDbId = 0;
        if ($role === 'alumni') {
            $alumniData = $this->alumniModel->findByEmail((string) ($currentUser['email'] ?? ''));
            $alumniDbId = is_array($alumniData) ? (int) ($alumniData['id'] ?? 0) : 0;
            if ($requestedAlumniId > 0 && $requestedAlumniId !== $alumniDbId) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Forbidden.',
                ]);
            }
        } elseif ($requestedAlumniId > 0) {
            $scopeService = new \App\Services\AssignmentScopeService();
            $scope = $scopeService->resolveCurrentUserScope();
            if (! $scopeService->isAdminOrGlobalScope($scope)) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Forbidden.',
                ]);
            }
            if ($scopeService->isOrgScoped($scope)) {
                $targetAlumni = $this->alumniModel->find($requestedAlumniId);
                if (! is_array($targetAlumni) || ! $scopeService->isAlumniInScope($targetAlumni, $scope)) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'Forbidden.',
                    ]);
                }
            }
            $alumniDbId = $requestedAlumniId;
        }

        if ($alumniDbId <= 0) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Alumni ID photo not found.',
            ]);
        }

        $row = $this->alumniFilesModel->getActiveAlumniIdPhoto($alumniDbId);
        if (! is_array($row) || empty($row['File_Path'])) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Alumni ID photo not found.',
            ]);
        }

        $storedPath = (string) $row['File_Path'];
        if ($role !== 'alumni') {
            \App\Models\Activity_Model::record(
                'Accessed Alumni ID Photo',
                'privacy_audit',
                "Accessed private Digital Alumni ID photo for alumni record #{$alumniDbId}.",
                [
                    'affected_record_id' => (string) $alumniDbId,
                    'status'             => 'success',
                ],
                $this->request
            );
        }

        if ($this->storage->isSupabaseReference($storedPath)) {
            $downloaded = $this->storage->downloadObject($storedPath);
            if (is_array($downloaded) && $downloaded['body'] !== '') {
                $mimeType = (string) ($row['Mime_Type'] ?? $downloaded['contentType'] ?? 'image/jpeg');
                return $this->response
                    ->setHeader('Content-Type', $mimeType)
                    ->setHeader('Cache-Control', 'private, no-store, max-age=0')
                    ->setHeader('X-Content-Type-Options', 'nosniff')
                    ->setHeader('Content-Disposition', 'inline')
                    ->setBody($downloaded['body']);
            }
            $signedUrl = $this->storage->createSignedUrl($storedPath, 120);
            if ($signedUrl !== null) {
                return $this->response
                    ->setHeader('Cache-Control', 'private, no-store')
                    ->redirect($signedUrl);
            }
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Alumni ID photo file is unavailable.',
            ]);
        }

        $filePath = $this->storage->resolveSafeLocalPath(WRITEPATH . 'uploads', $storedPath);
        if ($filePath === null || ! is_file($filePath)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Alumni ID photo file is missing.',
            ]);
        }

        $mimeType = (string) ($row['Mime_Type'] ?? 'image/jpeg');

        return $this->response
            ->setHeader('Content-Type', $mimeType)
            ->setHeader('Cache-Control', 'private, no-store, max-age=0')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Content-Disposition', 'inline')
            ->setBody((string) file_get_contents($filePath));
    }

    public function serveEmploymentProof(): ResponseInterface
    {
        if (! $this->isAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        helper('role');
        $currentUser = session('auth_user');
        $role = normalize_role((string) ($currentUser['role'] ?? ''));
        $requestedAlumniId = (int) ($this->request->getGet('alumni_id') ?? 0);

        $alumniDbId = 0;
        if ($role === 'alumni') {
            $ownAlumni = $this->alumniModel->findByEmail((string) ($currentUser['email'] ?? ''));
            $alumniDbId = is_array($ownAlumni) ? (int) ($ownAlumni['id'] ?? 0) : 0;
            if ($requestedAlumniId > 0 && $requestedAlumniId !== $alumniDbId) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Forbidden.',
                ]);
            }
        } elseif ($requestedAlumniId > 0) {
            $scopeService = new \App\Services\AssignmentScopeService();
            $scope = $scopeService->resolveCurrentUserScope();
            if (! $scopeService->isAdminOrGlobalScope($scope)) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Forbidden.',
                ]);
            }
            if ($scopeService->isOrgScoped($scope)) {
                $targetAlumni = $this->alumniModel->find($requestedAlumniId);
                if (! is_array($targetAlumni) || ! $scopeService->isAlumniInScope($targetAlumni, $scope)) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'Forbidden.',
                    ]);
                }
            }
            $alumniDbId = $requestedAlumniId;
        }

        if ($alumniDbId <= 0) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Proof of employment not found.',
            ]);
        }

        $row = $this->alumniFilesModel->getActiveEmploymentProof($alumniDbId);
        if (! is_array($row) || empty($row['File_Path'])) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Proof of employment not found.',
            ]);
        }

        if ($role !== 'alumni') {
            \App\Models\Activity_Model::record(
                'Accessed Proof of Employment',
                'privacy_audit',
                "Accessed private proof of employment for alumni record #{$alumniDbId}.",
                [
                    'affected_record_id' => (string) $alumniDbId,
                    'status'             => 'success',
                ],
                $this->request
            );
        }

        $storedPath = (string) $row['File_Path'];
        $mimeType = (string) ($row['Mime_Type'] ?? 'application/octet-stream');

        if ($this->storage->isSupabaseReference($storedPath)) {
            $downloaded = $this->storage->downloadObject($storedPath);
            if (is_array($downloaded) && $downloaded['body'] !== '') {
                $effectiveMime = $mimeType !== '' ? $mimeType : $downloaded['contentType'];
                $disposition = str_contains(strtolower($effectiveMime), 'pdf') ? 'attachment' : 'inline';
                $resp = $this->response
                    ->setHeader('Content-Type', $effectiveMime)
                    ->setHeader('Cache-Control', 'private, no-store, max-age=0')
                    ->setHeader('X-Content-Type-Options', 'nosniff')
                    ->setHeader('Content-Disposition', $disposition . '; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($row['Original_Name'] ?? 'employment_proof')) . '"');
                if ($disposition === 'attachment') {
                    $resp->setHeader('Content-Security-Policy', 'sandbox');
                }
                return $resp->setBody($downloaded['body']);
            }
            $signedUrl = $this->storage->createSignedUrl($storedPath, 120);
            if ($signedUrl !== null) {
                return $this->response
                    ->setHeader('Cache-Control', 'private, no-store')
                    ->redirect($signedUrl);
            }
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Proof of employment file is unavailable.',
            ]);
        }

        $filePath = $this->storage->resolveSafeLocalPath(WRITEPATH . 'uploads', $storedPath);
        if ($filePath === null || ! is_file($filePath)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Proof of employment file is missing.',
            ]);
        }

        $disposition = str_contains(strtolower($mimeType), 'pdf') ? 'attachment' : 'inline';
        $resp = $this->response
            ->setHeader('Content-Type', $mimeType)
            ->setHeader('Cache-Control', 'private, no-store, max-age=0')
            ->setHeader('X-Content-Type-Options', 'nosniff')
            ->setHeader('Content-Disposition', $disposition . '; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($row['Original_Name'] ?? 'employment_proof')) . '"');
        if ($disposition === 'attachment') {
            $resp->setHeader('Content-Security-Policy', 'sandbox');
        }

        return $resp->setBody((string) file_get_contents($filePath));
    }

    /**
     * Head Admin ONLY: Return campus-scoped alumni Digital ID data (Front & Back).
     */
    public function digitalId(int $alumniDbId): ResponseInterface
    {
        $resolved = $this->resolveHeadAdminDigitalIdData($alumniDbId);
        if (($resolved['success'] ?? false) !== true) {
            $status = (int) ($resolved['status'] ?? 403);
            if ($status === 403) {
                \App\Models\Activity_Model::recordSecurity(
                    'Blocked Digital ID Access',
                    'digital_id',
                    (string) ($resolved['message'] ?? 'Forbidden access to alumni Digital ID.'),
                    ['affected_record_id' => (string) $alumniDbId],
                    $this->request
                );
            }
            return $this->response
                ->setStatusCode($status)
                ->setJSON([
                    'success' => false,
                    'message' => (string) ($resolved['message'] ?? 'Forbidden.'),
                ]);
        }

        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        $alumniLabel = (string) ($resolved['data']['full_name'] ?? ('Alumni #' . $alumniDbId));
        \App\Models\Activity_Model::record(
            'Viewed Alumni Digital ID',
            'digital_id',
            "{$actorName} viewed the Digital Alumni ID of {$alumniLabel}.",
            [
                'affected_record_id' => (string) ($resolved['data']['alumni_id'] ?? $alumniDbId),
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'alumni'  => $resolved['data'],
        ]);
    }

    /**
     * Alumni ONLY: Return the Digital ID belonging strictly to the currently authenticated alumni.
     * Ownership is enforced solely from session('auth_user'); any URL/query parameters are ignored.
     */
    public function myDigitalId(): ResponseInterface
    {
        if (! $this->isAlumniAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized. Please log in as an alumni account.',
            ]);
        }

        $currentUser = session('auth_user');
        $sessionEmail = strtolower(trim((string) ($currentUser['email'] ?? '')));
        $sessionAccountId = trim((string) ($currentUser['account_id'] ?? ''));

        if ($sessionEmail === '' && $sessionAccountId === '') {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unable to verify your alumni session. Please log in again.',
            ]);
        }

        $db = \Config\Database::connect();
        $row = null;

        $suffixSelect = \App\Models\AlumniModel::hasSuffixColumn() ? 'a.suffix, ' : '';
        if ($sessionEmail !== '') {
            $row = $db->table('alumni a')
                ->select('a.id, a.alumni_id, a."FirstName", a."LastName", ' . $suffixSelect . 'a."Email", a."GraduationYear", a."Status", a."College_ID", a."Department_ID", a."Province", a."Municipality", a."Barangay", a."Contact_Number", a.sex, a.birth_month, a.birth_date, a.birth_year, a.emergency_contact, a.emergency_contact_name, c."College_Name", c."Campus_ID", d."Department_Name", cmp."Campus" AS "Campus_Name"')
                ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
                ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left')
                ->join('campuses cmp', 'cmp."Campus_ID" = c."Campus_ID"', 'left')
                ->where('LOWER(a."Email")', $sessionEmail)
                ->get()
                ->getRowArray();
        }

        if (! is_array($row) && $sessionAccountId !== '') {
            $row = $db->table('alumni a')
                ->select('a.id, a.alumni_id, a."FirstName", a."LastName", ' . $suffixSelect . 'a."Email", a."GraduationYear", a."Status", a."College_ID", a."Department_ID", a."Province", a."Municipality", a."Barangay", a."Contact_Number", a.sex, a.birth_month, a.birth_date, a.birth_year, a.emergency_contact, a.emergency_contact_name, c."College_Name", c."Campus_ID", d."Department_Name", cmp."Campus" AS "Campus_Name"')
                ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
                ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left')
                ->join('campuses cmp', 'cmp."Campus_ID" = c."Campus_ID"', 'left')
                ->where('a.alumni_id', $sessionAccountId)
                ->get()
                ->getRowArray();
        }

        $alumniIdNum = is_array($row) ? trim((string) ($row['alumni_id'] ?? '')) : '';
        if (! is_array($row) || $alumniIdNum === '') {
            return $this->response->setJSON([
                'success'   => true,
                'available' => false,
                'message'   => 'Your Digital ID is not yet available. Please contact the Alumni Office.',
            ]);
        }

        $alumniDbId = (int) ($row['id'] ?? 0);
        $firstName = trim((string) ($row['FirstName'] ?? ''));
        $lastName = trim((string) ($row['LastName'] ?? ''));
        $suffix = trim((string) ($row['suffix'] ?? ''));
        $fullName = \App\Models\AlumniModel::formatFullName($firstName, $lastName, $suffix);
        $initials = strtoupper(
            ($firstName !== '' ? mb_substr($firstName, 0, 1) : '') .
            ($lastName !== '' ? mb_substr($lastName, 0, 1) : '')
        ) ?: 'GV';

        $addressParts = array_values(array_filter([
            trim((string) ($row['Barangay'] ?? '')),
            trim((string) ($row['Municipality'] ?? '')),
            trim((string) ($row['Province'] ?? '')),
        ], static fn (string $part): bool => $part !== ''));
        $homeAddress = $addressParts !== [] ? implode(', ', $addressParts) : '';

        $extra = $this->extractOptionalSurveyPersonalDetails(trim((string) ($row['Email'] ?? '')));
        $dbSex = trim((string) ($row['sex'] ?? ''));
        $dbBirthMonth = (int) ($row['birth_month'] ?? 0);
        $dbBirthDate = (int) ($row['birth_date'] ?? 0);
        $dbBirthYear = (int) ($row['birth_year'] ?? 0);
        $dbBirthdateFormatted = ($dbBirthMonth >= 1 && $dbBirthMonth <= 12 && $dbBirthDate >= 1 && $dbBirthDate <= 31 && $dbBirthYear >= 1920 && checkdate($dbBirthMonth, $dbBirthDate, $dbBirthYear))
            ? ($dbBirthMonth . '/' . $dbBirthDate . '/' . $dbBirthYear)
            : '';
        $dbEmName = trim((string) ($row['emergency_contact_name'] ?? ''));
        $dbEmContact = trim((string) ($row['emergency_contact'] ?? ''));

        // Use dedicated Alumni ID photo (AlumniCardPicture folder) strictly separate from profile_picture
        $activeIdPhoto = $alumniDbId > 0 ? $this->alumniFilesModel->getActiveAlumniIdPhoto($alumniDbId) : null;
        $hasIdPicture = is_array($activeIdPhoto);
        $idPictureUrl = $hasIdPicture ? base_url('alumni/id-picture') : null;

        \App\Models\Activity_Model::record(
            'Viewed Digital Alumni ID',
            'digital_alumni_id',
            "{$fullName} accessed their Digital Alumni ID ({$alumniIdNum}).",
            [
                'affected_record_id' => $alumniIdNum !== '' ? $alumniIdNum : (string) $alumniDbId,
                'status'             => 'success',
            ],
            $this->request
        );

        $campusMeta = $this->resolveCampusIdCardMeta((int) ($row['Campus_ID'] ?? 0), (string) ($row['Campus_Name'] ?? ''));

        return $this->response->setJSON([
            'success'   => true,
            'available' => true,
            'alumni'    => [
                'alumni_id'                => $alumniIdNum,
                'first_name'               => $firstName,
                'last_name'                => $lastName,
                'suffix'                   => $suffix,
                'full_name'                => $fullName,
                'initials'                 => $initials,
                'email'                    => trim((string) ($row['Email'] ?? '')),
                'graduation_year'          => trim((string) ($row['GraduationYear'] ?? '')),
                'status'                   => trim((string) ($row['Status'] ?? 'pending')),
                'college'                  => trim((string) ($row['College_Name'] ?? '')),
                'course'                   => trim((string) ($row['Department_Name'] ?? '')),
                'campus'                   => trim((string) ($row['Campus_Name'] ?? '')),
                'contact_number'           => trim((string) ($row['Contact_Number'] ?? '')),
                'home_address'             => $homeAddress,
                'sex'                      => $dbSex !== '' ? $dbSex : $extra['sex'],
                'birthdate'                => $dbBirthdateFormatted !== '' ? $dbBirthdateFormatted : $extra['birthdate'],
                'emergency_contact_name'   => $dbEmName !== '' ? $dbEmName : $extra['emergency_contact_name'],
                'emergency_contact_number' => $dbEmContact !== '' ? $dbEmContact : $extra['emergency_contact_number'],
                'membership_label'         => 'LIFETIME MEMBER',
                'assoc_name'               => $campusMeta['assoc_name'],
                'signatory_name'           => $campusMeta['signatory_name'],
                'signatory_title'          => $campusMeta['signatory_title'],
                'has_id_picture'           => $hasIdPicture,
                'id_picture_url'           => $idPictureUrl,
                'has_profile_picture'      => $hasIdPicture,
                'profile_picture_url'      => $idPictureUrl,
                'logo_url'                 => base_url('images/ustp-alumni-logo.jpg'),
            ],
        ]);
    }

    /**
     * Alumni ONLY: Export a print-ready Front & Back CR80 PDF copy of the
     * currently authenticated alumnus's own Digital ID (strictly session-scoped).
     */
    public function downloadMyDigitalId(): ResponseInterface
    {
        if (! $this->isAlumniAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized. Please log in as an alumni account.',
            ]);
        }

        $currentUser = session('auth_user');
        $sessionEmail = strtolower(trim((string) ($currentUser['email'] ?? '')));
        $sessionAccountId = trim((string) ($currentUser['account_id'] ?? ''));

        if ($sessionEmail === '' && $sessionAccountId === '') {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unable to verify your alumni session. Please log in again.',
            ]);
        }

        $db = \Config\Database::connect();
        $suffixSelect = \App\Models\AlumniModel::hasSuffixColumn() ? 'a.suffix, ' : '';
        $row = null;

        if ($sessionEmail !== '') {
            $row = $db->table('alumni a')
                ->select('a.id, a.alumni_id, a."FirstName", a."LastName", ' . $suffixSelect . 'a."Email", a."GraduationYear", a."Status", a."College_ID", a."Department_ID", a."Province", a."Municipality", a."Barangay", a."Contact_Number", a.sex, a.birth_month, a.birth_date, a.birth_year, a.emergency_contact, a.emergency_contact_name, c."College_Name", c."Campus_ID", d."Department_Name", cmp."Campus" AS "Campus_Name"')
                ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
                ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left')
                ->join('campuses cmp', 'cmp."Campus_ID" = c."Campus_ID"', 'left')
                ->where('LOWER(a."Email")', $sessionEmail)
                ->get()
                ->getRowArray();
        }

        if (! is_array($row) && $sessionAccountId !== '') {
            $row = $db->table('alumni a')
                ->select('a.id, a.alumni_id, a."FirstName", a."LastName", ' . $suffixSelect . 'a."Email", a."GraduationYear", a."Status", a."College_ID", a."Department_ID", a."Province", a."Municipality", a."Barangay", a."Contact_Number", a.sex, a.birth_month, a.birth_date, a.birth_year, a.emergency_contact, a.emergency_contact_name, c."College_Name", c."Campus_ID", d."Department_Name", cmp."Campus" AS "Campus_Name"')
                ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
                ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left')
                ->join('campuses cmp', 'cmp."Campus_ID" = c."Campus_ID"', 'left')
                ->where('a.alumni_id', $sessionAccountId)
                ->get()
                ->getRowArray();
        }

        $alumniIdNum = is_array($row) ? trim((string) ($row['alumni_id'] ?? '')) : '';
        if (! is_array($row) || $alumniIdNum === '') {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Your Digital ID is not yet available for export.',
            ]);
        }

        $alumniDbId = (int) ($row['id'] ?? 0);
        $firstName = trim((string) ($row['FirstName'] ?? ''));
        $lastName = trim((string) ($row['LastName'] ?? ''));
        $suffix = trim((string) ($row['suffix'] ?? ''));
        $fullName = \App\Models\AlumniModel::formatFullName($firstName, $lastName, $suffix);
        $initials = strtoupper(
            ($firstName !== '' ? mb_substr($firstName, 0, 1) : '') .
            ($lastName !== '' ? mb_substr($lastName, 0, 1) : '')
        ) ?: 'GV';

        $addressParts = array_values(array_filter([
            trim((string) ($row['Barangay'] ?? '')),
            trim((string) ($row['Municipality'] ?? '')),
            trim((string) ($row['Province'] ?? '')),
        ], static fn (string $part): bool => $part !== ''));
        $homeAddress = $addressParts !== [] ? implode(', ', $addressParts) : '';

        $extra = $this->extractOptionalSurveyPersonalDetails(trim((string) ($row['Email'] ?? '')));
        $dbSex = trim((string) ($row['sex'] ?? ''));
        $dbBirthMonth = (int) ($row['birth_month'] ?? 0);
        $dbBirthDate = (int) ($row['birth_date'] ?? 0);
        $dbBirthYear = (int) ($row['birth_year'] ?? 0);
        $dbBirthdateFormatted = ($dbBirthMonth >= 1 && $dbBirthMonth <= 12 && $dbBirthDate >= 1 && $dbBirthDate <= 31 && $dbBirthYear >= 1920 && checkdate($dbBirthMonth, $dbBirthDate, $dbBirthYear))
            ? ($dbBirthMonth . '/' . $dbBirthDate . '/' . $dbBirthYear)
            : '';
        $dbEmName = trim((string) ($row['emergency_contact_name'] ?? ''));
        $dbEmContact = trim((string) ($row['emergency_contact'] ?? ''));

        // Strictly embed the dedicated Alumni ID card photo (AlumniCardPicture/)
        $activePhoto = $alumniDbId > 0 ? $this->alumniFilesModel->getActiveAlumniIdPhoto($alumniDbId) : null;
        $hasPhoto = is_array($activePhoto);
        $photoUrl = null;
        $photoDataUri = null;
        if ($hasPhoto) {
            $storedPath = (string) ($activePhoto['File_Path'] ?? '');
            $mimeType = (string) ($activePhoto['Mime_Type'] ?? 'image/jpeg');
            $photoUrl = base_url('alumni/id-picture');
            if ($this->storage->isSupabaseReference($storedPath)) {
                $downloaded = $this->storage->downloadObject($storedPath);
                if (is_array($downloaded) && $downloaded['body'] !== '') {
                    $resolvedMime = $mimeType !== '' ? $mimeType : ($downloaded['contentType'] ?: 'image/jpeg');
                    $photoDataUri = 'data:' . $resolvedMime . ';base64,' . base64_encode($downloaded['body']);
                }
            } else {
                $localPath = $this->storage->resolveSafeLocalPath(WRITEPATH . 'uploads', $storedPath);
                if ($localPath !== null && is_file($localPath)) {
                    $bytes = @file_get_contents($localPath);
                    if (is_string($bytes) && $bytes !== '') {
                        $photoDataUri = 'data:' . $mimeType . ';base64,' . base64_encode($bytes);
                    }
                }
            }
        }

        // Embed official USTP Alumni Association logo
        $logoDataUri = null;
        $logoPath = FCPATH . 'images' . DIRECTORY_SEPARATOR . 'ustp-alumni-logo.jpg';
        if (is_file($logoPath)) {
            $logoBytes = @file_get_contents($logoPath);
            if (is_string($logoBytes) && $logoBytes !== '') {
                $logoDataUri = 'data:image/jpeg;base64,' . base64_encode($logoBytes);
            }
        }

        $campusMeta = $this->resolveCampusIdCardMeta((int) ($row['Campus_ID'] ?? 0), (string) ($row['Campus_Name'] ?? ''));
        $data = [
            'id'                       => $alumniDbId,
            'alumni_id'                => $alumniIdNum,
            'first_name'               => $firstName,
            'last_name'                => $lastName,
            'suffix'                   => $suffix,
            'full_name'                => $fullName,
            'initials'                 => $initials,
            'email'                    => trim((string) ($row['Email'] ?? '')),
            'graduation_year'          => trim((string) ($row['GraduationYear'] ?? '')),
            'status'                   => trim((string) ($row['Status'] ?? 'active')),
            'college'                  => trim((string) ($row['College_Name'] ?? '')),
            'course'                   => trim((string) ($row['Department_Name'] ?? '')),
            'campus'                   => trim((string) ($row['Campus_Name'] ?? '')),
            'contact_number'           => trim((string) ($row['Contact_Number'] ?? '')),
            'home_address'             => $homeAddress,
            'sex'                      => $dbSex !== '' ? $dbSex : $extra['sex'],
            'birthdate'                => $dbBirthdateFormatted !== '' ? $dbBirthdateFormatted : $extra['birthdate'],
            'emergency_contact_name'   => $dbEmName !== '' ? $dbEmName : $extra['emergency_contact_name'],
            'emergency_contact_number' => $dbEmContact !== '' ? $dbEmContact : $extra['emergency_contact_number'],
            'membership_label'         => 'LIFETIME MEMBER',
            'assoc_name'               => $campusMeta['assoc_name'],
            'signatory_name'           => $campusMeta['signatory_name'],
            'signatory_title'          => $campusMeta['signatory_title'],
            'has_profile_picture'      => $hasPhoto,
            'profile_picture_url'      => $photoUrl,
            'profile_picture_data_uri' => $photoDataUri,
            'logo_url'                 => base_url('images/ustp-alumni-logo.jpg'),
            'logo_data_uri'            => $logoDataUri,
        ];

        $mode = strtolower(trim((string) ($this->request->getGet('mode') ?? 'sheet')));
        if (! in_array($mode, ['sheet', 'duplex'], true)) {
            $mode = 'sheet';
        }

        $html = $this->buildDigitalIdPdfHtml($data, $mode);

        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('dpi', 300);

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        \App\Models\Activity_Model::record(
            'Exported Digital Alumni ID',
            'digital_alumni_id',
            "{$fullName} exported their Digital Alumni ID ({$alumniIdNum}) as PDF.",
            [
                'affected_record_id' => $alumniIdNum,
                'status'             => 'success',
            ],
            $this->request
        );

        $safeId = preg_replace('/[^A-Za-z0-9_-]+/', '_', $alumniIdNum);
        $filename = 'Alumni_Digital_ID_' . $safeId . '_' . ($mode === 'duplex' ? 'Duplex' : 'Front_Back') . '.pdf';

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->setBody((string) $dompdf->output());
    }

    /**
     * Head Admin ONLY: Download print-ready Back-to-Back Digital ID PDF (Front & Back at CR80 85.6mm x 53.98mm).
     * Supports ?mode=sheet (both sides on one sheet) and ?mode=duplex (2-page centered duplex layout).
     */
    public function downloadDigitalId(int $alumniDbId): ResponseInterface
    {
        $resolved = $this->resolveHeadAdminDigitalIdData($alumniDbId, true);
        if (($resolved['success'] ?? false) !== true) {
            $status = (int) ($resolved['status'] ?? 403);
            if ($status === 403) {
                \App\Models\Activity_Model::recordSecurity(
                    'Blocked Digital ID Download',
                    'digital_id',
                    (string) ($resolved['message'] ?? 'Forbidden download of alumni Digital ID.'),
                    ['affected_record_id' => (string) $alumniDbId],
                    $this->request
                );
            }
            return $this->response
                ->setStatusCode($status)
                ->setJSON([
                    'success' => false,
                    'message' => (string) ($resolved['message'] ?? 'Forbidden.'),
                ]);
        }

        $data = $resolved['data'];
        if (($data['is_complete'] ?? false) !== true) {
            $missing = is_array($data['missing_fields'] ?? null) ? $data['missing_fields'] : [];
            $missingText = $missing !== [] ? (' Missing: ' . implode(', ', $missing) . '.') : '';
            return $this->response->setStatusCode(422)->setJSON([
                'success'        => false,
                'message'        => 'Cannot export Digital ID as PDF because the alumni information is incomplete.' . $missingText,
                'missing_fields' => $missing,
            ]);
        }

        $mode = strtolower(trim((string) ($this->request->getGet('mode') ?? 'sheet')));
        if (! in_array($mode, ['sheet', 'duplex'], true)) {
            $mode = 'sheet';
        }

        $html = $this->buildDigitalIdPdfHtml($data, $mode);

        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('dpi', 300);

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $safeId = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) ($data['alumni_id'] ?: $alumniDbId));
        $filename = 'Alumni_Digital_ID_' . $safeId . '_' . ($mode === 'duplex' ? 'Duplex' : 'Front_Back') . '.pdf';

        $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
        $alumniLabel = (string) ($data['full_name'] ?? ('Alumni #' . $alumniDbId));
        \App\Models\Activity_Model::record(
            'Downloaded Alumni Digital ID (PDF)',
            'digital_id',
            "{$actorName} downloaded the Digital Alumni ID PDF for {$alumniLabel}.",
            [
                'affected_record_id' => (string) ($data['alumni_id'] ?: $alumniDbId),
                'mode'               => $mode,
                'filename'           => $filename,
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->setBody((string) $dompdf->output());
    }

    /**
     * Strictly resolves an alumni record for Head Admin Digital ID generation,
     * enforcing server-side campus scope via AssignmentScopeService.
     *
     * @return array{success: bool, status?: int, message?: string, data?: array<string, mixed>}
     */
    private function resolveHeadAdminDigitalIdData(int $alumniDbId, bool $embedImagesForPdf = false): array
    {
        if (! $this->isStaffAuthorized()) {
            return [
                'success' => false,
                'status'  => 401,
                'message' => 'Unauthorized. Head Admin access required.',
            ];
        }

        if ($alumniDbId <= 0) {
            return [
                'success' => false,
                'status'  => 400,
                'message' => 'Invalid alumni record ID.',
            ];
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return [
                'success' => false,
                'status'  => 403,
                'message' => (string) ($scope['message'] ?? 'Forbidden. Valid Head Admin campus assignment required.'),
            ];
        }

        $db = \Config\Database::connect();
        $suffixSelect = \App\Models\AlumniModel::hasSuffixColumn() ? 'a.suffix, ' : '';
        $row = $db->table('alumni a')
            ->select('a.id, a.alumni_id, a."FirstName", a."LastName", ' . $suffixSelect . 'a."Email", a."GraduationYear", a."Status", a."College_ID", a."Department_ID", a."Province", a."Municipality", a."Barangay", a."Contact_Number", a.sex, a.birth_month, a.birth_date, a.birth_year, a.emergency_contact, a.emergency_contact_name, c."College_Name", c."Campus_ID", d."Department_Name", cmp."Campus" AS "Campus_Name"')
            ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
            ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left')
            ->join('campuses cmp', 'cmp."Campus_ID" = c."Campus_ID"', 'left')
            ->where('a.id', $alumniDbId)
            ->get()
            ->getRowArray();

        if (! is_array($row)) {
            return [
                'success' => false,
                'status'  => 404,
                'message' => 'Alumni record not found.',
            ];
        }

        // Strict server-side campus isolation check
        if (! $scopeService->isAlumniInScope($row, $scope)) {
            return [
                'success' => false,
                'status'  => 403,
                'message' => 'Forbidden. You can only view or generate Digital IDs for alumni within your assigned campus.',
            ];
        }

        $firstName = trim((string) ($row['FirstName'] ?? ''));
        $lastName = trim((string) ($row['LastName'] ?? ''));
        $suffix = trim((string) ($row['suffix'] ?? ''));
        $fullName = \App\Models\AlumniModel::formatFullName($firstName, $lastName, $suffix);
        $initials = strtoupper(
            ($firstName !== '' ? mb_substr($firstName, 0, 1) : '') .
            ($lastName !== '' ? mb_substr($lastName, 0, 1) : '')
        ) ?: 'GV';

        $addressParts = array_values(array_filter([
            trim((string) ($row['Barangay'] ?? '')),
            trim((string) ($row['Municipality'] ?? '')),
            trim((string) ($row['Province'] ?? '')),
        ], static fn (string $part): bool => $part !== ''));
        $homeAddress = $addressParts !== [] ? implode(', ', $addressParts) : '';

        // Optional personal details: prefer direct public.alumni columns, fallback to latest survey response
        $extra = $this->extractOptionalSurveyPersonalDetails(trim((string) ($row['Email'] ?? '')));
        $dbSex = trim((string) ($row['sex'] ?? ''));
        $dbBirthMonth = (int) ($row['birth_month'] ?? 0);
        $dbBirthDate = (int) ($row['birth_date'] ?? 0);
        $dbBirthYear = (int) ($row['birth_year'] ?? 0);
        $dbBirthdateFormatted = ($dbBirthMonth >= 1 && $dbBirthMonth <= 12 && $dbBirthDate >= 1 && $dbBirthDate <= 31 && $dbBirthYear >= 1920 && checkdate($dbBirthMonth, $dbBirthDate, $dbBirthYear))
            ? ($dbBirthMonth . '/' . $dbBirthDate . '/' . $dbBirthYear)
            : '';
        $dbEmName = trim((string) ($row['emergency_contact_name'] ?? ''));
        $dbEmContact = trim((string) ($row['emergency_contact'] ?? ''));

        $resolvedSex = $dbSex !== '' ? $dbSex : $extra['sex'];
        $resolvedBirthdate = $dbBirthdateFormatted !== '' ? $dbBirthdateFormatted : $extra['birthdate'];
        $resolvedEmName = $dbEmName !== '' ? $dbEmName : $extra['emergency_contact_name'];
        $resolvedEmNumber = $dbEmContact !== '' ? $dbEmContact : $extra['emergency_contact_number'];

        // Strictly use dedicated Alumni ID card photo (AlumniCardPicture/) so mobile, desktop, and PDF export are always identical
        $activePhoto = $this->alumniFilesModel->getActiveAlumniIdPhoto($alumniDbId);
        $hasProfilePicture = is_array($activePhoto);
        $profilePictureUrl = null;
        $profilePictureDataUri = null;

        if ($hasProfilePicture) {
            $storedPath = (string) ($activePhoto['File_Path'] ?? '');
            $mimeType = (string) ($activePhoto['Mime_Type'] ?? 'image/jpeg');
            $profilePictureUrl = base_url('alumni/id-picture?alumni_id=' . $alumniDbId);

            if ($embedImagesForPdf) {
                if ($this->storage->isSupabaseReference($storedPath)) {
                    $downloaded = $this->storage->downloadObject($storedPath);
                    if (is_array($downloaded) && $downloaded['body'] !== '') {
                        $resolvedMime = $mimeType !== '' ? $mimeType : ($downloaded['contentType'] ?: 'image/jpeg');
                        $profilePictureDataUri = 'data:' . $resolvedMime . ';base64,' . base64_encode($downloaded['body']);
                    }
                } else {
                    $localPath = $this->storage->resolveSafeLocalPath(WRITEPATH . 'uploads', $storedPath);
                    if ($localPath !== null && is_file($localPath)) {
                        $bytes = @file_get_contents($localPath);
                        if (is_string($bytes) && $bytes !== '') {
                            $profilePictureDataUri = 'data:' . $mimeType . ';base64,' . base64_encode($bytes);
                        }
                    }
                }
            }
        }

        // Resolve permanent official university logo asset
        $logoFile = FCPATH . 'images' . DIRECTORY_SEPARATOR . 'ustp-alumni-logo.jpg';
        $logoDataUri = null;
        if ($embedImagesForPdf && is_file($logoFile)) {
            $logoBytes = @file_get_contents($logoFile);
            if (is_string($logoBytes) && $logoBytes !== '') {
                $logoDataUri = 'data:image/jpeg;base64,' . base64_encode($logoBytes);
            }
        }

        $campusMeta = $this->resolveCampusIdCardMeta((int) ($row['Campus_ID'] ?? 0), (string) ($row['Campus_Name'] ?? ''));
        $payloadData = [
            'id'                       => (int) ($row['id'] ?? 0),
            'alumni_id'                => trim((string) ($row['alumni_id'] ?? '')),
            'first_name'               => $firstName,
            'last_name'                => $lastName,
            'suffix'                   => $suffix,
            'full_name'                => $fullName,
            'initials'                 => $initials,
            'email'                    => trim((string) ($row['Email'] ?? '')),
            'graduation_year'          => trim((string) ($row['GraduationYear'] ?? '')),
            'status'                   => trim((string) ($row['Status'] ?? 'pending')),
            'college'                  => trim((string) ($row['College_Name'] ?? '')),
            'course'                   => trim((string) ($row['Department_Name'] ?? '')),
            'campus'                   => trim((string) ($row['Campus_Name'] ?? '')),
            'contact_number'           => trim((string) ($row['Contact_Number'] ?? '')),
            'barangay'                 => trim((string) ($row['Barangay'] ?? '')),
            'municipality'             => trim((string) ($row['Municipality'] ?? '')),
            'province'                 => trim((string) ($row['Province'] ?? '')),
            'home_address'             => $homeAddress,
            'sex'                      => $resolvedSex,
            'birthdate'                => $resolvedBirthdate,
            'emergency_contact_name'   => $resolvedEmName,
            'emergency_contact_number' => $resolvedEmNumber,
            'membership_label'         => 'LIFETIME MEMBER',
            'assoc_name'               => $campusMeta['assoc_name'],
            'signatory_name'           => $campusMeta['signatory_name'],
            'signatory_title'          => $campusMeta['signatory_title'],
            'has_profile_picture'      => $hasProfilePicture,
            'profile_picture_url'      => $profilePictureUrl,
            'profile_picture_data_uri' => $profilePictureDataUri,
            'logo_url'                 => base_url('images/ustp-alumni-logo.jpg'),
            'logo_data_uri'            => $logoDataUri,
        ];

        $missingFields = $this->getMissingDigitalIdFields($payloadData);
        $payloadData['is_complete'] = ($missingFields === []);
        $payloadData['missing_fields'] = $missingFields;

        return [
            'success' => true,
            'data'    => $payloadData,
        ];
    }

    /**
     * Checks whether all required Front & Back Digital ID fields are populated.
     *
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function getMissingDigitalIdFields(array $data): array
    {
        $missing = [];

        if (trim((string) ($data['full_name'] ?? '')) === '') {
            $missing[] = 'Full Name';
        }
        if (trim((string) ($data['alumni_id'] ?? '')) === '') {
            $missing[] = 'Alumni ID Number';
        }
        if (trim((string) ($data['graduation_year'] ?? '')) === '') {
            $missing[] = 'Batch Year';
        }
        if (($data['has_profile_picture'] ?? false) !== true) {
            $missing[] = 'Alumni Photograph';
        }
        if (trim((string) ($data['sex'] ?? '')) === '') {
            $missing[] = 'Sex';
        }
        if (trim((string) ($data['birthdate'] ?? '')) === '') {
            $missing[] = 'Birthdate';
        }
        if (trim((string) ($data['course'] ?? '')) === '') {
            $missing[] = 'Degree / Program';
        }
        if (trim((string) ($data['contact_number'] ?? '')) === '') {
            $missing[] = 'Contact Number';
        }
        if (trim((string) ($data['home_address'] ?? '')) === '') {
            $missing[] = 'Home Address';
        }
        if (trim((string) ($data['emergency_contact_name'] ?? '')) === '') {
            $missing[] = 'Emergency Contact Name';
        }
        if (trim((string) ($data['emergency_contact_number'] ?? '')) === '') {
            $missing[] = 'Emergency Contact Number';
        }

        return $missing;
    }

    /**
     * Best-effort lookup of optional personal fields (sex, birthdate, emergency contact)
     * from the alumnus's most recent survey response, without modifying any table.
     *
     * @return array{sex: string, birthdate: string, emergency_contact_name: string, emergency_contact_number: string}
     */
    private function extractOptionalSurveyPersonalDetails(string $email): array
    {
        $result = [
            'sex'                      => '',
            'birthdate'                => '',
            'emergency_contact_name'   => '',
            'emergency_contact_number' => '',
        ];

        if ($email === '') {
            return $result;
        }

        try {
            $db = \Config\Database::connect();
            $latestResp = $db->table('responses')
                ->select('id')
                ->where('LOWER(user_email)', strtolower($email))
                ->orderBy('submitted_at', 'DESC')
                ->limit(1)
                ->get()
                ->getRowArray();

            if (! is_array($latestResp) || empty($latestResp['id'])) {
                return $result;
            }

            $answers = $db->table('answers a')
                ->select('a.answer_text, c.choice_text, q.question_text')
                ->join('choices c', 'c.id = a.choice_id', 'left')
                ->join('questions q', 'q.id = a.question_id', 'left')
                ->where('a.response_id', (int) $latestResp['id'])
                ->get()
                ->getResultArray();

            foreach ($answers as $ans) {
                $qText = strtolower(trim((string) ($ans['question_text'] ?? '')));
                $val = trim((string) ($ans['choice_text'] ?: $ans['answer_text'] ?: ''));
                if ($qText === '' || $val === '') {
                    continue;
                }

                if ($result['sex'] === '' && (str_contains($qText, 'sex') || str_contains($qText, 'gender'))) {
                    $result['sex'] = $val;
                } elseif ($result['birthdate'] === '' && (str_contains($qText, 'birth') || str_contains($qText, 'dob'))) {
                    $result['birthdate'] = $val;
                } elseif ($result['emergency_contact_number'] === '' && str_contains($qText, 'emergency') && (str_contains($qText, 'number') || str_contains($qText, 'phone') || str_contains($qText, 'mobile') || str_contains($qText, 'contact no'))) {
                    $result['emergency_contact_number'] = $val;
                } elseif ($result['emergency_contact_name'] === '' && str_contains($qText, 'emergency')) {
                    $result['emergency_contact_name'] = $val;
                }
            }
        } catch (\Throwable $e) {
            // Non-blocking optional metadata lookup
        }

        return $result;
    }

    /**
     * Build print-ready HTML for Dompdf containing exact CR80 (85.6mm x 53.98mm)
     * Front & Back USTP Alumni Association Digital ID cards.
     *
     * @param array<string, mixed> $data
     */
    /**
     * Center-top cover-crop an embedded photo data URI using PHP GD so Dompdf
     * renders the exact same aspect-preserving framing as CSS `object-fit: cover; object-position: center top;`.
     */
    private function cropImageDataUriForIdCard(string $dataUri, int $targetW = 480, int $targetH = 500): string
    {
        if ($dataUri === '' || ! function_exists('imagecreatefromstring') || ! str_starts_with($dataUri, 'data:')) {
            return $dataUri;
        }
        $commaPos = strpos($dataUri, ',');
        if ($commaPos === false) {
            return $dataUri;
        }
        $raw = base64_decode(substr($dataUri, $commaPos + 1), true);
        if (! is_string($raw) || $raw === '') {
            return $dataUri;
        }
        $src = @imagecreatefromstring($raw);
        if (! $src) {
            return $dataUri;
        }
        $srcW = imagesx($src);
        $srcH = imagesy($src);
        if ($srcW <= 0 || $srcH <= 0) {
            imagedestroy($src);
            return $dataUri;
        }

        $targetRatio = $targetW / $targetH;
        $srcRatio = $srcW / $srcH;

        if ($srcRatio > $targetRatio) {
            // Wider than target: crop left/right equally (center)
            $cropH = $srcH;
            $cropW = (int) round($srcH * $targetRatio);
            $srcX  = (int) floor(($srcW - $cropW) / 2);
            $srcY  = 0;
        } else {
            // Taller than target: keep top (center top framing for headshots)
            $cropW = $srcW;
            $cropH = (int) round($srcW / $targetRatio);
            $srcX  = 0;
            $srcY  = 0;
        }

        $dst = imagecreatetruecolor($targetW, $targetH);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefill($dst, 0, 0, $white);
        imagecopyresampled($dst, $src, 0, 0, $srcX, $srcY, $targetW, $targetH, $cropW, $cropH);

        ob_start();
        imagejpeg($dst, null, 92);
        $jpegBytes = ob_get_clean();

        imagedestroy($src);
        imagedestroy($dst);

        if (! is_string($jpegBytes) || $jpegBytes === '') {
            return $dataUri;
        }
        return 'data:image/jpeg;base64,' . base64_encode($jpegBytes);
    }

    /**
     * Resolve configurable Digital Alumni ID association & signatory labels from `campuses`.
     *
     * @return array{assoc_name: string, signatory_name: string, signatory_title: string}
     */
    private function resolveCampusIdCardMeta(int $campusId, string $campusName = ''): array
    {
        $cleanCampus = strtoupper(trim($campusName));
        $defaultAssoc = $cleanCampus !== '' ? "USTP ALUMNI ASSOCIATION - {$cleanCampus}" : 'USTP ALUMNI ASSOCIATION';
        $result = [
            'assoc_name'      => $defaultAssoc,
            'signatory_name'  => 'AUTHORIZED SIGNATORY',
            'signatory_title' => $defaultAssoc,
        ];

        if ($campusId <= 0) {
            return $result;
        }

        try {
            $db = \Config\Database::connect();
            $selectCols = [];
            foreach (['alumni_assoc_name', 'id_signatory_name', 'id_signatory_title'] as $col) {
                if ($db->fieldExists($col, 'campuses')) {
                    $selectCols[] = $col;
                }
            }
            if ($selectCols === []) {
                return $result;
            }
            $row = $db->table('campuses')
                ->select(implode(', ', $selectCols))
                ->where('Campus_ID', $campusId)
                ->get()
                ->getRowArray();
            if (is_array($row)) {
                if (! empty($row['alumni_assoc_name'])) {
                    $result['assoc_name'] = trim((string) $row['alumni_assoc_name']);
                }
                if (! empty($row['id_signatory_name'])) {
                    $result['signatory_name'] = trim((string) $row['id_signatory_name']);
                }
                if (! empty($row['id_signatory_title'])) {
                    $result['signatory_title'] = trim((string) $row['id_signatory_title']);
                } else {
                    $result['signatory_title'] = $result['assoc_name'] . ' PRESIDENT';
                }
            }
        } catch (\Throwable $e) {
            log_message('debug', 'AlumniController::resolveCampusIdCardMeta fallback used: {msg}', ['msg' => $e->getMessage()]);
        }

        return $result;
    }

    private function buildDigitalIdPdfHtml(array $data, string $mode = 'sheet'): string
    {
        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $fullName = $esc(strtoupper((string) ($data['full_name'] ?: 'ALUMNI MEMBER')));
        $alumniId = $esc((string) ($data['alumni_id'] ?: '—'));
        $batchText = $esc('BATCH ' . ($data['graduation_year'] ?: '—'));
        $initials = $esc((string) ($data['initials'] ?: 'GV'));
        $sex = $esc((string) ($data['sex'] ?: '—'));
        $birthdate = $esc((string) ($data['birthdate'] ?: '—'));
        $courseRaw = strtoupper(trim((string) ($data['course'] ?? '')));
        $collegeRaw = strtoupper(trim((string) ($data['college'] ?? '')));
        $course = $esc($courseRaw !== '' ? $courseRaw : '—');
        $frontCourse = $esc($courseRaw !== '' ? $courseRaw : ($collegeRaw !== '' ? $collegeRaw : 'USTP ALUMNUS'));
        $campusClean = strtoupper(trim((string) ($data['campus'] ?? '')));
        $campusLabel = $esc($campusClean !== '' ? ($campusClean . ' CAMPUS · OFFICIAL ALUMNI ID') : 'OFFICIAL ALUMNI IDENTIFICATION');
        $contact = $esc((string) ($data['contact_number'] ?: '—'));
        $address = $esc((string) ($data['home_address'] ?: '—'));
        $emName = $esc((string) ($data['emergency_contact_name'] ?: '—'));
        $emNum = $esc((string) ($data['emergency_contact_number'] ?: '—'));
        $assocName = $esc(strtoupper((string) ($data['assoc_name'] ?? 'USTP ALUMNI ASSOCIATION')));
        $signatoryName = $esc(strtoupper((string) ($data['signatory_name'] ?? 'AUTHORIZED SIGNATORY')));
        $signatoryTitle = $esc(strtoupper((string) ($data['signatory_title'] ?? $assocName)));

        $photoSrc = $this->cropImageDataUriForIdCard((string) ($data['profile_picture_data_uri'] ?? ''), 440, 512);
        $logoSrc = (string) ($data['logo_data_uri'] ?? '');

        $photoHtml = $photoSrc !== ''
            ? '<img src="' . $photoSrc . '" alt="Alumni Photo" style="width:21.9mm;height:25.5mm;display:block;">'
            : '<table cellpadding="0" cellspacing="0" style="width:21.9mm;height:25.5mm;border-collapse:collapse;background:#0c1f3d;"><tr><td style="width:21.9mm;height:25.5mm;text-align:center;vertical-align:middle;font-size:17pt;font-weight:bold;color:#f5c542;letter-spacing:0.6pt;">' . $initials . '</td></tr></table>';

        $logoHtml = $logoSrc !== ''
            ? '<img src="' . $logoSrc . '" alt="USTP Alumni Association Logo" style="width:8.4mm;height:8.4mm;display:block;">'
            : '';

        $signatureSvg = 'data:image/svg+xml;base64,' . base64_encode(
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 140 52" width="140" height="52">'
            . '<path d="M22,38 C28,12 42,6 44,18 C46,28 32,36 30,26 C28,18 46,16 56,14 C54,28 50,42 54,44 C58,46 66,22 72,20 C76,18 70,36 78,34 C84,32 90,22 96,24 C100,25 94,35 104,33 C112,31 118,27 128,26" fill="none" stroke="#1b365d" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"/>'
            . '<path d="M40,42 C62,38 88,36 118,39" fill="none" stroke="#1b365d" stroke-width="1.3" stroke-linecap="round"/>'
            . '</svg>'
        );

        $frontCard = '
        <div class="id-card front-card">
            <div class="front-header">
                <table class="header-tbl" cellpadding="0" cellspacing="0">
                    <tr>
                        <td class="header-logo-td">
                            <div class="front-logo-wrap">' . $logoHtml . '</div>
                        </td>
                        <td class="header-brand-td">
                            <div class="front-brand-title">USTP ALUMNI ASSOCIATION</div>
                            <div class="front-brand-sub">' . $campusLabel . '</div>
                        </td>
                    </tr>
                </table>
            </div>
            <div class="gold-bar-front"></div>

            <div class="front-photo-frame">' . $photoHtml . '</div>

            <div class="front-top-copy">
                <div><span class="front-member">LIFETIME MEMBER</span></div>
                <div class="front-name">' . $fullName . '</div>
                <div class="front-course">' . $frontCourse . '</div>
            </div>

            <div class="front-meta-strip">
                <table class="meta-tbl" cellpadding="0" cellspacing="0">
                    <tr>
                        <td class="meta-id-td">
                            <div class="front-meta-lbl">ALUMNI ID NO.</div>
                            <div class="front-id-num">' . $alumniId . '</div>
                        </td>
                        <td class="meta-batch-td">
                            <span class="front-batch">' . $batchText . '</span>
                        </td>
                    </tr>
                </table>
            </div>

            <div class="front-footer">
                <table class="footer-tbl" cellpadding="0" cellspacing="0">
                    <tr>
                        <td class="footer-left-td">UNIVERSITY OF SCIENCE AND TECHNOLOGY OF SOUTHERN PHILIPPINES</td>
                        <td class="footer-right-td">VERIFIED</td>
                    </tr>
                </table>
            </div>
        </div>';

        $backCard = '
        <div class="id-card back-card">
            <div class="back-header">
                <table class="back-header-tbl" cellpadding="0" cellspacing="0">
                    <tr>
                        <td class="back-header-left">PERSONAL DETAILS</td>
                        <td class="back-header-tag">OFFICIAL RECORD</td>
                    </tr>
                </table>
            </div>
            <div class="gold-bar-back"></div>

            <div class="back-divider"></div>

            <div class="back-details">
                <table class="back-pair-tbl" cellpadding="0" cellspacing="0">
                    <tr>
                        <td style="width:43%;vertical-align:top;padding-right:1.5mm;">
                            <div class="back-lbl">SEX</div>
                            <div class="back-val">' . $sex . '</div>
                        </td>
                        <td style="width:57%;vertical-align:top;">
                            <div class="back-lbl">BIRTHDATE</div>
                            <div class="back-val">' . $birthdate . '</div>
                        </td>
                    </tr>
                </table>

                <div class="back-field">
                    <div class="back-lbl">DEGREE / PROGRAM</div>
                    <div class="back-val back-val-clamp">' . $course . '</div>
                </div>

                <div class="back-field">
                    <div class="back-lbl">CONTACT NUMBER</div>
                    <div class="back-val">' . $contact . '</div>
                </div>

                <div class="back-field">
                    <div class="back-lbl">HOME ADDRESS</div>
                    <div class="back-val back-val-clamp">' . $address . '</div>
                </div>
            </div>

            <div class="back-emergency">
                <div class="back-em-lbl">IN CASE OF EMERGENCY, PLEASE CONTACT</div>
                <div class="back-em-val">' . $emName . '</div>
                <div class="back-em-num">' . $emNum . '</div>
            </div>

            <div class="back-cert">
                THE BEARER WHOSE PICTURE APPEARS HEREIN IS A BONA FIDE MEMBER OF
                <div class="back-cert-assoc">' . $assocName . '.</div>
            </div>

            <div class="back-sig-block">
                <div class="back-sig-line">
                    <img src="' . $signatureSvg . '" alt="Signature" style="width:16.5mm;height:6.2mm;display:block;margin:0 auto -0.4mm auto;">
                </div>
                <div class="back-sig-name">' . $signatoryName . '</div>
                <div class="back-sig-title">' . $signatoryTitle . '</div>
            </div>

            <div class="back-bottom-bar"></div>
        </div>';

        $bodyContent = $mode === 'duplex'
            ? '<div class="duplex-page">' . $frontCard . '</div><div class="duplex-page page-break">' . $backCard . '</div>'
            : '<div class="sheet-wrap"><div class="sheet-slot">' . $frontCard . '</div><div class="sheet-gap"></div><div class="sheet-slot">' . $backCard . '</div></div>';

        return '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<style>
    @page { size: A4 portrait; margin: 14mm; }
    * { box-sizing: border-box; }
    body { margin: 0; padding: 0; font-family: "DejaVu Sans", Arial, sans-serif; background: #ffffff; }
    .sheet-wrap { width: 100%; text-align: center; padding-top: 8mm; }
    .sheet-slot { display: inline-block; padding: 0; border: 0.2mm dashed #cbd5e1; border-radius: 2.8mm; }
    .sheet-gap { height: 12mm; }
    .duplex-page { width: 100%; text-align: center; padding-top: 20mm; }
    .page-break { page-break-before: always; }

    .id-card {
        position: relative;
        width: 85.6mm;
        height: 53.98mm;
        background: #ffffff;
        border: 0.25mm solid #cbd5e1;
        border-radius: 2.8mm;
        overflow: hidden;
        text-align: left;
        margin: 0 auto;
    }

    /* ---- FRONT SIDE (Official USTP Navy & Gold CR80 Layout) ---- */
    .front-header {
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        height: 13.35mm;
        background: #0c1f3d;
        z-index: 2;
    }
    .header-tbl { width: 100%; height: 13.35mm; border-collapse: collapse; }
    .header-logo-td { width: 14.8mm; padding-left: 3.9mm; vertical-align: middle; }
    .header-brand-td { padding: 0 3.9mm 0 1.2mm; vertical-align: middle; }
    .front-logo-wrap {
        width: 9.6mm;
        height: 9.6mm;
        background: #ffffff;
        border-radius: 1.5mm;
        padding: 0.6mm;
    }
    .front-brand-title {
        font-size: 7.1pt;
        font-weight: bold;
        letter-spacing: 0.2pt;
        line-height: 1.15;
        color: #f5c542;
    }
    .front-brand-sub {
        font-size: 4.3pt;
        font-weight: bold;
        letter-spacing: 0.18pt;
        line-height: 1.15;
        color: #e2e8f0;
        margin-top: 0.55mm;
    }
    .gold-bar-front {
        position: absolute;
        top: 13.35mm;
        left: 0;
        right: 0;
        height: 0.9mm;
        background: #f5c542;
        z-index: 2;
    }
    .front-photo-frame {
        position: absolute;
        left: 3.9mm;
        top: 18.85mm;
        width: 21.9mm;
        height: 25.5mm;
        border: 0.38mm solid #1b365d;
        border-radius: 1.9mm;
        background: #0c1f3d;
        padding: 0;
        overflow: hidden;
        z-index: 2;
    }
    .front-top-copy {
        position: absolute;
        left: 29.2mm;
        right: 3.9mm;
        top: 16.5mm;
        z-index: 2;
    }
    .front-member {
        display: inline-block;
        padding: 0.5mm 1.65mm;
        border-radius: 3mm;
        background: #fef6dc;
        border: 0.24mm solid #f5c542;
        color: #92400e;
        font-size: 4.3pt;
        font-weight: bold;
        letter-spacing: 0.22pt;
    }
    .front-name {
        margin-top: 1.0mm;
        font-size: 8.1pt;
        font-weight: bold;
        line-height: 1.2;
        color: #0c1f3d;
        max-height: 8.2mm;
        overflow: hidden;
        word-wrap: break-word;
    }
    .front-course {
        margin-top: 0.65mm;
        font-size: 4.7pt;
        font-weight: bold;
        line-height: 1.26;
        color: #475569;
        max-height: 5.2mm;
        overflow: hidden;
        word-wrap: break-word;
    }
    .front-meta-strip {
        position: absolute;
        left: 29.2mm;
        right: 3.9mm;
        bottom: 6.8mm;
        height: 8.2mm;
        padding: 0.9mm 1.85mm;
        background: #f8fafc;
        border: 0.22mm solid #e2e8f0;
        border-radius: 1.4mm;
        z-index: 2;
    }
    .meta-tbl { width: 100%; height: 6.3mm; border-collapse: collapse; }
    .meta-id-td { vertical-align: middle; text-align: left; }
    .meta-batch-td { vertical-align: middle; text-align: right; white-space: nowrap; }
    .front-meta-lbl {
        font-size: 3.6pt;
        font-weight: bold;
        letter-spacing: 0.16pt;
        color: #64748b;
        line-height: 1.1;
    }
    .front-id-num {
        font-family: "DejaVu Sans Mono", "DejaVu Sans", monospace;
        font-size: 6.6pt;
        font-weight: bold;
        letter-spacing: 0.12pt;
        color: #0c1f3d;
        line-height: 1.2;
        margin-top: 0.35mm;
    }
    .front-batch {
        display: inline-block;
        padding: 0.85mm 1.7mm;
        border-radius: 1.05mm;
        background: #0c1f3d;
        color: #f5c542;
        font-size: 4.7pt;
        font-weight: bold;
        letter-spacing: 0.16pt;
    }
    .front-footer {
        position: absolute;
        bottom: 0;
        left: 0;
        right: 0;
        height: 4.95mm;
        background: #08162b;
        border-top: 0.3mm solid #f5c542;
        z-index: 2;
    }
    .footer-tbl { width: 100%; height: 4.65mm; border-collapse: collapse; }
    .footer-left-td {
        padding-left: 3.9mm;
        vertical-align: middle;
        font-size: 3.55pt;
        font-weight: bold;
        letter-spacing: 0.08pt;
        color: #e2e8f0;
        white-space: nowrap;
    }
    .footer-right-td {
        padding-right: 3.9mm;
        vertical-align: middle;
        text-align: right;
        font-size: 3.65pt;
        font-weight: bold;
        letter-spacing: 0.2pt;
        color: #f5c542;
        white-space: nowrap;
    }

    /* ---- BACK SIDE (Official USTP Navy & Gold CR80 Layout) ---- */
    .back-header {
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        height: 8.4mm;
        background: #0c1f3d;
        z-index: 2;
    }
    .back-header-tbl { width: 100%; height: 8.4mm; border-collapse: collapse; }
    .back-header-left {
        padding-left: 3.9mm;
        vertical-align: middle;
        font-size: 6.4pt;
        font-weight: bold;
        letter-spacing: 0.45pt;
        color: #ffffff;
        white-space: nowrap;
    }
    .back-header-tag {
        padding-right: 3.9mm;
        vertical-align: middle;
        text-align: right;
        font-size: 4.1pt;
        font-weight: bold;
        letter-spacing: 0.25pt;
        color: #f5c542;
        white-space: nowrap;
    }
    .gold-bar-back {
        position: absolute;
        top: 8.4mm;
        left: 0;
        right: 0;
        height: 0.9mm;
        background: #f5c542;
        z-index: 2;
    }
    .back-divider {
        position: absolute;
        left: 50.9mm;
        top: 11.3mm;
        width: 0.22mm;
        height: 39.2mm;
        background: #e2e8f0;
        z-index: 1;
    }
    .back-details {
        position: absolute;
        left: 3.9mm;
        top: 11.1mm;
        width: 44.8mm;
        z-index: 2;
    }
    .back-pair-tbl { width: 100%; border-collapse: collapse; }
    .back-field { margin-top: 1.15mm; }
    .back-lbl {
        font-size: 3.6pt;
        font-weight: bold;
        letter-spacing: 0.14pt;
        color: #64748b;
        line-height: 1.1;
    }
    .back-val {
        font-size: 5.0pt;
        font-weight: bold;
        color: #0f172a;
        line-height: 1.22;
        margin-top: 0.18mm;
        word-wrap: break-word;
    }
    .back-val-clamp {
        max-height: 5.4mm;
        overflow: hidden;
    }
    .back-emergency {
        position: absolute;
        left: 3.9mm;
        bottom: 3.3mm;
        width: 44.8mm;
        padding: 1.05mm 1.45mm;
        background: #fefce8;
        border: 0.2mm solid #fde68a;
        border-left: 0.65mm solid #f5c542;
        border-radius: 1.1mm;
        z-index: 2;
    }
    .back-em-lbl {
        font-size: 3.45pt;
        font-weight: bold;
        letter-spacing: 0.1pt;
        color: #92400e;
        line-height: 1.15;
    }
    .back-em-val {
        font-size: 5.0pt;
        font-weight: bold;
        color: #0c1f3d;
        line-height: 1.2;
        margin-top: 0.35mm;
        white-space: nowrap;
        overflow: hidden;
    }
    .back-em-num {
        font-family: "DejaVu Sans Mono", "DejaVu Sans", monospace;
        font-size: 4.7pt;
        font-weight: bold;
        color: #334155;
        line-height: 1.15;
        margin-top: 0.18mm;
    }
    .back-cert {
        position: absolute;
        left: 53.3mm;
        right: 3.9mm;
        top: 11.1mm;
        padding: 1.45mm 1.55mm;
        border-radius: 1.3mm;
        background: #f8fafc;
        border: 0.2mm solid #dbe5ee;
        border-top: 0.5mm solid #0c1f3d;
        font-size: 4.0pt;
        font-weight: bold;
        line-height: 1.34;
        color: #334155;
        text-align: center;
        word-wrap: break-word;
        z-index: 2;
    }
    .back-cert-assoc {
        margin-top: 0.5mm;
        font-size: 4.2pt;
        font-weight: bold;
        color: #0c1f3d;
    }
    .back-sig-block {
        position: absolute;
        left: 53.3mm;
        right: 3.9mm;
        bottom: 3.5mm;
        text-align: center;
        z-index: 2;
    }
    .back-sig-line {
        width: 88%;
        margin: 0 auto 0.8mm auto;
        border-bottom: 0.26mm solid #0c1f3d;
        padding-bottom: 0.2mm;
    }
    .back-sig-name {
        font-size: 4.7pt;
        font-weight: bold;
        color: #0c1f3d;
        line-height: 1.18;
        word-wrap: break-word;
    }
    .back-sig-title {
        font-size: 3.65pt;
        font-weight: bold;
        color: #64748b;
        line-height: 1.22;
        margin-top: 0.3mm;
        word-wrap: break-word;
    }
    .back-bottom-bar {
        position: absolute;
        bottom: 0;
        left: 0;
        right: 0;
        height: 1.45mm;
        background: #0c1f3d;
        border-right: 21mm solid #f5c542;
        z-index: 2;
    }
</style>
</head>
<body>' . $bodyContent . '</body>
</html>';
    }
}
