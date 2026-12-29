<?php

namespace App\Controllers;

use CodeIgniter\HTTP\ResponseInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\SimpleType\Jc;

class StaffController extends BaseController
{
    public function dashboard(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/Dashboard.html');
    }

    public function alumniManagement(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/AlumniManagement.html');
    }

    public function alumniBatchDetails(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/AlumniBatchDetails.html');
    }

    public function alumniCollegeDetails(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/AlumniCollegeDetails.html');
    }

    public function alumniCourseDetails(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/AlumniCourseDetails.html');
    }

    public function events(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/Events.html');
    }

    public function news(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/News.html');
    }

    public function reports(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/Reports.html');
    }

    private function isReportAuthorized(): bool
    {
        if ($this->isCoordinatorAuthorized()) {
            return true;
        }
        $role = normalize_role(session('auth_user.role') ?? '');
        return is_developer_role($role);
    }

    public function previewCount(): ResponseInterface
    {
        if (! $this->isReportAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        try {
            $raw = $this->request->getJSON(true);
            if (! is_array($raw)) {
                $rawInput = $this->request->getRawInput();
                $raw = is_string($rawInput) ? json_decode($rawInput, true) : [];
            }
            if (! is_array($raw)) {
                $raw = $this->request->getPost();
            }

            $surveyId = (int) ($raw['survey_id'] ?? $raw['surveyId'] ?? 0);
            if ($surveyId <= 0) {
                return $this->response->setJSON([
                    'success' => true,
                    'count' => 0,
                ]);
            }

            // Enforce campus ownership on the selected survey for Head Admin / Coordinator
            $db = \Config\Database::connect();
            $surveyRow = $db->table('surveys')->where('id', $surveyId)->get()->getRowArray();
            if (! is_array($surveyRow)) {
                return $this->response->setStatusCode(404)->setJSON([
                    'success' => false,
                    'message' => 'Selected survey was not found.',
                    'count' => 0,
                ]);
            }
            $previewScopeService = new \App\Services\AssignmentScopeService();
            $previewScope = $previewScopeService->resolveCurrentUserScope();
            if (! $previewScopeService->isAdminOrGlobalScope($previewScope)) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'You do not have permission to access this survey.',
                    'count' => 0,
                ]);
            }
            if ($previewScopeService->isOrgScoped($previewScope)) {
                $userCampusId = (int) ($previewScope['campus_id'] ?? 0);
                $surveyCampusId = (int) ($surveyRow['campus_id'] ?? 0);
                if ($userCampusId <= 0 || $surveyCampusId !== $userCampusId) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'You do not have permission to access this survey.',
                        'count' => 0,
                    ]);
                }
            }

            $filters = is_array($raw['filters'] ?? null) ? $raw['filters'] : [];
            $filters = $this->applyCoordinatorReportScope($filters);
            $matchingResponses = $this->getMatchingSurveyResponses($surveyId, $filters);
            $programGroups = $this->getAlumniProgramGroups($filters, $surveyId, $matchingResponses, true);
            $totalAlumni = array_sum(array_map(static fn (array $g): int => (int) ($g['total'] ?? 0), $programGroups));

            return $this->response->setJSON([
                'success' => true,
                'count' => $totalAlumni,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'Error calculating preview count: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to calculate preview count right now. Please try again later.',
                'count' => 0,
            ]);
        }
    }

    /**
     * Unified live data endpoint for the Head Admin Reports Hub.
     * Returns all 3 live report datasets (Alumni Tracer, Graphs, Raw Data & Numbers)
     * plus cascading filter options, without requiring file export.
     */
    public function liveReportData(): ResponseInterface
    {
        if (! $this->isReportAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        try {
            $raw = $this->request->getJSON(true);
            if (! is_array($raw) || empty($raw)) {
                $raw = array_merge($this->request->getGet() ?? [], $this->request->getPost() ?? []);
            }

            $db = \Config\Database::connect();
            $scopeService = new \App\Services\AssignmentScopeService();
            $userScope = $scopeService->resolveCurrentUserScope();

            if (! $scopeService->isAdminOrGlobalScope($userScope) || ($scopeService->isOrgScoped($userScope) && (int) ($userScope['campus_id'] ?? 0) <= 0)) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => (string) ($userScope['message'] ?? 'Forbidden.'),
                ]);
            }

            // 1. Load campus-scoped surveys list with role-scoped response counts
            $coordScope = $this->resolveCoordinatorReportScope();
            $isCoordinator = ($coordScope !== null);

            $surveyBuilder = $db->table('surveys s')
                ->select('s.id, s.title, s.description, s.status, s.created_at, s.campus_id')
                ->orderBy('s.created_at', 'DESC')
                ->orderBy('s.id', 'DESC');
            if ($scopeService->isOrgScoped($userScope)) {
                $surveyBuilder->where('s.campus_id', (int) $userScope['campus_id']);
            }
            $surveyRows = $surveyBuilder->get()->getResultArray();

            // Preload scoped alumni (also builds cascading filter options)
            $alOptBuilder = $db->table('alumni a')
                ->select('a."Email", a.alumni_id, a."GraduationYear", c."College_Name", c."Abbreviation" as college_abbr, d."Department_Name", d."Abbreviation" as dept_abbr')
                ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
                ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left');
            if ($scopeService->isOrgScoped($userScope)) {
                $scopeService->applyAlumniScope($alOptBuilder, $userScope, 'a', 'c', 'd');
            }
            $alOptRows = $alOptBuilder->get()->getResultArray();

            $scopedEmailSet = [];
            $scopedAccountSet = [];
            $collegesMap = [];
            $coursesMap = [];
            $batchesMap = [];
            foreach ($alOptRows as $row) {
                $emKey = strtolower(trim((string) ($row['Email'] ?? '')));
                if ($emKey !== '') {
                    $scopedEmailSet[$emKey] = true;
                }
                $accKey = strtolower(trim((string) ($row['alumni_id'] ?? '')));
                if ($accKey !== '') {
                    $scopedAccountSet[$accKey] = true;
                }

                $cName = trim((string) ($row['College_Name'] ?? ''));
                $cAbbr = trim((string) ($row['college_abbr'] ?? ''));
                $dName = trim((string) ($row['Department_Name'] ?? ''));
                $dAbbr = trim((string) ($row['dept_abbr'] ?? ''));
                $yr = trim((string) ($row['GraduationYear'] ?? ''));

                if ($cName !== '') {
                    $collegesMap[$cName] = ['name' => $cName, 'abbr' => $cAbbr !== '' ? $cAbbr : $cName];
                }
                if ($dName !== '') {
                    $coursesMap[$dName] = [
                        'name'    => $dName,
                        'abbr'    => $dAbbr !== '' ? $dAbbr : $dName,
                        'college' => $cName,
                    ];
                }
                if ($yr !== '') {
                    $batchesMap[$yr] = $yr;
                }
            }
            ksort($collegesMap);
            ksort($coursesMap);
            krsort($batchesMap);

            $surveyIds = array_values(array_filter(array_map(static fn (array $s): int => (int) ($s['id'] ?? 0), $surveyRows)));
            $respCountBySurvey = [];
            if (! empty($surveyIds)) {
                if ($isCoordinator) {
                    $rcRows = $db->table('responses')
                        ->select('survey_id, user_email, user_id')
                        ->whereIn('survey_id', $surveyIds)
                        ->get()
                        ->getResultArray();
                    foreach ($rcRows as $rc) {
                        $em = strtolower(trim((string) ($rc['user_email'] ?? '')));
                        $uid = strtolower(trim((string) ($rc['user_id'] ?? '')));
                        if (($em !== '' && isset($scopedEmailSet[$em])) || ($uid !== '' && isset($scopedAccountSet[$uid]))) {
                            $sidKey = (int) ($rc['survey_id'] ?? 0);
                            $respCountBySurvey[$sidKey] = ($respCountBySurvey[$sidKey] ?? 0) + 1;
                        }
                    }
                } else {
                    $rcRows = $db->table('responses')
                        ->select('survey_id, COUNT(*) as cnt')
                        ->whereIn('survey_id', $surveyIds)
                        ->groupBy('survey_id')
                        ->get()
                        ->getResultArray();
                    foreach ($rcRows as $rc) {
                        $respCountBySurvey[(int) ($rc['survey_id'] ?? 0)] = (int) ($rc['cnt'] ?? 0);
                    }
                }
            }

            $surveysList = [];
            foreach ($surveyRows as $sr) {
                $sid = (int) ($sr['id'] ?? 0);
                $surveysList[] = [
                    'id'             => $sid,
                    'title'          => (string) ($sr['title'] ?? ('Survey #' . $sid)),
                    'status'         => (string) ($sr['status'] ?? ''),
                    'created_at'     => (string) ($sr['created_at'] ?? ''),
                    'response_count' => $respCountBySurvey[$sid] ?? 0,
                ];
            }

            // Resolve requested or default survey (prefer most recent survey with responses, else latest survey)
            $requestedSurveyId = (int) ($raw['survey_id'] ?? $raw['surveyId'] ?? 0);
            $selectedSurvey = null;
            if ($requestedSurveyId > 0) {
                foreach ($surveysList as $sItem) {
                    if ((int) $sItem['id'] === $requestedSurveyId) {
                        $selectedSurvey = $sItem;
                        break;
                    }
                }
                if ($selectedSurvey === null) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'Selected survey was not found or is outside your campus scope.',
                    ]);
                }
            } elseif (! empty($surveysList)) {
                foreach ($surveysList as $sItem) {
                    if ($sItem['response_count'] > 0) {
                        $selectedSurvey = $sItem;
                        break;
                    }
                }
                if ($selectedSurvey === null) {
                    $selectedSurvey = $surveysList[0];
                }
            }

            $surveyId = $selectedSurvey ? (int) $selectedSurvey['id'] : 0;

            // 3. Parse filters
            $filters = is_array($raw['filters'] ?? null) ? $raw['filters'] : [
                'graduation_year' => (string) ($raw['graduation_year'] ?? ''),
                'college'         => (string) ($raw['college'] ?? ''),
                'course'          => (string) ($raw['course'] ?? ($raw['department'] ?? '')),
                'review_status'   => (string) ($raw['review_status'] ?? 'all'),
                'date_from'       => (string) ($raw['date_from'] ?? ''),
                'date_to'         => (string) ($raw['date_to'] ?? ''),
                'search_query'    => (string) ($raw['search_query'] ?? ''),
            ];
            $filters = $this->applyCoordinatorReportScope($filters);
            $employmentFilter = trim((string) ($raw['employment_status'] ?? ($filters['employment_status'] ?? 'all')));

            // 4. Load survey questions & categories (excluding image-type questions)
            $categoriesMap = [];
            $selectedQuestions = [];
            if ($surveyId > 0) {
                $questionRows = $db->table('questions q')
                    ->select('q.id, q.category_id, q.question_text, q.question_type, q.rating_min, q.rating_max, q.rating_min_label, q.rating_max_label, cat.category_name, cat.order_number as cat_order, cat.description as cat_desc')
                    ->join('categories cat', 'cat.id = q.category_id', 'inner')
                    ->where('cat.survey_id', $surveyId)
                    ->where('q.question_type !=', 'image')
                    ->orderBy('cat.order_number', 'ASC')
                    ->orderBy('q.id', 'ASC')
                    ->get()
                    ->getResultArray();

                foreach ($questionRows as $row) {
                    if (strtolower(trim((string) ($row['question_type'] ?? ''))) === 'image') {
                        continue;
                    }
                    $catId = (int) ($row['category_id'] ?? 0);
                    $catName = trim((string) ($row['category_name'] ?? 'General Information'));
                    if ($catName === '') {
                        $catName = 'General Information';
                    }
                    if (! isset($categoriesMap[$catId])) {
                        $categoriesMap[$catId] = [
                            'id'          => $catId,
                            'name'        => $catName,
                            'description' => (string) ($row['cat_desc'] ?? ''),
                            'questions'   => [],
                        ];
                    }
                    $qItem = [
                        'id'               => (int) $row['id'],
                        'categoryId'       => $catId,
                        'categoryName'     => $catName,
                        'text'             => (string) ($row['question_text'] ?? ''),
                        'type'             => (string) ($row['question_type'] ?? 'text'),
                        'rating_min'       => isset($row['rating_min']) ? (int) $row['rating_min'] : null,
                        'rating_max'       => isset($row['rating_max']) ? (int) $row['rating_max'] : null,
                        'rating_min_label' => (string) ($row['rating_min_label'] ?? ''),
                        'rating_max_label' => (string) ($row['rating_max_label'] ?? ''),
                    ];
                    $categoriesMap[$catId]['questions'][] = $qItem;
                    $selectedQuestions[] = $qItem;
                }
            }
            $selectedCategories = array_values($categoriesMap);

            // 5. Compute matching responses, program groups (Alumni Tracer), and category choice statistics (Graphs + Raw Numbers)
            $matchingResponses = $surveyId > 0
                ? $this->getMatchingSurveyResponses($surveyId, $filters, array_column($selectedQuestions, 'id'))
                : [];
            $programGroups = $this->getAlumniProgramGroups($filters, $surveyId, $matchingResponses, true);

            // Apply optional employment_status filter to tracer graduate rows & recompute summaries cleanly
            $empNorm = strtolower($employmentFilter);
            $filteredProgramGroups = [];
            $collegeSummaryMap = [];
            $batchSummaryMap = [];
            $tracerRoster = [];

            $totalAlumni = 0;
            $employedTotal = 0;
            $unemployedTotal = 0;
            $notTrackedTotal = 0;
            $liveGenderRecords = [];
            $liveEmploymentByKey = [];
            $liveSectorCounts = [];
            $liveIndustryCounts = [];
            $liveAlumniSeq = 0;

            foreach ($programGroups as $grp) {
                $grads = is_array($grp['graduates'] ?? null) ? $grp['graduates'] : [];
                $keptGrads = [];
                $pEmp = 0;
                $pUnemp = 0;
                $pNt = 0;

                foreach ($grads as $g) {
                    $st = (string) ($g['status'] ?? 'Not Tracked');
                    if ($empNorm !== '' && $empNorm !== 'all' && strtolower($st) !== $empNorm) {
                        continue;
                    }
                    $keptGrads[] = $g;
                    $totalAlumni++;
                    $liveAlumniSeq++;
                    $liveKey = 'lr:' . $liveAlumniSeq;
                    $liveGenderRecords[] = [
                        'key' => $liveKey,
                        'sex' => isset($g['sex']) ? (string) $g['sex'] : null,
                    ];
                    $clsVal = isset($g['classification']) ? (string) $g['classification'] : '';
                    if ($clsVal !== '') {
                        $liveEmploymentByKey[$liveKey] = $clsVal;
                    } elseif ($st === 'Self-Employed') {
                        $liveEmploymentByKey[$liveKey] = 'self_employed';
                    } elseif ($st === 'Employed') {
                        $liveEmploymentByKey[$liveKey] = 'employed';
                    } elseif ($st === 'Unemployed') {
                        $liveEmploymentByKey[$liveKey] = 'unemployed';
                    }
                    if ($st !== 'Unemployed') {
                        $sKey = trim((string) ($g['sectorKey'] ?? ''));
                        if ($sKey !== '') {
                            $liveSectorCounts[$sKey] = ($liveSectorCounts[$sKey] ?? 0) + 1;
                        }
                        $indLbl = trim((string) ($g['industry'] ?? ''));
                        if ($indLbl !== '') {
                            $liveIndustryCounts[$indLbl] = ($liveIndustryCounts[$indLbl] ?? 0) + 1;
                        }
                    }
                    if ($st === 'Employed' || $st === 'Self-Employed') {
                        $pEmp++;
                        $employedTotal++;
                    } elseif ($st === 'Unemployed') {
                        $pUnemp++;
                        $unemployedTotal++;
                    } else {
                        $pNt++;
                        $notTrackedTotal++;
                    }

                    $gCollege = trim((string) ($g['college'] ?? ($grp['college'] ?? ''))) ?: 'Unassigned College';
                    $gCollegeAbbr = trim((string) ($g['collegeAbbr'] ?? ($grp['collegeAbbr'] ?? ''))) ?: $gCollege;
                    if (! isset($collegeSummaryMap[$gCollege])) {
                        $collegeSummaryMap[$gCollege] = [
                            'college'     => $gCollege,
                            'collegeAbbr' => $gCollegeAbbr,
                            'total'       => 0,
                            'employed'    => 0,
                            'unemployed'  => 0,
                            'notTracked'  => 0,
                        ];
                    }
                    $collegeSummaryMap[$gCollege]['total']++;
                    if ($st === 'Employed' || $st === 'Self-Employed') {
                        $collegeSummaryMap[$gCollege]['employed']++;
                    } elseif ($st === 'Unemployed') {
                        $collegeSummaryMap[$gCollege]['unemployed']++;
                    } else {
                        $collegeSummaryMap[$gCollege]['notTracked']++;
                    }

                    $gBatch = trim((string) ($g['batch'] ?? '')) ?: 'Unknown';
                    if (! isset($batchSummaryMap[$gBatch])) {
                        $batchSummaryMap[$gBatch] = [
                            'batch'      => $gBatch,
                            'total'      => 0,
                            'employed'   => 0,
                            'unemployed' => 0,
                            'notTracked' => 0,
                        ];
                    }
                    $batchSummaryMap[$gBatch]['total']++;
                    if ($st === 'Employed' || $st === 'Self-Employed') {
                        $batchSummaryMap[$gBatch]['employed']++;
                    } elseif ($st === 'Unemployed') {
                        $batchSummaryMap[$gBatch]['unemployed']++;
                    } else {
                        $batchSummaryMap[$gBatch]['notTracked']++;
                    }

                    $tracerRoster[] = [
                        'name'          => (string) ($g['name'] ?? ''),
                        'alumniId'      => (string) ($g['alumniId'] ?? ''),
                        'email'         => (string) ($g['email'] ?? ''),
                        'sex'           => \App\Services\AnalyticsService::normalizeGender(isset($g['sex']) ? (string) $g['sex'] : null),
                        'batch'         => $gBatch,
                        'college'       => $gCollege,
                        'collegeAbbr'   => $gCollegeAbbr,
                        'programName'   => (string) ($grp['programName'] ?? ''),
                        'programAbbr'   => (string) ($grp['programAbbr'] ?? ''),
                        'status'        => $st,
                        'employment'    => (string) ($g['employment'] ?? ''),
                        'sector'        => (string) ($g['sectorLabel'] ?? ''),
                        'industry'      => (string) ($g['industry'] ?? ''),
                        'supportingDoc' => (string) ($g['supportingDoc'] ?? ''),
                    ];
                }

                if (empty($keptGrads)) {
                    continue;
                }

                $pTotal = count($keptGrads);
                $pTracked = $pEmp + $pUnemp;
                $filteredProgramGroups[] = [
                    'programName'     => (string) ($grp['programName'] ?? ''),
                    'programAbbr'     => (string) ($grp['programAbbr'] ?? ''),
                    'college'         => (string) ($grp['college'] ?? ''),
                    'collegeAbbr'     => (string) ($grp['collegeAbbr'] ?? ''),
                    'total'           => $pTotal,
                    'trackedCount'    => $pTracked,
                    'employedCount'   => $pEmp,
                    'unemployedCount' => $pUnemp,
                    'notTrackedCount' => $pNt,
                    'trackingRate'    => $pTotal > 0 ? round(($pTracked / $pTotal) * 100, 1) : 0.0,
                    'employmentRate'  => $pTracked > 0 ? round(($pEmp / $pTracked) * 100, 1) : 0.0,
                ];
            }

            // Finalize college and batch summary rates
            $collegeSummary = [];
            foreach ($collegeSummaryMap as $cItem) {
                $tracked = $cItem['employed'] + $cItem['unemployed'];
                $cItem['tracked'] = $tracked;
                $cItem['trackingRate'] = $cItem['total'] > 0 ? round(($tracked / $cItem['total']) * 100, 1) : 0.0;
                $cItem['employmentRate'] = $tracked > 0 ? round(($cItem['employed'] / $tracked) * 100, 1) : 0.0;
                $collegeSummary[] = $cItem;
            }
            usort($collegeSummary, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

            $batchSummary = [];
            foreach ($batchSummaryMap as $bItem) {
                $tracked = $bItem['employed'] + $bItem['unemployed'];
                $bItem['tracked'] = $tracked;
                $bItem['trackingRate'] = $bItem['total'] > 0 ? round(($tracked / $bItem['total']) * 100, 1) : 0.0;
                $bItem['employmentRate'] = $tracked > 0 ? round(($bItem['employed'] / $tracked) * 100, 1) : 0.0;
                $batchSummary[] = $bItem;
            }
            usort($batchSummary, static fn (array $a, array $b): int => strcmp($b['batch'], $a['batch']));

            // Build category question choice stats for Graphs & Raw Numbers
            $categoriesWithStats = ($surveyId > 0 && ! empty($selectedCategories))
                ? $this->buildCategoryQuestionChoiceStatistics($db, $selectedCategories, $selectedQuestions, $matchingResponses)
                : [];

            // Normalize choiceStats/totalResponses aliases + attach per-choice department breakdown
            foreach ($categoriesWithStats as &$catStat) {
                if (! isset($catStat['questions']) || ! is_array($catStat['questions'])) {
                    continue;
                }
                foreach ($catStat['questions'] as &$qStat) {
                    $choiceStats = is_array($qStat['choiceStats'] ?? null) ? $qStat['choiceStats'] : [];
                    $collegeMatrix = is_array($qStat['collegeMatrix'] ?? null) ? $qStat['collegeMatrix'] : [];

                    // Collect per-choice department counts (filtered to coordinator's college when applicable)
                    $deptCountsByChoice = [];
                    foreach ($collegeMatrix as $colMat) {
                        if ($isCoordinator && ! empty($coordScope['college_id']) && (int) ($colMat['id'] ?? 0) !== (int) $coordScope['college_id']) {
                            continue;
                        }
                        foreach (($colMat['departments'] ?? []) as $dMat) {
                            $dAbbr = (string) ($dMat['abbr'] ?? ($dMat['name'] ?? 'DEPT'));
                            $dName = (string) ($dMat['name'] ?? $dAbbr);
                            foreach (($dMat['items'] ?? []) as $di) {
                                $lbl = (string) ($di['label'] ?? '');
                                $cnt = (int) ($di['count'] ?? 0);
                                if ($lbl !== '' && $cnt > 0) {
                                    $deptCountsByChoice[$lbl][$dAbbr] = [
                                        'abbr'  => $dAbbr,
                                        'name'  => $dName,
                                        'count' => ($deptCountsByChoice[$lbl][$dAbbr]['count'] ?? 0) + $cnt,
                                    ];
                                }
                            }
                        }
                    }

                    foreach ($choiceStats as &$cStat) {
                        $cLbl = (string) ($cStat['choice'] ?? '');
                        $cTotal = max(1, (int) ($cStat['count'] ?? 0));
                        $deptList = array_values($deptCountsByChoice[$cLbl] ?? []);
                        foreach ($deptList as &$dl) {
                            $dl['percentage'] = round(($dl['count'] / $cTotal) * 100, 1);
                        }
                        unset($dl);
                        $cStat['departments'] = $deptList;
                    }
                    unset($cStat);

                    $qStat['choices'] = $choiceStats;
                    $qStat['choiceStats'] = $choiceStats;
                    $qStat['total_responses'] = (int) ($qStat['totalResponses'] ?? 0);
                }
                unset($qStat);
            }
            unset($catStat);

            $trackedTotal = $employedTotal + $unemployedTotal;

            $scopeMeta = [
                'is_coordinator' => $isCoordinator,
                'campus_name'    => (string) ($userScope['campus_name'] ?? ''),
                'college_id'     => $isCoordinator ? (int) ($coordScope['college_id'] ?? 0) : 0,
                'college_name'   => $isCoordinator ? (string) ($coordScope['college'] ?? '') : '',
                'college_abbr'   => $isCoordinator ? (string) ($userScope['college_abbr'] ?? ($coordScope['college'] ?? '')) : '',
            ];

            return $this->response->setJSON([
                'success'         => true,
                'scope'           => $scopeMeta,
                'surveys'         => $surveysList,
                'selected_survey' => $selectedSurvey,
                'filter_options'  => [
                    'colleges'   => array_values($collegesMap),
                    'courses'    => array_values($coursesMap),
                    'batches'    => array_values($batchesMap),
                    'categories' => array_map(static fn (array $c): array => [
                        'id'   => (int) ($c['id'] ?? 0),
                        'name' => (string) ($c['name'] ?? ''),
                    ], $selectedCategories),
                ],
                'summary' => [
                    'total_alumni'      => $totalAlumni,
                    'tracked_count'     => $trackedTotal,
                    'employed_count'    => $employedTotal,
                    'unemployed_count'  => $unemployedTotal,
                    'not_tracked_count' => $notTrackedTotal,
                    'tracking_rate'     => $totalAlumni > 0 ? round(($trackedTotal / $totalAlumni) * 100, 1) : 0.0,
                    'employment_rate'   => $trackedTotal > 0 ? round(($employedTotal / $trackedTotal) * 100, 1) : 0.0,
                    'response_count'    => count($matchingResponses),
                    'programs_count'    => count($filteredProgramGroups),
                    'colleges_count'    => count($collegeSummary),
                    'batches_count'     => count($batchSummary),
                ],
                'alumni_tracer' => [
                    'program_groups'  => $filteredProgramGroups,
                    'college_summary' => $collegeSummary,
                    'batch_summary'   => $batchSummary,
                    'roster'          => $tracerRoster,
                ],
                'graphs' => [
                    'categories' => $categoriesWithStats,
                ],
                'raw_data' => [
                    'questions' => $selectedQuestions,
                    'responses' => $matchingResponses,
                ],
                'genderAnalytics'   => \App\Services\AnalyticsService::buildGenderAnalytics($liveGenderRecords, $liveEmploymentByKey),
                'sectorAnalytics'   => \App\Services\AnalyticsService::buildSectorAnalytics($liveSectorCounts),
                'industryAnalytics' => \App\Services\AnalyticsService::buildIndustryAnalytics($liveIndustryCounts, 10),
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'StaffController::liveReportData failed: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to load live report data right now. Please try again later.',
            ]);
        }
    }

    public function generate(): ResponseInterface
    {
        if (! $this->isReportAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        try {
            $jsonData = $this->request->getJSON(true);
            if (! is_array($jsonData)) {
                $rawInput = $this->request->getRawInput();
                $jsonData = is_string($rawInput) ? json_decode($rawInput, true) : [];
            }
            if (! is_array($jsonData) || empty($jsonData)) {
                $jsonData = $this->request->getPost();
            }

            if (! is_array($jsonData) || empty($jsonData)) {
                return $this->response->setStatusCode(400)->setJSON([
                    'success' => false,
                    'message' => 'Invalid data provided for report generation.',
                ]);
            }

            // Check if this is a survey report request
            $surveyId = (int) ($jsonData['survey_id'] ?? $jsonData['surveyId'] ?? 0);
            if ($surveyId > 0) {
                return $this->generateSurveyReport($jsonData);
            }

            // Fallback for legacy alumni general report
            return $this->generateLegacyAlumniReport($jsonData);

        } catch (\Throwable $e) {
            log_message('error', 'Error generating report: {msg}', ['msg' => $e->getMessage()]);
            \App\Models\Activity_Model::record(
                'Generated Report',
                'reports',
                'Report generation failed due to a server error.',
                [
                    'error_message' => $e->getMessage(),
                    'status'        => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to generate the report right now. Please try again later.',
            ]);
        }
    }

    /**
     * Survey-Based Multi-Step Custom Report Generator
     */
    private function generateSurveyReport(array $payload): ResponseInterface
    {
        $db = \Config\Database::connect();
        $surveyId = (int) ($payload['survey_id'] ?? $payload['surveyId'] ?? 0);

        $survey = $db->table('surveys')->where('id', $surveyId)->get()->getRowArray();
        if (! is_array($survey)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Selected survey was not found.',
            ]);
        }

        $reportScopeService = new \App\Services\AssignmentScopeService();
        $reportScope = $reportScopeService->resolveCurrentUserScope();
        if (! $reportScopeService->isAdminOrGlobalScope($reportScope)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'You do not have permission to generate reports for this survey.',
            ]);
        }
        if ($reportScopeService->isOrgScoped($reportScope)) {
            $userCampusId = (int) ($reportScope['campus_id'] ?? 0);
            $surveyCampusId = (int) ($survey['campus_id'] ?? 0);
            if ($userCampusId <= 0 || $surveyCampusId !== $userCampusId) {
                \App\Models\Activity_Model::recordSecurity(
                    'Blocked Cross-Campus Survey Report Access',
                    'reports',
                    "Attempted to generate report for Survey #{$surveyId} outside assigned campus.",
                    ['affected_record_id' => (string) $surveyId, 'campus_id' => $userCampusId ?: null],
                    $this->request
                );
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'You do not have permission to generate reports for this survey.',
                ]);
            }
        }

        $actorName = trim((string) (session('auth_user.name') ?? 'Staff'));
        $surveyTitle = (string) ($survey['title'] ?? ('Survey #' . $surveyId));
        \App\Models\Activity_Model::record(
            'Generated Survey Report',
            'reports',
            "{$actorName} generated a report for survey \"{$surveyTitle}\".",
            [
                'affected_record_id' => (string) $surveyId,
                'survey_title'       => $surveyTitle,
                'status'             => 'success',
            ],
            $this->request
        );

        $selectedQuestionIds = array_values(array_filter(array_map('intval', (array) ($payload['selected_questions'] ?? $payload['selectedQuestions'] ?? []))));

        // Fetch selected questions strictly belonging to this survey's categories
        $questionRows = [];
        if (! empty($selectedQuestionIds)) {
            $questionRows = $db->table('questions q')
                ->select('q.id, q.category_id, q.question_text, q.question_type, q.rating_min, q.rating_max, q.rating_min_label, q.rating_max_label, cat.category_name, cat.order_number as cat_order, cat.description as cat_desc')
                ->join('categories cat', 'cat.id = q.category_id', 'inner')
                ->where('cat.survey_id', $surveyId)
                ->whereIn('q.id', $selectedQuestionIds)
                ->where('q.question_type !=', 'image')
                ->orderBy('cat.order_number', 'ASC')
                ->orderBy('q.id', 'ASC')
                ->get()
                ->getResultArray();
        } else {
            $questionRows = $db->table('questions q')
                ->select('q.id, q.category_id, q.question_text, q.question_type, q.rating_min, q.rating_max, q.rating_min_label, q.rating_max_label, cat.category_name, cat.order_number as cat_order, cat.description as cat_desc')
                ->join('categories cat', 'cat.id = q.category_id', 'inner')
                ->where('cat.survey_id', $surveyId)
                ->where('q.question_type !=', 'image')
                ->orderBy('cat.order_number', 'ASC')
                ->orderBy('q.id', 'ASC')
                ->get()
                ->getResultArray();
        }

        // Extra defensive filter for questions that accept images
        $questionRows = array_values(array_filter($questionRows, static function (array $row): bool {
            return strtolower(trim((string) ($row['question_type'] ?? ''))) !== 'image';
        }));

        // Group questions under categories
        $categoriesMap = [];
        $selectedQuestions = [];
        foreach ($questionRows as $row) {
            $catId = (int) ($row['category_id'] ?? 0);
            $catName = trim((string) ($row['category_name'] ?? 'General Information'));
            if ($catName === '') $catName = 'General Information';

            if (! isset($categoriesMap[$catId])) {
                $categoriesMap[$catId] = [
                    'id' => $catId,
                    'name' => $catName,
                    'description' => (string) ($row['cat_desc'] ?? ''),
                    'questions' => [],
                ];
            }

            $qItem = [
                'id' => (int) $row['id'],
                'categoryId' => $catId,
                'categoryName' => $catName,
                'text' => (string) ($row['question_text'] ?? ''),
                'type' => (string) ($row['question_type'] ?? 'text'),
                'rating_min' => isset($row['rating_min']) ? (int) $row['rating_min'] : null,
                'rating_max' => isset($row['rating_max']) ? (int) $row['rating_max'] : null,
                'rating_min_label' => (string) ($row['rating_min_label'] ?? ''),
                'rating_max_label' => (string) ($row['rating_max_label'] ?? ''),
            ];

            $categoriesMap[$catId]['questions'][] = $qItem;
            $selectedQuestions[] = $qItem;
        }

        $selectedCategories = array_values($categoriesMap);
        $filters = is_array($payload['filters'] ?? null) ? $payload['filters'] : [];
        $filters = $this->applyCoordinatorReportScope($filters);
        $matchingResponses = $this->getMatchingSurveyResponses($surveyId, $filters, array_column($selectedQuestions, 'id'));
        $programGroups = $this->getAlumniProgramGroups($filters, $surveyId, $matchingResponses, true);

        // Compile Choice & Response Statistics (Category -> Question -> Choices & number of responses)
        $selectedCategories = $this->buildCategoryQuestionChoiceStatistics(
            $db,
            $selectedCategories,
            $selectedQuestions,
            $matchingResponses
        );

        $reportType = strtolower(trim((string) ($payload['report_type'] ?? $payload['reportType'] ?? 'alumni_tracer')));
        if (! in_array($reportType, ['alumni_tracer', 'graphs', 'raw_numbers'], true)) {
            $reportType = 'alumni_tracer';
        }

        $format = strtolower(trim((string) ($payload['format'] ?? 'pdf')));
        $cleanTitle = preg_replace('/[^a-zA-Z0-9_-]+/', '_', trim((string) ($survey['title'] ?? 'survey')));

        $typePrefixMap = [
            'alumni_tracer' => 'Alumni_Tracer_Report_',
            'graphs' => 'Survey_Graphs_Report_',
            'raw_numbers' => 'Survey_Raw_Numbers_Report_',
        ];
        $prefix = $typePrefixMap[$reportType] ?? 'Survey_Report_';
        $campusSlug = '';
        if ($reportScope !== null && ! empty($reportScope['campus_name'])) {
            $cleanCampus = preg_replace('/[^a-zA-Z0-9_-]+/', '_', trim((string) $reportScope['campus_name']));
            if ($cleanCampus !== '' && $cleanCampus !== '_') {
                $campusSlug = trim($cleanCampus, '_') . '_';
            }
        }
        $filename = $prefix . $campusSlug . $cleanTitle . '_' . date('Y-m-d_His');

        switch ($reportType) {
            case 'graphs':
                switch ($format) {
                    case 'csv':
                    case 'excel':
                    case 'xlsx':
                        $file = $this->generateSurveyGraphsSpreadsheetReport($survey, $selectedCategories, $selectedQuestions, $matchingResponses, $filename, $filters);
                        $mimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
                        $extension = 'xlsx';
                        break;
                    case 'docx':
                    case 'word':
                        $file = $this->generateSurveyGraphsDocxReport($survey, $selectedCategories, $selectedQuestions, $matchingResponses, $filename, $filters);
                        $mimeType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
                        $extension = 'docx';
                        break;
                    case 'pdf':
                    default:
                        $file = $this->generateSurveyGraphsPdfReport($survey, $selectedCategories, $selectedQuestions, $matchingResponses, $filename, $filters);
                        $mimeType = 'application/pdf';
                        $extension = 'pdf';
                        break;
                }
                break;

            case 'raw_numbers':
                switch ($format) {
                    case 'csv':
                    case 'excel':
                    case 'xlsx':
                        $file = $this->generateSurveyRawNumbersSpreadsheetReport($survey, $selectedCategories, $selectedQuestions, $matchingResponses, $filename, $filters);
                        $mimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
                        $extension = 'xlsx';
                        break;
                    case 'docx':
                    case 'word':
                        $file = $this->generateSurveyRawNumbersDocxReport($survey, $selectedCategories, $selectedQuestions, $matchingResponses, $filename, $filters);
                        $mimeType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
                        $extension = 'docx';
                        break;
                    case 'pdf':
                    default:
                        $file = $this->generateSurveyRawNumbersPdfReport($survey, $selectedCategories, $selectedQuestions, $matchingResponses, $filename, $filters);
                        $mimeType = 'application/pdf';
                        $extension = 'pdf';
                        break;
                }
                break;

            case 'alumni_tracer':
            default:
                switch ($format) {
                    case 'csv':
                    case 'excel':
                    case 'xlsx':
                        $file = $this->generateSurveyCsvReport($survey, $selectedCategories, $selectedQuestions, $matchingResponses, $filename, $filters, $programGroups);
                        $mimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
                        $extension = 'xlsx';
                        break;
                    case 'docx':
                    case 'word':
                        $file = $this->generateSurveyDocxReport($survey, $selectedCategories, $selectedQuestions, $matchingResponses, $filename, $filters, $programGroups);
                        $mimeType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
                        $extension = 'docx';
                        break;
                    case 'pdf':
                    default:
                        $file = $this->generateSurveyPdfReport($survey, $selectedCategories, $selectedQuestions, $matchingResponses, $filename, $filters, $programGroups);
                        $mimeType = 'application/pdf';
                        $extension = 'pdf';
                        break;
                }
                break;
        }

        return $this->streamAndDeleteReportFile($file, $filename . '.' . $extension, $mimeType);
    }

    /**
     * Stream a generated report file directly to the client and immediately unlink it from disk
     * so no PII report files linger in writable directories.
     */
    private function streamAndDeleteReportFile(string $filePath, string $downloadFilename, string $mimeType): ResponseInterface
    {
        if (! is_file($filePath)) {
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to generate report file.',
            ]);
        }

        $binary = @file_get_contents($filePath);
        @unlink($filePath);

        if ($binary === false) {
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to read generated report file.',
            ]);
        }

        $safeDownloadName = preg_replace('/[^a-zA-Z0-9._-]+/', '_', basename($downloadFilename)) ?: 'report';

        return $this->response
            ->setHeader('Content-Type', $mimeType)
            ->setHeader('Content-Disposition', 'attachment; filename="' . $safeDownloadName . '"')
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->setHeader('Pragma', 'no-cache')
            ->setBody($binary);
    }

    private function createReportTempPath(string $filename, string $extension): string
    {
        $tmpDir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'gv_reports';
        if (! is_dir($tmpDir)) {
            @mkdir($tmpDir, 0750, true);
        }
        $safeName = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $filename) ?: 'report';
        $safeExt = preg_replace('/[^a-z0-9]+/i', '', $extension) ?: 'bin';

        return $tmpDir . DIRECTORY_SEPARATOR . $safeName . '_' . bin2hex(random_bytes(4)) . '.' . $safeExt;
    }

    /**
     * Filters responses by system and survey answer criteria
     * @return array<int, array<string, mixed>>
     */
    private function getMatchingSurveyResponses(int $surveyId, array $filters, array $selectedQuestionIds = []): array
    {
        $db = \Config\Database::connect();

        $scopeService = new \App\Services\AssignmentScopeService();
        $userScope = $scopeService->resolveCurrentUserScope();

        // 1. Fetch raw responses for the survey, enforcing survey campus ownership in SQL for scoped roles
        $respQuery = $db->table('responses r')
            ->select('r.*')
            ->join('surveys s', 's.id = r.survey_id', 'inner')
            ->where('r.survey_id', $surveyId);
        if (! $scopeService->isAdminOrGlobalScope($userScope)) {
            return [];
        }
        if ($scopeService->isOrgScoped($userScope)) {
            $scopeCampusId = (int) ($userScope['campus_id'] ?? 0);
            if ($scopeCampusId <= 0) {
                return [];
            }
            $respQuery->where('s.campus_id', $scopeCampusId);
        }
        $responseRows = $respQuery
            ->orderBy('r.submitted_at', 'DESC')
            ->get()
            ->getResultArray();

        if (empty($responseRows)) {
            return [];
        }

        // 2. Fetch alumni indexed by lowercase email and alumni_id, strictly scoped to the logged-in user's assignment
        $alumniBuilder = $db->table('alumni a')
            ->select('a.*, c.Abbreviation as college_abbr, c.College_Name, d.Department_Name, d.Abbreviation as dept_abbr')
            ->join('colleges c', 'c.College_ID = a.College_ID', 'left')
            ->join('departments d', 'd.Department_ID = a.Department_ID', 'left');

        if ($userScope !== null) {
            $scopeService->applyAlumniScope($alumniBuilder, $userScope, 'a', 'c', 'd');
        }

        $alumniRows = $alumniBuilder
            ->get()
            ->getResultArray();
        $alumniByEmail = [];
        $alumniByAccountId = [];
        foreach ($alumniRows as $al) {
            $emailKey = strtolower(trim((string) ($al['Email'] ?? '')));
            if ($emailKey !== '') {
                $alumniByEmail[$emailKey] = $al;
            }
            $accKey = strtolower(trim((string) ($al['alumni_id'] ?? '')));
            if ($accKey !== '') {
                $alumniByAccountId[$accKey] = $al;
            }
        }

        // If scoped (Head Admin or Coordinator), drop any survey response from outside the user's verified scope
        if ($userScope !== null) {
            $responseRows = array_values(array_filter($responseRows, static function (array $rr) use ($alumniByEmail, $alumniByAccountId): bool {
                $emailKey = strtolower(trim((string) ($rr['user_email'] ?? '')));
                $accKey = strtolower(trim((string) ($rr['user_id'] ?? '')));
                return ($emailKey !== '' && isset($alumniByEmail[$emailKey]))
                    || ($accKey !== '' && isset($alumniByAccountId[$accKey]));
            }));
            if (empty($responseRows)) {
                return [];
            }
        }

        // Extract system filter values
        $filterYear = trim((string) ($filters['graduation_year'] ?? $filters['graduationYear'] ?? ''));
        $filterCollege = trim((string) ($filters['college'] ?? ''));
        $filterCourse = trim((string) ($filters['course'] ?? $filters['department'] ?? ''));
        $filterReviewStatus = strtolower(trim((string) ($filters['review_status'] ?? $filters['reviewStatus'] ?? 'all')));
        $filterDateFrom = trim((string) ($filters['date_from'] ?? $filters['dateFrom'] ?? ''));
        $filterDateTo = trim((string) ($filters['date_to'] ?? $filters['dateTo'] ?? ''));
        $filterSearch = strtolower(trim((string) ($filters['search_query'] ?? $filters['searchQuery'] ?? '')));

        // Answer filters: [question_id => [choice_id / choice_text]]
        $answerFilters = is_array($filters['answer_filters'] ?? $filters['answerFilters'] ?? null)
            ? ($filters['answer_filters'] ?? $filters['answerFilters'])
            : [];

        // 3. Pre-fetch answers ONCE for this survey via indexed JOIN (avoids O(K^2) CI4 whereIn bind expansion)
        $responseIdSet = [];
        foreach ($responseRows as $r) {
            $responseIdSet[(int) $r['id']] = true;
        }
        $answerRows = [];
        if ($responseIdSet !== []) {
            if (! isset($this->surveyAnswersCache[$surveyId])) {
                $this->surveyAnswersCache[$surveyId] = $db->table('answers a')
                    ->select('a.id, a.response_id, a.question_id, a.choice_id, a.answer_text, a.answer_image_path, c.choice_text, q.question_text, q.analytics_key')
                    ->join('responses r_ans', 'r_ans.id = a.response_id', 'inner')
                    ->join('choices c', 'c.id = a.choice_id', 'left')
                    ->join('questions q', 'q.id = a.question_id', 'left')
                    ->where('r_ans.survey_id', $surveyId)
                    ->get()
                    ->getResultArray();
            }
            foreach ($this->surveyAnswersCache[$surveyId] as $ansRow) {
                if (isset($responseIdSet[(int) ($ansRow['response_id'] ?? 0)])) {
                    $answerRows[] = $ansRow;
                }
            }
        }

        $answersByResponseId = [];
        foreach ($answerRows as $ans) {
            $rId = (int) $ans['response_id'];
            $qId = (int) $ans['question_id'];
            $value = $ans['choice_text'] ?? $ans['answer_text'] ?? '';
            if (trim((string) ($ans['answer_image_path'] ?? '')) !== '') {
                $value = basename($ans['answer_image_path']);
            }
            $answersByResponseId[$rId][$qId] = [
                'id' => (int) $ans['id'],
                'choice_id' => $ans['choice_id'] !== null ? (int) $ans['choice_id'] : null,
                'choice_text' => (string) ($ans['choice_text'] ?? ''),
                'value' => (string) $value,
                'answer_text' => (string) ($ans['answer_text'] ?? ''),
            ];
        }

        // 4. Filter responses
        $matching = [];
        foreach ($responseRows as $resp) {
            $respId = (int) $resp['id'];
            $email = strtolower(trim((string) ($resp['user_email'] ?? '')));
            $alumni = $alumniByEmail[$email] ?? null;

            $alumniName = '';
            if (is_array($alumni)) {
                $alumniName = trim(($alumni['FirstName'] ?? '') . ' ' . ($alumni['LastName'] ?? ''));
            }
            if ($alumniName === '') {
                $alumniName = trim((string) ($resp['user_name'] ?? '')) ?: ($email ?: 'Alumni Respondent');
            }

            $collegeId = is_array($alumni) && ! empty($alumni['College_ID']) ? (int) $alumni['College_ID'] : 0;
            $collegeAbbr = is_array($alumni) ? trim((string) ($alumni['college_abbr'] ?? '')) : '';
            $collegeName = is_array($alumni) ? trim((string) ($alumni['College_Name'] ?? '')) : '';
            $college = $collegeAbbr ?: ($collegeName ?: 'CET');
            $deptId = is_array($alumni) && ! empty($alumni['Department_ID']) ? (int) $alumni['Department_ID'] : 0;
            $course = is_array($alumni) ? trim((string) ($alumni['Department_Name'] ?? '')) : '';
            $deptAbbr = is_array($alumni) ? trim((string) ($alumni['dept_abbr'] ?? '')) : '';
            $gradYear = is_array($alumni) ? trim((string) ($alumni['GraduationYear'] ?? '')) : '';
            $alumniRecordId = is_array($alumni) ? trim((string) ($alumni['alumni_id'] ?? '')) : '';
            $reviewStatus = strtolower(trim((string) ($resp['review_status'] ?? 'pending')));
            $submittedAt = (string) ($resp['submitted_at'] ?? '');

            // System filter checks
            if ($filterYear !== '' && strcasecmp($gradYear, $filterYear) !== 0) {
                continue;
            }
            if ($filterCollege !== '' && strcasecmp($college, $filterCollege) !== 0 && strcasecmp($collegeName, $filterCollege) !== 0) {
                continue;
            }
            if ($filterCourse !== '' && strcasecmp($course, $filterCourse) !== 0 && strcasecmp($deptAbbr, $filterCourse) !== 0) {
                continue;
            }
            if ($filterReviewStatus !== '' && $filterReviewStatus !== 'all' && $reviewStatus !== $filterReviewStatus) {
                continue;
            }
            if ($filterDateFrom !== '' && $submittedAt !== '') {
                if (strtotime($submittedAt) < strtotime($filterDateFrom . ' 00:00:00')) {
                    continue;
                }
            }
            if ($filterDateTo !== '' && $submittedAt !== '') {
                if (strtotime($submittedAt) > strtotime($filterDateTo . ' 23:59:59')) {
                    continue;
                }
            }
            if ($filterSearch !== '') {
                $searchable = strtolower($alumniName . ' ' . $email . ' ' . $alumniRecordId . ' ' . $college . ' ' . $course);
                if (! str_contains($searchable, $filterSearch)) {
                    continue;
                }
            }

            // Answer filter checks
            if (! empty($answerFilters)) {
                $passedAnswerFilters = true;
                foreach ($answerFilters as $targetQId => $allowedChoices) {
                    $targetQId = (int) $targetQId;
                    $allowedChoices = is_array($allowedChoices) ? array_map('strval', $allowedChoices) : [strval($allowedChoices)];
                    $allowedChoices = array_filter(array_map('trim', $allowedChoices));
                    if (empty($allowedChoices)) {
                        continue;
                    }

                    $ans = $answersByResponseId[$respId][$targetQId] ?? null;
                    if ($ans === null) {
                        $passedAnswerFilters = false;
                        break;
                    }

                    $val = trim((string) ($ans['value'] ?? ''));
                    $cText = trim((string) ($ans['choice_text'] ?? ''));
                    $cId = $ans['choice_id'] !== null ? strval($ans['choice_id']) : '';

                    $matchesChoice = in_array($val, $allowedChoices, true)
                        || in_array($cText, $allowedChoices, true)
                        || ($cId !== '' && in_array($cId, $allowedChoices, true));

                    if (! $matchesChoice) {
                        $passedAnswerFilters = false;
                        break;
                    }
                }

                if (! $passedAnswerFilters) {
                    continue;
                }
            }

            // Format answers for selected questions
            $respAnswers = [];
            foreach ($selectedQuestionIds as $qId) {
                $qAns = $answersByResponseId[$respId][$qId] ?? null;
                $respAnswers[$qId] = $qAns !== null ? $qAns['value'] : '—';
            }

            $matching[] = [
                'id' => $respId,
                'name' => $alumniName,
                'email' => $email,
                'alumniId' => $alumniRecordId,
                'college_id' => $collegeId,
                'college' => $college ?: '—',
                'college_abbr' => $collegeAbbr ?: ($college !== '—' ? $college : 'CET'),
                'college_name' => $collegeName ?: ($college ?: 'CET'),
                'department_id' => $deptId,
                'course' => $course ?: '—',
                'dept_abbr' => $deptAbbr ?: ($course ?: '—'),
                'graduationYear' => $gradYear ?: '—',
                'reviewStatus' => $reviewStatus ?: 'pending',
                'submittedAt' => $submittedAt,
                'answers' => $respAnswers,
            ];
        }

        return $matching;
    }

    /**
     * Fetches the full College -> Department hierarchy from the database.
     */
    private function getCollegeDepartmentHierarchy(\CodeIgniter\Database\BaseConnection $db): array
    {
        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        $scopedCampusId = 0;
        if (($scope['scopeType'] ?? '') === 'denied') {
            return [];
        }
        if (in_array((string) ($scope['scopeType'] ?? ''), ['campus', 'college'], true)) {
            $scopedCampusId = (int) ($scope['campus_id'] ?? 0);
            if ($scopedCampusId <= 0) {
                return [];
            }
        }

        $collegeBuilder = $db->table('colleges')->orderBy('College_ID', 'ASC');
        $deptBuilder = $db->table('departments')->orderBy('College_ID', 'ASC')->orderBy('Department_ID', 'ASC');
        if ($scopedCampusId > 0) {
            $collegeBuilder->where('Campus_ID', $scopedCampusId);
            $deptBuilder->where('Campus_ID', $scopedCampusId);
        }
        $collegeRows = $collegeBuilder->get()->getResultArray();
        $deptRows = $deptBuilder->get()->getResultArray();

        $hierarchy = [];
        $collegeIdToKey = [];

        foreach ($collegeRows as $cRow) {
            $cId = (int) ($cRow['College_ID'] ?? 0);
            $abbr = trim((string) ($cRow['Abbreviation'] ?? ''));
            $name = trim((string) ($cRow['College_Name'] ?? ''));
            $key = $abbr !== '' ? $abbr : ($name !== '' ? $name : 'COL_' . $cId);

            $hierarchy[$key] = [
                'id' => $cId,
                'key' => $key,
                'abbr' => $abbr !== '' ? $abbr : $key,
                'name' => $name !== '' ? $name : $key,
                'departments' => [],
            ];
            if ($cId > 0) {
                $collegeIdToKey[$cId] = $key;
            }
        }

        if (empty($hierarchy)) {
            $hierarchy = [
                'CET' => [
                    'id' => 1,
                    'key' => 'CET',
                    'abbr' => 'CET',
                    'name' => 'College of Engineering',
                    'departments' => [],
                ],
                'CA' => [
                    'id' => 2,
                    'key' => 'CA',
                    'abbr' => 'CA',
                    'name' => 'College of Agriculture',
                    'departments' => [],
                ],
            ];
        }

        foreach ($deptRows as $dRow) {
            $dId = (int) ($dRow['Department_ID'] ?? 0);
            $cId = (int) ($dRow['College_ID'] ?? 0);
            $dAbbr = trim((string) ($dRow['Abbreviation'] ?? ''));
            $dName = trim((string) ($dRow['Department_Name'] ?? ''));
            if ($dName === '' && $dAbbr === '') {
                continue;
            }

            $colKey = $collegeIdToKey[$cId] ?? array_key_first($hierarchy);
            $deptKey = $dId > 0 ? 'dept_' . $dId : ('dept_' . md5($dAbbr . '|' . $dName));
            $label = ($dAbbr !== '' && $dName !== '' && strcasecmp($dAbbr, $dName) !== 0)
                ? ($dAbbr . ' — ' . $dName)
                : ($dName !== '' ? $dName : $dAbbr);

            $hierarchy[$colKey]['departments'][$deptKey] = [
                'id' => $dId,
                'key' => $deptKey,
                'abbr' => $dAbbr !== '' ? $dAbbr : $dName,
                'name' => $dName !== '' ? $dName : $dAbbr,
                'label' => $label,
            ];
        }

        // Ensure every college has at least one department row
        foreach ($hierarchy as $colKey => &$colInfo) {
            if (empty($colInfo['departments'])) {
                $fallbackKey = 'dept_gen_' . $colKey;
                $colInfo['departments'][$fallbackKey] = [
                    'id' => 0,
                    'key' => $fallbackKey,
                    'abbr' => $colInfo['abbr'],
                    'name' => 'All Programs',
                    'label' => $colInfo['abbr'] . ' — All Programs',
                ];
            }
        }
        unset($colInfo);

        // If the current user is a Program Coordinator, restrict the hierarchy strictly
        // to their assigned college (all departments belonging to that college).
        $coordScope = $this->resolveCoordinatorReportScope();
        if ($coordScope !== null) {
            $scopedHierarchy = [];
            foreach ($hierarchy as $colKey => $colInfo) {
                $matchesCollegeId = ($coordScope['college_id'] ?? 0) > 0
                    && (int) ($colInfo['id'] ?? 0) === (int) $coordScope['college_id'];
                $matchesCollegeName = ($coordScope['college'] ?? '') !== '' && (
                    strcasecmp((string) ($colInfo['name'] ?? ''), (string) $coordScope['college']) === 0
                    || strcasecmp((string) ($colInfo['abbr'] ?? ''), (string) $coordScope['college']) === 0
                );
                if ($matchesCollegeId || $matchesCollegeName) {
                    $scopedHierarchy[$colKey] = $colInfo;
                }
            }
            if (! empty($scopedHierarchy)) {
                return $scopedHierarchy;
            }
            return [];
        }

        return $hierarchy;
    }

    /**
     * Resolves a record's (collegeKey, deptKey) against the College -> Department hierarchy.
     */
    private function resolveCollegeAndDepartmentKeys(
        array $hierarchy,
        int $collegeId,
        string $collegeAbbrOrName,
        int $deptId,
        string $deptName,
        string $deptAbbr = ''
    ): array {
        $resolvedColKey = null;

        if ($collegeId > 0) {
            foreach ($hierarchy as $cKey => $cInfo) {
                if ((int) ($cInfo['id'] ?? 0) === $collegeId) {
                    $resolvedColKey = $cKey;
                    break;
                }
            }
        }

        if ($resolvedColKey === null && $collegeAbbrOrName !== '' && $collegeAbbrOrName !== '—') {
            if (isset($hierarchy[$collegeAbbrOrName])) {
                $resolvedColKey = $collegeAbbrOrName;
            } else {
                foreach ($hierarchy as $cKey => $cInfo) {
                    if (
                        strcasecmp((string) ($cInfo['abbr'] ?? ''), $collegeAbbrOrName) === 0
                        || strcasecmp((string) ($cInfo['name'] ?? ''), $collegeAbbrOrName) === 0
                    ) {
                        $resolvedColKey = $cKey;
                        break;
                    }
                }
            }
        }

        // Also check if deptId belongs to a known college in the hierarchy
        if ($deptId > 0) {
            foreach ($hierarchy as $cKey => $cInfo) {
                foreach ($cInfo['departments'] as $dKey => $dInfo) {
                    if ((int) ($dInfo['id'] ?? 0) === $deptId) {
                        return [$cKey, $dKey];
                    }
                }
            }
        }

        if ($resolvedColKey === null) {
            $resolvedColKey = (string) array_key_first($hierarchy);
        }

        $depts = $hierarchy[$resolvedColKey]['departments'] ?? [];
        $resolvedDeptKey = null;

        if ($deptId > 0 && isset($depts['dept_' . $deptId])) {
            $resolvedDeptKey = 'dept_' . $deptId;
        }

        if ($resolvedDeptKey === null && ($deptName !== '' || $deptAbbr !== '')) {
            foreach ($depts as $dKey => $dInfo) {
                if (
                    ($deptName !== '' && $deptName !== '—' && (
                        strcasecmp((string) ($dInfo['name'] ?? ''), $deptName) === 0
                        || strcasecmp((string) ($dInfo['abbr'] ?? ''), $deptName) === 0
                        || strcasecmp((string) ($dInfo['label'] ?? ''), $deptName) === 0
                    ))
                    || ($deptAbbr !== '' && $deptAbbr !== '—' && (
                        strcasecmp((string) ($dInfo['abbr'] ?? ''), $deptAbbr) === 0
                        || strcasecmp((string) ($dInfo['name'] ?? ''), $deptAbbr) === 0
                    ))
                ) {
                    $resolvedDeptKey = $dKey;
                    break;
                }
            }
        }

        if ($resolvedDeptKey === null) {
            $resolvedDeptKey = (string) array_key_first($depts);
        }

        return [$resolvedColKey, $resolvedDeptKey];
    }

    /**
     * Builds Choice and Response Statistics for Category-Question Hierarchy
     * Format:
     * Category
     *    Question
     *      Choices      number of responses
     *      College -> Department breakdown matrix
     */
    private function buildCategoryQuestionChoiceStatistics(\CodeIgniter\Database\BaseConnection $db, array $selectedCategories, array $selectedQuestions, array $matchingResponses): array
    {
        $selectedQIds = array_values(array_filter(array_map('intval', array_column($selectedQuestions, 'id'))));
        if (empty($selectedQIds)) {
            return $selectedCategories;
        }

        $hierarchy = $this->getCollegeDepartmentHierarchy($db);
        $allCollegeAbbrs = [];
        foreach ($hierarchy as $cKey => $cInfo) {
            $allCollegeAbbrs[$cKey] = $cInfo['abbr'];
        }

        $choiceColorPalette = [
            '#1e4a76', // Navy
            '#dc2626', // Crimson
            '#0d9488', // Teal
            '#d97706', // Amber
            '#7c3aed', // Purple
            '#2563eb', // Blue
            '#db2777', // Pink
            '#475569', // Slate
        ];

        // Response to (college, department) mapping
        $responseCollegeMap = [];
        $responseLocationMap = [];
        foreach ($matchingResponses as $mr) {
            $rId = (int) ($mr['id'] ?? 0);
            [$colKey, $deptKey] = $this->resolveCollegeAndDepartmentKeys(
                $hierarchy,
                (int) ($mr['college_id'] ?? 0),
                trim((string) ($mr['college_abbr'] ?? $mr['college'] ?? '')),
                (int) ($mr['department_id'] ?? 0),
                trim((string) ($mr['course'] ?? '')),
                trim((string) ($mr['dept_abbr'] ?? ''))
            );
            $responseCollegeMap[$rId] = $colKey;
            $responseLocationMap[$rId] = [
                'college' => $colKey,
                'dept' => $deptKey,
            ];
        }

        // 1. Fetch predefined choices for all selected questions
        $choiceRows = $db->table('choices')
            ->select('id, question_id, choice_text')
            ->whereIn('question_id', $selectedQIds)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $choicesByQuestion = [];
        foreach ($choiceRows as $cRow) {
            $qId = (int) $cRow['question_id'];
            $choicesByQuestion[$qId][] = [
                'id' => (int) $cRow['id'],
                'text' => trim((string) ($cRow['choice_text'] ?? '')),
            ];
        }

        // 2. Fetch all raw answer rows for matching responses (reuse request cache when available)
        $matchingResponseIds = array_values(array_filter(array_map('intval', array_column($matchingResponses, 'id'))));
        $rawAnswers = [];
        if (! empty($matchingResponseIds)) {
            $matchingIdSet = array_fill_keys($matchingResponseIds, true);
            $selectedQIdSet = array_fill_keys($selectedQIds, true);
            $reusedFromCache = false;
            foreach ($this->surveyAnswersCache as $cachedRows) {
                foreach ($cachedRows as $cr) {
                    $crRespId = (int) ($cr['response_id'] ?? 0);
                    $crQId = (int) ($cr['question_id'] ?? 0);
                    if (isset($matchingIdSet[$crRespId]) && isset($selectedQIdSet[$crQId])) {
                        $rawAnswers[] = $cr;
                        $reusedFromCache = true;
                    }
                }
                if ($reusedFromCache) {
                    break;
                }
            }
            if (! $reusedFromCache) {
                $respIdSql = implode(',', $matchingResponseIds);
                $qIdSql = implode(',', $selectedQIds);
                $rawAnswers = $db->table('answers a')
                    ->select('a.response_id, a.question_id, a.choice_id, a.answer_text, c.choice_text')
                    ->join('choices c', 'c.id = a.choice_id', 'left')
                    ->where("a.response_id = ANY(ARRAY[{$respIdSql}]::int[])", null, false)
                    ->where("a.question_id = ANY(ARRAY[{$qIdSql}]::int[])", null, false)
                    ->get()
                    ->getResultArray();
            }
        }

        $defaultColKey = (string) array_key_first($hierarchy);
        $defaultDeptKey = (string) array_key_first($hierarchy[$defaultColKey]['departments']);

        $answersByQId = [];
        foreach ($rawAnswers as $row) {
            $qId = (int) $row['question_id'];
            $rId = (int) $row['response_id'];
            $loc = $responseLocationMap[$rId] ?? ['college' => $defaultColKey, 'dept' => $defaultDeptKey];
            $answersByQId[$qId][] = [
                'choice_id' => $row['choice_id'] !== null ? (int) $row['choice_id'] : null,
                'choice_text' => trim((string) ($row['choice_text'] ?? '')),
                'answer_text' => trim((string) ($row['answer_text'] ?? '')),
                'value' => trim((string) ($row['choice_text'] ?? $row['answer_text'] ?? '')),
                'college' => $loc['college'],
                'dept' => $loc['dept'],
            ];
        }

        // 3. For each category and each question, compile choice statistics & College -> Department Matrix
        foreach ($selectedCategories as &$category) {
            foreach ($category['questions'] as &$question) {
                $qId = (int) $question['id'];
                $qType = strtolower(trim((string) ($question['type'] ?? 'text')));
                $qAnswers = $answersByQId[$qId] ?? [];
                $choicesList = [];
                $choiceDeptTally = []; // [choiceText][colKey][deptKey] => int

                if ($qType === 'multiple_choice') {
                    $definedChoices = $choicesByQuestion[$qId] ?? [];
                    $choiceCounts = [];
                    $choiceColleges = [];
                    $choiceIdToText = [];

                    foreach ($definedChoices as $dc) {
                        $cText = $dc['text'];
                        $choiceCounts[$cText] = 0;
                        $choiceColleges[$cText] = array_fill_keys(array_keys($allCollegeAbbrs), 0);
                        $choiceIdToText[$dc['id']] = $cText;
                    }

                    foreach ($qAnswers as $ans) {
                        $col = $ans['college'] ?? $defaultColKey;
                        $dept = $ans['dept'] ?? $defaultDeptKey;
                        $targetText = '';
                        if ($ans['choice_id'] !== null && isset($choiceIdToText[$ans['choice_id']])) {
                            $targetText = $choiceIdToText[$ans['choice_id']];
                        } elseif ($ans['choice_text'] !== '' && isset($choiceCounts[$ans['choice_text']])) {
                            $targetText = $ans['choice_text'];
                        } elseif ($ans['value'] !== '') {
                            $targetText = $ans['value'];
                        }

                        if ($targetText !== '') {
                            $choiceCounts[$targetText] = ($choiceCounts[$targetText] ?? 0) + 1;
                            $choiceColleges[$targetText][$col] = ($choiceColleges[$targetText][$col] ?? 0) + 1;
                            $choiceDeptTally[$targetText][$col][$dept] = ($choiceDeptTally[$targetText][$col][$dept] ?? 0) + 1;
                        }
                    }

                    if (empty($choiceCounts)) {
                        $choiceCounts['No choices configured'] = 0;
                        $choiceColleges['No choices configured'] = array_fill_keys(array_keys($allCollegeAbbrs), 0);
                    }

                    foreach ($choiceCounts as $cText => $count) {
                        $colDetails = [];
                        foreach ($allCollegeAbbrs as $colAbbr) {
                            $colCnt = (int) ($choiceColleges[$cText][$colAbbr] ?? 0);
                            $colPct = $count > 0 ? round(($colCnt / $count) * 100, 1) : 0.0;
                            $colDetails[$colAbbr] = [
                                'abbr' => $colAbbr,
                                'count' => $colCnt,
                                'percentage' => $colPct,
                                'formatted' => $colAbbr . ' - ' . number_format($colCnt) . ' - ' . number_format($colPct, 1) . '%',
                            ];
                        }
                        $choicesList[] = [
                            'choice' => $cText,
                            'count' => $count,
                            'colleges' => $colDetails,
                        ];
                    }
                } elseif ($qType === 'rating') {
                    $definedChoices = $choicesByQuestion[$qId] ?? [];
                    if (! empty($definedChoices)) {
                        $choiceCounts = [];
                        $choiceColleges = [];
                        foreach ($definedChoices as $dc) {
                            $choiceCounts[$dc['text']] = 0;
                            $choiceColleges[$dc['text']] = array_fill_keys(array_keys($allCollegeAbbrs), 0);
                        }
                        foreach ($qAnswers as $ans) {
                            $col = $ans['college'] ?? $defaultColKey;
                            $dept = $ans['dept'] ?? $defaultDeptKey;
                            $val = $ans['choice_text'] !== '' ? $ans['choice_text'] : $ans['value'];
                            if (isset($choiceCounts[$val])) {
                                $choiceCounts[$val]++;
                                $choiceColleges[$val][$col] = ($choiceColleges[$val][$col] ?? 0) + 1;
                                $choiceDeptTally[$val][$col][$dept] = ($choiceDeptTally[$val][$col][$dept] ?? 0) + 1;
                            } elseif ($val !== '') {
                                $choiceCounts[$val] = ($choiceCounts[$val] ?? 0) + 1;
                                $choiceColleges[$val][$col] = ($choiceColleges[$val][$col] ?? 0) + 1;
                                $choiceDeptTally[$val][$col][$dept] = ($choiceDeptTally[$val][$col][$dept] ?? 0) + 1;
                            }
                        }
                        foreach ($choiceCounts as $cText => $count) {
                            $colDetails = [];
                            foreach ($allCollegeAbbrs as $colAbbr) {
                                $colCnt = (int) ($choiceColleges[$cText][$colAbbr] ?? 0);
                                $colPct = $count > 0 ? round(($colCnt / $count) * 100, 1) : 0.0;
                                $colDetails[$colAbbr] = [
                                    'abbr' => $colAbbr,
                                    'count' => $colCnt,
                                    'percentage' => $colPct,
                                    'formatted' => $colAbbr . ' - ' . number_format($colCnt) . ' - ' . number_format($colPct, 1) . '%',
                                ];
                            }
                            $choicesList[] = [
                                'choice' => $cText,
                                'count' => $count,
                                'colleges' => $colDetails,
                            ];
                        }
                    } else {
                        $min = ! empty($question['rating_min']) ? (int) $question['rating_min'] : 1;
                        $max = ! empty($question['rating_max']) ? (int) $question['rating_max'] : 5;
                        $minLabel = trim((string) ($question['rating_min_label'] ?? ''));
                        $maxLabel = trim((string) ($question['rating_max_label'] ?? ''));

                        $scaleCounts = [];
                        $scaleColleges = [];
                        $scoreToLabel = [];
                        for ($s = $min; $s <= $max; $s++) {
                            $label = (string) $s;
                            if ($s === $min && $minLabel !== '') {
                                $label .= ' (' . $minLabel . ')';
                            } elseif ($s === $max && $maxLabel !== '') {
                                $label .= ' (' . $maxLabel . ')';
                            }
                            $scaleCounts[$label] = 0;
                            $scaleColleges[$label] = array_fill_keys(array_keys($allCollegeAbbrs), 0);
                            $scoreToLabel[$s] = $label;
                        }

                        foreach ($qAnswers as $ans) {
                            $col = $ans['college'] ?? $defaultColKey;
                            $dept = $ans['dept'] ?? $defaultDeptKey;
                            $numVal = is_numeric($ans['value']) ? (int) $ans['value'] : null;
                            if ($numVal !== null && isset($scoreToLabel[$numVal])) {
                                $lbl = $scoreToLabel[$numVal];
                                $scaleCounts[$lbl] = ($scaleCounts[$lbl] ?? 0) + 1;
                                $scaleColleges[$lbl][$col] = ($scaleColleges[$lbl][$col] ?? 0) + 1;
                                $choiceDeptTally[$lbl][$col][$dept] = ($choiceDeptTally[$lbl][$col][$dept] ?? 0) + 1;
                            } elseif ($ans['value'] !== '') {
                                $lbl = $ans['value'];
                                $scaleCounts[$lbl] = ($scaleCounts[$lbl] ?? 0) + 1;
                                $scaleColleges[$lbl][$col] = ($scaleColleges[$lbl][$col] ?? 0) + 1;
                                $choiceDeptTally[$lbl][$col][$dept] = ($choiceDeptTally[$lbl][$col][$dept] ?? 0) + 1;
                            }
                        }

                        foreach ($scaleCounts as $label => $cnt) {
                            $colDetails = [];
                            foreach ($allCollegeAbbrs as $colAbbr) {
                                $colCnt = (int) ($scaleColleges[$label][$colAbbr] ?? 0);
                                $colPct = $cnt > 0 ? round(($colCnt / $cnt) * 100, 1) : 0.0;
                                $colDetails[$colAbbr] = [
                                    'abbr' => $colAbbr,
                                    'count' => $colCnt,
                                    'percentage' => $colPct,
                                    'formatted' => $colAbbr . ' - ' . number_format($colCnt) . ' - ' . number_format($colPct, 1) . '%',
                                ];
                            }
                            $choicesList[] = [
                                'choice' => $label,
                                'count' => $cnt,
                                'colleges' => $colDetails,
                            ];
                        }
                    }
                } else {
                    // Open-ended / text questions
                    if (empty($qAnswers)) {
                        $choicesList[] = [
                            'choice' => 'No responses submitted',
                            'count' => 0,
                            'colleges' => [],
                        ];
                    } else {
                        $textCounts = [];
                        $textColleges = [];
                        foreach ($qAnswers as $ans) {
                            $val = trim((string) $ans['value']);
                            $col = $ans['college'] ?? $defaultColKey;
                            $dept = $ans['dept'] ?? $defaultDeptKey;
                            if ($val !== '' && $val !== '—') {
                                $textCounts[$val] = ($textCounts[$val] ?? 0) + 1;
                                $textColleges[$val][$col] = ($textColleges[$val][$col] ?? 0) + 1;
                                $choiceDeptTally[$val][$col][$dept] = ($choiceDeptTally[$val][$col][$dept] ?? 0) + 1;
                            }
                        }

                        if (empty($textCounts)) {
                            $choicesList[] = [
                                'choice' => 'No responses submitted',
                                'count' => 0,
                                'colleges' => [],
                            ];
                        } else {
                            arsort($textCounts);
                            foreach ($textCounts as $tText => $cnt) {
                                $colDetails = [];
                                foreach ($allCollegeAbbrs as $colAbbr) {
                                    $colCnt = (int) ($textColleges[$tText][$colAbbr] ?? 0);
                                    $colPct = $cnt > 0 ? round(($colCnt / $cnt) * 100, 1) : 0.0;
                                    $colDetails[$colAbbr] = [
                                        'abbr' => $colAbbr,
                                        'count' => $colCnt,
                                        'percentage' => $colPct,
                                        'formatted' => $colAbbr . ' - ' . number_format($colCnt) . ' - ' . number_format($colPct, 1) . '%',
                                    ];
                                }
                                $choicesList[] = [
                                    'choice' => $tText,
                                    'count' => $cnt,
                                    'colleges' => $colDetails,
                                ];
                            }
                        }
                    }
                }

                $qTotalResponses = array_sum(array_column($choicesList, 'count'));
                foreach ($choicesList as $cIdx => &$cItem) {
                    $cCount = (int) ($cItem['count'] ?? 0);
                    $cItem['percentage'] = $qTotalResponses > 0 ? round(($cCount / $qTotalResponses) * 100, 1) : 0.0;
                    $cItem['percentage_formatted'] = number_format($cItem['percentage'], 1) . '%';
                    $cItem['color'] = $choiceColorPalette[$cIdx % count($choiceColorPalette)];
                }
                unset($cItem);

                // Build College -> Department Breakdown Matrix for this question
                $collegeMatrix = [];
                foreach ($hierarchy as $colKey => $colInfo) {
                    $colTotal = 0;
                    $colItems = [];
                    foreach ($choicesList as $cIdx => $cItem) {
                        $cLabel = (string) ($cItem['choice'] ?? '');
                        $cColor = (string) ($cItem['color'] ?? $choiceColorPalette[$cIdx % count($choiceColorPalette)]);
                        $cColCnt = 0;
                        foreach ($colInfo['departments'] as $dKey => $_dInfo) {
                            $cColCnt += (int) ($choiceDeptTally[$cLabel][$colKey][$dKey] ?? 0);
                        }
                        $colTotal += $cColCnt;
                        $colItems[$cLabel] = [
                            'label' => $cLabel,
                            'count' => $cColCnt,
                            'percentage' => 0.0,
                            'color' => $cColor,
                        ];
                    }
                    foreach ($colItems as &$ci) {
                        $ci['percentage'] = $colTotal > 0 ? round(($ci['count'] / $colTotal) * 100, 1) : 0.0;
                    }
                    unset($ci);

                    $deptMatrix = [];
                    foreach ($colInfo['departments'] as $dKey => $dInfo) {
                        $dTotal = 0;
                        $dItems = [];
                        foreach ($choicesList as $cIdx => $cItem) {
                            $cLabel = (string) ($cItem['choice'] ?? '');
                            $cColor = (string) ($cItem['color'] ?? $choiceColorPalette[$cIdx % count($choiceColorPalette)]);
                            $dCnt = (int) ($choiceDeptTally[$cLabel][$colKey][$dKey] ?? 0);
                            $dTotal += $dCnt;
                            $dItems[] = [
                                'label' => $cLabel,
                                'count' => $dCnt,
                                'percentage' => 0.0,
                                'color' => $cColor,
                            ];
                        }
                        foreach ($dItems as &$di) {
                            $di['percentage'] = $dTotal > 0 ? round(($di['count'] / $dTotal) * 100, 1) : 0.0;
                        }
                        unset($di);

                        $deptMatrix[$dKey] = [
                            'id' => $dInfo['id'],
                            'key' => $dKey,
                            'abbr' => $dInfo['abbr'],
                            'name' => $dInfo['name'],
                            'label' => $dInfo['label'],
                            'total' => $dTotal,
                            'percentage_of_all' => $qTotalResponses > 0 ? round(($dTotal / $qTotalResponses) * 100, 1) : 0.0,
                            'percentage_of_college' => $colTotal > 0 ? round(($dTotal / $colTotal) * 100, 1) : 0.0,
                            'items' => $dItems,
                        ];
                    }

                    $collegeMatrix[$colKey] = [
                        'id' => $colInfo['id'],
                        'key' => $colKey,
                        'abbr' => $colInfo['abbr'],
                        'name' => $colInfo['name'],
                        'total' => $colTotal,
                        'percentage' => $qTotalResponses > 0 ? round(($colTotal / $qTotalResponses) * 100, 1) : 0.0,
                        'items' => array_values($colItems),
                        'departments' => $deptMatrix,
                    ];
                }

                $question['choiceStats'] = $choicesList;
                $question['totalResponses'] = $qTotalResponses;
                $question['collegeMatrix'] = $collegeMatrix;
            }
            unset($question);
        }
        unset($category);

        return $selectedCategories;
    }

    /**
     * Generates Excel (.xlsx) Export for Graduate Tracer Report per Program
     */
    private function generateSurveyCsvReport(array $survey, array $selectedCategories, array $selectedQuestions, array $matchingResponses, string $filename, array $filters, array $programGroups = []): string
    {
        $filepath = $this->createReportTempPath($filename, 'xlsx');

        if (empty($programGroups)) {
            $programGroups = $this->getAlumniProgramGroups($filters, (int) ($survey['id'] ?? 0), $matchingResponses);
        }

        return $this->writeProgramAlumniOutcomeSpreadsheet($filepath, $programGroups);
    }

    /**
     * Generates PDF Export for Graduate Tracer Report per Program using Dompdf
     */
    private function generateSurveyPdfReport(array $survey, array $selectedCategories, array $selectedQuestions, array $matchingResponses, string $filename, array $filters, array $programGroups = []): string
    {
        $filepath = $this->createReportTempPath($filename, 'pdf');

        if (empty($programGroups)) {
            $programGroups = $this->getAlumniProgramGroups($filters, (int) ($survey['id'] ?? 0), $matchingResponses);
        }

        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8">';
        $html .= '<style>
            @page { margin: 8mm 6mm; }
            body { font-family: Tahoma, Arial, Helvetica, sans-serif; font-size: 10pt; color: #000000; line-height: 1.15; }
            .outcome-header-table { width: 100%; border-collapse: collapse; margin-bottom: 24px; border: 1px solid #000000; font-family: Tahoma, Arial, Helvetica, sans-serif; font-size: 10pt; color: #000000; table-layout: fixed; }
            .outcome-header-table tr { height: 15px; }
            .outcome-header-table tr.row-instructions { height: 75px; }
            .outcome-header-table td { padding: 1px 4px; border: 1px solid #d9d9d9; vertical-align: top; line-height: 1.15; }
            .outcome-header-table tr.row-highlight td { background-color: #ffe599; border-top: 1px solid #000000; border-bottom: 1px solid #000000; }
            .outcome-header-table td.col-label { width: 23.84%; text-align: right; font-weight: bold; white-space: nowrap; border-left: 1px solid #000000; }
            .outcome-header-table td.col-value { width: 76.16%; text-align: left; border-right: 1px solid #000000; }

            .tracer-outcome-table { width: 100%; border-collapse: collapse; font-family: Tahoma, Arial, Helvetica, sans-serif; font-size: 10pt; color: #000000; }
            .tracer-outcome-table th, .tracer-outcome-table td { border: 1px solid #000000; padding: 1px 4px; vertical-align: middle; word-wrap: break-word; line-height: 1.15; }
            .tracer-outcome-table tr.tr-num { height: 15px; }
            .tracer-outcome-table tr.tr-title { height: 30px; }
            .tracer-outcome-table tr.tr-banner { height: 15px; }
            .tracer-outcome-table tr.tr-data { height: 15px; }
            .tracer-outcome-table tr.tr-sum { height: 15px; }
            .tracer-outcome-table th.th-num { text-align: center; font-weight: normal; background-color: #ffffff; height: 15px; padding: 1px 2px; }
            .tracer-outcome-table th.th-title { text-align: center; font-weight: bold; background-color: #ffffff; height: 30px; padding: 2px 4px; }
            .tracer-outcome-table .th-sub { font-weight: normal; font-style: italic; font-size: 10pt; }
            .tracer-outcome-table td.td-campus-banner { background-color: #dbe5f1; font-weight: bold; text-align: left; height: 15px; padding: 1px 4px; text-transform: uppercase; }
            .tracer-outcome-table td.td-prog { width: 23.84%; vertical-align: top; text-align: left; padding: 1px 4px; border-left: 1px solid #000000; border-right: 1px solid #000000; }
            .tracer-outcome-table td.td-seq { width: 2.67%; text-align: center; padding: 1px 1px; white-space: nowrap; }
            .tracer-outcome-table td.td-grad-name { width: 18.49%; text-align: left; padding: 1px 4px; }
            .tracer-outcome-table td.td-status { width: 15.58%; text-align: center; padding: 1px 2px; }
            .tracer-outcome-table td.td-emp { width: 29.19%; text-align: left; padding: 1px 4px; }
            .tracer-outcome-table td.td-doc-cell { width: 10.23%; text-align: left; border-color: #e5e7eb; border-right: 1px solid #000000; padding: 1px 4px; }
            .tracer-outcome-table td.td-yellow-top { background-color: #ffff99; font-weight: bold; text-align: center; border-bottom: none; vertical-align: bottom; padding: 1px 2px 0 2px; height: 15px; }
            .tracer-outcome-table td.td-yellow-bottom { background-color: #ffff99; font-weight: bold; text-align: center; border-top: none; vertical-align: top; padding: 0 2px 1px 2px; height: 15px; }
            .tracer-outcome-table td.td-yellow-merged { background-color: #ffff99; font-weight: bold; text-align: center; vertical-align: middle; height: 30px; padding: 1px 2px; }
            .tracer-outcome-table td.td-yellow-cell { background-color: #ffff99; font-weight: bold; text-align: center; height: 15px; padding: 1px 2px; }
            .tracer-outcome-table td.td-sum-e { width: 4.19%; }
            .tracer-outcome-table td.td-sum-ue { width: 4.19%; }
            .tracer-outcome-table td.td-sum-nt { width: 7.21%; }
            .tracer-outcome-table td.td-black-top { width: 29.19%; background-color: #000000; border-bottom: none; height: 15px; }
            .tracer-outcome-table td.td-black-bottom { width: 29.19%; background-color: #000000; border-top: none; height: 15px; }
        </style></head><body>';

        // Institutional Outcome Indicator Header Block
        $html .= $this->buildInstitutionalOutcomeHeaderHtml();

        // Graduate Tracer Outcome Table per Program
        $html .= $this->buildProgramAlumniOutcomeTableHtml($programGroups);

        $html .= '</body></html>';

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        file_put_contents($filepath, $dompdf->output());
        return $filepath;
    }

    /**
     * Generates Word DOCX Document for Graduate Tracer Report per Program
     */
    private function escapeWordXmlText(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        // Strip illegal XML 1.0 control characters except \t, \n, \r
        $clean = preg_replace('/[^\x{0009}\x{000a}\x{000d}\x{0020}-\x{D7FF}\x{E000}-\x{FFFD}]+/u', ' ', $text);
        return htmlspecialchars((string) $clean, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function generateSurveyDocxReport(array $survey, array $selectedCategories, array $selectedQuestions, array $matchingResponses, string $filename, array $filters, array $programGroups = []): string
    {
        $filepath = $this->createReportTempPath($filename, 'docx');

        if (empty($programGroups)) {
            $programGroups = $this->getAlumniProgramGroups($filters, (int) ($survey['id'] ?? 0), $matchingResponses);
        }

        \PhpOffice\PhpWord\Settings::setZipClass(\PhpOffice\PhpWord\Settings::PCLZIP);

        $phpWord = new PhpWord();
        $phpWord->setDefaultFontName('Tahoma');
        $phpWord->setDefaultFontSize(10);

        $section = $phpWord->addSection([
            'orientation' => 'landscape',
            'pageSizeW' => 16838,
            'pageSizeH' => 11906,
            'marginTop' => 567,
            'marginRight' => 567,
            'marginBottom' => 567,
            'marginLeft' => 567,
        ]);

        // Institutional Outcome Indicator Header Block
        $this->addInstitutionalOutcomeHeaderToWordSection($phpWord, $section);
        $section->addTextBreak(1);

        // Graduate Tracer Outcome Table per Program
        $this->addProgramAlumniOutcomeTableToWordSection($phpWord, $section, $programGroups);

        $writer = IOFactory::createWriter($phpWord, 'Word2007');
        $writer->save($filepath);
        return $filepath;
    }

    /**
     * Compiles Graduate Tracer Status Overview & College -> Department Distribution Breakdown
     * Statuses: Employed, Unemployed, Not Tracked
     */
    private function compileTracerStatusOverview(array $survey, array $matchingResponses, array $filters): array
    {
        $db = \Config\Database::connect();
        $hierarchy = $this->getCollegeDepartmentHierarchy($db);

        $collegeList = [];
        foreach ($hierarchy as $cKey => $cInfo) {
            $collegeList[$cKey] = $cInfo['name'];
        }

        // 2. Fetch alumni cohort matching demographic filters
        $alumniBuilder = $db->table('alumni a')
            ->select('a.id, a.alumni_id, a.FirstName, a.LastName, a.Email, a.College_ID, a.Department_ID, a.GraduationYear, a.Status, c.Abbreviation as college_abbr, c.College_Name, d.Department_Name, d.Abbreviation as dept_abbr')
            ->join('colleges c', 'c.College_ID = a.College_ID', 'left')
            ->join('departments d', 'd.Department_ID = a.Department_ID', 'left');

        $scopeService = new \App\Services\AssignmentScopeService();
        $userScope = $scopeService->resolveCurrentUserScope();
        if ($userScope !== null) {
            $scopeService->applyAlumniScope($alumniBuilder, $userScope, 'a', 'c', 'd');
        }

        $filterYear = trim((string) ($filters['graduation_year'] ?? $filters['graduationYear'] ?? ''));
        $filterCollege = trim((string) ($filters['college'] ?? ''));
        $filterCourse = trim((string) ($filters['course'] ?? $filters['department'] ?? ''));
        $filterReviewStatus = strtolower(trim((string) ($filters['review_status'] ?? $filters['reviewStatus'] ?? 'all')));

        if ($filterYear !== '') {
            $alumniBuilder->where('a.GraduationYear', $filterYear);
        }
        if ($filterCollege !== '') {
            $alumniBuilder->groupStart()
                ->where('c.Abbreviation', $filterCollege)
                ->orWhere('c.College_Name', $filterCollege)
                ->groupEnd();
        }
        if ($filterCourse !== '') {
            $alumniBuilder->groupStart()
                ->where('d.Department_Name', $filterCourse)
                ->orWhere('d.Abbreviation', $filterCourse)
                ->groupEnd();
        }
        // Always exclude inactive alumni from current employability denominators;
        // response review-status filtering is already applied in getMatchingSurveyResponses().
        $alumniBuilder->where("LOWER(COALESCE(a.\"Status\"::text, '')) !=", 'inactive');

        $cohortAlumni = $alumniBuilder->get()->getResultArray();

        // 3. Map responses to status:
        //    - Employed (E): respondent chose "Employed"
        //    - Unemployed (UE): respondent answered the survey and chose any other choice (did not choose "Employed")
        //    - Not Tracked (NT): account did not respond/answer the survey
        $matchingResponseIds = array_values(array_filter(array_map('intval', array_column($matchingResponses, 'id'))));
        $statusByResponseId = [];
        if (! empty($matchingResponseIds)) {
            $answers = $db->table('answers a')
                ->select('a.response_id, a.question_id, a.choice_id, a.answer_text, c.choice_text, q.question_text, q.analytics_key')
                ->join('choices c', 'c.id = a.choice_id', 'left')
                ->join('questions q', 'q.id = a.question_id', 'left')
                ->whereIn('a.response_id', $matchingResponseIds)
                ->get()
                ->getResultArray();

            $answersByResp = [];
            foreach ($answers as $ans) {
                $rId = (int) ($ans['response_id'] ?? 0);
                if ($rId > 0) {
                    $answersByResp[$rId][] = $ans;
                }
            }

            foreach ($matchingResponseIds as $rId) {
                $respAnswers = $answersByResp[$rId] ?? [];
                $cls = \App\Services\AnalyticsService::classifyResponseAnswers($respAnswers);
                if ($cls !== null) {
                    $statusByResponseId[$rId] = \App\Services\AnalyticsService::isGainfullyEmployed($cls) ? 'Employed' : 'Unemployed';
                }
            }
        }

        $statusByEmail = [];
        foreach ($matchingResponses as $mr) {
            $email = strtolower(trim((string) ($mr['email'] ?? '')));
            if ($email === '' || isset($statusByEmail[$email])) continue;
            $rId = (int) ($mr['id'] ?? 0);
            if (isset($statusByResponseId[$rId])) {
                $statusByEmail[$email] = $statusByResponseId[$rId];
            }
        }

        // 4. Aggregate cohort into breakdown and College -> Department matrix
        $breakdown = [
            'Employed' => ['label' => 'Employed', 'total' => 0, 'colleges' => array_fill_keys(array_keys($collegeList), 0)],
            'Unemployed' => ['label' => 'Unemployed', 'total' => 0, 'colleges' => array_fill_keys(array_keys($collegeList), 0)],
            'Not Tracked' => ['label' => 'Not Tracked', 'total' => 0, 'colleges' => array_fill_keys(array_keys($collegeList), 0)],
        ];

        $statusDeptTally = [
            'Employed' => [],
            'Unemployed' => [],
            'Not Tracked' => [],
        ];

        $matchedCohortEmails = [];
        foreach ($cohortAlumni as $a) {
            $email = strtolower(trim((string) ($a['Email'] ?? '')));
            [$colKey, $deptKey] = $this->resolveCollegeAndDepartmentKeys(
                $hierarchy,
                (int) ($a['College_ID'] ?? 0),
                trim((string) ($a['college_abbr'] ?? $a['College_Name'] ?? '')),
                (int) ($a['Department_ID'] ?? 0),
                trim((string) ($a['Department_Name'] ?? '')),
                trim((string) ($a['dept_abbr'] ?? ''))
            );

            if ($email !== '' && isset($statusByEmail[$email])) {
                $st = $statusByEmail[$email];
                $matchedCohortEmails[$email] = true;
            } else {
                $st = 'Not Tracked';
            }

            $breakdown[$st]['total']++;
            $breakdown[$st]['colleges'][$colKey] = ($breakdown[$st]['colleges'][$colKey] ?? 0) + 1;
            $statusDeptTally[$st][$colKey][$deptKey] = ($statusDeptTally[$st][$colKey][$deptKey] ?? 0) + 1;
        }

        foreach ($statusByEmail as $email => $st) {
            if (! isset($matchedCohortEmails[$email])) {
                $respCollege = (string) array_key_first($hierarchy);
                $respDept = (string) array_key_first($hierarchy[$respCollege]['departments']);
                foreach ($matchingResponses as $mr) {
                    if (strtolower(trim((string) ($mr['email'] ?? ''))) === $email) {
                        [$respCollege, $respDept] = $this->resolveCollegeAndDepartmentKeys(
                            $hierarchy,
                            (int) ($mr['college_id'] ?? 0),
                            trim((string) ($mr['college_abbr'] ?? $mr['college'] ?? '')),
                            (int) ($mr['department_id'] ?? 0),
                            trim((string) ($mr['course'] ?? '')),
                            trim((string) ($mr['dept_abbr'] ?? ''))
                        );
                        break;
                    }
                }
                $breakdown[$st]['total']++;
                $breakdown[$st]['colleges'][$respCollege] = ($breakdown[$st]['colleges'][$respCollege] ?? 0) + 1;
                $statusDeptTally[$st][$respCollege][$respDept] = ($statusDeptTally[$st][$respCollege][$respDept] ?? 0) + 1;
            }
        }

        $totalAlumni = array_sum(array_column($breakdown, 'total'));
        $slices = [];
        $statusColors = [
            'Employed' => '#1e4a76',
            'Unemployed' => '#dc2626',
            'Not Tracked' => '#64748b',
        ];

        foreach ($breakdown as $stKey => &$stInfo) {
            $stTotal = (int) $stInfo['total'];
            $stPct = $totalAlumni > 0 ? round(($stTotal / $totalAlumni) * 100, 1) : 0.0;
            $stInfo['percentage'] = $stPct;
            $stInfo['color'] = $statusColors[$stKey] ?? '#0284c7';

            $collegeDetails = [];
            foreach ($stInfo['colleges'] as $colAbbr => $colCount) {
                $colPct = $stTotal > 0 ? round(($colCount / $stTotal) * 100, 1) : 0.0;
                $collegeDetails[$colAbbr] = [
                    'abbr' => $colAbbr,
                    'name' => $collegeList[$colAbbr] ?? $colAbbr,
                    'count' => $colCount,
                    'percentage' => $colPct,
                    'formatted' => $colAbbr . ' - ' . number_format($colCount) . ' - ' . number_format($colPct, 1) . '%',
                ];
            }
            $stInfo['college_breakdown'] = $collegeDetails;

            $slices[] = [
                'label' => $stKey,
                'value' => $stTotal,
                'percentage' => $stPct,
                'color' => $statusColors[$stKey] ?? '#0284c7',
            ];
        }
        unset($stInfo);

        // Build College -> Department Breakdown Matrix for Tracer Status Overview
        $collegeMatrix = [];
        foreach ($hierarchy as $colKey => $colInfo) {
            $colTotal = 0;
            $colItems = [];
            foreach ($statusColors as $stKey => $stColor) {
                $stColCnt = 0;
                foreach ($colInfo['departments'] as $dKey => $_dInfo) {
                    $stColCnt += (int) ($statusDeptTally[$stKey][$colKey][$dKey] ?? 0);
                }
                $colTotal += $stColCnt;
                $colItems[$stKey] = [
                    'label' => $stKey,
                    'count' => $stColCnt,
                    'percentage' => 0.0,
                    'color' => $stColor,
                ];
            }
            foreach ($colItems as &$ci) {
                $ci['percentage'] = $colTotal > 0 ? round(($ci['count'] / $colTotal) * 100, 1) : 0.0;
            }
            unset($ci);

            $deptMatrix = [];
            foreach ($colInfo['departments'] as $dKey => $dInfo) {
                $dTotal = 0;
                $dItems = [];
                foreach ($statusColors as $stKey => $stColor) {
                    $dCnt = (int) ($statusDeptTally[$stKey][$colKey][$dKey] ?? 0);
                    $dTotal += $dCnt;
                    $dItems[] = [
                        'label' => $stKey,
                        'count' => $dCnt,
                        'percentage' => 0.0,
                        'color' => $stColor,
                    ];
                }
                foreach ($dItems as &$di) {
                    $di['percentage'] = $dTotal > 0 ? round(($di['count'] / $dTotal) * 100, 1) : 0.0;
                }
                unset($di);

                $deptMatrix[$dKey] = [
                    'id' => $dInfo['id'],
                    'key' => $dKey,
                    'abbr' => $dInfo['abbr'],
                    'name' => $dInfo['name'],
                    'label' => $dInfo['label'],
                    'total' => $dTotal,
                    'percentage_of_all' => $totalAlumni > 0 ? round(($dTotal / $totalAlumni) * 100, 1) : 0.0,
                    'percentage_of_college' => $colTotal > 0 ? round(($dTotal / $colTotal) * 100, 1) : 0.0,
                    'items' => $dItems,
                ];
            }

            $collegeMatrix[$colKey] = [
                'id' => $colInfo['id'],
                'key' => $colKey,
                'abbr' => $colInfo['abbr'],
                'name' => $colInfo['name'],
                'total' => $colTotal,
                'percentage' => $totalAlumni > 0 ? round(($colTotal / $totalAlumni) * 100, 1) : 0.0,
                'items' => array_values($colItems),
                'departments' => $deptMatrix,
            ];
        }

        return [
            'total_alumni' => $totalAlumni,
            'total_responses' => count($matchingResponses),
            'colleges' => array_keys($collegeList),
            'breakdown' => $breakdown,
            'slices' => $slices,
            'college_matrix' => $collegeMatrix,
        ];
    }

    /**
     * Generates a high-clarity Donut/Pie Chart PNG file with slices, center total badge, and right-side legend
     */
    private function generateGdPieChartFile(array $slices, int $width = 360, int $height = 195): string
    {
        $tempPath = $this->createReportTempPath('pie_' . uniqid('', true), 'png');

        // Render at 2x resolution for smooth anti-aliased edges
        $scale = 2;
        $rw = $width * $scale;
        $rh = $height * $scale;

        $canvas = imagecreatetruecolor($rw, $rh);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $rw, $rh, $white);

        $total = array_sum(array_column($slices, 'value'));
        $cx = (int) ($rh * 0.50);
        $cy = (int) ($rh * 0.50);
        $diameter = (int) ($rh * 0.80);
        $innerDiameter = (int) ($diameter * 0.46);

        $defaultPalette = [
            [30, 74, 118],   // #1e4a76 Navy
            [220, 38, 38],   // #dc2626 Crimson
            [13, 148, 136],  // #0d9488 Teal
            [217, 119, 6],   // #d97706 Amber
            [124, 58, 237],  // #7c3aed Purple
            [37, 99, 235],   // #2563eb Blue
            [219, 39, 119],  // #db2777 Pink
            [100, 116, 139], // #64748b Slate
        ];

        $shadowColor = imagecolorallocate($canvas, 226, 232, 240);
        imagefilledellipse($canvas, $cx, $cy + 4, $diameter + 6, $diameter + 6, $shadowColor);

        if ($total <= 0) {
            $gray = imagecolorallocate($canvas, 203, 213, 225);
            imagefilledellipse($canvas, $cx, $cy, $diameter, $diameter, $gray);
        } else {
            $startAngle = 0.0;
            foreach ($slices as $idx => $s) {
                $val = (float) ($s['value'] ?? 0);
                if ($val <= 0) continue;
                $degrees = ($val / $total) * 360.0;
                $endAngle = $startAngle + $degrees;

                $rgb = $defaultPalette[$idx % count($defaultPalette)];
                if (! empty($s['color']) && preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $s['color'], $m)) {
                    $rgb = [hexdec($m[1]), hexdec($m[2]), hexdec($m[3])];
                }

                $color = imagecolorallocate($canvas, $rgb[0], $rgb[1], $rgb[2]);
                $sAng = (int) round($startAngle);
                $eAng = (int) round($endAngle);
                if ($eAng > $sAng) {
                    imagefilledarc($canvas, $cx, $cy, $diameter, $diameter, $sAng, $eAng, $color, IMG_ARC_PIE);
                }
                $startAngle = $endAngle;
            }
        }

        // Donut center cutout
        imagefilledellipse($canvas, $cx, $cy, $innerDiameter, $innerDiameter, $white);
        $ringBorder = imagecolorallocate($canvas, 226, 232, 240);
        imageellipse($canvas, $cx, $cy, $innerDiameter, $innerDiameter, $ringBorder);

        // Downsample 2x canvas onto final image
        $img = imagecreatetruecolor($width, $height);
        $finalWhite = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, $width, $height, $finalWhite);
        imagecopyresampled($img, $canvas, 0, 0, 0, 0, $width, $height, $rw, $rh);
        imagedestroy($canvas);

        // Center total text inside donut hole
        $fcx = (int) ($height * 0.50);
        $fcy = (int) ($height * 0.50);
        $navyText = imagecolorallocate($img, 30, 74, 118);
        $mutedText = imagecolorallocate($img, 100, 116, 139);
        $totalStr = number_format((int) $total);
        $lblStr = 'TOTAL';
        imagestring($img, 1, $fcx - (int) (strlen($lblStr) * 2.5), $fcy - 11, $lblStr, $mutedText);
        imagestring($img, 4, $fcx - (int) (strlen($totalStr) * 4), $fcy - 1, $totalStr, $navyText);

        // Right-side legend on final image
        $legendX = (int) ($height * 1.02);
        $legendY = 16;
        $textColor = imagecolorallocate($img, 15, 23, 42);
        $subColor = imagecolorallocate($img, 71, 85, 105);

        foreach ($slices as $idx => $s) {
            $val = (float) ($s['value'] ?? 0);
            $label = (string) ($s['label'] ?? '');
            $pct = $total > 0 ? round(($val / $total) * 100, 1) : 0.0;

            $rgb = $defaultPalette[$idx % count($defaultPalette)];
            if (! empty($s['color']) && preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $s['color'], $m)) {
                $rgb = [hexdec($m[1]), hexdec($m[2]), hexdec($m[3])];
            }

            $boxColor = imagecolorallocate($img, $rgb[0], $rgb[1], $rgb[2]);
            imagefilledrectangle($img, $legendX, $legendY + 2, $legendX + 10, $legendY + 12, $boxColor);

            $shortLabel = strlen($label) > 20 ? substr($label, 0, 19) . '.' : $label;
            imagestring($img, 3, $legendX + 15, $legendY, $shortLabel, $textColor);
            imagestring($img, 2, $legendX + 15, $legendY + 13, number_format($val) . ' (' . number_format($pct, 1) . '%)', $subColor);

            $legendY += 31;
            if ($legendY > $height - 22) {
                break;
            }
        }

        imagepng($img, $tempPath);
        imagedestroy($img);
        return $tempPath;
    }

    /**
     * Reads a file and returns data:image/png;base64,... URI
     */
    private function getFileAsBase64Png(string $filePath): string
    {
        if (! file_exists($filePath)) {
            return '';
        }
        $data = file_get_contents($filePath);
        return 'data:image/png;base64,' . base64_encode($data);
    }

    /**
     * Renders the Top Centered GRAPH Showcase HTML block (Pie/Donut Chart + Overall Distribution Bars) for PDF
     */
    private function renderPdfTopGraphShowcaseHtml(string $pieBase64, array $slices, int $totalCount, string $unitLabel = 'Responses'): string
    {
        $html = '<div class="graph-top-showcase">';
        $html .= '<div class="graph-top-header">GRAPH &mdash; OVERALL VISUAL DISTRIBUTION (' . number_format($totalCount) . ' ' . htmlspecialchars($unitLabel, ENT_QUOTES, 'UTF-8') . ')</div>';
        $html .= '<table class="graph-top-table"><tr>';

        // Left/Center: Donut / Pie Chart Image
        $html .= '<td class="graph-top-pie-cell">';
        if ($pieBase64 !== '') {
            $html .= '<img src="' . $pieBase64 . '" style="width: 245px; height: auto;" />';
        }
        $html .= '</td>';

        // Right: Overall Distribution Progress Bars & Summary
        $html .= '<td class="graph-top-bars-cell">';
        $html .= '<div class="graph-bars-heading">Overall Distribution Summary</div>';
        $html .= '<table class="overall-bars-table">';

        foreach ($slices as $s) {
            $lbl = htmlspecialchars((string) ($s['label'] ?? 'Option'), ENT_QUOTES, 'UTF-8');
            $val = (int) ($s['value'] ?? 0);
            $pct = (float) ($s['percentage'] ?? ($totalCount > 0 ? round(($val / $totalCount) * 100, 1) : 0.0));
            $color = htmlspecialchars((string) ($s['color'] ?? '#1e4a76'), ENT_QUOTES, 'UTF-8');
            $barWidth = max(0, min(100, (int) round($pct)));

            $html .= '<tr>';
            $html .= '<td class="ob-label-cell"><span class="color-dot" style="background-color: ' . $color . ';"></span>' . $lbl . '</td>';
            $html .= '<td class="ob-bar-cell">';
            $html .= '<table class="progress-track-table"><tr>';
            if ($barWidth > 0) {
                $html .= '<td style="width: ' . $barWidth . '%; background-color: ' . $color . '; height: 7px; padding: 0;"></td>';
            }
            if ($barWidth < 100) {
                $html .= '<td style="width: ' . (100 - $barWidth) . '%; background-color: #e2e8f0; height: 7px; padding: 0;"></td>';
            }
            $html .= '</tr></table>';
            $html .= '</td>';
            $html .= '<td class="ob-stat-cell"><strong>' . number_format($val) . '</strong> (' . number_format($pct, 1) . '%)</td>';
            $html .= '</tr>';
        }

        $html .= '</table>';
        $html .= '</td>';
        $html .= '</tr></table>';
        $html .= '</div>';

        return $html;
    }

    /**
     * Renders the Bottom Multi-Column College | College | College & Department Breakdown Matrix HTML for PDF
     * Format:
     *   College 1       | College 2       | College 3
     *   Department 1    | Department 1    | Department 1
     *   Department 2    | Department 2    | Department 2
     */
    private function renderPdfCollegeDepartmentMatrixHtml(array $collegeMatrix, int $grandTotal, string $unitLabel = 'Responses'): string
    {
        if (empty($collegeMatrix)) {
            return '';
        }

        $html = '';
        // Render one column per college (stacked vertically, never side-by-side)
        $collegeChunks = array_chunk($collegeMatrix, 1, true);

        foreach ($collegeChunks as $chunk) {
            $colCount = count($chunk);
            $colWidthPct = round(100 / max(1, $colCount), 2);

            $html .= '<table class="college-dept-matrix">';

            // Row 1: College | College | College Headers
            $html .= '<tr class="matrix-college-row">';
            foreach ($chunk as $colKey => $colData) {
                $cAbbr = htmlspecialchars((string) ($colData['abbr'] ?? $colKey), ENT_QUOTES, 'UTF-8');
                $cName = htmlspecialchars((string) ($colData['name'] ?? $colKey), ENT_QUOTES, 'UTF-8');
                $cTotal = (int) ($colData['total'] ?? 0);
                $cPct = (float) ($colData['percentage'] ?? 0.0);

                // Build compact summary of choices/statuses for this college header
                $summaryParts = [];
                foreach (($colData['items'] ?? []) as $cItem) {
                    $iLbl = htmlspecialchars((string) ($cItem['label'] ?? ''), ENT_QUOTES, 'UTF-8');
                    $iCnt = (int) ($cItem['count'] ?? 0);
                    $iPct = (float) ($cItem['percentage'] ?? 0.0);
                    $summaryParts[] = $iLbl . ': <strong>' . number_format($iCnt) . '</strong> (' . number_format($iPct, 1) . '%)';
                }

                $html .= '<td class="matrix-college-cell" style="width: ' . $colWidthPct . '%;">';
                $html .= '<div class="mc-title">' . $cAbbr . ' &mdash; ' . $cName . '</div>';
                $html .= '<div class="mc-sub">College Total: <strong>' . number_format($cTotal) . ' ' . htmlspecialchars($unitLabel, ENT_QUOTES, 'UTF-8') . '</strong> (' . number_format($cPct, 1) . '% of Overall)</div>';
                if (! empty($summaryParts)) {
                    $html .= '<div class="mc-summary-strip">' . implode(' &nbsp;&bull;&nbsp; ', $summaryParts) . '</div>';
                }
                $html .= '</td>';
            }
            $html .= '</tr>';

            // Prepare aligned Department rows underneath each College column
            $deptLists = [];
            $maxDeptRows = 1;
            foreach ($chunk as $colKey => $colData) {
                $depts = array_values($colData['departments'] ?? []);
                $deptLists[$colKey] = $depts;
                if (count($depts) > $maxDeptRows) {
                    $maxDeptRows = count($depts);
                }
            }

            // Rows 2..N: Department | Department | Department
            for ($r = 0; $r < $maxDeptRows; $r++) {
                $html .= '<tr class="matrix-dept-row">';
                foreach ($chunk as $colKey => $colData) {
                    $dept = $deptLists[$colKey][$r] ?? null;
                    if ($dept !== null) {
                        $dAbbr = htmlspecialchars((string) ($dept['abbr'] ?? ''), ENT_QUOTES, 'UTF-8');
                        $dName = htmlspecialchars((string) ($dept['name'] ?? ''), ENT_QUOTES, 'UTF-8');
                        $dTitle = ($dAbbr !== '' && $dName !== '' && strcasecmp($dAbbr, $dName) !== 0)
                            ? ('<strong>' . $dAbbr . '</strong> &mdash; ' . $dName)
                            : ('<strong>' . ($dName ?: $dAbbr) . '</strong>');
                        $dTotal = (int) ($dept['total'] ?? 0);
                        $dPctAll = (float) ($dept['percentage_of_all'] ?? 0.0);
                        $dPctCol = (float) ($dept['percentage_of_college'] ?? 0.0);
                        $items = $dept['items'] ?? [];

                        $html .= '<td class="matrix-dept-cell" style="width: ' . $colWidthPct . '%;">';

                        // Department header line
                        $html .= '<table class="dept-hdr-line"><tr>';
                        $html .= '<td class="dh-name">' . $dTitle . '</td>';
                        $html .= '<td class="dh-badge"><span>' . number_format($dTotal) . ' (' . number_format($dPctAll, 1) . '%)</span></td>';
                        $html .= '</tr></table>';
                        $html .= '<div class="dept-share-meta">College Share: <strong>' . number_format($dPctCol, 1) . '%</strong> &nbsp;|&nbsp; Overall Share: <strong>' . number_format($dPctAll, 1) . '%</strong></div>';

                        // Stacked proportional bar for department items
                        $html .= '<table class="dept-stacked-bar"><tr>';
                        if ($dTotal > 0) {
                            $usedPct = 0;
                            foreach ($items as $it) {
                                $itCnt = (int) ($it['count'] ?? 0);
                                if ($itCnt <= 0) continue;
                                $itPct = max(1, (int) round(($itCnt / $dTotal) * 100));
                                if ($usedPct + $itPct > 100) {
                                    $itPct = max(1, 100 - $usedPct);
                                }
                                $usedPct += $itPct;
                                $itColor = htmlspecialchars((string) ($it['color'] ?? '#1e4a76'), ENT_QUOTES, 'UTF-8');
                                $html .= '<td style="width: ' . $itPct . '%; background-color: ' . $itColor . '; height: 5px; padding: 0;"></td>';
                            }
                            if ($usedPct < 100) {
                                $html .= '<td style="width: ' . (100 - $usedPct) . '%; background-color: #e2e8f0; height: 5px; padding: 0;"></td>';
                            }
                        } else {
                            $html .= '<td style="width: 100%; background-color: #e2e8f0; height: 5px; padding: 0;"></td>';
                        }
                        $html .= '</tr></table>';

                        // Item breakdown rows inside department cell
                        $html .= '<table class="dept-items-table">';
                        foreach ($items as $it) {
                            $itLbl = htmlspecialchars((string) ($it['label'] ?? ''), ENT_QUOTES, 'UTF-8');
                            $itCnt = (int) ($it['count'] ?? 0);
                            $itPct = (float) ($it['percentage'] ?? 0.0);
                            $itColor = htmlspecialchars((string) ($it['color'] ?? '#1e4a76'), ENT_QUOTES, 'UTF-8');

                            $html .= '<tr>';
                            $html .= '<td class="di-lbl"><span class="color-dot" style="background-color: ' . $itColor . ';"></span>' . $itLbl . '</td>';
                            $html .= '<td class="di-val"><strong>' . number_format($itCnt) . '</strong> (' . number_format($itPct, 1) . '%)</td>';
                            $html .= '</tr>';
                        }
                        $html .= '</table>';

                        $html .= '</td>';
                    } else {
                        $html .= '<td class="matrix-dept-cell is-empty" style="width: ' . $colWidthPct . '%;">';
                        $html .= '<div class="dept-empty-dash">&mdash;</div>';
                        $html .= '</td>';
                    }
                }
                $html .= '</tr>';
            }

            $html .= '</table>';
        }

        return $html;
    }

    /**
     * Generates PDF Export for Survey Graphs Report using the Top GRAPH + Multi-Column College & Department Breakdown format
     */
    private function generateSurveyGraphsPdfReport(array $survey, array $selectedCategories, array $selectedQuestions, array $matchingResponses, string $filename, array $filters): string
    {
        $filepath = $this->createReportTempPath($filename, 'pdf');

        $tempFilesToClean = [];

        // 1. Compile Graduate Tracer Overview
        $tracerOverview = $this->compileTracerStatusOverview($survey, $matchingResponses, $filters);
        $overviewPieFile = $this->generateGdPieChartFile($tracerOverview['slices'], 360, 195);
        $tempFilesToClean[] = $overviewPieFile;
        $overviewPieBase64 = $this->getFileAsBase64Png($overviewPieFile);

        $institutionName = htmlspecialchars($this->getInstitutionHeaderName(), ENT_QUOTES, 'UTF-8');
        $surveyTitle = htmlspecialchars((string) ($survey['title'] ?? 'Survey Report'), ENT_QUOTES, 'UTF-8');
        $filterSummary = htmlspecialchars($this->buildFilterSummaryString($filters) ?: 'All survey respondents (No filters applied)', ENT_QUOTES, 'UTF-8');
        $totalRespondents = count($matchingResponses);
        $totalQuestions = count($selectedQuestions);
        $totalCohortAlumni = (int) ($tracerOverview['total_alumni'] ?? $totalRespondents);
        $overallRespPct = $totalCohortAlumni > 0 ? round(($totalRespondents / $totalCohortAlumni) * 100, 1) : 0.0;
        $generatedAt = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('F j, Y · g:i A');

        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8">';
        $html .= '<style>
            @page { margin: 11mm 10mm; }
            body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 8.2pt; color: #0f172a; line-height: 1.35; margin: 0; padding: 0; }
            .header-banner { background: #0c1f3d; color: #ffffff; padding: 13px 16px; border-bottom: 4px solid #f4b41a; text-align: center; margin-bottom: 10px; }
            .inst-name { font-size: 11pt; font-weight: bold; color: #ffffff; text-transform: uppercase; letter-spacing: 0.4px; }
            .doc-title { font-size: 9.8pt; font-weight: bold; color: #f4b41a; margin-top: 3px; letter-spacing: 0.4px; }
            .survey-title { font-size: 8.5pt; color: #e2e8f0; margin-top: 3px; }

            .meta-kpi-table { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 9px; }
            .kpi-box { border: 1px solid #cbd5e1; border-radius: 5px; padding: 6px 8px; text-align: center; }
            .kpi-navy { background: #eff6ff; border-color: #bfdbfe; }
            .kpi-green { background: #ecfdf5; border-color: #a7f3d0; }
            .kpi-gold { background: #fffbeb; border-color: #fde68a; }
            .kpi-slate { background: #f8fafc; border-color: #e2e8f0; }
            .kpi-value { font-size: 12pt; font-weight: bold; color: #0c1f3d; margin-bottom: 1px; }
            .kpi-green .kpi-value { color: #15803d; }
            .kpi-gold .kpi-value { color: #b45309; }
            .kpi-label { font-size: 6.7pt; font-weight: bold; color: #475569; text-transform: uppercase; }

            .meta-info-box { background: #f8fafc; border: 1px solid #e2e8f0; border-left: 4px solid #1b365d; padding: 5px 9px; font-size: 7.7pt; color: #334155; margin-bottom: 11px; }

            /* Unified Card Container */
            .report-graph-card { border: 1px solid #cbd5e1; border-radius: 5px; margin-bottom: 13px; background: #ffffff; }
            .card-main-banner { background: #0c1f3d; color: #ffffff; padding: 7px 10px; font-size: 8.8pt; font-weight: bold; border-bottom: 2px solid #f4b41a; }

            .category-banner { background: #1b365d; color: #ffffff; padding: 6px 10px; font-size: 8.8pt; font-weight: bold; text-transform: uppercase; border-left: 4px solid #f4b41a; margin-top: 13px; margin-bottom: 9px; letter-spacing: 0.4px; }

            .q-card-header { background: #f8fafc; border-bottom: 1px solid #cbd5e1; padding: 7px 10px; }
            .q-head-tbl { width: 100%; border-collapse: collapse; }
            .q-head-tbl td { padding: 0; vertical-align: middle; }
            .q-num { display: inline-block; background: #1b365d; color: #f4b41a; font-weight: bold; font-size: 7.8pt; padding: 2px 6px; border-radius: 4px; margin-right: 5px; }
            .q-text { font-weight: bold; color: #0f172a; font-size: 8.7pt; }
            .q-badge { display: inline-block; background: #e0ecff; color: #1b365d; font-size: 6.6pt; font-weight: bold; padding: 1px 6px; border-radius: 999px; margin-left: 5px; text-transform: uppercase; }
            .q-meta-line { font-size: 7.4pt; color: #475569; text-align: right; white-space: nowrap; }
            .q-meta-line strong { color: #0c1f3d; }

            /* Top Centered GRAPH Showcase Block */
            .graph-top-showcase { background: #ffffff; border-bottom: 1.5px solid #cbd5e1; page-break-inside: avoid; }
            .graph-top-header { background: #eff6ff; color: #0c1f3d; text-align: center; font-weight: bold; font-size: 7.4pt; letter-spacing: 0.05em; padding: 4px 8px; border-bottom: 1px solid #bfdbfe; text-transform: uppercase; }
            .graph-top-table { width: 100%; border-collapse: collapse; }
            .graph-top-pie-cell { width: 46%; padding: 8px 10px; text-align: center; vertical-align: middle; border-right: 1px dashed #cbd5e1; }
            .graph-top-bars-cell { width: 54%; padding: 8px 12px; vertical-align: middle; }
            .graph-bars-heading { font-size: 7.4pt; font-weight: bold; color: #1b365d; text-transform: uppercase; margin-bottom: 5px; letter-spacing: 0.03em; }

            .overall-bars-table { width: 100%; border-collapse: collapse; }
            .overall-bars-table td { padding: 2.5px 3px; vertical-align: middle; font-size: 7.5pt; }
            .ob-label-cell { width: 38%; color: #0f172a; font-weight: 600; }
            .ob-bar-cell { width: 36%; }
            .ob-stat-cell { width: 26%; text-align: right; color: #0c1f3d; font-weight: bold; white-space: nowrap; }
            .progress-track-table { width: 100%; border-collapse: collapse; border-radius: 3px; overflow: hidden; }

            .color-dot { display: inline-block; width: 7px; height: 7px; border-radius: 2px; margin-right: 4px; vertical-align: middle; }

            /* Bottom College & Department Breakdown Matrix */
            .college-dept-matrix { width: 100%; border-collapse: collapse; table-layout: fixed; }
            .matrix-college-row td.matrix-college-cell { background: #1b365d; color: #ffffff; padding: 6px 9px; vertical-align: top; border-right: 1px solid #335c85; border-bottom: 2px solid #f4b41a; text-align: center; }
            .matrix-college-row td.matrix-college-cell:last-child { border-right: none; }
            .mc-title { font-size: 8.5pt; font-weight: bold; color: #ffffff; margin-bottom: 2px; }
            .mc-sub { font-size: 7pt; color: #f4b41a; margin-bottom: 3px; font-weight: bold; }
            .mc-summary-strip { font-size: 6.7pt; color: #f8fafc; background: #0c1f3d; padding: 2px 6px; border-radius: 3px; display: inline-block; }

            .matrix-dept-row td.matrix-dept-cell { padding: 7px 9px; vertical-align: top; border-right: 1px solid #cbd5e1; border-bottom: 1px solid #cbd5e1; background: #ffffff; }
            .matrix-dept-row td.matrix-dept-cell:last-child { border-right: none; }
            .matrix-dept-row td.matrix-dept-cell.is-empty { background: #f8fafc; text-align: center; vertical-align: middle; }
            .dept-empty-dash { color: #cbd5e1; font-size: 11pt; font-weight: bold; padding: 12px 0; }

            .dept-hdr-line { width: 100%; border-collapse: collapse; margin-bottom: 2px; }
            .dept-hdr-line td { padding: 0; vertical-align: top; }
            .dh-name { font-size: 7.7pt; color: #0c1f3d; font-weight: bold; padding-right: 4px; }
            .dh-badge { text-align: right; white-space: nowrap; }
            .dh-badge span { display: inline-block; background: #eff6ff; color: #1b365d; border: 1px solid #bfdbfe; font-size: 6.6pt; font-weight: bold; padding: 1px 5px; border-radius: 3px; }
            .dept-share-meta { font-size: 6.7pt; color: #64748b; margin-bottom: 4px; }

            .dept-stacked-bar { width: 100%; border-collapse: collapse; margin-bottom: 4px; }

            .dept-items-table { width: 100%; border-collapse: collapse; }
            .dept-items-table td { padding: 2px 0; font-size: 7.2pt; border-bottom: 1px dotted #e2e8f0; }
            .dept-items-table tr:last-child td { border-bottom: none; }
            .di-lbl { color: #334155; }
            .di-val { text-align: right; color: #0f172a; font-weight: bold; white-space: nowrap; }

            .mean-pill { margin: 6px 9px 7px 9px; padding: 5px 9px; background: #fffdf5; border: 1px solid #f5d67b; border-left: 4px solid #f4b41a; font-size: 7.6pt; color: #92400e; }
            .footer-note { font-size: 7.2pt; color: #64748b; text-align: right; margin-top: 14px; border-top: 1px solid #cbd5e1; padding-top: 5px; }
        </style></head><body>';

        $html .= '<div class="header-banner">
            <div class="inst-name">' . $institutionName . '</div>
            <div class="doc-title">SURVEY VISUAL GRAPHS &amp; DISTRIBUTION ANALYSIS</div>
            <div class="survey-title">Survey: ' . $surveyTitle . '</div>
        </div>';

        $html .= '<table class="meta-kpi-table"><tr>
            <td style="width: 25%;"><div class="kpi-box kpi-navy"><div class="kpi-value">' . number_format($totalCohortAlumni) . '</div><div class="kpi-label">Total Alumni Cohort</div></div></td>
            <td style="width: 25%;"><div class="kpi-box kpi-green"><div class="kpi-value">' . number_format($totalRespondents) . '</div><div class="kpi-label">Survey Responses</div></div></td>
            <td style="width: 25%;"><div class="kpi-box kpi-gold"><div class="kpi-value">' . number_format($overallRespPct, 1) . '%</div><div class="kpi-label">Response Rate</div></div></td>
            <td style="width: 25%;"><div class="kpi-box kpi-slate"><div class="kpi-value">' . number_format($totalQuestions) . '</div><div class="kpi-label">Questions Analyzed</div></div></td>
        </tr></table>';

        $html .= '<div class="meta-info-box">
            <strong>Generated On:</strong> ' . $generatedAt . ' &nbsp;|&nbsp;
            <strong>Filter Scope:</strong> ' . $filterSummary . '
        </div>';

        // 1. Graduate Tracer Status Overview Card
        $html .= '<div class="report-graph-card">';
        $html .= '<div class="card-main-banner">
            <table style="width: 100%; border-collapse: collapse;">
                <tr>
                    <td style="color: #ffffff; font-weight: bold; font-size: 8.5pt; text-transform: uppercase;">Graduate Tracer Status &amp; College / Department Breakdown</td>
                    <td style="color: #f4b41a; font-size: 7.2pt; text-align: right; font-weight: bold;">Cohort: ' . number_format($totalCohortAlumni) . ' Alumni</td>
                </tr>
            </table>
        </div>';

        $html .= $this->renderPdfTopGraphShowcaseHtml($overviewPieBase64, $tracerOverview['slices'], $totalCohortAlumni, 'Alumni');
        $html .= $this->renderPdfCollegeDepartmentMatrixHtml($tracerOverview['college_matrix'] ?? [], $totalCohortAlumni, 'Alumni');
        $html .= '</div>';

        // 2. Categorical Question Hierarchy
        $globalQIdx = 1;

        foreach ($selectedCategories as $cat) {
            $catName = htmlspecialchars((string) ($cat['name'] ?? 'Category'), ENT_QUOTES, 'UTF-8');
            $questions = $cat['questions'] ?? [];
            if (empty($questions)) continue;

            $html .= '<div class="category-banner">' . $catName . '</div>';

            foreach ($questions as $q) {
                $qText = htmlspecialchars((string) ($q['text'] ?? 'Question'), ENT_QUOTES, 'UTF-8');
                $qType = strtolower(trim((string) ($q['type'] ?? 'text')));
                $choiceStats = $q['choiceStats'] ?? [];
                $collegeMatrix = $q['collegeMatrix'] ?? [];
                $qTotalResponses = (int) ($q['totalResponses'] ?? 0);
                $respRate = $totalRespondents > 0 ? round(($qTotalResponses / $totalRespondents) * 100, 1) : 0.0;

                $typeBadge = match ($qType) {
                    'multiple_choice' => 'Multiple Choice',
                    'rating' => 'Rating Scale',
                    default => 'Open Response',
                };

                $html .= '<div class="report-graph-card">';
                $html .= '<div class="q-card-header"><table class="q-head-tbl"><tr>';
                $html .= '<td><span class="q-num">Q' . $globalQIdx . '</span><span class="q-text">' . $qText . '</span><span class="q-badge">' . $typeBadge . '</span></td>';
                $html .= '<td class="q-meta-line"><strong>' . number_format($qTotalResponses) . '</strong> answers &middot; <strong>' . number_format($respRate, 1) . '%</strong> rate</td>';
                $html .= '</tr></table></div>';

                if (! empty($choiceStats)) {
                    $qSlices = [];
                    $sumWeighted = 0;
                    $sumCount = 0;

                    foreach ($choiceStats as $cs) {
                        $qSlices[] = [
                            'label' => $cs['choice'],
                            'value' => $cs['count'],
                            'percentage' => $cs['percentage'] ?? 0.0,
                            'color' => $cs['color'] ?? '#1b365d',
                        ];

                        if ($qType === 'rating') {
                            if (preg_match('/^\s*(\d+)/', (string) ($cs['choice'] ?? ''), $m)) {
                                $sumWeighted += ((int) $m[1] * (int) $cs['count']);
                                $sumCount += (int) $cs['count'];
                            }
                        }
                    }

                    $qPieFile = $this->generateGdPieChartFile($qSlices, 360, 185);
                    $tempFilesToClean[] = $qPieFile;
                    $qPieBase64 = $this->getFileAsBase64Png($qPieFile);

                    $html .= $this->renderPdfTopGraphShowcaseHtml($qPieBase64, $qSlices, $qTotalResponses, 'Responses');
                    $html .= $this->renderPdfCollegeDepartmentMatrixHtml($collegeMatrix, $qTotalResponses, 'Responses');

                    if ($qType === 'rating' && $sumCount > 0) {
                        $meanRating = round($sumWeighted / $sumCount, 2);
                        $maxRating = ! empty($q['rating_max']) ? (int) $q['rating_max'] : 5;
                        $html .= '<div class="mean-pill"><strong>Rating Mean Score:</strong> ' . number_format($meanRating, 2) . ' / ' . $maxRating . ' &nbsp;|&nbsp; <em>Total Rated Responses: ' . number_format($sumCount) . '</em></div>';
                    }
                } else {
                    $html .= '<div style="padding: 10px; font-style: italic; color: #64748b;">No response choices recorded for this question.</div>';
                }

                $html .= '</div>';
                $globalQIdx++;
            }
        }

        $html .= '<div class="footer-note">Official System-Generated Graphical Analysis Report &middot; ' . $institutionName . '</div>';
        $html .= '</body></html>';

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        file_put_contents($filepath, $dompdf->output());

        foreach ($tempFilesToClean as $tf) {
            if (file_exists($tf)) {
                @unlink($tf);
            }
        }

        return $filepath;
    }

    /**
     * Helper to add the Top GRAPH + College & Department Breakdown table to a Word section (USTP Navy & Gold)
     */
    private function addWordGraphAndCollegeDeptMatrix(
        \PhpOffice\PhpWord\Element\Section $section,
        string $pieFile,
        array $slices,
        array $collegeMatrix,
        int $grandTotal,
        string $unitLabel = 'Responses'
    ): void {
        // 1. Top Centered GRAPH Table (Pie Chart + Overall Distribution Summary)
        $graphTable = $section->addTable(['borderSize' => 6, 'borderColor' => 'CBD5E1', 'cellMargin' => 80]);
        $graphTable->addRow();
        $topBannerCell = $graphTable->addCell(9600, ['gridSpan' => 2, 'bgColor' => 'EFF6FF']);
        $topBannerCell->addText(
            'OVERALL VISUAL DISTRIBUTION (' . number_format($grandTotal) . ' ' . strtoupper($unitLabel) . ')',
            ['bold' => true, 'size' => 8.5, 'color' => '0C1F3D'],
            ['alignment' => \PhpOffice\PhpWord\SimpleType\Jc::CENTER, 'spaceAfter' => 20]
        );

        $maxVal = 0;
        foreach ($slices as $s) {
            $v = (int) ($s['value'] ?? 0);
            if ($v > $maxVal) $maxVal = $v;
        }

        $graphTable->addRow();
        $pieCell = $graphTable->addCell(4600, ['bgColor' => 'FFFFFF', 'valign' => 'center']);
        if (file_exists($pieFile)) {
            $pieCell->addImage($pieFile, [
                'width' => 225,
                'height' => 122,
                'alignment' => \PhpOffice\PhpWord\SimpleType\Jc::CENTER,
            ]);
        }

        $summaryCell = $graphTable->addCell(5000, ['bgColor' => 'F8FAFC', 'valign' => 'center']);
        $summaryCell->addText('Distribution Summary', ['bold' => true, 'size' => 8.8, 'color' => '1B365D'], ['spaceAfter' => 50]);
        foreach ($slices as $s) {
            $lbl = (string) ($s['label'] ?? 'Option');
            $val = (int) ($s['value'] ?? 0);
            $pct = (float) ($s['percentage'] ?? ($grandTotal > 0 ? round(($val / $grandTotal) * 100, 1) : 0.0));
            $isTop = $maxVal > 0 && $val === $maxVal;
            $summaryCell->addText(
                '• ' . $lbl . ': ' . number_format($val) . ' (' . number_format($pct, 1) . '%)' . ($isTop ? '  [Top]' : ''),
                ['bold' => $isTop, 'size' => 8.5, 'color' => $isTop ? '15803D' : '0F172A'],
                ['spaceAfter' => 25]
            );
        }

        if (empty($collegeMatrix)) {
            return;
        }

        $collegeChunks = array_chunk($collegeMatrix, 1, true);
        foreach ($collegeChunks as $chunk) {
            $colCount = count($chunk);
            $cellWidth = (int) floor(9600 / max(1, $colCount));

            $matrixTable = $section->addTable(['borderSize' => 6, 'borderColor' => 'CBD5E1', 'cellMargin' => 70]);

            $matrixTable->addRow();
            foreach ($chunk as $colKey => $colData) {
                $cAbbr = (string) ($colData['abbr'] ?? $colKey);
                $cName = (string) ($colData['name'] ?? $colKey);
                $cTotal = (int) ($colData['total'] ?? 0);
                $cPct = (float) ($colData['percentage'] ?? 0.0);

                $colHdrCell = $matrixTable->addCell($cellWidth, ['bgColor' => '1B365D']);
                $colHdrCell->addText(
                    $cAbbr . ' — ' . $cName,
                    ['bold' => true, 'size' => 9, 'color' => 'FFFFFF'],
                    ['alignment' => \PhpOffice\PhpWord\SimpleType\Jc::CENTER, 'spaceAfter' => 20]
                );
                $colHdrCell->addText(
                    'College Total: ' . number_format($cTotal) . ' (' . number_format($cPct, 1) . '%)',
                    ['bold' => true, 'size' => 8, 'color' => 'F4B41A'],
                    ['alignment' => \PhpOffice\PhpWord\SimpleType\Jc::CENTER, 'spaceAfter' => 10]
                );
            }

            $deptLists = [];
            $maxDeptRows = 1;
            foreach ($chunk as $colKey => $colData) {
                $depts = array_values($colData['departments'] ?? []);
                $deptLists[$colKey] = $depts;
                if (count($depts) > $maxDeptRows) {
                    $maxDeptRows = count($depts);
                }
            }

            for ($r = 0; $r < $maxDeptRows; $r++) {
                $matrixTable->addRow();
                $rowBg = ($r % 2 === 1) ? 'F8FAFC' : 'FFFFFF';
                foreach ($chunk as $colKey => $colData) {
                    $dept = $deptLists[$colKey][$r] ?? null;
                    if ($dept !== null) {
                        $dAbbr = (string) ($dept['abbr'] ?? '');
                        $dName = (string) ($dept['name'] ?? '');
                        $dTitle = ($dAbbr !== '' && $dName !== '' && strcasecmp($dAbbr, $dName) !== 0)
                            ? ($dAbbr . ' — ' . $dName)
                            : ($dName ?: $dAbbr);
                        $dTotal = (int) ($dept['total'] ?? 0);
                        $dPctAll = (float) ($dept['percentage_of_all'] ?? 0.0);
                        $dPctCol = (float) ($dept['percentage_of_college'] ?? 0.0);

                        $dCell = $matrixTable->addCell($cellWidth, ['bgColor' => $rowBg]);
                        $dCell->addText($dTitle, ['bold' => true, 'size' => 8.7, 'color' => '0C1F3D'], ['spaceAfter' => 15]);
                        $dCell->addText(
                            'Total: ' . number_format($dTotal) . ' (' . number_format($dPctAll, 1) . '% Overall · ' . number_format($dPctCol, 1) . '% of College)',
                            ['italic' => true, 'size' => 7.6, 'color' => '475569'],
                            ['spaceAfter' => 30]
                        );

                        foreach (($dept['items'] ?? []) as $it) {
                            $itLbl = (string) ($it['label'] ?? '');
                            $itCnt = (int) ($it['count'] ?? 0);
                            $itPct = (float) ($it['percentage'] ?? 0.0);
                            $dCell->addText(
                                '  • ' . $itLbl . ': ' . number_format($itCnt) . ' (' . number_format($itPct, 1) . '%)',
                                ['size' => 8, 'color' => '1E293B'],
                                ['spaceAfter' => 10]
                            );
                        }
                    } else {
                        $emptyCell = $matrixTable->addCell($cellWidth, ['bgColor' => 'F8FAFC', 'valign' => 'center']);
                        $emptyCell->addText('—', ['bold' => true, 'size' => 9, 'color' => 'CBD5E1'], ['alignment' => \PhpOffice\PhpWord\SimpleType\Jc::CENTER]);
                    }
                }
            }
        }
    }

    /**
     * Generates Word DOCX Export for Survey Graphs Report (USTP Navy & Gold)
     */
    private function generateSurveyGraphsDocxReport(array $survey, array $selectedCategories, array $selectedQuestions, array $matchingResponses, string $filename, array $filters): string
    {
        $filepath = $this->createReportTempPath($filename, 'docx');

        $tempFilesToClean = [];

        $tracerOverview = $this->compileTracerStatusOverview($survey, $matchingResponses, $filters);
        $overviewPieFile = $this->generateGdPieChartFile($tracerOverview['slices'], 360, 195);
        $tempFilesToClean[] = $overviewPieFile;

        \PhpOffice\PhpWord\Settings::setZipClass(\PhpOffice\PhpWord\Settings::PCLZIP);

        $phpWord = new PhpWord();
        $phpWord->setDefaultFontName('Calibri');
        $phpWord->setDefaultFontSize(9.5);

        $section = $phpWord->addSection([
            'orientation' => 'portrait',
            'marginTop' => 640,
            'marginRight' => 640,
            'marginBottom' => 640,
            'marginLeft' => 640,
        ]);

        $institutionName = $this->getInstitutionHeaderName();
        $surveyTitle = (string) ($survey['title'] ?? 'Survey Report');
        $filterSummary = $this->buildFilterSummaryString($filters) ?: 'All survey respondents (No filters applied)';
        $totalRespondents = count($matchingResponses);
        $totalQuestions = count($selectedQuestions);
        $totalCohortAlumni = (int) ($tracerOverview['total_alumni'] ?? $totalRespondents);
        $overallRespPct = $totalCohortAlumni > 0 ? round(($totalRespondents / $totalCohortAlumni) * 100, 1) : 0.0;
        $generatedAt = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('F j, Y · g:i A');

        // USTP Navy Header Banner
        $bannerTable = $section->addTable(['borderSize' => 0, 'cellMargin' => 100]);
        $bannerTable->addRow();
        $bCell = $bannerTable->addCell(9600, ['bgColor' => '0C1F3D']);
        $bCell->addText(strtoupper($institutionName), ['bold' => true, 'size' => 12, 'color' => 'FFFFFF'], ['alignment' => Jc::CENTER, 'spaceAfter' => 35]);
        $bCell->addText('SURVEY VISUAL GRAPHS & DISTRIBUTION ANALYSIS', ['bold' => true, 'size' => 10.5, 'color' => 'F4B41A'], ['alignment' => Jc::CENTER, 'spaceAfter' => 25]);
        $bCell->addText('Survey: ' . $surveyTitle, ['size' => 9.2, 'color' => 'E2E8F0'], ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);

        $section->addTextBreak(1);

        // KPI + Metadata Table
        $metaTable = $section->addTable(['borderSize' => 6, 'borderColor' => 'CBD5E1', 'cellMargin' => 70]);
        $metaTable->addRow();
        $metaTable->addCell(3200, ['bgColor' => 'EFF6FF'])->addText('Cohort: ' . number_format($totalCohortAlumni) . ' Alumni', ['bold' => true, 'size' => 9, 'color' => '0C1F3D'], ['alignment' => Jc::CENTER]);
        $metaTable->addCell(3200, ['bgColor' => 'ECFDF5'])->addText('Responses: ' . number_format($totalRespondents) . ' (' . number_format($overallRespPct, 1) . '%)', ['bold' => true, 'size' => 9, 'color' => '15803D'], ['alignment' => Jc::CENTER]);
        $metaTable->addCell(3200, ['bgColor' => 'FFFBEB'])->addText('Questions Analyzed: ' . number_format($totalQuestions), ['bold' => true, 'size' => 9, 'color' => 'B45309'], ['alignment' => Jc::CENTER]);
        $metaTable->addRow();
        $metaTable->addCell(9600, ['gridSpan' => 3, 'bgColor' => 'F8FAFC'])->addText('Generated: ' . $generatedAt . '   |   Filters: ' . $filterSummary, ['size' => 8.2, 'color' => '475569']);
        $section->addTextBreak(1);

        // 1. Graduate Tracer Status Overview
        $section->addText(
            'GRADUATE TRACER STATUS & COLLEGE / DEPARTMENT BREAKDOWN',
            ['bold' => true, 'size' => 10, 'color' => 'FFFFFF'],
            ['shading' => ['fill' => '0C1F3D'], 'spaceBefore' => 60, 'spaceAfter' => 40]
        );
        $this->addWordGraphAndCollegeDeptMatrix(
            $section,
            $overviewPieFile,
            $tracerOverview['slices'],
            $tracerOverview['college_matrix'] ?? [],
            $totalCohortAlumni,
            'Alumni'
        );
        $section->addTextBreak(1);

        // 2. Questions
        $globalQIdx = 1;

        foreach ($selectedCategories as $cat) {
            $catName = (string) ($cat['name'] ?? 'Category');
            $questions = $cat['questions'] ?? [];
            if (empty($questions)) continue;

            $section->addText(
                strtoupper($catName),
                ['bold' => true, 'size' => 10.5, 'color' => 'FFFFFF'],
                ['shading' => ['fill' => '1B365D'], 'spaceBefore' => 140, 'spaceAfter' => 80]
            );

            foreach ($questions as $q) {
                $qText = (string) ($q['text'] ?? 'Question');
                $choiceStats = $q['choiceStats'] ?? [];
                $collegeMatrix = $q['collegeMatrix'] ?? [];
                $qTotalResponses = (int) ($q['totalResponses'] ?? 0);
                $respRate = $totalRespondents > 0 ? round(($qTotalResponses / $totalRespondents) * 100, 1) : 0.0;

                $section->addText('Q' . $globalQIdx . '. ' . $qText, ['bold' => true, 'size' => 9.8, 'color' => '0C1F3D'], ['spaceBefore' => 100, 'spaceAfter' => 20]);
                $section->addText(
                    number_format($qTotalResponses) . ' answers gathered  (' . number_format($respRate, 1) . '% response rate)',
                    ['italic' => true, 'size' => 8, 'color' => '475569'],
                    ['spaceAfter' => 40]
                );

                if (! empty($choiceStats)) {
                    $qSlices = [];
                    foreach ($choiceStats as $cs) {
                        $qSlices[] = [
                            'label' => $cs['choice'],
                            'value' => $cs['count'],
                            'percentage' => $cs['percentage'] ?? 0.0,
                            'color' => $cs['color'] ?? '#1b365d',
                        ];
                    }
                    $qPieFile = $this->generateGdPieChartFile($qSlices, 360, 185);
                    $tempFilesToClean[] = $qPieFile;

                    $this->addWordGraphAndCollegeDeptMatrix(
                        $section,
                        $qPieFile,
                        $qSlices,
                        $collegeMatrix,
                        $qTotalResponses,
                        'Responses'
                    );
                }
                $globalQIdx++;
            }
        }

        $writer = IOFactory::createWriter($phpWord, 'Word2007');
        $writer->save($filepath);

        foreach ($tempFilesToClean as $tf) {
            if (file_exists($tf)) {
                @unlink($tf);
            }
        }

        return $filepath;
    }

    /**
     * Helper to write a USTP Navy & Gold Top GRAPH + Structured College & Department Breakdown into Excel
     */
    private function writeExcelGraphAndCollegeDeptBlock(
        \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet,
        int &$row,
        string $blockTitle,
        string $pieFile,
        array $slices,
        array $collegeMatrix,
        int $grandTotal,
        string $unitLabel = 'Responses'
    ): void {
        $navyDark = '0C1F3D';
        $navyMid = '1B365D';
        $borderColor = 'CBD5E1';

        // 1. Section Title Banner
        $sheet->mergeCells("A{$row}:D{$row}");
        $sheet->setCellValue("A{$row}", $blockTitle . '  (Total: ' . number_format($grandTotal) . ' ' . $unitLabel . ')');
        $sheet->getStyle("A{$row}:D{$row}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 10.5],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyDark]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(24);
        $row++;

        // 2. Top GRAPH Sub-banner
        $sheet->mergeCells("A{$row}:D{$row}");
        $sheet->setCellValue("A{$row}", 'OVERALL VISUAL DISTRIBUTION');
        $sheet->getStyle("A{$row}:D{$row}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => $navyMid], 'size' => 9],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EFF6FF']],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => 'BFDBFE']]],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(19);
        $row++;

        // Embed Pie Chart on Left (A) and Clean Distribution Table on Right (B:D)
        $graphStartRow = $row;
        if (file_exists($pieFile)) {
            $drawing = new \PhpOffice\PhpSpreadsheet\Worksheet\Drawing();
            $drawing->setName($blockTitle);
            $drawing->setPath($pieFile);
            $drawing->setCoordinates("A{$graphStartRow}");
            $drawing->setOffsetX(8);
            $drawing->setOffsetY(4);
            $drawing->setWidth(235);
            $drawing->setHeight(128);
            $drawing->setWorksheet($sheet);
        }

        $sheet->setCellValue("B{$row}", 'Option / Status');
        $sheet->setCellValue("C{$row}", 'Count');
        $sheet->setCellValue("D{$row}", 'Share (%)');
        $sheet->getStyle("B{$row}:D{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyMid]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getStyle("B{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT);
        $sheet->getRowDimension($row)->setRowHeight(20);

        $maxVal = 0;
        foreach ($slices as $s) {
            $v = (int) ($s['value'] ?? 0);
            if ($v > $maxVal) $maxVal = $v;
        }

        $sRow = $row + 1;
        foreach ($slices as $idx => $s) {
            $lbl = (string) ($s['label'] ?? 'Option');
            $val = (int) ($s['value'] ?? 0);
            $pct = (float) ($s['percentage'] ?? ($grandTotal > 0 ? round(($val / $grandTotal) * 100, 1) : 0.0));
            $isTop = $maxVal > 0 && $val === $maxVal;

            $sheet->setCellValueExplicit("B{$sRow}", \App\Services\ExportSanitizer::neutralizeFormula($lbl), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->setCellValue("C{$sRow}", $val);
            $sheet->setCellValue("D{$sRow}", $pct / 100);

            $bg = $isTop ? 'ECFDF5' : (($idx % 2 === 1) ? 'F8FAFC' : 'FFFFFF');
            $sheet->getStyle("B{$sRow}:D{$sRow}")->applyFromArray([
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
                'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => $borderColor]]],
                'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getStyle("C{$sRow}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("C{$sRow}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color($isTop ? '15803D' : $navyDark));
            $sheet->getStyle("D{$sRow}")->getNumberFormat()->setFormatCode('0.0%');
            $sheet->getStyle("D{$sRow}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
            if ($isTop) {
                $sheet->getStyle("B{$sRow}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('15803D'));
            }
            $sheet->getRowDimension($sRow)->setRowHeight(19);
            $sRow++;
        }

        $row = max($graphStartRow + 8, $sRow + 1);

        // 3. Structured College -> Department Breakdown Table
        $collegeList = array_values($collegeMatrix);
        if (empty($collegeList)) {
            $row += 1;
            return;
        }

        foreach ($collegeList as $colData) {
            $cAbbr = (string) ($colData['abbr'] ?? '');
            $cName = (string) ($colData['name'] ?? '');
            $cTotal = (int) ($colData['total'] ?? 0);
            $cPct = (float) ($colData['percentage'] ?? 0.0);

            $sheet->mergeCells("A{$row}:D{$row}");
            $sheet->setCellValueExplicit("A{$row}", \App\Services\ExportSanitizer::neutralizeFormula(strtoupper("{$cAbbr} — {$cName}") . '   |   College Total: ' . number_format($cTotal) . ' (' . number_format($cPct, 1) . '%)'), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->getStyle("A{$row}:D{$row}")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 9.5],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyMid]],
                'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getRowDimension($row)->setRowHeight(22);
            $row++;

            // Clean Department Breakdown Header Row
            $sheet->setCellValue("A{$row}", 'Department / Program');
            $sheet->setCellValue("B{$row}", 'Choice / Status');
            $sheet->setCellValue("C{$row}", 'Count');
            $sheet->setCellValue("D{$row}", 'Share (%)');
            $sheet->getStyle("A{$row}:D{$row}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => '334155']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
                'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => $borderColor]]],
                'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getStyle("A{$row}:B{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT);
            $sheet->getRowDimension($row)->setRowHeight(20);
            $row++;

            $depts = array_values($colData['departments'] ?? []);
            if (! empty($depts)) {
                foreach ($depts as $dIdx => $dept) {
                    $dAbbr = (string) ($dept['abbr'] ?? '');
                    $dName = (string) ($dept['name'] ?? '');
                    $dTitle = ($dAbbr !== '' && $dName !== '' && strcasecmp($dAbbr, $dName) !== 0)
                        ? ($dAbbr . ' — ' . $dName)
                        : ($dName ?: $dAbbr);
                    $dTotal = (int) ($dept['total'] ?? 0);
                    $dPctCol = (float) ($dept['percentage_of_college'] ?? 0.0);
                    $items = array_values($dept['items'] ?? []);

                    if (empty($items)) {
                        $sheet->setCellValueExplicit("A{$row}", \App\Services\ExportSanitizer::neutralizeFormula($dTitle), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                        $sheet->setCellValue("B{$row}", 'No recorded responses');
                        $sheet->setCellValue("C{$row}", $dTotal);
                        $sheet->setCellValue("D{$row}", $dPctCol / 100);
                        $sheet->getStyle("A{$row}:D{$row}")->applyFromArray([
                            'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => $borderColor]]],
                        ]);
                        $sheet->getStyle("D{$row}")->getNumberFormat()->setFormatCode('0.0%');
                        $row++;
                        continue;
                    }

                    foreach ($items as $iIdx => $it) {
                        $itLbl = (string) ($it['label'] ?? '');
                        $itCnt = (int) ($it['count'] ?? 0);
                        $itPct = (float) ($it['percentage'] ?? 0.0);

                        $sheet->setCellValueExplicit("A{$row}", \App\Services\ExportSanitizer::neutralizeFormula($iIdx === 0 ? "{$dTitle} (n={$dTotal})" : ''), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                        $sheet->setCellValueExplicit("B{$row}", \App\Services\ExportSanitizer::neutralizeFormula($itLbl), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                        $sheet->setCellValue("C{$row}", $itCnt);
                        $sheet->setCellValue("D{$row}", $itPct / 100);

                        $bg = ($dIdx % 2 === 1) ? 'F8FAFC' : 'FFFFFF';
                        $sheet->getStyle("A{$row}:D{$row}")->applyFromArray([
                            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
                            'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => $borderColor]]],
                            'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER, 'wrapText' => true],
                        ]);
                        if ($iIdx === 0) {
                            $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color($navyDark));
                        }
                        $sheet->getStyle("C{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                        $sheet->getStyle("C{$row}")->getFont()->setBold(true);
                        $sheet->getStyle("D{$row}")->getNumberFormat()->setFormatCode('0.0%');
                        $sheet->getStyle("D{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
                        $sheet->getRowDimension($row)->setRowHeight(20);
                        $row++;
                    }
                }
            }
        }

        $row += 2;
    }

    /**
     * Generates Styled USTP Excel Workbook for Survey Graphs Report
     */
    private function generateSurveyGraphsSpreadsheetReport(array $survey, array $selectedCategories, array $selectedQuestions, array $matchingResponses, string $filename, array $filters): string
    {
        $filepath = $this->createReportTempPath($filename, 'xlsx');

        $tempFilesToClean = [];

        $tracerOverview = $this->compileTracerStatusOverview($survey, $matchingResponses, $filters);
        $overviewPieFile = $this->generateGdPieChartFile($tracerOverview['slices'], 360, 195);
        $tempFilesToClean[] = $overviewPieFile;

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Graphical Analysis');

        $institutionName = $this->getInstitutionHeaderName();
        $surveyTitle = (string) ($survey['title'] ?? 'Survey Report');
        $filterSummary = $this->buildFilterSummaryString($filters) ?: 'All survey respondents (No filters applied)';
        $totalRespondents = count($matchingResponses);
        $totalCohortAlumni = (int) ($tracerOverview['total_alumni'] ?? $totalRespondents);
        $overallRespPct = $totalCohortAlumni > 0 ? round(($totalRespondents / $totalCohortAlumni) * 100, 1) : 0.0;
        $generatedAt = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('F j, Y · g:i A');

        $navyDark = '0C1F3D';
        $gold = 'F4B41A';

        // Institutional Banner (Rows 1-3)
        $sheet->mergeCells('A1:D1');
        $sheet->setCellValue('A1', strtoupper($institutionName));
        $sheet->getStyle('A1:D1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyDark]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(28);

        $sheet->mergeCells('A2:D2');
        $sheet->setCellValueExplicit('A2', \App\Services\ExportSanitizer::neutralizeFormula('SURVEY VISUAL GRAPHS & DISTRIBUTION ANALYSIS — ' . $surveyTitle), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheet->getStyle('A2:D2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10.5, 'color' => ['rgb' => $gold]],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyDark]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(22);

        $sheet->mergeCells('A3:D3');
        $sheet->getStyle('A3:D3')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($gold);
        $sheet->getRowDimension(3)->setRowHeight(5);

        // Metadata Summary (Rows 5-6)
        $sheet->setCellValue('A5', 'Total Cohort / Responses:');
        $sheet->setCellValue('B5', number_format($totalCohortAlumni) . ' Alumni  |  ' . number_format($totalRespondents) . ' Responses (' . number_format($overallRespPct, 1) . '%)');
        $sheet->mergeCells('B5:D5');

        $sheet->setCellValue('A6', 'Generated / Filters:');
        $sheet->setCellValueExplicit('B6', \App\Services\ExportSanitizer::neutralizeFormula($generatedAt . '  |  ' . $filterSummary), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheet->mergeCells('B6:D6');

        foreach ([5, 6] as $mr) {
            $sheet->getStyle("A{$mr}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('475569'));
            $sheet->getStyle("A{$mr}:D{$mr}")->applyFromArray([
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
                'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getRowDimension($mr)->setRowHeight(20);
        }

        $row = 8;

        // 1. Graduate Tracer Status Overview Block
        $this->writeExcelGraphAndCollegeDeptBlock(
            $sheet,
            $row,
            'GRADUATE TRACER STATUS & COLLEGE / DEPARTMENT BREAKDOWN',
            $overviewPieFile,
            $tracerOverview['slices'],
            $tracerOverview['college_matrix'] ?? [],
            $totalCohortAlumni,
            'Alumni'
        );

        // 2. Questions Blocks
        $globalQIdx = 1;
        foreach ($selectedCategories as $cat) {
            $catName = (string) ($cat['name'] ?? 'Category');
            $questions = $cat['questions'] ?? [];
            if (empty($questions)) continue;

            foreach ($questions as $q) {
                $qText = (string) ($q['text'] ?? 'Question');
                $choiceStats = $q['choiceStats'] ?? [];
                $collegeMatrix = $q['collegeMatrix'] ?? [];
                $qTotalResponses = (int) ($q['totalResponses'] ?? 0);

                $qSlices = [];
                foreach ($choiceStats as $cs) {
                    $qSlices[] = [
                        'label' => $cs['choice'],
                        'value' => $cs['count'],
                        'percentage' => $cs['percentage'] ?? 0.0,
                        'color' => $cs['color'] ?? '#1b365d',
                    ];
                }

                $qPieFile = $this->generateGdPieChartFile($qSlices, 360, 185);
                $tempFilesToClean[] = $qPieFile;

                $this->writeExcelGraphAndCollegeDeptBlock(
                    $sheet,
                    $row,
                    "[{$catName}] Q{$globalQIdx}. {$qText}",
                    $qPieFile,
                    $qSlices,
                    $collegeMatrix,
                    $qTotalResponses,
                    'Responses'
                );

                $globalQIdx++;
            }
        }

        foreach (['A' => 36, 'B' => 34, 'C' => 14, 'D' => 16] as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save($filepath);

        foreach ($tempFilesToClean as $tf) {
            if (file_exists($tf)) {
                @unlink($tf);
            }
        }

        return $filepath;
    }

    /**
     * Generates PDF Export for Survey Raw Response Counts & Frequency Report
     */
    private function generateSurveyRawNumbersPdfReport(array $survey, array $selectedCategories, array $selectedQuestions, array $matchingResponses, string $filename, array $filters): string
    {
        $filepath = $this->createReportTempPath($filename, 'pdf');

        $institutionName = htmlspecialchars($this->getInstitutionHeaderName(), ENT_QUOTES, 'UTF-8');
        $surveyTitle = htmlspecialchars((string) ($survey['title'] ?? 'Survey Report'), ENT_QUOTES, 'UTF-8');
        $filterSummary = htmlspecialchars($this->buildFilterSummaryString($filters) ?: 'All survey respondents (No filters applied)', ENT_QUOTES, 'UTF-8');
        $totalRespondents = count($matchingResponses);
        $totalQuestions = count($selectedQuestions);
        $generatedAt = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('F j, Y · g:i A');

        // Calculate grand total raw answers and average coverage across all questions
        $grandTotalRawAnswers = 0;
        $questionRates = [];
        foreach ($selectedCategories as $cat) {
            foreach (($cat['questions'] ?? []) as $q) {
                $qTot = (int) ($q['totalResponses'] ?? 0);
                $grandTotalRawAnswers += $qTot;
                $questionRates[] = $totalRespondents > 0 ? round(($qTot / $totalRespondents) * 100, 1) : 0.0;
            }
        }
        $avgCoverageRate = count($questionRates) > 0 ? round(array_sum($questionRates) / count($questionRates), 1) : 0.0;

        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8">';
        $html .= '<style>
            @page { margin: 13mm 11mm; }
            body { font-family: DejaVu Sans, Helvetica, Arial, sans-serif; font-size: 8.8pt; color: #0f172a; line-height: 1.38; margin: 0; padding: 0; }
            .banner { background: #0c1f3d; color: #ffffff; padding: 13px 16px; border-bottom: 4px solid #f4b41a; text-align: center; margin-bottom: 11px; }
            .banner-inst { font-size: 11pt; font-weight: bold; letter-spacing: 0.4px; text-transform: uppercase; }
            .banner-title { font-size: 10pt; font-weight: bold; color: #f4b41a; margin-top: 3px; letter-spacing: 0.4px; }
            .banner-survey { font-size: 8.8pt; color: #e2e8f0; margin-top: 3px; }

            .kpi-table { width: 100%; border-collapse: separate; border-spacing: 6px 0; margin: 0 -6px 10px; }
            .kpi-cell { width: 25%; border: 1px solid #cbd5e1; border-radius: 5px; padding: 7px 8px; text-align: center; }
            .kpi-navy { background: #eff6ff; border-color: #bfdbfe; }
            .kpi-green { background: #ecfdf5; border-color: #a7f3d0; }
            .kpi-gold { background: #fffbeb; border-color: #fde68a; }
            .kpi-slate { background: #f8fafc; border-color: #e2e8f0; }
            .kpi-val { font-size: 13pt; font-weight: bold; color: #0c1f3d; }
            .kpi-green .kpi-val { color: #15803d; }
            .kpi-gold .kpi-val { color: #b45309; }
            .kpi-lbl { font-size: 7pt; font-weight: bold; color: #475569; text-transform: uppercase; margin-top: 2px; }

            .meta-box { background: #f8fafc; border: 1px solid #e2e8f0; border-left: 4px solid #1b365d; padding: 6px 10px; font-size: 8pt; color: #334155; margin-bottom: 8px; }
            .legend-box { background: #fffdf5; border: 1px solid #f5d67b; padding: 5px 10px; font-size: 7.6pt; color: #475569; margin-bottom: 12px; }
            .legend-box strong { color: #0c1f3d; }

            .cat-banner { background: #1b365d; color: #ffffff; padding: 6px 10px; font-size: 9pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.4px; border-left: 4px solid #f4b41a; margin-top: 14px; margin-bottom: 9px; }

            .q-card { border: 1px solid #cbd5e1; border-radius: 5px; margin-bottom: 12px; page-break-inside: avoid; background: #ffffff; }
            .q-head { width: 100%; border-collapse: collapse; background: #f8fafc; border-bottom: 1px solid #e2e8f0; }
            .q-head td { padding: 7px 9px; vertical-align: middle; }
            .q-pill { display: inline-block; background: #1b365d; color: #f4b41a; font-size: 7.8pt; font-weight: bold; padding: 2px 6px; border-radius: 4px; margin-right: 5px; }
            .q-title { font-weight: bold; color: #0f172a; font-size: 8.9pt; }
            .q-type { display: inline-block; background: #e0ecff; color: #1b365d; font-size: 7pt; font-weight: bold; padding: 1px 6px; border-radius: 999px; margin-left: 5px; }
            .q-stat { text-align: right; font-size: 7.6pt; color: #475569; white-space: nowrap; }
            .q-stat strong { color: #0c1f3d; }

            .raw-table { width: 100%; border-collapse: collapse; font-size: 8.3pt; }
            .raw-table th { background: #f1f5f9; color: #334155; font-size: 7.3pt; font-weight: bold; text-transform: uppercase; padding: 5px 7px; border-bottom: 1.5px solid #cbd5e1; text-align: left; }
            .raw-table td { padding: 5px 7px; border-bottom: 1px solid #e2e8f0; vertical-align: middle; }
            .raw-table tr.alt td { background: #fafcff; }
            .raw-table tr.top-choice td { background: #ecfdf5; }
            .raw-table tr.total-row td { background: #eff6ff; font-weight: bold; border-top: 1.5px solid #1b365d; border-bottom: none; color: #0c1f3d; }

            .c-opt { width: 6%; text-align: center !important; color: #64748b; font-weight: bold; }
            .c-choice { width: 38%; color: #0f172a; }
            .c-bar { width: 20%; }
            .c-count { width: 12%; text-align: center !important; font-weight: bold; color: #0c1f3d; font-size: 8.8pt; }
            .c-share { width: 12%; text-align: right !important; font-weight: bold; color: #0f172a; }
            .c-rate { width: 12%; text-align: right !important; color: #475569; }

            .bar-track { width: 100%; height: 7px; background: #e2e8f0; border-radius: 4px; overflow: hidden; }
            .bar-fill { height: 7px; background: #1b365d; border-radius: 4px; }
            .bar-fill.is-top { background: #15803d; }
            .top-tag { display: inline-block; background: #dcfce7; color: #15803d; font-size: 6.6pt; font-weight: bold; padding: 1px 5px; border-radius: 999px; margin-left: 4px; text-transform: uppercase; }

            .summary-table { width: 100%; border-collapse: collapse; font-size: 8.2pt; margin-top: 8px; }
            .summary-table th { background: #0c1f3d; color: #ffffff; font-size: 7.4pt; font-weight: bold; text-transform: uppercase; padding: 6px 7px; border: 1px solid #0c1f3d; text-align: left; }
            .summary-table td { padding: 5px 7px; border: 1px solid #cbd5e1; vertical-align: middle; }
            .summary-table tr:nth-child(even) td { background: #f8fafc; }
            .summary-table tr.grand-total-row td { background: #eff6ff; font-weight: bold; border-top: 2px solid #0c1f3d; color: #0c1f3d; }

            .footer-note { font-size: 7.4pt; color: #64748b; text-align: right; margin-top: 16px; border-top: 1px solid #cbd5e1; padding-top: 5px; }
        </style></head><body>';

        $html .= '<div class="banner">
            <div class="banner-inst">' . $institutionName . '</div>
            <div class="banner-title">SURVEY RAW FREQUENCY &amp; TOTALS REPORT</div>
            <div class="banner-survey">Survey: ' . $surveyTitle . '</div>
        </div>';

        $html .= '<table class="kpi-table"><tr>
            <td class="kpi-cell kpi-navy"><div class="kpi-val">' . number_format($totalRespondents) . '</div><div class="kpi-lbl">Survey Respondents</div></td>
            <td class="kpi-cell kpi-slate"><div class="kpi-val">' . number_format($totalQuestions) . '</div><div class="kpi-lbl">Questions Evaluated</div></td>
            <td class="kpi-cell kpi-gold"><div class="kpi-val">' . number_format($grandTotalRawAnswers) . '</div><div class="kpi-lbl">Total Answers Gathered</div></td>
            <td class="kpi-cell kpi-green"><div class="kpi-val">' . number_format($avgCoverageRate, 1) . '%</div><div class="kpi-lbl">Avg. Response Rate</div></td>
        </tr></table>';

        $html .= '<div class="meta-box">
            <strong>Generated On:</strong> ' . $generatedAt . ' &nbsp;|&nbsp;
            <strong>Filter Scope:</strong> ' . $filterSummary . '
        </div>';

        $html .= '<div class="legend-box">
            <strong>Guide:</strong> <strong>Responses (n)</strong> = exact count per choice &nbsp;&middot;&nbsp;
            <strong>% of Question</strong> = share among answers for that question &nbsp;&middot;&nbsp;
            <strong>% of Respondents</strong> = share of all ' . number_format($totalRespondents) . ' survey respondents.
        </div>';

        $globalQIdx = 1;
        $summaryMatrixRows = [];

        foreach ($selectedCategories as $cat) {
            $catName = htmlspecialchars((string) ($cat['name'] ?? 'Category'), ENT_QUOTES, 'UTF-8');
            $questions = $cat['questions'] ?? [];
            if (empty($questions)) continue;

            $html .= '<div class="cat-banner">' . $catName . '</div>';

            foreach ($questions as $q) {
                $qText = htmlspecialchars((string) ($q['text'] ?? 'Question'), ENT_QUOTES, 'UTF-8');
                $qType = strtolower(trim((string) ($q['type'] ?? 'text')));
                $choiceStats = $q['choiceStats'] ?? [];
                $qTotalResponses = (int) ($q['totalResponses'] ?? 0);
                $respRate = $totalRespondents > 0 ? round(($qTotalResponses / $totalRespondents) * 100, 1) : 0.0;

                $typeBadge = match ($qType) {
                    'multiple_choice' => 'Multiple Choice',
                    'rating' => 'Rating Scale',
                    default => 'Open Response',
                };

                $summaryMatrixRows[] = [
                    'qNum' => 'Q' . $globalQIdx,
                    'catName' => $catName,
                    'qText' => $qText,
                    'type' => $typeBadge,
                    'choicesCount' => count($choiceStats),
                    'totalAnswers' => $qTotalResponses,
                    'respRate' => $respRate,
                ];

                $maxCount = 0;
                foreach ($choiceStats as $ci) {
                    $cVal = (int) ($ci['count'] ?? 0);
                    if ($cVal > $maxCount) $maxCount = $cVal;
                }

                $html .= '<div class="q-card">';
                $html .= '<table class="q-head"><tr>';
                $html .= '<td><span class="q-pill">Q' . $globalQIdx . '</span><span class="q-title">' . $qText . '</span><span class="q-type">' . $typeBadge . '</span></td>';
                $html .= '<td class="q-stat"><strong>' . number_format($qTotalResponses) . '</strong> answers &middot; <strong>' . number_format($respRate, 1) . '%</strong> rate</td>';
                $html .= '</tr></table>';

                if (! empty($choiceStats)) {
                    $html .= '<table class="raw-table">';
                    $html .= '<thead><tr>
                        <th class="c-opt">#</th>
                        <th class="c-choice">Answer Choice</th>
                        <th class="c-bar">Distribution</th>
                        <th class="c-count">Responses (n)</th>
                        <th class="c-share">% of Question</th>
                        <th class="c-rate">% of Respondents</th>
                    </tr></thead><tbody>';

                    $optIdx = 1;
                    $sumCount = 0;

                    foreach ($choiceStats as $cItem) {
                        $cText = htmlspecialchars((string) ($cItem['choice'] ?? 'Option'), ENT_QUOTES, 'UTF-8');
                        $count = (int) ($cItem['count'] ?? 0);
                        $pct = (float) ($cItem['percentage'] ?? 0.0);
                        $rateVsAlumni = $totalRespondents > 0 ? round(($count / $totalRespondents) * 100, 1) : 0.0;
                        $sumCount += $count;

                        $isTop = $maxCount > 0 && $count === $maxCount;
                        $barWidth = max(0, min(100, round($pct, 1)));
                        $rowCls = $isTop ? ' class="top-choice"' : (($optIdx % 2 === 0) ? ' class="alt"' : '');

                        $html .= '<tr' . $rowCls . '>';
                        $html .= '<td class="c-opt">' . $optIdx . '</td>';
                        $html .= '<td class="c-choice">' . $cText . ($isTop ? '<span class="top-tag">Top</span>' : '') . '</td>';
                        $html .= '<td class="c-bar"><div class="bar-track"><div class="bar-fill' . ($isTop ? ' is-top' : '') . '" style="width:' . $barWidth . '%;"></div></div></td>';
                        $html .= '<td class="c-count">' . number_format($count) . '</td>';
                        $html .= '<td class="c-share">' . number_format($pct, 1) . '%</td>';
                        $html .= '<td class="c-rate">' . number_format($rateVsAlumni, 1) . '%</td>';
                        $html .= '</tr>';

                        $optIdx++;
                    }

                    $totalCoverageRate = $totalRespondents > 0 ? round(($sumCount / $totalRespondents) * 100, 1) : 0.0;

                    $html .= '<tr class="total-row">';
                    $html .= '<td class="c-opt">&Sigma;</td>';
                    $html .= '<td colspan="2">TOTAL ANSWERS FOR QUESTION Q' . $globalQIdx . '</td>';
                    $html .= '<td class="c-count">' . number_format($sumCount) . '</td>';
                    $html .= '<td class="c-share">100.0%</td>';
                    $html .= '<td class="c-rate">' . number_format($totalCoverageRate, 1) . '%</td>';
                    $html .= '</tr>';

                    $html .= '</tbody></table>';
                } else {
                    $html .= '<div style="padding: 9px 10px; font-style: italic; color: #64748b; font-size: 8.2pt;">No responses recorded for this question.</div>';
                }

                $html .= '</div>';
                $globalQIdx++;
            }
        }

        // Questions Grand Summary Matrix
        if (! empty($summaryMatrixRows)) {
            $html .= '<div class="cat-banner" style="background:#0c1f3d; margin-top:16px;">OVERALL QUESTIONS SUMMARY</div>';
            $html .= '<table class="summary-table">';
            $html .= '<thead><tr>
                <th style="width:7%; text-align:center;">Q#</th>
                <th style="width:20%;">Category</th>
                <th style="width:39%;">Question</th>
                <th style="width:12%;">Type</th>
                <th style="width:11%; text-align:center;">Answers (n)</th>
                <th style="width:11%; text-align:right;">Resp. Rate</th>
            </tr></thead><tbody>';

            $totalAnswersAll = 0;
            foreach ($summaryMatrixRows as $sm) {
                $totalAnswersAll += (int) $sm['totalAnswers'];
                $html .= '<tr>';
                $html .= '<td style="text-align:center; font-weight:bold; color:#1b365d;">' . $sm['qNum'] . '</td>';
                $html .= '<td>' . $sm['catName'] . '</td>';
                $html .= '<td>' . $sm['qText'] . '</td>';
                $html .= '<td>' . $sm['type'] . '</td>';
                $html .= '<td style="text-align:center; font-weight:bold; color:#0c1f3d;">' . number_format($sm['totalAnswers']) . '</td>';
                $html .= '<td style="text-align:right; font-weight:bold; color:#15803d;">' . number_format($sm['respRate'], 1) . '%</td>';
                $html .= '</tr>';
            }

            $overallAvgRate = count($summaryMatrixRows) > 0 ? round(array_sum(array_column($summaryMatrixRows, 'respRate')) / count($summaryMatrixRows), 1) : 0.0;

            $html .= '<tr class="grand-total-row">';
            $html .= '<td colspan="4" style="text-align:right; text-transform:uppercase;">Grand Total Across All Questions:</td>';
            $html .= '<td style="text-align:center; font-size:9.2pt;">' . number_format($totalAnswersAll) . '</td>';
            $html .= '<td style="text-align:right; font-size:9pt;">' . number_format($overallAvgRate, 1) . '% avg</td>';
            $html .= '</tr>';

            $html .= '</tbody></table>';
        }

        $html .= '<div class="footer-note">Official System-Generated Raw Frequency Report &middot; ' . $institutionName . '</div>';
        $html .= '</body></html>';

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        file_put_contents($filepath, $dompdf->output());
        return $filepath;
    }

    /**
     * Generates Word DOCX Export for Survey Raw Response Counts & Frequency Report
     */
    private function generateSurveyRawNumbersDocxReport(array $survey, array $selectedCategories, array $selectedQuestions, array $matchingResponses, string $filename, array $filters): string
    {
        $filepath = $this->createReportTempPath($filename, 'docx');

        \PhpOffice\PhpWord\Settings::setZipClass(\PhpOffice\PhpWord\Settings::PCLZIP);

        $phpWord = new PhpWord();
        $phpWord->setDefaultFontName('Calibri');
        $phpWord->setDefaultFontSize(10);

        $section = $phpWord->addSection([
            'orientation' => 'portrait',
            'marginTop' => 720,
            'marginRight' => 720,
            'marginBottom' => 720,
            'marginLeft' => 720,
        ]);

        $institutionName = $this->getInstitutionHeaderName();
        $surveyTitle = (string) ($survey['title'] ?? 'Survey Report');
        $filterSummary = $this->buildFilterSummaryString($filters) ?: 'All survey respondents (No filters applied)';
        $totalRespondents = count($matchingResponses);
        $totalQuestions = count($selectedQuestions);
        $generatedAt = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('F j, Y · g:i A');

        $grandTotalRawAnswers = 0;
        foreach ($selectedCategories as $cat) {
            foreach (($cat['questions'] ?? []) as $q) {
                $grandTotalRawAnswers += (int) ($q['totalResponses'] ?? 0);
            }
        }

        // USTP Navy Header Banner Table
        $bannerTable = $section->addTable(['borderSize' => 0, 'cellMargin' => 100]);
        $bannerTable->addRow();
        $bCell = $bannerTable->addCell(9600, ['bgColor' => '0C1F3D']);
        $bCell->addText(strtoupper($institutionName), ['bold' => true, 'size' => 12, 'color' => 'FFFFFF'], ['alignment' => Jc::CENTER, 'spaceAfter' => 40]);
        $bCell->addText('SURVEY RAW FREQUENCY & TOTALS REPORT', ['bold' => true, 'size' => 10.5, 'color' => 'F4B41A'], ['alignment' => Jc::CENTER, 'spaceAfter' => 30]);
        $bCell->addText('Survey: ' . $surveyTitle, ['size' => 9.5, 'color' => 'E2E8F0'], ['alignment' => Jc::CENTER, 'spaceAfter' => 0]);

        $section->addTextBreak(1);

        // KPI + Metadata Table
        $metaTable = $section->addTable(['borderSize' => 6, 'borderColor' => 'CBD5E1', 'cellMargin' => 70]);
        $metaTable->addRow();
        $metaTable->addCell(3200, ['bgColor' => 'EFF6FF'])->addText('Respondents: ' . number_format($totalRespondents), ['bold' => true, 'size' => 9.5, 'color' => '0C1F3D'], ['alignment' => Jc::CENTER]);
        $metaTable->addCell(3200, ['bgColor' => 'FFFBEB'])->addText('Questions: ' . number_format($totalQuestions), ['bold' => true, 'size' => 9.5, 'color' => 'B45309'], ['alignment' => Jc::CENTER]);
        $metaTable->addCell(3200, ['bgColor' => 'ECFDF5'])->addText('Total Answers: ' . number_format($grandTotalRawAnswers), ['bold' => true, 'size' => 9.5, 'color' => '15803D'], ['alignment' => Jc::CENTER]);
        $metaTable->addRow();
        $metaTable->addCell(9600, ['gridSpan' => 3, 'bgColor' => 'F8FAFC'])->addText('Generated: ' . $generatedAt . '   |   Filters: ' . $filterSummary, ['size' => 8.5, 'color' => '475569']);

        $section->addText('Guide: Responses (n) = exact count per choice · % of Question = share within question · % of Respondents = share of all respondents.', ['italic' => true, 'size' => 8.2, 'color' => '64748B'], ['spaceBefore' => 80, 'spaceAfter' => 80]);

        $globalQIdx = 1;
        $summaryRows = [];

        foreach ($selectedCategories as $cat) {
            $catName = (string) ($cat['name'] ?? 'Category');
            $questions = $cat['questions'] ?? [];
            if (empty($questions)) continue;

            $section->addText(strtoupper($catName), ['bold' => true, 'size' => 10.5, 'color' => 'FFFFFF'], ['shading' => ['fill' => '1B365D'], 'spaceBefore' => 160, 'spaceAfter' => 80]);

            foreach ($questions as $q) {
                $qText = (string) ($q['text'] ?? 'Question');
                $qType = strtolower(trim((string) ($q['type'] ?? 'text')));
                $choiceStats = $q['choiceStats'] ?? [];
                $qTotalResponses = (int) ($q['totalResponses'] ?? 0);
                $respRate = $totalRespondents > 0 ? round(($qTotalResponses / $totalRespondents) * 100, 1) : 0.0;

                $typeBadge = match ($qType) {
                    'multiple_choice' => 'Multiple Choice',
                    'rating' => 'Rating Scale',
                    default => 'Open Response',
                };

                $summaryRows[] = [
                    'qNum' => 'Q' . $globalQIdx,
                    'catName' => $catName,
                    'qText' => $qText,
                    'type' => $typeBadge,
                    'totalAnswers' => $qTotalResponses,
                    'respRate' => $respRate,
                ];

                $section->addText('Q' . $globalQIdx . '. ' . $qText . '  [' . $typeBadge . ' · ' . number_format($qTotalResponses) . ' answers]', ['bold' => true, 'size' => 9.8, 'color' => '0C1F3D'], ['spaceBefore' => 110, 'spaceAfter' => 40]);

                if (! empty($choiceStats)) {
                    $maxCount = 0;
                    foreach ($choiceStats as $ci) {
                        $cv = (int) ($ci['count'] ?? 0);
                        if ($cv > $maxCount) $maxCount = $cv;
                    }

                    $table = $section->addTable(['borderSize' => 6, 'borderColor' => 'CBD5E1', 'cellMargin' => 60]);
                    $table->addRow();
                    $table->addCell(700, ['bgColor' => '1B365D'])->addText('#', ['bold' => true, 'size' => 8.5, 'color' => 'FFFFFF'], ['alignment' => Jc::CENTER]);
                    $table->addCell(4500, ['bgColor' => '1B365D'])->addText('Answer Choice', ['bold' => true, 'size' => 8.5, 'color' => 'FFFFFF']);
                    $table->addCell(1500, ['bgColor' => '1B365D'])->addText('Responses (n)', ['bold' => true, 'size' => 8.5, 'color' => 'FFFFFF'], ['alignment' => Jc::CENTER]);
                    $table->addCell(1450, ['bgColor' => '1B365D'])->addText('% of Question', ['bold' => true, 'size' => 8.5, 'color' => 'FFFFFF'], ['alignment' => Jc::CENTER]);
                    $table->addCell(1450, ['bgColor' => '1B365D'])->addText('% of Respondents', ['bold' => true, 'size' => 8.5, 'color' => 'FFFFFF'], ['alignment' => Jc::CENTER]);

                    $optIdx = 1;
                    $sumCount = 0;

                    foreach ($choiceStats as $cItem) {
                        $cText = (string) ($cItem['choice'] ?? '');
                        $cnt = (int) ($cItem['count'] ?? 0);
                        $pct = (float) ($cItem['percentage'] ?? 0.0);
                        $rateVsAlumni = $totalRespondents > 0 ? round(($cnt / $totalRespondents) * 100, 1) : 0.0;
                        $sumCount += $cnt;

                        $isTop = $maxCount > 0 && $cnt === $maxCount;
                        $rowBg = $isTop ? 'ECFDF5' : (($optIdx % 2 === 0) ? 'F8FAFC' : 'FFFFFF');

                        $table->addRow();
                        $table->addCell(700, ['bgColor' => $rowBg])->addText((string) $optIdx, ['size' => 8.5, 'color' => '64748B'], ['alignment' => Jc::CENTER]);
                        $table->addCell(4500, ['bgColor' => $rowBg])->addText($cText . ($isTop ? '  (Top)' : ''), ['bold' => $isTop, 'size' => 8.5, 'color' => $isTop ? '15803D' : '0F172A']);
                        $table->addCell(1500, ['bgColor' => $rowBg])->addText(number_format($cnt), ['bold' => true, 'size' => 8.5, 'color' => $isTop ? '15803D' : '0C1F3D'], ['alignment' => Jc::CENTER]);
                        $table->addCell(1450, ['bgColor' => $rowBg])->addText(number_format($pct, 1) . '%', ['bold' => true, 'size' => 8.5], ['alignment' => Jc::CENTER]);
                        $table->addCell(1450, ['bgColor' => $rowBg])->addText(number_format($rateVsAlumni, 1) . '%', ['size' => 8.5, 'color' => '475569'], ['alignment' => Jc::CENTER]);

                        $optIdx++;
                    }

                    $totalCoverage = $totalRespondents > 0 ? round(($sumCount / $totalRespondents) * 100, 1) : 0.0;
                    $table->addRow();
                    $table->addCell(700, ['bgColor' => 'EFF6FF'])->addText('Σ', ['bold' => true, 'size' => 8.5, 'color' => '0C1F3D'], ['alignment' => Jc::CENTER]);
                    $table->addCell(4500, ['bgColor' => 'EFF6FF'])->addText('TOTAL ANSWERS FOR QUESTION Q' . $globalQIdx, ['bold' => true, 'size' => 8.5, 'color' => '0C1F3D']);
                    $table->addCell(1500, ['bgColor' => 'EFF6FF'])->addText(number_format($sumCount), ['bold' => true, 'size' => 9, 'color' => '0C1F3D'], ['alignment' => Jc::CENTER]);
                    $table->addCell(1450, ['bgColor' => 'EFF6FF'])->addText('100.0%', ['bold' => true, 'size' => 8.5, 'color' => '0C1F3D'], ['alignment' => Jc::CENTER]);
                    $table->addCell(1450, ['bgColor' => 'EFF6FF'])->addText(number_format($totalCoverage, 1) . '%', ['bold' => true, 'size' => 8.5, 'color' => '0C1F3D'], ['alignment' => Jc::CENTER]);
                }
                $globalQIdx++;
            }
        }

        if (! empty($summaryRows)) {
            $section->addText('OVERALL QUESTIONS SUMMARY', ['bold' => true, 'size' => 10.5, 'color' => 'FFFFFF'], ['shading' => ['fill' => '0C1F3D'], 'spaceBefore' => 200, 'spaceAfter' => 80]);
            $sTable = $section->addTable(['borderSize' => 6, 'borderColor' => 'CBD5E1', 'cellMargin' => 60]);
            $sTable->addRow();
            $sTable->addCell(700, ['bgColor' => '0C1F3D'])->addText('Q#', ['bold' => true, 'size' => 8.5, 'color' => 'FFFFFF'], ['alignment' => Jc::CENTER]);
            $sTable->addCell(2100, ['bgColor' => '0C1F3D'])->addText('Category', ['bold' => true, 'size' => 8.5, 'color' => 'FFFFFF']);
            $sTable->addCell(3800, ['bgColor' => '0C1F3D'])->addText('Question', ['bold' => true, 'size' => 8.5, 'color' => 'FFFFFF']);
            $sTable->addCell(1500, ['bgColor' => '0C1F3D'])->addText('Answers (n)', ['bold' => true, 'size' => 8.5, 'color' => 'FFFFFF'], ['alignment' => Jc::CENTER]);
            $sTable->addCell(1500, ['bgColor' => '0C1F3D'])->addText('Resp. Rate', ['bold' => true, 'size' => 8.5, 'color' => 'FFFFFF'], ['alignment' => Jc::CENTER]);

            $totalAll = 0;
            foreach ($summaryRows as $idx => $sm) {
                $totalAll += (int) $sm['totalAnswers'];
                $bg = ($idx % 2 === 1) ? 'F8FAFC' : 'FFFFFF';
                $sTable->addRow();
                $sTable->addCell(700, ['bgColor' => $bg])->addText($sm['qNum'], ['bold' => true, 'size' => 8.5, 'color' => '1B365D'], ['alignment' => Jc::CENTER]);
                $sTable->addCell(2100, ['bgColor' => $bg])->addText($sm['catName'], ['size' => 8.5]);
                $sTable->addCell(3800, ['bgColor' => $bg])->addText($sm['qText'], ['size' => 8.5]);
                $sTable->addCell(1500, ['bgColor' => $bg])->addText(number_format($sm['totalAnswers']), ['bold' => true, 'size' => 8.5], ['alignment' => Jc::CENTER]);
                $sTable->addCell(1500, ['bgColor' => $bg])->addText(number_format($sm['respRate'], 1) . '%', ['bold' => true, 'size' => 8.5, 'color' => '15803D'], ['alignment' => Jc::CENTER]);
            }
            $avgRate = round(array_sum(array_column($summaryRows, 'respRate')) / count($summaryRows), 1);
            $sTable->addRow();
            $sTable->addCell(6600, ['gridSpan' => 3, 'bgColor' => 'EFF6FF'])->addText('GRAND TOTAL ACROSS ALL QUESTIONS', ['bold' => true, 'size' => 8.5, 'color' => '0C1F3D'], ['alignment' => Jc::RIGHT]);
            $sTable->addCell(1500, ['bgColor' => 'EFF6FF'])->addText(number_format($totalAll), ['bold' => true, 'size' => 9, 'color' => '0C1F3D'], ['alignment' => Jc::CENTER]);
            $sTable->addCell(1500, ['bgColor' => 'EFF6FF'])->addText(number_format($avgRate, 1) . '% avg', ['bold' => true, 'size' => 8.5, 'color' => '0C1F3D'], ['alignment' => Jc::CENTER]);
        }

        $writer = IOFactory::createWriter($phpWord, 'Word2007');
        $writer->save($filepath);
        return $filepath;
    }

    /**
     * Generates Styled 2-Sheet USTP Excel Workbook for Survey Raw Response Counts & Frequency Report
     */
    private function generateSurveyRawNumbersSpreadsheetReport(array $survey, array $selectedCategories, array $selectedQuestions, array $matchingResponses, string $filename, array $filters): string
    {
        $filepath = $this->createReportTempPath($filename, 'xlsx');

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10.5);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Raw Frequency Report');

        $institutionName = $this->getInstitutionHeaderName();
        $surveyTitle = (string) ($survey['title'] ?? 'Survey Report');
        $filterSummary = $this->buildFilterSummaryString($filters) ?: 'All survey respondents (No filters applied)';
        $totalRespondents = count($matchingResponses);
        $generatedAt = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format('F j, Y · g:i A');

        $grandTotalRawAnswers = 0;
        $qRates = [];
        foreach ($selectedCategories as $cat) {
            foreach (($cat['questions'] ?? []) as $q) {
                $qt = (int) ($q['totalResponses'] ?? 0);
                $grandTotalRawAnswers += $qt;
                $qRates[] = $totalRespondents > 0 ? round(($qt / $totalRespondents) * 100, 1) : 0.0;
            }
        }
        $avgCoverage = count($qRates) > 0 ? round(array_sum($qRates) / count($qRates), 1) : 0.0;

        $navyDark = '0C1F3D';
        $navyMid = '1B365D';
        $gold = 'F4B41A';
        $borderColor = 'CBD5E1';

        // Banner (Rows 1-3)
        $sheet->mergeCells('A1:F1');
        $sheet->setCellValue('A1', strtoupper($institutionName));
        $sheet->getStyle('A1:F1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyDark]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(28);

        $sheet->mergeCells('A2:F2');
        $sheet->setCellValueExplicit('A2', \App\Services\ExportSanitizer::neutralizeFormula('SURVEY RAW FREQUENCY & TOTALS REPORT — ' . $surveyTitle), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheet->getStyle('A2:F2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10.5, 'color' => ['rgb' => $gold]],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyDark]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(22);

        $sheet->mergeCells('A3:F3');
        $sheet->getStyle('A3:F3')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($gold);
        $sheet->getRowDimension(3)->setRowHeight(5);

        // Metadata (Rows 5-6)
        $sheet->setCellValue('A5', 'Generated On:');
        $sheet->setCellValue('B5', $generatedAt);
        $sheet->mergeCells('B5:C5');
        $sheet->setCellValue('D5', 'Survey Respondents:');
        $sheet->setCellValue('E5', $totalRespondents);
        $sheet->mergeCells('E5:F5');

        $sheet->setCellValue('A6', 'Filter Scope:');
        $sheet->setCellValueExplicit('B6', \App\Services\ExportSanitizer::neutralizeFormula($filterSummary), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheet->mergeCells('B6:C6');
        $sheet->setCellValue('D6', 'Total Answers / Avg Rate:');
        $sheet->setCellValue('E6', number_format($grandTotalRawAnswers) . ' answers (' . number_format($avgCoverage, 1) . '% avg)');
        $sheet->mergeCells('E6:F6');

        foreach ([5, 6] as $mr) {
            $sheet->getStyle("A{$mr}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('475569'));
            $sheet->getStyle("D{$mr}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('475569'));
            $sheet->getStyle("A{$mr}:F{$mr}")->applyFromArray([
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFC']],
                'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']]],
                'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getRowDimension($mr)->setRowHeight(20);
        }

        // Grouped Question Tables (Row 8+)
        $row = 8;
        $globalQIdx = 1;
        $summaryRows = [];

        foreach ($selectedCategories as $cat) {
            $catName = (string) ($cat['name'] ?? 'Category');
            $questions = $cat['questions'] ?? [];
            if (empty($questions)) continue;

            // Category Banner
            $sheet->mergeCells("A{$row}:F{$row}");
            $sheet->setCellValueExplicit("A{$row}", \App\Services\ExportSanitizer::neutralizeFormula('CATEGORY: ' . strtoupper($catName)), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->getStyle("A{$row}:F{$row}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 10.5, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyMid]],
                'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            ]);
            $sheet->getRowDimension($row)->setRowHeight(24);
            $row++;

            foreach ($questions as $q) {
                $qText = (string) ($q['text'] ?? 'Question');
                $qType = strtolower(trim((string) ($q['type'] ?? 'text')));
                $choiceStats = $q['choiceStats'] ?? [];
                $qTotalResponses = (int) ($q['totalResponses'] ?? 0);
                $respRate = $totalRespondents > 0 ? ($qTotalResponses / $totalRespondents) : 0.0;
                $typeLabel = match ($qType) {
                    'multiple_choice' => 'Multiple Choice',
                    'rating' => 'Rating Scale',
                    default => 'Open Response',
                };

                $summaryRows[] = [
                    'qNum' => 'Q' . $globalQIdx,
                    'catName' => $catName,
                    'qText' => $qText,
                    'type' => $typeLabel,
                    'totalAnswers' => $qTotalResponses,
                    'respRate' => $respRate,
                ];

                // Question Title Bar
                $sheet->mergeCells("A{$row}:F{$row}");
                $sheet->setCellValueExplicit("A{$row}", \App\Services\ExportSanitizer::neutralizeFormula("Q{$globalQIdx}. {$qText}   [{$typeLabel}]"), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $sheet->getStyle("A{$row}:F{$row}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => $navyDark]],
                    'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'E0ECFF']],
                    'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => '93C5FD']]],
                    'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER, 'wrapText' => true],
                ]);
                $sheet->getRowDimension($row)->setRowHeight(23);
                $row++;

                // Sub-headers
                $subHeaders = ['Opt #', 'Answer Choice', 'Responses (n)', '% of Question', '% of Respondents', 'Highlight'];
                $subCols = ['A', 'B', 'C', 'D', 'E', 'F'];
                foreach ($subHeaders as $idx => $sh) {
                    $sheet->setCellValue($subCols[$idx] . $row, $sh);
                }
                $sheet->getStyle("A{$row}:F{$row}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => '334155']],
                    'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F1F5F9']],
                    'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => $borderColor]]],
                    'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getStyle("B{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT);
                $sheet->getRowDimension($row)->setRowHeight(20);
                $row++;

                $maxCount = 0;
                foreach ($choiceStats as $ci) {
                    $cv = (int) ($ci['count'] ?? 0);
                    if ($cv > $maxCount) $maxCount = $cv;
                }

                $optIdx = 1;
                foreach ($choiceStats as $cItem) {
                    $cText = (string) ($cItem['choice'] ?? '');
                    $cnt = (int) ($cItem['count'] ?? 0);
                    $pct = (float) ($cItem['percentage'] ?? 0.0);
                    $rateVsAlumni = $totalRespondents > 0 ? ($cnt / $totalRespondents) : 0.0;
                    $isTop = $maxCount > 0 && $cnt === $maxCount;

                    $sheet->setCellValue("A{$row}", $optIdx);
                    $sheet->setCellValueExplicit("B{$row}", \App\Services\ExportSanitizer::neutralizeFormula($cText), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    $sheet->setCellValue("C{$row}", $cnt);
                    $sheet->setCellValue("D{$row}", $pct / 100);
                    $sheet->setCellValue("E{$row}", $rateVsAlumni);
                    $sheet->setCellValue("F{$row}", $isTop ? 'Top Choice' : '');

                    $rowBg = $isTop ? 'ECFDF5' : (($optIdx % 2 === 0) ? 'F8FAFC' : 'FFFFFF');
                    $sheet->getStyle("A{$row}:F{$row}")->applyFromArray([
                        'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $rowBg]],
                        'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => $borderColor]]],
                        'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER, 'wrapText' => true],
                    ]);
                    $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("C{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                    $sheet->getStyle("C{$row}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color($isTop ? '15803D' : $navyDark));
                    $sheet->getStyle("D{$row}")->getNumberFormat()->setFormatCode('0.0%');
                    $sheet->getStyle("D{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
                    $sheet->getStyle("E{$row}")->getNumberFormat()->setFormatCode('0.0%');
                    $sheet->getStyle("E{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
                    $sheet->getStyle("F{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                    if ($isTop) {
                        $sheet->getStyle("B{$row}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('15803D'));
                        $sheet->getStyle("F{$row}")->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('15803D'));
                    }
                    $sheet->getRowDimension($row)->setRowHeight(21);

                    $row++;
                    $optIdx++;
                }

                // Question Total Row
                $sheet->setCellValue("A{$row}", 'Σ');
                $sheet->setCellValue("B{$row}", "TOTAL ANSWERS FOR QUESTION Q{$globalQIdx}");
                $sheet->setCellValue("C{$row}", $qTotalResponses);
                $sheet->setCellValue("D{$row}", 1.0);
                $sheet->setCellValue("E{$row}", $respRate);
                $sheet->setCellValue("F{$row}", '');
                $sheet->getStyle("A{$row}:F{$row}")->applyFromArray([
                    'font' => ['bold' => true, 'size' => 9.5, 'color' => ['rgb' => $navyDark]],
                    'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EFF6FF']],
                    'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => '93C5FD']]],
                    'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
                ]);
                $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("C{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("D{$row}")->getNumberFormat()->setFormatCode('0.0%');
                $sheet->getStyle("D{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
                $sheet->getStyle("E{$row}")->getNumberFormat()->setFormatCode('0.0%');
                $sheet->getStyle("E{$row}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
                $sheet->getRowDimension($row)->setRowHeight(22);

                $row += 2;
                $globalQIdx++;
            }
        }

        $widths = ['A' => 10, 'B' => 46, 'C' => 16, 'D' => 16, 'E' => 18, 'F' => 16];
        foreach ($widths as $col => $w) {
            $sheet->getColumnDimension($col)->setWidth($w);
        }

        // Sheet 2: Questions Summary Matrix
        $sumSheet = $spreadsheet->createSheet();
        $sumSheet->setTitle('Questions Summary');
        $sumSheet->mergeCells('A1:F1');
        $sumSheet->setCellValueExplicit('A1', \App\Services\ExportSanitizer::neutralizeFormula('OVERALL QUESTIONS SUMMARY — ' . $surveyTitle), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sumSheet->getStyle('A1:F1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyDark]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $sumSheet->getRowDimension(1)->setRowHeight(26);

        $sHeaders = ['Q#', 'Category', 'Question', 'Type', 'Total Answers (n)', 'Response Rate (%)'];
        foreach ($sHeaders as $idx => $hTitle) {
            $sumSheet->setCellValue(['A', 'B', 'C', 'D', 'E', 'F'][$idx] . '3', $hTitle);
        }
        $sumSheet->getStyle('A3:F3')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $navyMid]],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $sumSheet->getRowDimension(3)->setRowHeight(24);

        $sr = 4;
        $totAns = 0;
        foreach ($summaryRows as $idx => $sm) {
            $totAns += (int) $sm['totalAnswers'];
            $sumSheet->setCellValue("A{$sr}", $sm['qNum']);
            $sumSheet->setCellValueExplicit("B{$sr}", \App\Services\ExportSanitizer::neutralizeFormula((string) $sm['catName']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sumSheet->setCellValueExplicit("C{$sr}", \App\Services\ExportSanitizer::neutralizeFormula((string) $sm['qText']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sumSheet->setCellValueExplicit("D{$sr}", \App\Services\ExportSanitizer::neutralizeFormula((string) $sm['type']), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sumSheet->setCellValue("E{$sr}", $sm['totalAnswers']);
            $sumSheet->setCellValue("F{$sr}", $sm['respRate']);
            $bg = ($idx % 2 === 1) ? 'F8FAFC' : 'FFFFFF';
            $sumSheet->getStyle("A{$sr}:F{$sr}")->applyFromArray([
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => $bg]],
                'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => $borderColor]]],
                'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER, 'wrapText' => true],
            ]);
            $sumSheet->getStyle("A{$sr}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            $sumSheet->getStyle("E{$sr}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            $sumSheet->getStyle("F{$sr}")->getNumberFormat()->setFormatCode('0.0%');
            $sumSheet->getStyle("F{$sr}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
            $sumSheet->getRowDimension($sr)->setRowHeight(21);
            $sr++;
        }

        $avgRateDec = count($summaryRows) > 0 ? array_sum(array_column($summaryRows, 'respRate')) / count($summaryRows) : 0.0;
        $sumSheet->mergeCells("A{$sr}:D{$sr}");
        $sumSheet->setCellValue("A{$sr}", 'GRAND TOTAL ACROSS ALL QUESTIONS');
        $sumSheet->setCellValue("E{$sr}", $totAns);
        $sumSheet->setCellValue("F{$sr}", $avgRateDec);
        $sumSheet->getStyle("A{$sr}:F{$sr}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => $navyDark]],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EFF6FF']],
            'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => '93C5FD']]],
        ]);
        $sumSheet->getStyle("A{$sr}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
        $sumSheet->getStyle("E{$sr}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
        $sumSheet->getStyle("F{$sr}")->getNumberFormat()->setFormatCode('0.0%');
        $sumSheet->getStyle("F{$sr}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
        $sumSheet->getRowDimension($sr)->setRowHeight(23);

        foreach (['A' => 8, 'B' => 26, 'C' => 46, 'D' => 16, 'E' => 18, 'F' => 18] as $col => $w) {
            $sumSheet->getColumnDimension($col)->setWidth($w);
        }

        $spreadsheet->setActiveSheetIndex(0);
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save($filepath);
        return $filepath;
    }

    /**
     * Queries the alumni list grouped by program and classifies each graduate's tracer status:
     * - Employed (E): accounts that responded to the survey and chose "Employed"
     * - Unemployed (UE): accounts that responded to the survey and did not choose "Employed" (chose another choice)
     * - Not Tracked (NT): accounts that did not respond/answer the survey
     *
     * @param array<string, mixed> $filters
     * @param int $surveyId
     * @param array<int, array<string, mixed>> $matchingResponses
     * @return array<int, array<string, mixed>>
     */
    private function getAlumniProgramGroups(array $filters = [], int $surveyId = 0, array $matchingResponses = [], bool $responsesPreFiltered = false): array
    {
        $db = \Config\Database::connect();

        // Preload department abbreviations by department name
        $deptRows = $db->table('departments')
            ->select('Department_ID, Department_Name, Abbreviation')
            ->orderBy('Department_Name', 'ASC')
            ->get()
            ->getResultArray();

        $abbrByCourseName = [];
        foreach ($deptRows as $dRow) {
            $dName = strtolower(trim((string) ($dRow['Department_Name'] ?? '')));
            $dAbbr = trim((string) ($dRow['Abbreviation'] ?? ''));
            if ($dName !== '' && $dAbbr !== '') {
                $abbrByCourseName[$dName] = $dAbbr;
            }
        }

        // Resolve survey responses and classify each respondent as Employed or Unemployed
        $responseRows = [];
        if ($responsesPreFiltered || ! empty($matchingResponses)) {
            foreach ($matchingResponses as $mr) {
                $responseRows[] = [
                    'id' => (int) ($mr['id'] ?? 0),
                    'user_email' => (string) ($mr['email'] ?? $mr['user_email'] ?? ''),
                    'user_name' => (string) ($mr['name'] ?? $mr['user_name'] ?? ''),
                ];
            }
        } else {
            $respBuilder = $db->table('responses r')
                ->select('r.id, r.survey_id, r.user_email, r.user_name, r.submitted_at')
                ->join('surveys s', 's.id = r.survey_id', 'inner')
                ->orderBy('r.submitted_at', 'DESC')
                ->orderBy('r.id', 'DESC');
            if ($surveyId > 0) {
                $respBuilder->where('r.survey_id', $surveyId);
            }
            $scopeSvc = new \App\Services\AssignmentScopeService();
            $uScope = $scopeSvc->resolveCurrentUserScope();
            if (! $scopeSvc->isAdminOrGlobalScope($uScope)) {
                $responseRows = [];
            } elseif ($scopeSvc->isOrgScoped($uScope)) {
                $cId = (int) ($uScope['campus_id'] ?? 0);
                if ($cId <= 0) {
                    $responseRows = [];
                } else {
                    $respBuilder->where('s.campus_id', $cId);
                    $responseRows = $respBuilder->get()->getResultArray();
                }
            } else {
                $responseRows = $respBuilder->get()->getResultArray();
            }
        }

        $responseIds = array_values(array_filter(array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $responseRows)));
        $answersByResp = [];
        if (! empty($responseIds)) {
            $respIdSet = array_fill_keys($responseIds, true);
            if ($surveyId > 0 && isset($this->surveyAnswersCache[$surveyId])) {
                $answerRows = [];
                foreach ($this->surveyAnswersCache[$surveyId] as $cachedAns) {
                    if (isset($respIdSet[(int) ($cachedAns['response_id'] ?? 0)])) {
                        $answerRows[] = $cachedAns;
                    }
                }
            } else {
                $respIdSql = implode(',', $responseIds);
                $answerRows = $db->table('answers a')
                    ->select('a.response_id, a.question_id, a.choice_id, a.answer_text, a.answer_image_path, c.choice_text, q.question_text, q.analytics_key')
                    ->join('choices c', 'c.id = a.choice_id', 'left')
                    ->join('questions q', 'q.id = a.question_id', 'left')
                    ->where("a.response_id = ANY(ARRAY[{$respIdSql}]::int[])", null, false)
                    ->get()
                    ->getResultArray();
            }

            foreach ($answerRows as $ans) {
                $rId = (int) ($ans['response_id'] ?? 0);
                if ($rId > 0) {
                    $answersByResp[$rId][] = $ans;
                }
            }
        }

        $respondentInfoByEmail = [];
        $respondentInfoByName = [];
        foreach ($responseRows as $resp) {
            $rId = (int) ($resp['id'] ?? 0);
            if ($rId <= 0) {
                continue;
            }
            $respAnswers = $answersByResp[$rId] ?? [];
            $choseEmployed = false;
            $foundEmploymentQuestion = false;
            $exactEmploymentName = '';
            $employmentName = '';
            $supportingDoc = '';

            foreach ($respAnswers as $ans) {
                $val = trim((string) ($ans['choice_text'] ?: $ans['answer_text'] ?: ''));
                $imgPath = trim((string) ($ans['answer_image_path'] ?? ''));
                $qText = strtolower(trim((string) ($ans['question_text'] ?? '')));
                $qNorm = strtolower(trim((string) (preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\s]/i', '', $qText) ?? '') ?? '')));

                if ($imgPath !== '' && $supportingDoc === '') {
                    $supportingDoc = basename($imgPath);
                }

                if ($val === '') {
                    continue;
                }

                $isExactEmploymentNameQ = ($qNorm === 'name of employment business or company');
                $isEmploymentNameQ = $isExactEmploymentNameQ
                    || str_contains($qText, 'company')
                    || str_contains($qText, 'business')
                    || str_contains($qText, 'employer')
                    || str_contains($qText, 'organization')
                    || str_contains($qText, 'workplace')
                    || str_contains($qText, 'name of employment');

                if ($isExactEmploymentNameQ) {
                    $exactEmploymentName = $val;
                    continue;
                }

                if ($isEmploymentNameQ) {
                    if ($employmentName === '') {
                        $employmentName = $val;
                    }
                    continue;
                }

                if (str_contains($qText, 'employ') || str_contains($qText, 'status') || str_contains($qText, 'job') || str_contains($qText, 'work') || str_contains($qText, 'occupation')) {
                    if (stripos($val, 'employed') !== false || stripos($val, 'unemployed') !== false || str_contains($qText, 'status')) {
                        $foundEmploymentQuestion = true;
                        if (stripos($val, 'employed') !== false && stripos($val, 'unemployed') === false && stripos($val, 'not employed') === false) {
                            $choseEmployed = true;
                        }
                    }
                }
            }

            $resolvedEmploymentName = $exactEmploymentName !== '' ? $exactEmploymentName : $employmentName;
            $dims = \App\Services\AnalyticsService::classifyResponseDimensions($respAnswers);
            $classifiedStatus = $dims['employment'];
            $isGainfullyEmp = \App\Services\AnalyticsService::isGainfullyEmployed($classifiedStatus);

            $info = [
                'status'         => \App\Services\AnalyticsService::displayStatus($classifiedStatus),
                'classification' => $classifiedStatus,
                'employment'     => $isGainfullyEmp ? $resolvedEmploymentName : '',
                'sectorKey'      => is_array($dims['sector'] ?? null) ? (string) ($dims['sector']['key'] ?? '') : '',
                'sectorLabel'    => is_array($dims['sector'] ?? null) ? (string) ($dims['sector']['label'] ?? '') : '',
                'industry'       => is_string($dims['industry'] ?? null) ? $dims['industry'] : '',
                'supportingDoc'  => $supportingDoc,
            ];

            $emailKey = strtolower(trim((string) ($resp['user_email'] ?? '')));
            if ($emailKey !== '' && ! isset($respondentInfoByEmail[$emailKey])) {
                $respondentInfoByEmail[$emailKey] = $info;
            }

            $nameKey = strtolower(preg_replace('/\s+/', ' ', trim((string) ($resp['user_name'] ?? ''))) ?? '');
            if ($nameKey !== '' && ! isset($respondentInfoByName[$nameKey])) {
                $respondentInfoByName[$nameKey] = $info;
            }
        }

        // Fetch alumni joined with colleges and departments, strictly scoped to the logged-in user's campus/college/department
        $suffixSelect = \App\Models\AlumniModel::hasSuffixColumn() ? 'alumni.suffix, ' : '';
        $alumniBuilder = $db->table('alumni')
            ->select('alumni.id, alumni.alumni_id, alumni.FirstName, alumni.LastName, ' . $suffixSelect . 'alumni.Email, alumni.sex, alumni.GraduationYear, alumni.Status, alumni.College_ID, alumni.Department_ID, c.College_Name AS College, c.Abbreviation AS College_Abbr, d.Department_Name AS Course, d.Abbreviation AS Course_Abbr')
            ->join('colleges c', 'c.College_ID = alumni.College_ID', 'left')
            ->join('departments d', 'd.Department_ID = alumni.Department_ID', 'left')
            ->where("LOWER(COALESCE(alumni.\"Status\"::text, '')) !=", 'inactive');

        $scopeService = new \App\Services\AssignmentScopeService();
        $userScope = $scopeService->resolveCurrentUserScope();
        if ($userScope !== null) {
            $scopeService->applyAlumniScope($alumniBuilder, $userScope, 'alumni', 'c', 'd');
        }

        $alumniRows = $alumniBuilder
            ->orderBy('d.Department_Name', 'ASC')
            ->orderBy('alumni.LastName', 'ASC')
            ->orderBy('alumni.FirstName', 'ASC')
            ->get()
            ->getResultArray();

        $filterYear = trim((string) ($filters['graduation_year'] ?? $filters['graduationYear'] ?? ''));
        $filterCollege = trim((string) ($filters['college'] ?? ''));
        $filterCourse = trim((string) ($filters['course'] ?? $filters['department'] ?? ''));
        $filterSearch = strtolower(trim((string) ($filters['search_query'] ?? $filters['searchQuery'] ?? '')));

        $groupsByProgram = [];
        foreach ($alumniRows as $al) {
            $firstName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($al['FirstName'] ?? ''));
            $lastName = \App\Services\TextStandardizer::toAlumniSurname((string) ($al['LastName'] ?? ''));
            $suffix = \App\Services\TextStandardizer::formatSuffix((string) ($al['suffix'] ?? '')) ?? '';
            $email = strtolower(trim((string) ($al['Email'] ?? '')));
            $alumniRecordId = trim((string) ($al['alumni_id'] ?? ''));
            $college = trim((string) ($al['College'] ?? ''));
            $collegeAbbr = trim((string) ($al['College_Abbr'] ?? ''));
            $course = trim((string) ($al['Course'] ?? ''));
            $courseAbbr = trim((string) ($al['Course_Abbr'] ?? ''));
            $gradYear = trim((string) ($al['GraduationYear'] ?? ''));

            if ($filterYear !== '' && strcasecmp($gradYear, $filterYear) !== 0) {
                continue;
            }
            if ($filterCollege !== '' && strcasecmp($college, $filterCollege) !== 0 && strcasecmp($collegeAbbr, $filterCollege) !== 0) {
                continue;
            }
            if ($filterCourse !== '' && strcasecmp($course, $filterCourse) !== 0 && strcasecmp($courseAbbr, $filterCourse) !== 0) {
                continue;
            }
            if ($filterSearch !== '') {
                $searchable = strtolower($firstName . ' ' . $lastName . ' ' . $suffix . ' ' . $email . ' ' . $alumniRecordId . ' ' . $college . ' ' . $course);
                if (! str_contains($searchable, $filterSearch)) {
                    continue;
                }
            }

            $programName = $course !== '' ? $course : 'Unassigned Program';
            if ($courseAbbr === '' && isset($abbrByCourseName[strtolower($programName)])) {
                $courseAbbr = $abbrByCourseName[strtolower($programName)];
            }
            $programAbbr = $this->deriveProgramAbbreviation($programName, $courseAbbr);

            if ($lastName !== '' && $firstName !== '') {
                $formattedName = $lastName . ', ' . $firstName . ($suffix !== '' ? ' ' . $suffix : '');
            } else {
                $formattedName = \App\Models\AlumniModel::formatFullName($firstName, $lastName, $suffix) ?: ($email ?: 'Unnamed Graduate');
            }

            if (! isset($groupsByProgram[$programName])) {
                $groupsByProgram[$programName] = [
                    'programName' => $programName,
                    'programAbbr' => $programAbbr,
                    'college'     => $college !== '' ? $college : 'Unassigned College',
                    'collegeAbbr' => $collegeAbbr !== '' ? $collegeAbbr : ($college !== '' ? $college : 'N/A'),
                    'graduates'   => [],
                    'total' => 0,
                    'employedCount' => 0,
                    'unemployedCount' => 0,
                    'notTrackedCount' => 0,
                ];
            }

            $fullNameKey = strtolower(preg_replace('/\s+/', ' ', trim($firstName . ' ' . $lastName)) ?? '');
            $matchedInfo = null;
            if ($email !== '' && isset($respondentInfoByEmail[$email])) {
                $matchedInfo = $respondentInfoByEmail[$email];
            } elseif ($fullNameKey !== '' && isset($respondentInfoByName[$fullNameKey])) {
                $matchedInfo = $respondentInfoByName[$fullNameKey];
            }

            $gradStatus = $matchedInfo['status'] ?? 'Not Tracked';
            $groupsByProgram[$programName]['graduates'][] = [
                'name'           => $formattedName,
                'alumniId'       => $alumniRecordId,
                'email'          => $email,
                'sex'            => isset($al['sex']) ? (string) $al['sex'] : null,
                'batch'          => $gradYear,
                'college'        => $college !== '' ? $college : 'Unassigned College',
                'collegeAbbr'    => $collegeAbbr !== '' ? $collegeAbbr : ($college !== '' ? $college : 'N/A'),
                'status'         => $gradStatus,
                'classification' => $matchedInfo['classification'] ?? null,
                'employment'     => $matchedInfo['employment'] ?? '',
                'sectorKey'      => $matchedInfo['sectorKey'] ?? '',
                'sectorLabel'    => $matchedInfo['sectorLabel'] ?? '',
                'industry'       => $matchedInfo['industry'] ?? '',
                'supportingDoc'  => $matchedInfo['supportingDoc'] ?? '',
            ];
        }

        // Finalize E, UE, and NT counts for each program
        foreach ($groupsByProgram as &$grp) {
            $employedCount = 0;
            $unemployedCount = 0;
            $notTrackedCount = 0;

            foreach ($grp['graduates'] as $grad) {
                $st = (string) ($grad['status'] ?? 'Not Tracked');
                if ($st === 'Employed' || $st === 'Self-Employed') {
                    $employedCount++;
                } elseif ($st === 'Unemployed') {
                    $unemployedCount++;
                } else {
                    $notTrackedCount++;
                }
            }

            $grp['total'] = count($grp['graduates']);
            $grp['employedCount'] = $employedCount;
            $grp['unemployedCount'] = $unemployedCount;
            $grp['notTrackedCount'] = $notTrackedCount;
        }
        unset($grp);

        return array_values($groupsByProgram);
    }

    private function deriveProgramAbbreviation(string $programName, string $dbAbbr = ''): string
    {
        $cleanAbbr = trim($dbAbbr);
        if ($cleanAbbr !== '') {
            return strtoupper($cleanAbbr);
        }

        $stopWords = ['in', 'of', 'and', 'the', 'for', 'on', 'with', 'to', 'a', 'an'];
        $words = preg_split('/[\s\-_\/]+/', trim($programName)) ?: [];
        $initials = '';
        foreach ($words as $word) {
            $cleanWord = preg_replace('/[^a-zA-Z]/', '', $word);
            if ($cleanWord === '' || in_array(strtolower($cleanWord), $stopWords, true)) {
                continue;
            }
            $initials .= strtoupper($cleanWord[0]);
        }

        return $initials !== '' ? $initials : strtoupper(substr(preg_replace('/[^a-zA-Z0-9]/', '', $programName), 0, 6) ?: 'PROG');
    }

    private function buildProgramAlumniOutcomeTableHtml(array $programGroups): string
    {
        $institutionName = $this->getInstitutionHeaderName();
        $campusBannerText = str_ends_with(strtoupper($institutionName), 'CAMPUS')
            ? strtoupper($institutionName)
            : strtoupper($institutionName) . ' CAMPUS';

        $institutionEsc = htmlspecialchars($institutionName, ENT_QUOTES, 'UTF-8');
        $campusBannerEsc = htmlspecialchars($campusBannerText, ENT_QUOTES, 'UTF-8');

        $html = '<table class="tracer-outcome-table">';
        // Exact proportions matching 860px reference: 205px, 23px, 159px, 36px, 36px, 62px, 251px, 88px
        $html .= '<colgroup>
            <col style="width: 23.84%;">
            <col style="width: 2.67%;">
            <col style="width: 18.49%;">
            <col style="width: 4.19%;">
            <col style="width: 4.19%;">
            <col style="width: 7.21%;">
            <col style="width: 29.19%;">
            <col style="width: 10.23%;">
        </colgroup>';

        $html .= '<tbody>';
        $html .= '<tr class="tr-title">
            <th colspan="2" class="th-title">Program Name</th>
            <th class="th-title">Name of Graduate</th>
            <th colspan="3" class="th-title">Graduate Tracer Status<br><span class="th-sub">(Employed, Unemployed, Not Tracked)</span></th>
            <th class="th-title">Name of Employment / Business / Company</th>
            <th class="th-title">Supporting Documentation</th>
        </tr>';
        $html .= '<tr class="tr-banner">
            <td colspan="7" class="td-campus-banner">' . $campusBannerEsc . '</td>
            <td class="td-doc-cell"></td>
        </tr>';

        if (empty($programGroups)) {
            $html .= '<tr class="tr-data">
                <td class="td-prog" style="border-top: 1px solid #000000; border-bottom: 1px solid #000000;">—</td>
                <td class="td-seq">1</td>
                <td class="td-grad-name">No alumni records found</td>
                <td colspan="3" class="td-status">Not Tracked</td>
                <td class="td-emp"></td>
                <td class="td-doc-cell"></td>
            </tr>';
        } else {
            $grandTotalGraduates = 0;
            $grandEmployedCount = 0;
            $grandUnemployedCount = 0;
            $grandNotTrackedCount = 0;

            foreach ($programGroups as $group) {
                $programNameEsc = htmlspecialchars((string) ($group['programName'] ?? ''), ENT_QUOTES, 'UTF-8');
                $programAbbrEsc = htmlspecialchars((string) ($group['programAbbr'] ?? ''), ENT_QUOTES, 'UTF-8');
                $graduates = $group['graduates'] ?? [];
                $gradCount = count($graduates);

                foreach ($graduates as $idx => $grad) {
                    if ($gradCount === 1) {
                        $progBorderStyle = 'border-top: 1px solid #000000; border-bottom: 1px solid #000000;';
                    } elseif ($idx === 0) {
                        $progBorderStyle = 'border-top: 1px solid #000000; border-bottom: none;';
                    } elseif ($idx === $gradCount - 1) {
                        $progBorderStyle = 'border-top: none; border-bottom: 1px solid #000000;';
                    } else {
                        $progBorderStyle = 'border-top: none; border-bottom: none;';
                    }

                    $gradNameEsc = htmlspecialchars((string) ($grad['name'] ?? ''), ENT_QUOTES, 'UTF-8');
                    $statusEsc = htmlspecialchars((string) ($grad['status'] ?? 'Not Tracked'), ENT_QUOTES, 'UTF-8');
                    $empEsc = htmlspecialchars((string) ($grad['employment'] ?? ''), ENT_QUOTES, 'UTF-8');
                    $docEsc = htmlspecialchars((string) ($grad['supportingDoc'] ?? ''), ENT_QUOTES, 'UTF-8');

                    $html .= '<tr class="tr-data">';
                    $html .= '<td class="td-prog" style="' . $progBorderStyle . '">' . ($idx === 0 ? $programNameEsc : '') . '</td>';
                    $html .= '<td class="td-seq">' . ($idx + 1) . '</td>';
                    $html .= '<td class="td-grad-name">' . $gradNameEsc . '</td>';
                    $html .= '<td colspan="3" class="td-status">' . $statusEsc . '</td>';
                    $html .= '<td class="td-emp">' . $empEsc . '</td>';
                    $html .= '<td class="td-doc-cell">' . $docEsc . '</td>';
                    $html .= '</tr>';
                }

                $totalGraduates = (int) ($group['total'] ?? $gradCount);
                $employedCount = (int) ($group['employedCount'] ?? 0);
                $unemployedCount = (int) ($group['unemployedCount'] ?? 0);
                $notTrackedCount = (int) ($group['notTrackedCount'] ?? $totalGraduates);

                $grandTotalGraduates += $totalGraduates;
                $grandEmployedCount += $employedCount;
                $grandUnemployedCount += $unemployedCount;
                $grandNotTrackedCount += $notTrackedCount;

                // Program Summary Row 1 (15px) & Row 2 (15px) = 30px total
                $html .= '<tr class="tr-sum">';
                $html .= '<td colspan="2" rowspan="2" class="td-yellow-merged">TOTAL NUMBER OF STUDENTS - ' . $programAbbrEsc . '<br>' . $institutionEsc . '</td>';
                $html .= '<td rowspan="2" class="td-yellow-merged">' . $totalGraduates . '</td>';
                $html .= '<td class="td-yellow-cell td-sum-e">E</td>';
                $html .= '<td class="td-yellow-cell td-sum-ue">UE</td>';
                $html .= '<td class="td-yellow-cell td-sum-nt">NT</td>';
                $html .= '<td rowspan="2" class="td-black-top" style="border-bottom: 1px solid #000000;">&nbsp;</td>';
                $html .= '<td class="td-doc-cell"></td>';
                $html .= '</tr>';

                // Program Summary Row 2 (15px)
                $html .= '<tr class="tr-sum">';
                $html .= '<td class="td-yellow-cell td-sum-e">' . $employedCount . '</td>';
                $html .= '<td class="td-yellow-cell td-sum-ue">' . $unemployedCount . '</td>';
                $html .= '<td class="td-yellow-cell td-sum-nt">' . $notTrackedCount . '</td>';
                $html .= '<td class="td-doc-cell"></td>';
                $html .= '</tr>';
            }

            // Overall Grand Total Block (2 rows = 30px total) — canonical AnalyticsService employability rate
            $gtMetrics = \App\Services\AnalyticsService::computeMetrics($grandEmployedCount, 0, $grandUnemployedCount, $grandNotTrackedCount);
            $employedPctText = number_format($gtMetrics['employmentRate'], 1) . '%';

            $blueBase = 'background-color: #8db4e2; font-weight: bold; text-align: center; vertical-align: middle; padding: 1px 2px;';
            $html .= '<tr class="tr-sum">';
            $html .= '<td colspan="2" rowspan="2" style="' . $blueBase . ' height: 30px; border-top: 1px solid #000000; border-bottom: 1px solid #000000; border-left: 1px solid #000000; border-right: none;">GRAND TOTAL</td>';
            $html .= '<td rowspan="2" style="' . $blueBase . ' height: 30px; border-top: 1px solid #000000; border-bottom: 1px solid #000000; border-left: none; border-right: none;">' . $grandTotalGraduates . '</td>';
            $html .= '<td class="td-sum-e" style="' . $blueBase . ' height: 15px; border-top: 1px solid #000000; border-bottom: none; border-left: none; border-right: none;">E</td>';
            $html .= '<td class="td-sum-ue" style="' . $blueBase . ' height: 15px; border-top: 1px solid #000000; border-bottom: none; border-left: none; border-right: none;">UE</td>';
            $html .= '<td class="td-sum-nt" style="' . $blueBase . ' height: 15px; border-top: 1px solid #000000; border-bottom: none; border-left: none; border-right: 1px solid #000000;">NT</td>';
            $html .= '<td style="' . $blueBase . ' height: 15px; border-top: 1px solid #000000; border-bottom: none; border-left: 1px solid #000000; border-right: 1px solid #000000;">PERCENTAGE</td>';
            $html .= '<td class="td-doc-cell"></td>';
            $html .= '</tr>';

            $html .= '<tr class="tr-sum">';
            $html .= '<td class="td-sum-e" style="' . $blueBase . ' height: 15px; border-top: none; border-bottom: 1px solid #000000; border-left: none; border-right: none;">' . $grandEmployedCount . '</td>';
            $html .= '<td class="td-sum-ue" style="' . $blueBase . ' height: 15px; border-top: none; border-bottom: 1px solid #000000; border-left: none; border-right: none;">' . $grandUnemployedCount . '</td>';
            $html .= '<td class="td-sum-nt" style="' . $blueBase . ' height: 15px; border-top: none; border-bottom: 1px solid #000000; border-left: none; border-right: 1px solid #000000;">' . $grandNotTrackedCount . '</td>';
            $html .= '<td style="' . $blueBase . ' height: 15px; border-top: none; border-bottom: 1px solid #000000; border-left: 1px solid #000000; border-right: 1px solid #000000;">' . $employedPctText . '</td>';
            $html .= '<td class="td-doc-cell"></td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table>';
        return $html;
    }

    private function addProgramAlumniOutcomeTableToWordSection(PhpWord $phpWord, $section, array $programGroups): void
    {
        $institutionName = $this->getInstitutionHeaderName();
        $campusBannerText = str_ends_with(strtoupper($institutionName), 'CAMPUS')
            ? strtoupper($institutionName)
            : strtoupper($institutionName) . ' CAMPUS';

        $tableStyleName = 'TracerOutcomeTable_' . uniqid();
        $phpWord->addTableStyle($tableStyleName, [
            'borderColor' => '000000',
            'borderSize' => 6,
            'cellMarginTop' => 20,
            'cellMarginBottom' => 20,
            'cellMarginLeft' => 40,
            'cellMarginRight' => 40,
        ]);

        $table = $section->addTable($tableStyleName);

        // Exact proportions matching 860px reference (total = 15700 twips):
        // Col A=205px (3742), Col B=23px (420), Col C=159px (2903),
        // Col D=36px (657), Col E=36px (657), Col F=62px (1132),
        // Col G=251px (4582), Col H=88px (1607)
        $wProg = 3742;
        $wSeq = 420;
        $wName = 2903;
        $wStatE = 657;
        $wStatUE = 657;
        $wStatNT = 1132;
        $wStatTotal = $wStatE + $wStatUE + $wStatNT; // 2446
        $wEmp = 4582;
        $wDoc = 1607;

        $noSpacePara = ['alignment' => Jc::CENTER, 'spaceAfter' => 0, 'spaceBefore' => 0];
        $leftPara = ['alignment' => Jc::LEFT, 'spaceAfter' => 0, 'spaceBefore' => 0];

        // Row 1: Column Headers (first page only, no tblHeader repeat) - height 30px (450 twips)
        $table->addRow(450, ['cantSplit' => true]);
        $table->addCell($wProg + $wSeq, ['gridSpan' => 2, 'valign' => 'center'])->addText($this->escapeWordXmlText('Program Name'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
        $table->addCell($wName, ['valign' => 'center'])->addText($this->escapeWordXmlText('Name of Graduate'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
        $statusHdrCell = $table->addCell($wStatTotal, ['gridSpan' => 3, 'valign' => 'center']);
        $statusHdrCell->addText($this->escapeWordXmlText('Graduate Tracer Status'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
        $statusHdrCell->addText($this->escapeWordXmlText('(Employed, Unemployed, Not Tracked)'), ['name' => 'Tahoma', 'italic' => true, 'size' => 10], $noSpacePara);
        $table->addCell($wEmp, ['valign' => 'center'])->addText($this->escapeWordXmlText('Name of Employment / Business / Company'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
        $table->addCell($wDoc, ['valign' => 'center'])->addText($this->escapeWordXmlText('Supporting Documentation'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

        // Row 2: Campus Banner - height 15px (225 twips)
        $table->addRow(225, ['cantSplit' => true]);
        $table->addCell($wProg + $wSeq + $wName + $wStatTotal + $wEmp, ['gridSpan' => 7, 'bgColor' => 'DBE5F1', 'valign' => 'center'])
            ->addText($this->escapeWordXmlText($campusBannerText), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $leftPara);
        $table->addCell($wDoc, ['valign' => 'center'])->addText('', ['name' => 'Tahoma', 'size' => 10], $leftPara);

        if (empty($programGroups)) {
            $table->addRow(225);
            $table->addCell($wProg)->addText('—', ['name' => 'Tahoma', 'size' => 10], $leftPara);
            $table->addCell($wSeq)->addText('1', ['name' => 'Tahoma', 'size' => 10], $noSpacePara);
            $table->addCell($wName)->addText($this->escapeWordXmlText('No alumni records found'), ['name' => 'Tahoma', 'size' => 10], $leftPara);
            $table->addCell($wStatTotal, ['gridSpan' => 3])->addText($this->escapeWordXmlText('Not Tracked'), ['name' => 'Tahoma', 'size' => 10], $noSpacePara);
            $table->addCell($wEmp)->addText('', ['name' => 'Tahoma', 'size' => 10], $leftPara);
            $table->addCell($wDoc)->addText('', ['name' => 'Tahoma', 'size' => 10], $leftPara);
            return;
        }

        $grandTotalGraduates = 0;
        $grandEmployedCount = 0;
        $grandUnemployedCount = 0;
        $grandNotTrackedCount = 0;

        foreach ($programGroups as $group) {
            $programName = (string) ($group['programName'] ?? '');
            $programAbbr = (string) ($group['programAbbr'] ?? '');
            $graduates = $group['graduates'] ?? [];
            $gradCount = count($graduates);

            foreach ($graduates as $idx => $grad) {
                $table->addRow(225, ['cantSplit' => true]);
                $progCellStyle = $idx === 0 ? ['vMerge' => 'restart', 'valign' => 'top'] : ['vMerge' => 'continue'];
                $progCell = $table->addCell($wProg, $progCellStyle);
                if ($idx === 0) {
                    $progCell->addText($this->escapeWordXmlText($programName), ['name' => 'Tahoma', 'size' => 10], $leftPara);
                }

                $table->addCell($wSeq, ['valign' => 'center', 'cellMarginLeft' => 10, 'cellMarginRight' => 10])->addText((string) ($idx + 1), ['name' => 'Tahoma', 'size' => 10], $noSpacePara);
                $table->addCell($wName, ['valign' => 'center'])->addText($this->escapeWordXmlText((string) ($grad['name'] ?? '')), ['name' => 'Tahoma', 'size' => 10], $leftPara);
                $table->addCell($wStatTotal, ['gridSpan' => 3, 'valign' => 'center'])->addText($this->escapeWordXmlText((string) ($grad['status'] ?? 'Not Tracked')), ['name' => 'Tahoma', 'size' => 10], $noSpacePara);
                $table->addCell($wEmp, ['valign' => 'center'])->addText($this->escapeWordXmlText((string) ($grad['employment'] ?? '')), ['name' => 'Tahoma', 'size' => 10], $leftPara);
                $table->addCell($wDoc, ['valign' => 'center'])->addText($this->escapeWordXmlText((string) ($grad['supportingDoc'] ?? '')), ['name' => 'Tahoma', 'size' => 10], $leftPara);
            }

            $totalGraduates = (int) ($group['total'] ?? $gradCount);
            $employedCount = (int) ($group['employedCount'] ?? 0);
            $unemployedCount = (int) ($group['unemployedCount'] ?? 0);
            $notTrackedCount = (int) ($group['notTrackedCount'] ?? $totalGraduates);

            $grandTotalGraduates += $totalGraduates;
            $grandEmployedCount += $employedCount;
            $grandUnemployedCount += $unemployedCount;
            $grandNotTrackedCount += $notTrackedCount;

            // Program Summary Row 1 - height 15px (225 twips)
            $table->addRow(225, ['cantSplit' => true]);
            $totalLabelCell = $table->addCell($wProg + $wSeq, ['gridSpan' => 2, 'vMerge' => 'restart', 'bgColor' => 'FFFF99', 'valign' => 'center']);
            $totalLabelCell->addText($this->escapeWordXmlText('TOTAL NUMBER OF STUDENTS - ' . $programAbbr), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
            $totalLabelCell->addText($this->escapeWordXmlText($institutionName), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

            $table->addCell($wName, ['vMerge' => 'restart', 'bgColor' => 'FFFF99', 'valign' => 'center'])
                ->addText((string) $totalGraduates, ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
            $table->addCell($wStatE, ['bgColor' => 'FFFF99', 'valign' => 'center'])->addText('E', ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
            $table->addCell($wStatUE, ['bgColor' => 'FFFF99', 'valign' => 'center'])->addText('UE', ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
            $table->addCell($wStatNT, ['bgColor' => 'FFFF99', 'valign' => 'center'])->addText('NT', ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
            $table->addCell($wEmp, ['vMerge' => 'restart', 'bgColor' => '000000', 'valign' => 'center'])->addText('', ['name' => 'Tahoma', 'size' => 10], $noSpacePara);
            $table->addCell($wDoc, ['valign' => 'center'])->addText('', ['name' => 'Tahoma', 'size' => 10], $noSpacePara);

            // Program Summary Row 2 - height 15px (225 twips)
            $table->addRow(225, ['cantSplit' => true]);
            $table->addCell($wProg + $wSeq, ['gridSpan' => 2, 'vMerge' => 'continue', 'bgColor' => 'FFFF99']);
            $table->addCell($wName, ['vMerge' => 'continue', 'bgColor' => 'FFFF99']);
            $table->addCell($wStatE, ['bgColor' => 'FFFF99', 'valign' => 'center'])->addText((string) $employedCount, ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
            $table->addCell($wStatUE, ['bgColor' => 'FFFF99', 'valign' => 'center'])->addText((string) $unemployedCount, ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
            $table->addCell($wStatNT, ['bgColor' => 'FFFF99', 'valign' => 'center'])->addText((string) $notTrackedCount, ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);
            $table->addCell($wEmp, ['vMerge' => 'continue', 'bgColor' => '000000']);
            $table->addCell($wDoc, ['valign' => 'center'])->addText('', ['name' => 'Tahoma', 'size' => 10], $noSpacePara);
        }

        // Overall Grand Total Block (2 rows = 450 twips) — canonical AnalyticsService employability rate
        $gtMetrics = \App\Services\AnalyticsService::computeMetrics($grandEmployedCount, 0, $grandUnemployedCount, $grandNotTrackedCount);
        $employedPctText = number_format($gtMetrics['employmentRate'], 1) . '%';

        // Grand Total Row 1
        $table->addRow(225, ['cantSplit' => true]);
        $table->addCell($wProg + $wSeq, [
            'gridSpan' => 2,
            'vMerge' => 'restart',
            'bgColor' => '8DB4E2',
            'valign' => 'center',
            'borderRightColor' => '8DB4E2',
        ])->addText('GRAND TOTAL', ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

        $table->addCell($wName, [
            'vMerge' => 'restart',
            'bgColor' => '8DB4E2',
            'valign' => 'center',
            'borderLeftColor' => '8DB4E2',
            'borderRightColor' => '8DB4E2',
        ])->addText((string) $grandTotalGraduates, ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

        $table->addCell($wStatE, [
            'bgColor' => '8DB4E2',
            'valign' => 'center',
            'borderLeftColor' => '8DB4E2',
            'borderRightColor' => '8DB4E2',
            'borderBottomColor' => '8DB4E2',
        ])->addText('E', ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

        $table->addCell($wStatUE, [
            'bgColor' => '8DB4E2',
            'valign' => 'center',
            'borderLeftColor' => '8DB4E2',
            'borderRightColor' => '8DB4E2',
            'borderBottomColor' => '8DB4E2',
        ])->addText('UE', ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

        $table->addCell($wStatNT, [
            'bgColor' => '8DB4E2',
            'valign' => 'center',
            'borderLeftColor' => '8DB4E2',
            'borderBottomColor' => '8DB4E2',
        ])->addText('NT', ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

        $table->addCell($wEmp, [
            'bgColor' => '8DB4E2',
            'valign' => 'center',
            'borderBottomColor' => '8DB4E2',
        ])->addText('PERCENTAGE', ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

        $table->addCell($wDoc, ['valign' => 'center'])->addText('', ['name' => 'Tahoma', 'size' => 10], $noSpacePara);

        // Grand Total Row 2
        $table->addRow(225, ['cantSplit' => true]);
        $table->addCell($wProg + $wSeq, [
            'gridSpan' => 2,
            'vMerge' => 'continue',
            'bgColor' => '8DB4E2',
            'borderRightColor' => '8DB4E2',
        ]);
        $table->addCell($wName, [
            'vMerge' => 'continue',
            'bgColor' => '8DB4E2',
            'borderLeftColor' => '8DB4E2',
            'borderRightColor' => '8DB4E2',
        ]);
        $table->addCell($wStatE, [
            'bgColor' => '8DB4E2',
            'valign' => 'center',
            'borderLeftColor' => '8DB4E2',
            'borderRightColor' => '8DB4E2',
            'borderTopColor' => '8DB4E2',
        ])->addText((string) $grandEmployedCount, ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

        $table->addCell($wStatUE, [
            'bgColor' => '8DB4E2',
            'valign' => 'center',
            'borderLeftColor' => '8DB4E2',
            'borderRightColor' => '8DB4E2',
            'borderTopColor' => '8DB4E2',
        ])->addText((string) $grandUnemployedCount, ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

        $table->addCell($wStatNT, [
            'bgColor' => '8DB4E2',
            'valign' => 'center',
            'borderLeftColor' => '8DB4E2',
            'borderTopColor' => '8DB4E2',
        ])->addText((string) $grandNotTrackedCount, ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

        $table->addCell($wEmp, [
            'bgColor' => '8DB4E2',
            'valign' => 'center',
            'borderTopColor' => '8DB4E2',
        ])->addText($employedPctText, ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $noSpacePara);

        $table->addCell($wDoc, ['valign' => 'center'])->addText('', ['name' => 'Tahoma', 'size' => 10], $noSpacePara);
    }

    private function writeProgramAlumniOutcomeSpreadsheet(string $filepath, array $programGroups): string
    {
        $institutionName = $this->getInstitutionHeaderName();
        $campusBannerText = str_ends_with(strtoupper($institutionName), 'CAMPUS')
            ? strtoupper($institutionName)
            : strtoupper($institutionName) . ' CAMPUS';

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Tahoma')->setSize(10);

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Graduate Tracer Report');

        // Exact pixel column widths from reference screenshots (Total = 860px)
        $sheet->getColumnDimension('A')->setWidth(205, 'px'); // Col 1a: Program Name & Top Header Labels
        $sheet->getColumnDimension('B')->setWidth(23, 'px');  // Col 1b: Sequence # (1, 2, 3...)
        $sheet->getColumnDimension('C')->setWidth(159, 'px'); // Col 2: Name of Graduate
        $sheet->getColumnDimension('D')->setWidth(36, 'px');  // Col 3a: Status E
        $sheet->getColumnDimension('E')->setWidth(36, 'px');  // Col 3b: Status UE
        $sheet->getColumnDimension('F')->setWidth(62, 'px');  // Col 3c: Status NT
        $sheet->getColumnDimension('G')->setWidth(251, 'px'); // Col 4: Name of Employment / Business / Company
        $sheet->getColumnDimension('H')->setWidth(88, 'px');  // Col 5: Supporting Documentation

        $thinBlackBorder = [
            'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
            'color' => ['rgb' => '000000'],
        ];
        $thinGreyBorder = [
            'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
            'color' => ['rgb' => 'D9D9D9'],
        ];

        // ============================================================
        // TOP INSTITUTIONAL OUTCOME INDICATOR HEADER BLOCK (Rows 1–7)
        // Label in Column A (205px), Value merged across B:H (655px)
        // ============================================================
        for ($r = 1; $r <= 7; $r++) {
            $sheet->mergeCells("B{$r}:H{$r}");
            $sheet->getStyle("A{$r}")->getAlignment()
                ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT)
                ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP);
            $sheet->getStyle("B{$r}:H{$r}")->getAlignment()
                ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT)
                ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP)
                ->setWrapText(true);
            $sheet->getStyle("A{$r}:H{$r}")->getBorders()->getAllBorders()->applyFromArray($thinGreyBorder);
            $sheet->getStyle("H{$r}")->getBorders()->getRight()->applyFromArray($thinBlackBorder);
            $sheet->getStyle("A{$r}")->getBorders()->getLeft()->applyFromArray($thinBlackBorder);
            $sheet->getRowDimension($r)->setRowHeight($r === 4 ? 75 : 15, 'px');
        }

        // Row 1: NAME OF INSTITUTION (15px)
        $sheet->setCellValue('A1', 'NAME OF INSTITUTION:');
        $sheet->setCellValue('B1', $institutionName);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setItalic(true);
        $sheet->getStyle('B1:H1')->getFont()->setItalic(true);
        $sheet->getStyle('A1:H1')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('FFE599');
        $sheet->getStyle('A1:H1')->getBorders()->getTop()->applyFromArray($thinBlackBorder);
        $sheet->getStyle('A1:H1')->getBorders()->getBottom()->applyFromArray($thinBlackBorder);

        // Row 2: PROGRAM (15px)
        $sheet->setCellValue('A2', 'PROGRAM:');
        $sheet->setCellValue('B2', 'HIGHER EDUCATION PROGRAM');
        $sheet->getStyle('A2:H2')->getFont()->setBold(true);

        // Row 3: INDICATOR/S (15px)
        $sheet->setCellValue('A3', 'INDICATOR/S:');
        $sheet->getStyle('A3')->getFont()->setBold(true);
        $indRich = new \PhpOffice\PhpSpreadsheet\RichText\RichText();
        $indBold = $indRich->createTextRun('Outcome Indicator 2: ');
        $indBold->getFont()->setName('Tahoma')->setSize(10)->setBold(true);
        $indNorm = $indRich->createTextRun('Percentage of graduates (2 years prior) that are employed');
        $indNorm->getFont()->setName('Tahoma')->setSize(10);
        $sheet->setCellValue('B3', $indRich);

        // Row 4: INSTRUCTIONS (75px)
        $sheet->setCellValue('A4', 'INSTRUCTIONS:');
        $sheet->getStyle('A4')->getFont()->setBold(true);
        $instRich = new \PhpOffice\PhpSpreadsheet\RichText\RichText();
        $addInstText = static function (\PhpOffice\PhpSpreadsheet\RichText\RichText $rt, string $text, bool $bold = false): void {
            $run = $rt->createTextRun($text);
            $run->getFont()->setName('Tahoma')->setSize(10)->setBold($bold);
        };
        $addInstText($instRich, 'In ');
        $addInstText($instRich, 'Column 1', true);
        $addInstText($instRich, ", in the campus header, input the name and address of each campus. List down the degree program for each graduate.\nIn ");
        $addInstText($instRich, 'Column 2', true);
        $addInstText($instRich, ' and ');
        $addInstText($instRich, 'Column 3', true);
        $addInstText($instRich, ", list down all the 1st semester FY 2023-2024 graduates per degree program and then provide the status for each graduate.\nIn ");
        $addInstText($instRich, 'Column 4', true);
        $addInstText($instRich, ', input the employment, business, or company of the graduate. For this purpose, Employment refers to any mode or form of employment regardless of status, including self-employment.');
        $sheet->setCellValue('B4', $instRich);

        // Row 5: REFERENCES (15px)
        $sheet->setCellValue('A5', 'REFERENCES:');
        $sheet->getStyle('A5')->getFont()->setBold(true);
        $sheet->setCellValue('B5', 'Summary Sheets');

        // Row 6: MEANS OF VERIFICATION (15px)
        $sheet->setCellValue('A6', 'MEANS OF VERIFICATION:');
        $sheet->getStyle('A6')->getFont()->setBold(true);
        $sheet->setCellValue('B6', '1. Graduate tracer study');

        // Row 7: LINK TO GOOGLE DRIVE FOLDER (15px)
        $sheet->setCellValue('A7', 'LINK TO GOOGLE DRIVE FOLDER:');
        $sheet->setCellValue('B7', '(Please input your Google Drive Folder link here.)');
        $sheet->getStyle('A7')->getFont()->setBold(true)->setItalic(true);
        $sheet->getStyle('B7:H7')->getFont()->setItalic(true);
        $sheet->getStyle('A7:H7')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('FFE599');
        $sheet->getStyle('A7:H7')->getBorders()->getTop()->applyFromArray($thinBlackBorder);
        $sheet->getStyle('A7:H7')->getBorders()->getBottom()->applyFromArray($thinBlackBorder);

        // ============================================================
        // 2 BLANK GAP ROWS BETWEEN HEADER AND TABLE (Rows 8–9, 12px each)
        // ============================================================
        $sheet->getRowDimension(8)->setRowHeight(12, 'px');
        $sheet->getRowDimension(9)->setRowHeight(12, 'px');

        // ============================================================
        // GRADUATE TRACER TABLE HEADERS (Rows 10–11)
        // ============================================================
        // Row 10: Column Titles - height 30px
        $sheet->mergeCells('A10:B10');
        $sheet->setCellValue('A10', 'Program Name');
        $sheet->setCellValue('C10', 'Name of Graduate');
        $sheet->mergeCells('D10:F10');

        $statusHdrRich = new \PhpOffice\PhpSpreadsheet\RichText\RichText();
        $stBold = $statusHdrRich->createTextRun("Graduate Tracer Status\n");
        $stBold->getFont()->setName('Tahoma')->setSize(10)->setBold(true);
        $stItal = $statusHdrRich->createTextRun('(Employed, Unemployed, Not Tracked)');
        $stItal->getFont()->setName('Tahoma')->setSize(10)->setItalic(true);
        $sheet->setCellValue('D10', $statusHdrRich);

        $sheet->setCellValue('G10', 'Name of Employment / Business / Company');
        $sheet->setCellValue('H10', 'Supporting Documentation');

        $sheet->getStyle('A10:C10')->getFont()->setBold(true);
        $sheet->getStyle('G10:H10')->getFont()->setBold(true);
        $sheet->getStyle('A10:H10')->getAlignment()
            ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER)
            ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER)
            ->setWrapText(true);
        $sheet->getStyle('A10:H10')->getBorders()->getAllBorders()->applyFromArray($thinBlackBorder);
        $sheet->getRowDimension(10)->setRowHeight(30, 'px');

        // Row 11: Campus Banner - height 15px
        $sheet->mergeCells('A11:G11');
        $sheet->setCellValue('A11', $campusBannerText);
        $sheet->getStyle('A11:G11')->getFont()->setBold(true);
        $sheet->getStyle('A11:G11')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('DBE5F1');
        $sheet->getStyle('A11:G11')->getAlignment()
            ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT)
            ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);
        $sheet->getStyle('A11:G11')->getBorders()->getAllBorders()->applyFromArray($thinBlackBorder);
        $sheet->getStyle('H11')->getBorders()->getRight()->applyFromArray($thinBlackBorder);
        $sheet->getRowDimension(11)->setRowHeight(15, 'px');

        // ============================================================
        // PER-PROGRAM GRADUATE ROWS & SUMMARY BLOCKS (Row 12+)
        // ============================================================
        $currentRow = 12;

        if (empty($programGroups)) {
            $sheet->setCellValue("A{$currentRow}", '—');
            $sheet->setCellValue("B{$currentRow}", 1);
            $sheet->setCellValue("C{$currentRow}", 'No alumni records found');
            $sheet->mergeCells("D{$currentRow}:F{$currentRow}");
            $sheet->setCellValue("D{$currentRow}", 'Not Tracked');
            $sheet->getStyle("B{$currentRow}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("D{$currentRow}:F{$currentRow}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("A{$currentRow}:G{$currentRow}")->getBorders()->getAllBorders()->applyFromArray($thinBlackBorder);
            $sheet->getStyle("H{$currentRow}")->getBorders()->getRight()->applyFromArray($thinBlackBorder);
            $sheet->getRowDimension($currentRow)->setRowHeight(15, 'px');
        } else {
            $grandTotalGraduates = 0;
            $grandEmployedCount = 0;
            $grandUnemployedCount = 0;
            $grandNotTrackedCount = 0;

            foreach ($programGroups as $group) {
                $programName = (string) ($group['programName'] ?? '');
                $programAbbr = (string) ($group['programAbbr'] ?? '');
                $graduates = $group['graduates'] ?? [];
                $gradCount = count($graduates);

                $startRow = $currentRow;
                foreach ($graduates as $idx => $grad) {
                    if ($idx === 0) {
                        $sheet->setCellValueExplicit("A{$currentRow}", \App\Services\ExportSanitizer::neutralizeFormula($programName), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    }
                    $sheet->setCellValue("B{$currentRow}", $idx + 1);
                    $sheet->setCellValueExplicit("C{$currentRow}", \App\Services\ExportSanitizer::neutralizeFormula((string) ($grad['name'] ?? '')), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    $sheet->mergeCells("D{$currentRow}:F{$currentRow}");
                    $sheet->setCellValueExplicit("D{$currentRow}", \App\Services\ExportSanitizer::neutralizeFormula((string) ($grad['status'] ?? 'Not Tracked')), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit("G{$currentRow}", \App\Services\ExportSanitizer::neutralizeFormula((string) ($grad['employment'] ?? '')), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit("H{$currentRow}", \App\Services\ExportSanitizer::neutralizeFormula((string) ($grad['supportingDoc'] ?? '')), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    $sheet->getRowDimension($currentRow)->setRowHeight(15, 'px');

                    $currentRow++;
                }
                $endRow = $currentRow - 1;

                if ($endRow >= $startRow) {
                    // Range-level styling once per program block (eliminates O(N) per-cell style cloning overhead)
                    $sheet->getStyle("B{$startRow}:B{$endRow}")->getAlignment()
                        ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER)
                        ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);
                    $sheet->getStyle("C{$startRow}:C{$endRow}")->getAlignment()
                        ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT)
                        ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);
                    $sheet->getStyle("D{$startRow}:F{$endRow}")->getAlignment()
                        ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER)
                        ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);
                    $sheet->getStyle("G{$startRow}:H{$endRow}")->getAlignment()
                        ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT)
                        ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER);
                    $sheet->getStyle("B{$startRow}:G{$endRow}")->getBorders()->getAllBorders()->applyFromArray($thinBlackBorder);
                    $sheet->getStyle("H{$startRow}:H{$endRow}")->getBorders()->getAllBorders()->applyFromArray($thinGreyBorder);
                    $sheet->getStyle("H{$startRow}:H{$endRow}")->getBorders()->getRight()->applyFromArray($thinBlackBorder);

                    if ($endRow > $startRow) {
                        $sheet->mergeCells("A{$startRow}:A{$endRow}");
                    }
                    $sheet->getStyle("A{$startRow}:A{$endRow}")->getAlignment()
                        ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_LEFT)
                        ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP)
                        ->setWrapText(true);
                    $sheet->getStyle("A{$startRow}:A{$endRow}")->getBorders()->getOutline()->applyFromArray($thinBlackBorder);
                }

                $totalGraduates = (int) ($group['total'] ?? $gradCount);
                $employedCount = (int) ($group['employedCount'] ?? 0);
                $unemployedCount = (int) ($group['unemployedCount'] ?? 0);
                $notTrackedCount = (int) ($group['notTrackedCount'] ?? $totalGraduates);

                $grandTotalGraduates += $totalGraduates;
                $grandEmployedCount += $employedCount;
                $grandUnemployedCount += $unemployedCount;
                $grandNotTrackedCount += $notTrackedCount;

                // 2-Row Program Summary Block (15px + 15px = 30px)
                $sumRow1 = $currentRow;
                $sumRow2 = $currentRow + 1;

                // Col 1 (A:B merged across 2 rows): TOTAL NUMBER OF STUDENTS - {ABBR} \n {INSTITUTION}
                $sheet->mergeCells("A{$sumRow1}:B{$sumRow2}");
                $sheet->setCellValue("A{$sumRow1}", "TOTAL NUMBER OF STUDENTS - {$programAbbr}\n{$institutionName}");

                // Col 2 (C merged across 2 rows): Total count
                $sheet->mergeCells("C{$sumRow1}:C{$sumRow2}");
                $sheet->setCellValue("C{$sumRow1}", $totalGraduates);

                // Col 3 (D, E, F): Row 1 = E | UE | NT, Row 2 = counts
                $sheet->setCellValue("D{$sumRow1}", 'E');
                $sheet->setCellValue("E{$sumRow1}", 'UE');
                $sheet->setCellValue("F{$sumRow1}", 'NT');
                $sheet->setCellValue("D{$sumRow2}", $employedCount);
                $sheet->setCellValue("E{$sumRow2}", $unemployedCount);
                $sheet->setCellValue("F{$sumRow2}", $notTrackedCount);

                // Col 4 (G merged across 2 rows): Solid black fill
                $sheet->mergeCells("G{$sumRow1}:G{$sumRow2}");
                $sheet->setCellValue("G{$sumRow1}", '');

                // Style Yellow Summary Cells (A..F)
                $sheet->getStyle("A{$sumRow1}:F{$sumRow2}")->getFont()->setBold(true);
                $sheet->getStyle("A{$sumRow1}:F{$sumRow2}")->getFill()
                    ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('FFFF99');
                $sheet->getStyle("A{$sumRow1}:F{$sumRow2}")->getAlignment()
                    ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER)
                    ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER)
                    ->setWrapText(true);
                $sheet->getStyle("A{$sumRow1}:F{$sumRow2}")->getBorders()->getAllBorders()->applyFromArray($thinBlackBorder);

                // Style Solid Black Cell (G)
                $sheet->getStyle("G{$sumRow1}:G{$sumRow2}")->getFill()
                    ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('000000');
                $sheet->getStyle("G{$sumRow1}:G{$sumRow2}")->getBorders()->getAllBorders()->applyFromArray($thinBlackBorder);

                // Style Supporting Doc Summary Cells (H - unmerged 2 rows with light grey borders and black right edge)
                $sheet->getStyle("H{$sumRow1}:H{$sumRow2}")->getBorders()->getAllBorders()->applyFromArray($thinGreyBorder);
                $sheet->getStyle("H{$sumRow1}:H{$sumRow2}")->getBorders()->getRight()->applyFromArray($thinBlackBorder);

                $sheet->getRowDimension($sumRow1)->setRowHeight(15, 'px');
                $sheet->getRowDimension($sumRow2)->setRowHeight(15, 'px');

                $currentRow += 2;
            }

            // 2-Row Overall Grand Total Block (15px + 15px = 30px) — canonical AnalyticsService employability rate
            $gtRow1 = $currentRow;
            $gtRow2 = $currentRow + 1;
            $gtMetrics = \App\Services\AnalyticsService::computeMetrics($grandEmployedCount, 0, $grandUnemployedCount, $grandNotTrackedCount);
            $employedPctText = number_format($gtMetrics['employmentRate'], 1) . '%';

            // Col 1 (A:B merged across 2 rows): GRAND TOTAL
            $sheet->mergeCells("A{$gtRow1}:B{$gtRow2}");
            $sheet->setCellValue("A{$gtRow1}", 'GRAND TOTAL');

            // Col 2 (C merged across 2 rows): Grand Total Students
            $sheet->mergeCells("C{$gtRow1}:C{$gtRow2}");
            $sheet->setCellValue("C{$gtRow1}", $grandTotalGraduates);

            // Col 3 (D, E, F): Row 1 = E | UE | NT, Row 2 = grand counts
            $sheet->setCellValue("D{$gtRow1}", 'E');
            $sheet->setCellValue("E{$gtRow1}", 'UE');
            $sheet->setCellValue("F{$gtRow1}", 'NT');
            $sheet->setCellValue("D{$gtRow2}", $grandEmployedCount);
            $sheet->setCellValue("E{$gtRow2}", $grandUnemployedCount);
            $sheet->setCellValue("F{$gtRow2}", $grandNotTrackedCount);

            // Col 4 (G): Row 1 = PERCENTAGE, Row 2 = employed percentage over total alumni
            $sheet->setCellValue("G{$gtRow1}", 'PERCENTAGE');
            $sheet->setCellValue("G{$gtRow2}", $employedPctText);

            // Style Blue Grand Total Block (A..G)
            $sheet->getStyle("A{$gtRow1}:G{$gtRow2}")->getFont()->setBold(true);
            $sheet->getStyle("A{$gtRow1}:G{$gtRow2}")->getFill()
                ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                ->getStartColor()->setRGB('8DB4E2');
            $sheet->getStyle("A{$gtRow1}:G{$gtRow2}")->getAlignment()
                ->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER)
                ->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER)
                ->setWrapText(true);

            // Outer borders for A..F and G..G matching the reference screenshot
            $sheet->getStyle("A{$gtRow1}:F{$gtRow2}")->getBorders()->getOutline()->applyFromArray($thinBlackBorder);
            $sheet->getStyle("G{$gtRow1}:G{$gtRow2}")->getBorders()->getOutline()->applyFromArray($thinBlackBorder);

            // Supporting Doc column (H)
            $sheet->getStyle("H{$gtRow1}:H{$gtRow2}")->getBorders()->getAllBorders()->applyFromArray($thinGreyBorder);
            $sheet->getStyle("H{$gtRow1}:H{$gtRow2}")->getBorders()->getRight()->applyFromArray($thinBlackBorder);

            $sheet->getRowDimension($gtRow1)->setRowHeight(15, 'px');
            $sheet->getRowDimension($gtRow2)->setRowHeight(15, 'px');
        }

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save($filepath);

        return $filepath;
    }

    /** @var array<int, array<int, array<string, mixed>>> Request-scoped answer cache keyed by survey_id */
    private array $surveyAnswersCache = [];

    private function getInstitutionHeaderName(): string
    {
        $campusModel = new \App\Models\CampusModel();
        $campusRow = null;

        $campusIdOrName = $this->getHeadAdminCampusId();
        if ($campusIdOrName !== null && $campusIdOrName !== '') {
            if (is_numeric($campusIdOrName)) {
                $campusRow = $campusModel->where('Campus_ID', (int) $campusIdOrName)->first();
            }
            if (! is_array($campusRow)) {
                $campusRow = $campusModel->where('Campus', (string) $campusIdOrName)->first();
            }
        }

        if (! is_array($campusRow)) {
            $headAdminEmail = trim((string) (session('auth_user.email') ?? session('auth_user.Email') ?? ''));
            if ($headAdminEmail !== '') {
                $campusRow = $campusModel->where('LOWER("Alumni_Head_Email")', strtolower($headAdminEmail))->first();
            }
        }

        if (! is_array($campusRow)) {
            $campusRow = $campusModel->orderBy('Campus_ID', 'ASC')->first();
        }

        if (is_array($campusRow)) {
            $abbreviation = trim((string) ($campusRow['Abbreviation'] ?? ''));
            $campusName = trim((string) ($campusRow['Campus'] ?? ''));
            $combined = trim($abbreviation . ' ' . $campusName);
            if ($combined !== '') {
                return strtoupper($combined);
            }
        }

        return 'USTP CLAVERIA';
    }

    private function buildInstitutionalOutcomeHeaderHtml(): string
    {
        $institutionName = htmlspecialchars($this->getInstitutionHeaderName(), ENT_QUOTES, 'UTF-8');

        return '
        <table class="outcome-header-table">
            <tr class="row-highlight">
                <td class="col-label"><em>NAME OF INSTITUTION:</em></td>
                <td class="col-value"><em>' . $institutionName . '</em></td>
            </tr>
            <tr>
                <td class="col-label">PROGRAM:</td>
                <td class="col-value"><strong>HIGHER EDUCATION PROGRAM</strong></td>
            </tr>
            <tr>
                <td class="col-label">INDICATOR/S:</td>
                <td class="col-value"><strong>Outcome Indicator 2:</strong> Percentage of graduates (2 years prior) that are employed</td>
            </tr>
            <tr class="row-instructions">
                <td class="col-label">INSTRUCTIONS:</td>
                <td class="col-value">
                    In <strong>Column 1</strong>, in the campus header, input the name and address of each campus. List down the degree program for each graduate.<br>
                    In <strong>Column 2</strong> and <strong>Column 3</strong>, list down all the 1st semester FY 2023-2024 graduates per degree program and then provide the status for each graduate.<br>
                    In <strong>Column 4</strong>, input the employment, business, or company of the graduate. For this purpose, Employment refers to any mode or form of employment regardless of status, including self-employment.
                </td>
            </tr>
            <tr>
                <td class="col-label">REFERENCES:</td>
                <td class="col-value">Summary Sheets</td>
            </tr>
            <tr>
                <td class="col-label">MEANS OF VERIFICATION:</td>
                <td class="col-value">1. Graduate tracer study</td>
            </tr>
            <tr class="row-highlight">
                <td class="col-label"><em>LINK TO GOOGLE DRIVE FOLDER:</em></td>
                <td class="col-value"><em>(Please input your Google Drive Folder link here.)</em></td>
            </tr>
        </table>';
    }

    private function addInstitutionalOutcomeHeaderToWordSection(PhpWord $phpWord, $section): void
    {
        $institutionName = $this->getInstitutionHeaderName();
        $outcomeTableStyleName = 'OutcomeHeaderTable_' . uniqid();
        $phpWord->addTableStyle($outcomeTableStyleName, [
            'borderColor' => '000000',
            'borderSize' => 6,
            'cellMarginTop' => 20,
            'cellMarginBottom' => 20,
            'cellMarginLeft' => 40,
            'cellMarginRight' => 40,
        ]);

        $table = $section->addTable($outcomeTableStyleName);
        // Matches Column A (205px = 3742 twips) and Columns B:H (655px = 11958 twips)
        $labelWidth = 3742;
        $valueWidth = 11958;
        $rightPara = ['alignment' => Jc::RIGHT, 'spaceAfter' => 0, 'spaceBefore' => 0];
        $leftPara = ['alignment' => Jc::LEFT, 'spaceAfter' => 0, 'spaceBefore' => 0];

        // Row 1: NAME OF INSTITUTION (15px = 225 twips, yellow highlight)
        $table->addRow(225);
        $table->addCell($labelWidth, ['bgColor' => 'FFE599'])->addText($this->escapeWordXmlText('NAME OF INSTITUTION:'), ['name' => 'Tahoma', 'bold' => true, 'italic' => true, 'size' => 10], $rightPara);
        $table->addCell($valueWidth, ['bgColor' => 'FFE599'])->addText($this->escapeWordXmlText($institutionName), ['name' => 'Tahoma', 'italic' => true, 'size' => 10], $leftPara);

        // Row 2: PROGRAM (15px = 225 twips)
        $table->addRow(225);
        $table->addCell($labelWidth)->addText($this->escapeWordXmlText('PROGRAM:'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $rightPara);
        $table->addCell($valueWidth)->addText($this->escapeWordXmlText('HIGHER EDUCATION PROGRAM'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $leftPara);

        // Row 3: INDICATOR/S (15px = 225 twips)
        $table->addRow(225);
        $table->addCell($labelWidth)->addText($this->escapeWordXmlText('INDICATOR/S:'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $rightPara);
        $indCell = $table->addCell($valueWidth);
        $indRun = $indCell->addTextRun($leftPara);
        $indRun->addText($this->escapeWordXmlText('Outcome Indicator 2: '), ['name' => 'Tahoma', 'bold' => true, 'size' => 10]);
        $indRun->addText($this->escapeWordXmlText('Percentage of graduates (2 years prior) that are employed'), ['name' => 'Tahoma', 'size' => 10]);

        // Row 4: INSTRUCTIONS (75px = 1125 twips)
        $table->addRow(1125);
        $table->addCell($labelWidth)->addText($this->escapeWordXmlText('INSTRUCTIONS:'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $rightPara);
        $instCell = $table->addCell($valueWidth);

        $line1 = $instCell->addTextRun($leftPara);
        $line1->addText($this->escapeWordXmlText('In '), ['name' => 'Tahoma', 'size' => 10]);
        $line1->addText($this->escapeWordXmlText('Column 1'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10]);
        $line1->addText($this->escapeWordXmlText(', in the campus header, input the name and address of each campus. List down the degree program for each graduate.'), ['name' => 'Tahoma', 'size' => 10]);

        $line2 = $instCell->addTextRun($leftPara);
        $line2->addText($this->escapeWordXmlText('In '), ['name' => 'Tahoma', 'size' => 10]);
        $line2->addText($this->escapeWordXmlText('Column 2'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10]);
        $line2->addText($this->escapeWordXmlText(' and '), ['name' => 'Tahoma', 'size' => 10]);
        $line2->addText($this->escapeWordXmlText('Column 3'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10]);
        $line2->addText($this->escapeWordXmlText(', list down all the 1st semester FY 2023-2024 graduates per degree program and then provide the status for each graduate.'), ['name' => 'Tahoma', 'size' => 10]);

        $line3 = $instCell->addTextRun($leftPara);
        $line3->addText($this->escapeWordXmlText('In '), ['name' => 'Tahoma', 'size' => 10]);
        $line3->addText($this->escapeWordXmlText('Column 4'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10]);
        $line3->addText($this->escapeWordXmlText(', input the employment, business, or company of the graduate. For this purpose, Employment refers to any mode or form of employment regardless of status, including self-employment.'), ['name' => 'Tahoma', 'size' => 10]);

        // Row 5: REFERENCES (15px = 225 twips)
        $table->addRow(225);
        $table->addCell($labelWidth)->addText($this->escapeWordXmlText('REFERENCES:'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $rightPara);
        $table->addCell($valueWidth)->addText($this->escapeWordXmlText('Summary Sheets'), ['name' => 'Tahoma', 'size' => 10], $leftPara);

        // Row 6: MEANS OF VERIFICATION (15px = 225 twips)
        $table->addRow(225);
        $table->addCell($labelWidth)->addText($this->escapeWordXmlText('MEANS OF VERIFICATION:'), ['name' => 'Tahoma', 'bold' => true, 'size' => 10], $rightPara);
        $table->addCell($valueWidth)->addText($this->escapeWordXmlText('1. Graduate tracer study'), ['name' => 'Tahoma', 'size' => 10], $leftPara);

        // Row 7: LINK TO GOOGLE DRIVE FOLDER (15px = 225 twips, yellow highlight)
        $table->addRow(225);
        $table->addCell($labelWidth, ['bgColor' => 'FFE599'])->addText($this->escapeWordXmlText('LINK TO GOOGLE DRIVE FOLDER:'), ['name' => 'Tahoma', 'bold' => true, 'italic' => true, 'size' => 10], $rightPara);
        $table->addCell($valueWidth, ['bgColor' => 'FFE599'])->addText($this->escapeWordXmlText('(Please input your Google Drive Folder link here.)'), ['name' => 'Tahoma', 'italic' => true, 'size' => 10], $leftPara);
    }

    private function buildFilterSummaryString(array $filters): string
    {
        $parts = [];
        if (! empty($filters['graduation_year'] ?? $filters['graduationYear'] ?? null)) {
            $parts[] = 'Graduation Year: ' . ($filters['graduation_year'] ?? $filters['graduationYear']);
        }
        if (! empty($filters['college'] ?? null)) {
            $parts[] = 'College: ' . $filters['college'];
        }
        if (! empty($filters['course'] ?? $filters['department'] ?? null)) {
            $parts[] = 'Program: ' . ($filters['course'] ?? $filters['department']);
        }
        if (! empty($filters['review_status'] ?? $filters['reviewStatus'] ?? null) && strtolower((string) ($filters['review_status'] ?? $filters['reviewStatus'])) !== 'all') {
            $parts[] = 'Review Status: ' . ucfirst($filters['review_status'] ?? $filters['reviewStatus']);
        }
        if (! empty($filters['date_from'] ?? $filters['dateFrom'] ?? null)) {
            $parts[] = 'From: ' . ($filters['date_from'] ?? $filters['dateFrom']);
        }
        if (! empty($filters['date_to'] ?? $filters['dateTo'] ?? null)) {
            $parts[] = 'To: ' . ($filters['date_to'] ?? $filters['dateTo']);
        }
        if (! empty($filters['search_query'] ?? $filters['searchQuery'] ?? null)) {
            $parts[] = 'Search: "' . ($filters['search_query'] ?? $filters['searchQuery']) . '"';
        }
        if (! empty($filters['answer_filters'] ?? $filters['answerFilters'] ?? null)) {
            $afCount = count($filters['answer_filters'] ?? $filters['answerFilters']);
            $parts[] = $afCount . ' Survey Answer Filter' . ($afCount === 1 ? '' : 's');
        }

        return implode('; ', $parts);
    }

    /**
     * Legacy General Alumni Report Generator (Fallback)
     */
    private function generateLegacyAlumniReport(array $jsonData): ResponseInterface
    {
        $format = strtolower((string) ($jsonData['format'] ?? 'excel'));
        $reportType = strtolower((string) ($jsonData['reportType'] ?? 'comprehensive'));
        $includeSummary = (bool) ($jsonData['includeSummary'] ?? true);
        $includeCharts = (bool) ($jsonData['includeCharts'] ?? true);
        $includeDetails = (bool) ($jsonData['includeDetails'] ?? true);
        $includeContactInfo = (bool) ($jsonData['includeContactInfo'] ?? true);

        if (! in_array($reportType, ['comprehensive', 'master_list', 'status', 'year', 'college', 'course'], true)) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Invalid report type specified.',
            ]);
        }

        if (! $includeSummary && ! $includeCharts && ! $includeDetails) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Select at least one report content option.',
            ]);
        }

        // Load alumni data strictly scoped to the logged-in user's verified assignment
        $userScope = (new \App\Services\AssignmentScopeService())->resolveCurrentUserScope();
        if ($userScope !== null && ($userScope['valid'] ?? false) !== true) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($userScope['message'] ?? 'Forbidden.'),
            ]);
        }

        $alumniModel = new \App\Models\AlumniModel();
        $alumniData = $alumniModel->getSortedList('last_name_asc', [], $userScope);

        $reportData = $this->prepareReportData($alumniData, [
            'reportType' => $reportType,
            'includeSummary' => $includeSummary,
            'includeCharts' => $includeCharts,
            'includeDetails' => $includeDetails,
            'includeContactInfo' => $includeContactInfo,
        ]);
        $reportData['charts'] = [];

        $filename = 'alumni_report_' . date('Y-m-d');
        
        switch ($format) {
            case 'excel':
            case 'csv':
            case 'xlsx':
                $file = $this->generateExcelReport($reportData, $filename);
                $mimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
                $extension = 'xlsx';
                break;
            case 'pdf':
                $file = $this->generatePdfReport($reportData, $filename);
                $mimeType = 'application/pdf';
                $extension = 'pdf';
                break;
            case 'word':
                $file = $this->generateWordReport($reportData, $filename);
                $mimeType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
                $extension = 'docx';
                break;
            default:
                return $this->response->setStatusCode(400)->setJSON([
                    'success' => false,
                    'message' => 'Invalid format specified.',
                ]);
        }

        return $this->streamAndDeleteReportFile($file, $filename . '.' . $extension, $mimeType);
    }

    private function prepareReportData($alumniData, array $options): array
    {
        $reportType = $options['reportType'] ?? 'comprehensive';
        $normalizedRecords = array_map(function (array $alumni): array {
            $firstName = trim((string) ($alumni['FirstName'] ?? ''));
            $lastName = trim((string) ($alumni['LastName'] ?? ''));
            return [
                'name' => trim($firstName . ' ' . $lastName),
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => (string) ($alumni['Email'] ?? ''),
                'year' => (string) ($alumni['GraduationYear'] ?? 'Unknown'),
                'status' => (string) ($alumni['Status'] ?? 'Unknown'),
                'college' => (string) ($alumni['College'] ?? 'Unknown'),
                'course' => (string) ($alumni['Course'] ?? 'Unknown'),
            ];
        }, $alumniData);

        $sectionLabels = $this->getReportSectionLabels();
        $reportTitles = $this->getReportTypeLabels();
        $sectionOrder = match ($reportType) {
            'status' => ['status'],
            'year' => ['year'],
            'college' => ['college'],
            'course' => ['course'],
            'master_list' => [],
            default => ['status', 'year', 'college', 'course'],
        };

        $groupSections = [
            'status' => $this->groupRecords($normalizedRecords, 'status', 'Status'),
            'year' => $this->groupRecords($normalizedRecords, 'year', 'Graduation Year', true),
            'college' => $this->groupRecords($normalizedRecords, 'college', 'College'),
            'course' => $this->groupRecords($normalizedRecords, 'course', 'Course'),
        ];

        $summary = [];
        foreach ($groupSections as $key => $section) {
            $summary[$key] = array_map(
                static fn (array $group): array => [
                    'label' => $group['label'],
                    'count' => $group['count'],
                ],
                $section['groups']
            );
        }

        return [
            'reportType' => $reportType,
            'reportTitle' => $reportTitles[$reportType] ?? 'Alumni Report',
            'generatedDate' => date('Y-m-d H:i:s'),
            'total' => count($normalizedRecords),
            'records' => $normalizedRecords,
            'sections' => array_intersect_key($groupSections, array_flip($sectionOrder)),
            'sectionOrder' => $sectionOrder,
            'sectionLabels' => $sectionLabels,
            'summary' => $summary,
            'chartKeys' => $sectionOrder === [] ? ['status', 'year', 'college', 'course'] : $sectionOrder,
            'options' => [
                'includeSummary' => (bool) ($options['includeSummary'] ?? true),
                'includeCharts' => (bool) ($options['includeCharts'] ?? true),
                'includeDetails' => (bool) ($options['includeDetails'] ?? true),
                'includeContactInfo' => (bool) ($options['includeContactInfo'] ?? true),
            ],
        ];
    }

    private function generateExcelReport($reportData, $filename): string
    {
        $filepath = $this->createReportTempPath($filename, 'xlsx');

        $programGroups = $this->getAlumniProgramGroups([]);
        return $this->writeProgramAlumniOutcomeSpreadsheet($filepath, $programGroups);
    }

    private function generatePdfReport($reportData, $filename): string
    {
        $filepath = $this->createReportTempPath($filename, 'pdf');
        $html = $this->buildHtmlReport($reportData, 'pdf');

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        file_put_contents($filepath, $dompdf->output());
        return $filepath;
    }

    private function generateWordReport($reportData, $filename): string
    {
        $filepath = $this->createReportTempPath($filename, 'docx');

        $phpWord = new PhpWord();
        $phpWord->setDefaultFontName('Tahoma');
        $phpWord->setDefaultFontSize(10);

        $section = $phpWord->addSection([
            'orientation' => 'landscape',
            'pageSizeW' => 16838,
            'pageSizeH' => 11906,
            'marginTop' => 567,
            'marginBottom' => 567,
            'marginLeft' => 567,
            'marginRight' => 567,
        ]);

        $this->addInstitutionalOutcomeHeaderToWordSection($phpWord, $section);
        $section->addTextBreak(1);

        $programGroups = $this->getAlumniProgramGroups([]);
        $this->addProgramAlumniOutcomeTableToWordSection($phpWord, $section, $programGroups);

        $writer = IOFactory::createWriter($phpWord, 'Word2007');
        $writer->save($filepath);
        return $filepath;
    }

    private function buildHtmlReport(array $reportData, string $variant): string
    {
        $isWord = $variant === 'word';
        $html = '<!DOCTYPE html>';
        $html .= $isWord
            ? '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40">'
            : '<html>';
        $html .= '<head><meta charset="utf-8"><title>' . $this->escapeHtml($reportData['reportTitle']) . '</title><style>';
        $html .= '@page { margin: 8mm 6mm; }';
        $html .= 'body { font-family: Tahoma, Arial, Helvetica, sans-serif; font-size: 10pt; color: #000000; line-height: 1.15; }';
        $html .= '.outcome-header-table { width: 100%; border-collapse: collapse; margin-bottom: 24px; border: 1px solid #000000; font-family: Tahoma, Arial, Helvetica, sans-serif; font-size: 10pt; color: #000000; table-layout: fixed; }';
        $html .= '.outcome-header-table tr { height: 15px; }';
        $html .= '.outcome-header-table tr.row-instructions { height: 75px; }';
        $html .= '.outcome-header-table td { padding: 1px 4px; border: 1px solid #d9d9d9; vertical-align: top; line-height: 1.15; }';
        $html .= '.outcome-header-table tr.row-highlight td { background-color: #ffe599; border-top: 1px solid #000000; border-bottom: 1px solid #000000; }';
        $html .= '.outcome-header-table td.col-label { width: 23.84%; text-align: right; font-weight: bold; white-space: nowrap; border-left: 1px solid #000000; }';
        $html .= '.outcome-header-table td.col-value { width: 76.16%; text-align: left; border-right: 1px solid #000000; }';
        $html .= '.tracer-outcome-table { width: 100%; border-collapse: collapse; font-family: Tahoma, Arial, Helvetica, sans-serif; font-size: 10pt; color: #000000; }';
        $html .= '.tracer-outcome-table th, .tracer-outcome-table td { border: 1px solid #000000; padding: 1px 4px; vertical-align: middle; word-wrap: break-word; line-height: 1.15; }';
        $html .= '.tracer-outcome-table tr.tr-num { height: 15px; }';
        $html .= '.tracer-outcome-table tr.tr-title { height: 30px; }';
        $html .= '.tracer-outcome-table tr.tr-banner { height: 15px; }';
        $html .= '.tracer-outcome-table tr.tr-data { height: 15px; }';
        $html .= '.tracer-outcome-table tr.tr-sum { height: 15px; }';
        $html .= '.tracer-outcome-table th.th-num { text-align: center; font-weight: normal; background-color: #ffffff; height: 15px; padding: 1px 2px; }';
        $html .= '.tracer-outcome-table th.th-title { text-align: center; font-weight: bold; background-color: #ffffff; height: 30px; padding: 2px 4px; }';
        $html .= '.tracer-outcome-table .th-sub { font-weight: normal; font-style: italic; font-size: 10pt; }';
        $html .= '.tracer-outcome-table td.td-campus-banner { background-color: #dbe5f1; font-weight: bold; text-align: left; height: 15px; padding: 1px 4px; text-transform: uppercase; }';
        $html .= '.tracer-outcome-table td.td-prog { width: 23.84%; vertical-align: top; text-align: left; padding: 1px 4px; border-left: 1px solid #000000; border-right: 1px solid #000000; }';
        $html .= '.tracer-outcome-table td.td-seq { width: 2.67%; text-align: center; padding: 1px 1px; white-space: nowrap; }';
        $html .= '.tracer-outcome-table td.td-grad-name { width: 18.49%; text-align: left; padding: 1px 4px; }';
        $html .= '.tracer-outcome-table td.td-status { width: 15.58%; text-align: center; padding: 1px 2px; }';
        $html .= '.tracer-outcome-table td.td-emp { width: 29.19%; text-align: left; padding: 1px 4px; }';
        $html .= '.tracer-outcome-table td.td-doc-cell { width: 10.23%; text-align: left; border-color: #e5e7eb; border-right: 1px solid #000000; padding: 1px 4px; }';
        $html .= '.tracer-outcome-table td.td-yellow-top { background-color: #ffff99; font-weight: bold; text-align: center; border-bottom: none; vertical-align: bottom; padding: 1px 2px 0 2px; height: 15px; }';
        $html .= '.tracer-outcome-table td.td-yellow-bottom { background-color: #ffff99; font-weight: bold; text-align: center; border-top: none; vertical-align: top; padding: 0 2px 1px 2px; height: 15px; }';
        $html .= '.tracer-outcome-table td.td-yellow-merged { background-color: #ffff99; font-weight: bold; text-align: center; vertical-align: middle; height: 30px; padding: 1px 2px; }';
        $html .= '.tracer-outcome-table td.td-yellow-cell { background-color: #ffff99; font-weight: bold; text-align: center; height: 15px; padding: 1px 2px; }';
        $html .= '.tracer-outcome-table td.td-sum-e { width: 4.19%; }';
        $html .= '.tracer-outcome-table td.td-sum-ue { width: 4.19%; }';
        $html .= '.tracer-outcome-table td.td-sum-nt { width: 7.21%; }';
        $html .= '.tracer-outcome-table td.td-black-top { width: 29.19%; background-color: #000000; border-bottom: none; height: 15px; }';
        $html .= '.tracer-outcome-table td.td-black-bottom { width: 29.19%; background-color: #000000; border-top: none; height: 15px; }';
        $html .= '</style></head><body>';
        $html .= $this->buildInstitutionalOutcomeHeaderHtml();
        $programGroups = $this->getAlumniProgramGroups([]);
        $html .= $this->buildProgramAlumniOutcomeTableHtml($programGroups);
        $html .= '</body></html>';
        return $html;
    }

    private function groupRecords(array $records, string $field, string $title, bool $sortDesc = false): array
    {
        $groups = [];
        foreach ($records as $record) {
            $label = trim((string) ($record[$field] ?? ''));
            if ($label === '') {
                $label = 'Unknown';
            }

            if (! isset($groups[$label])) {
                $groups[$label] = [
                    'label' => $label,
                    'count' => 0,
                    'records' => [],
                ];
            }

            $groups[$label]['count']++;
            $groups[$label]['records'][] = $record;
        }

        if ($sortDesc) {
            uksort($groups, static fn ($a, $b): int => strnatcasecmp((string) $b, (string) $a));
        } else {
            uasort($groups, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcasecmp($a['label'], $b['label']));
        }

        return [
            'title' => $title,
            'groups' => array_values($groups),
        ];
    }

    private function getReportSectionLabels(): array
    {
        return [
            'status' => 'Status',
            'year' => 'Graduation Year',
            'college' => 'College',
            'course' => 'Course',
        ];
    }

    private function getReportTypeLabels(): array
    {
        return [
            'comprehensive' => 'Comprehensive Alumni Report',
            'master_list' => 'Alumni Master List',
            'status' => 'Alumni Status Report',
            'year' => 'Graduation Year Report',
            'college' => 'College Distribution Report',
            'course' => 'Course Distribution Report',
        ];
    }

    private function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    private function isStaffAuthorized(): bool
    {
        if (! session()->has('auth_user')) {
            return false;
        }

        $role = strtolower((string) (session('auth_user.role') ?? ''));
        return in_array($role, ['head_admin', 'admin'], true);
    }

    private function isCoordinatorAuthorized(): bool
    {
        if (! session()->has('auth_user')) {
            return false;
        }

        $role = strtolower((string) (session('auth_user.role') ?? ''));
        return in_array($role, ['coordinator', 'head_admin', 'admin'], true);
    }

    /**
     * Resolves the assigned college (and optional campus/department metadata) for a logged-in Coordinator.
     * Returns null for Head Admin / Admin users (unrestricted campus scope).
     *
     * @return array{campus_id: int, college: string, college_id: int, department: string, department_id: int, department_ids: list<int>, valid: bool}|null
     */
    private function resolveCoordinatorReportScope(): ?array
    {
        if (! session()->has('auth_user')) {
            return null;
        }

        $role = strtolower(trim((string) (session('auth_user.role') ?? '')));
        if ($role !== 'coordinator') {
            return null;
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $verifiedScope = $scopeService->resolveCurrentUserScope();
        if (is_array($verifiedScope) && ($verifiedScope['role'] ?? '') === 'coordinator') {
            if (($verifiedScope['valid'] ?? false) !== true) {
                return [
                    'campus_id'      => 0,
                    'college'        => '',
                    'college_id'     => 0,
                    'department'     => '',
                    'department_id'  => 0,
                    'department_ids' => [],
                    'valid'          => false,
                ];
            }

            return [
                'campus_id'      => (int) ($verifiedScope['campus_id'] ?? 0),
                'college'        => trim((string) ($verifiedScope['college_name'] ?? '')),
                'college_id'     => (int) ($verifiedScope['college_id'] ?? 0),
                'department'     => trim((string) ($verifiedScope['department_name'] ?? '')),
                'department_id'  => (int) ($verifiedScope['department_id'] ?? 0),
                'department_ids' => array_values(array_map('intval', $verifiedScope['department_ids'] ?? [])),
                'valid'          => true,
            ];
        }

        return [
            'campus_id'      => 0,
            'college'        => '',
            'college_id'     => 0,
            'department'     => '',
            'department_id'  => 0,
            'department_ids' => [],
            'valid'          => false,
        ];
    }

    /**
     * Enforces strict college-level scoping on report filters when the requester is a Coordinator.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function applyCoordinatorReportScope(array $filters): array
    {
        $scope = $this->resolveCoordinatorReportScope();
        if ($scope === null) {
            return $filters;
        }

        $filters['_coordinator_scoped'] = true;

        if (($scope['valid'] ?? false) !== true || ($scope['college'] ?? '') === '' || ($scope['college_id'] ?? 0) <= 0) {
            // Deny accidental cross-college or campus-wide fallback if coordinator assignment is invalid
            $filters['college'] = '__UNASSIGNED_COLLEGE__';
            unset($filters['course'], $filters['department']);
            return $filters;
        }

        // Always lock the college filter to the coordinator's verified assigned college
        $filters['college'] = $scope['college'];

        // Optional department sub-filter is allowed only when it belongs to the coordinator's college
        $requestedCourse = trim((string) ($filters['course'] ?? $filters['department'] ?? ''));
        if ($requestedCourse !== '') {
            $db = \Config\Database::connect();
            $deptRow = $db->table('departments')
                ->where('"College_ID"', (int) $scope['college_id'])
                ->groupStart()
                    ->where('LOWER("Department_Name")', strtolower($requestedCourse))
                    ->orWhere('LOWER("Abbreviation")', strtolower($requestedCourse))
                ->groupEnd()
                ->get()
                ->getRowArray();

            if (is_array($deptRow)) {
                $canonicalDept = trim((string) ($deptRow['Department_Name'] ?? $requestedCourse));
                $filters['course'] = $canonicalDept;
                $filters['department'] = $canonicalDept;
            } else {
                unset($filters['course'], $filters['department']);
            }
        } else {
            unset($filters['course'], $filters['department']);
        }

        return $filters;
    }

    public function surveys(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/Surveys.html');
    }

    public function surveyCreate(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/SurveyCreate.html');
    }

    public function surveyResponseDetails(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/SurveyResponseDetails.html');
    }

    public function surveyAllResponsesDetails(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/SurveyAllResponsesDetails.html');
    }

    public function surveyResponses(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/SurveyResponses.html');
    }

    public function coordinators(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/Coordinators.html');
    }

    private function getHeadAdminCampusId(): ?string
    {
        $userAccountModel = new \App\Models\UserAccountModel();
        $headAdminEmail = (string) (session('auth_user.email') ?? session('auth_user.Email') ?? '');
        if ($headAdminEmail !== '') {
            $headAdminAccount = $userAccountModel->findByEmail($headAdminEmail);
            if ($headAdminAccount !== null && isset($headAdminAccount['Campus']) && $headAdminAccount['Campus'] !== '' && $headAdminAccount['Campus'] !== null) {
                return (string) $headAdminAccount['Campus'];
            }
        }

        $sessionCampus = session('auth_user.campus') ?? session('auth_user.Campus') ?? null;
        if ($sessionCampus !== null && (string) $sessionCampus !== '') {
            return (string) $sessionCampus;
        }

        return null;
    }

    private function getHeadAdminCampusQueryValues(): array
    {
        $campusId = $this->getHeadAdminCampusId();
        if ($campusId === null || $campusId === '') {
            return [];
        }

        $campusModel = new \App\Models\CampusModel();
        $values = [];

        if (is_numeric($campusId)) {
            $values[] = (int) $campusId;
        } else {
            $campusRow = $campusModel->where('Campus', (string) $campusId)->first();
            if ($campusRow && !empty($campusRow['Campus_ID'])) {
                $values[] = (int) $campusRow['Campus_ID'];
            }
        }

        return array_values(array_unique(array_filter($values, fn ($v) => $v !== null && $v !== '')));
    }

    private static ?bool $coordinatorHasStatusColumn = null;
    private static ?bool $coordinatorHasCreatedAtColumn = null;

    private function ensureCoordinatorStatusColumn(): bool
    {
        if (self::$coordinatorHasStatusColumn !== null) {
            return self::$coordinatorHasStatusColumn;
        }

        $db = \Config\Database::connect();
        try {
            self::$coordinatorHasStatusColumn = $db->fieldExists('status', 'user_accounts');
        } catch (\Throwable $e) {
            log_message('debug', 'hasCoordinatorStatusColumn notice: {msg}', ['msg' => $e->getMessage()]);
            self::$coordinatorHasStatusColumn = false;
        }

        return self::$coordinatorHasStatusColumn;
    }

    private function hasCoordinatorCreatedAtColumn(): bool
    {
        if (self::$coordinatorHasCreatedAtColumn !== null) {
            return self::$coordinatorHasCreatedAtColumn;
        }

        $db = \Config\Database::connect();
        try {
            self::$coordinatorHasCreatedAtColumn = $db->fieldExists('created_at', 'user_accounts');
        } catch (\Throwable $e) {
            self::$coordinatorHasCreatedAtColumn = false;
        }

        return self::$coordinatorHasCreatedAtColumn;
    }

    private function normalizeCoordinatorStatusValue($raw): string
    {
        $val = strtolower(trim((string) ($raw ?? 'active')));
        if ($val === 'inactive' || $val === 'deactivated' || $val === 'disabled') {
            return 'Inactive';
        }
        return 'Active';
    }

    private function fetchCoordinatorActivitySummaryMap(array $coordinators): array
    {
        if ($coordinators === []) {
            return ['lastActivity' => [], 'lastLogin' => []];
        }

        $emails = [];
        $names = [];
        foreach ($coordinators as $c) {
            $em = strtolower(trim((string) ($c['Email'] ?? '')));
            if ($em !== '') {
                $emails[$em] = true;
            }
            $nm = strtolower(trim((string) (($c['First_Name'] ?? '') . ' ' . ($c['Last_Name'] ?? ''))));
            if ($nm !== '') {
                $names[$nm] = true;
            }
        }

        $lastActivity = [];
        $lastLogin = [];

        try {
            $db = \Config\Database::connect();
            $rows = $db->table('activities')
                ->select('user_name, action, category, details, created_at')
                ->where('LOWER(user_type)', 'coordinator')
                ->orderBy('created_at', 'DESC')
                ->limit(1500)
                ->get()
                ->getResultArray();

            foreach ($rows as $row) {
                $createdAt = (string) ($row['created_at'] ?? '');
                if ($createdAt === '') {
                    continue;
                }
                $rowEmail = '';
                $detailsRaw = $row['details'] ?? null;
                if (is_string($detailsRaw) && $detailsRaw !== '') {
                    $decoded = json_decode($detailsRaw, true);
                    if (is_array($decoded) && ! empty($decoded['email'])) {
                        $rowEmail = strtolower(trim((string) $decoded['email']));
                    }
                }
                $rowName = strtolower(trim((string) ($row['user_name'] ?? '')));
                $key = ($rowEmail !== '' && isset($emails[$rowEmail]))
                    ? $rowEmail
                    : (($rowName !== '' && isset($names[$rowName])) ? 'name:' . $rowName : '');

                if ($key === '') {
                    continue;
                }

                if (! isset($lastActivity[$key])) {
                    $lastActivity[$key] = [
                        'timestamp' => $createdAt,
                        'action'    => (string) ($row['action'] ?? ''),
                    ];
                }
                if (! isset($lastLogin[$key]) && strtolower((string) ($row['category'] ?? '')) === 'auth' && str_contains(strtolower((string) ($row['action'] ?? '')), 'log')) {
                    $lastLogin[$key] = $createdAt;
                }
            }
        } catch (\Throwable $e) {
            log_message('debug', 'fetchCoordinatorActivitySummaryMap notice: {msg}', ['msg' => $e->getMessage()]);
        }

        return ['lastActivity' => $lastActivity, 'lastLogin' => $lastLogin];
    }

    public function getCoordinators(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $hasStatusCol = $this->ensureCoordinatorStatusColumn();
        $hasCreatedAtCol = $this->hasCoordinatorCreatedAtColumn();

        $campusQueryValues = $this->getHeadAdminCampusQueryValues();
        if (empty($campusQueryValues)) {
            return $this->response->setJSON([
                'success'      => true,
                'coordinators' => [],
                'summary'      => ['total' => 0, 'active' => 0, 'inactive' => 0, 'recently_added' => 0],
                'colleges'     => [],
                'pagination'   => ['page' => 1, 'per_page' => 15, 'total' => 0, 'total_pages' => 1, 'from' => 0, 'to' => 0],
            ]);
        }

        $campusId = (int) $campusQueryValues[0];
        $campusModel = new \App\Models\CampusModel();
        $collegeModel = new \App\Models\CollegeModel();
        $userAccountModel = new \App\Models\UserAccountModel();

        // Fetch campuses to map Campus_ID to Campus name
        $campusMap = [];
        foreach ($campusModel->findAll() as $c) {
            if (isset($c['Campus_ID']) && isset($c['Campus'])) {
                $campusMap[(string) $c['Campus_ID']] = (string) $c['Campus'];
                $campusMap[(string) $c['Campus']] = (string) $c['Campus'];
            }
        }

        // Fetch campus colleges for filter & Add/Edit dropdowns
        $campusColleges = [];
        foreach ($collegeModel->findByCampusId($campusId) as $col) {
            $colName = trim((string) ($col['College_Name'] ?? ''));
            if ($colName !== '') {
                $campusColleges[] = [
                    'id'           => (int) ($col['College_ID'] ?? 0),
                    'college'      => $colName,
                    'abbreviation' => (string) ($col['Abbreviation'] ?? ''),
                ];
            }
        }
        usort($campusColleges, static fn (array $a, array $b): int => strnatcasecmp($a['college'], $b['college']));

        // Query parameters
        $search = trim((string) ($this->request->getGet('search') ?? ''));
        $collegeFilter = trim((string) ($this->request->getGet('college') ?? ''));
        $statusFilter = strtolower(trim((string) ($this->request->getGet('status') ?? '')));
        $sort = strtolower(trim((string) ($this->request->getGet('sort') ?? 'name_asc')));
        $page = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = (int) ($this->request->getGet('per_page') ?? 15);
        if ($perPage < 1 || $perPage > 15) {
            $perPage = 15;
        }

        $summaryCols = ['id', 'First_Name', 'Last_Name', 'Email', 'College', 'Campus'];
        if ($hasStatusCol) {
            $summaryCols[] = 'status';
        }
        if ($hasCreatedAtCol) {
            $summaryCols[] = 'created_at';
        }
        $summarySelect = implode(', ', $summaryCols);

        // Compute campus-wide summary counts from actual database records
        $allCampusCoords = $userAccountModel
            ->select($summarySelect)
            ->where('LOWER("Role")', 'coordinator')
            ->whereIn('Campus', $campusQueryValues)
            ->findAll();

        $summary = [
            'total'          => count($allCampusCoords),
            'active'         => 0,
            'inactive'       => 0,
            'recently_added' => 0,
        ];
        $thirtyDaysAgo = strtotime('-30 days');

        foreach ($allCampusCoords as $row) {
            $st = $this->normalizeCoordinatorStatusValue($row['status'] ?? 'Active');
            if ($st === 'Inactive') {
                $summary['inactive']++;
            } else {
                $summary['active']++;
            }
            $createdTs = ! empty($row['created_at']) ? strtotime((string) $row['created_at']) : false;
            if ($createdTs !== false && $createdTs >= $thirtyDaysAgo) {
                $summary['recently_added']++;
            }
        }

        // Build filtered query (server-side filtering, sorting, and pagination)
        $nameExtCols = $this->getUserAccountNameExtColumns();
        $listCols = ['id', 'First_Name', 'Last_Name', 'Email', 'College', 'Department', 'Campus'];
        if ($nameExtCols['middle']) {
            $listCols[] = 'Middle_Name';
        }
        if ($nameExtCols['suffix']) {
            $listCols[] = 'Suffix';
        }
        if ($hasStatusCol) {
            $listCols[] = 'status';
        }
        if ($hasCreatedAtCol) {
            $listCols[] = 'created_at';
        }
        $listSelect = implode(', ', $listCols);

        $builder = $userAccountModel->builder();
        $builder->select($listSelect)
            ->where('LOWER("Role")', 'coordinator')
            ->whereIn('Campus', $campusQueryValues);

        if ($search !== '') {
            $like = '%' . strtolower($search) . '%';
            $builder->groupStart()
                ->where('LOWER("First_Name") LIKE', $like)
                ->orWhere('LOWER("Last_Name") LIKE', $like)
                ->orWhere("LOWER(COALESCE(\"First_Name\", '') || ' ' || COALESCE(\"Last_Name\", '')) LIKE", $like)
                ->orWhere('LOWER("Email") LIKE', $like)
                ->groupEnd();
        }

        if ($collegeFilter !== '') {
            if (strtolower($collegeFilter) === '__unassigned__') {
                $builder->groupStart()
                    ->where('"College" IS NULL', null, false)
                    ->orWhere('TRIM("College")', '')
                    ->groupEnd();
            } else {
                $builder->where('LOWER(TRIM("College"))', strtolower($collegeFilter));
            }
        }

        if ($hasStatusCol) {
            if ($statusFilter === 'active') {
                $builder->groupStart()
                    ->where('status IS NULL', null, false)
                    ->orWhere('LOWER(TRIM(status))', 'active')
                    ->groupEnd();
            } elseif ($statusFilter === 'inactive') {
                $builder->where("LOWER(TRIM(COALESCE(status, ''))) IN ('inactive', 'deactivated', 'disabled')", null, false);
            }
        } elseif ($statusFilter === 'inactive') {
            // Without status column all accounts are Active
            $builder->where('1 = 0', null, false);
        }

        $totalFiltered = (int) $builder->countAllResults(false);
        $totalPages = max(1, (int) ceil($totalFiltered / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * $perPage;

        $createdOrderCol = $hasCreatedAtCol ? 'created_at' : 'id';
        switch ($sort) {
            case 'name_desc':
                $builder->orderBy('First_Name', 'DESC')->orderBy('Last_Name', 'DESC');
                break;
            case 'created_desc':
                $builder->orderBy($createdOrderCol, 'DESC')->orderBy('First_Name', 'ASC');
                break;
            case 'created_asc':
                $builder->orderBy($createdOrderCol, 'ASC')->orderBy('First_Name', 'ASC');
                break;
            case 'name_asc':
            default:
                $builder->orderBy('First_Name', 'ASC')->orderBy('Last_Name', 'ASC');
                break;
        }

        $pagedRows = $builder->limit($perPage, $offset)->get()->getResultArray();
        $activityInfo = $this->fetchCoordinatorActivitySummaryMap($pagedRows);

        $formatted = array_map(function (array $coordinator) use ($campusMap, $activityInfo): array {
            $item = $this->formatCoordinatorForResponse($coordinator, $campusMap);
            $emailKey = strtolower(trim($item['email']));
            $nameKey = 'name:' . strtolower(trim($item['firstName'] . ' ' . $item['lastName']));
            $lastAct = $activityInfo['lastActivity'][$emailKey] ?? $activityInfo['lastActivity'][$nameKey] ?? null;
            $lastLog = $activityInfo['lastLogin'][$emailKey] ?? $activityInfo['lastLogin'][$nameKey] ?? null;
            $item['lastActivity'] = is_array($lastAct) ? ($lastAct['timestamp'] ?? '') : '';
            $item['lastActivityAction'] = is_array($lastAct) ? ($lastAct['action'] ?? '') : '';
            $item['lastLogin'] = is_string($lastLog) ? $lastLog : '';
            return $item;
        }, $pagedRows);

        return $this->response->setJSON([
            'success'      => true,
            'coordinators' => $formatted,
            'summary'      => $summary,
            'colleges'     => $campusColleges,
            'pagination'   => [
                'page'        => $page,
                'per_page'    => $perPage,
                'total'       => $totalFiltered,
                'total_pages' => $totalPages,
                'from'        => $totalFiltered > 0 ? ($offset + 1) : 0,
                'to'          => min($offset + count($formatted), $totalFiltered),
            ],
        ]);
    }

    private function formatCoordinatorForResponse(array $coordinator, array $campusMap = []): array
    {
        $rawCampus = (string) ($coordinator['Campus'] ?? '');
        $campusName = $campusMap[$rawCampus] ?? $rawCampus;
        $firstName = trim((string) ($coordinator['First_Name'] ?? ''));
        $middleName = trim((string) ($coordinator['Middle_Name'] ?? $coordinator['middle_name'] ?? ''));
        $lastName = trim((string) ($coordinator['Last_Name'] ?? ''));
        $suffix = trim((string) ($coordinator['Suffix'] ?? $coordinator['suffix'] ?? ''));
        $fullName = trim(implode(' ', array_filter([$firstName, $middleName, $lastName, $suffix], static fn ($v) => $v !== '')));

        return [
            'id'         => (string) ($coordinator['Email'] ?? ''),
            'firstName'  => $firstName,
            'middleName' => $middleName,
            'lastName'   => $lastName,
            'suffix'     => $suffix,
            'fullName'   => $fullName,
            'email'      => (string) ($coordinator['Email'] ?? ''),
            'campus'     => $campusName,
            'college'    => (string) ($coordinator['College'] ?? ''),
            'status'     => $this->normalizeCoordinatorStatusValue($coordinator['status'] ?? 'Active'),
            'createdAt'  => (string) ($coordinator['created_at'] ?? ''),
        ];
    }

    /**
     * Check whether `Middle_Name` and `Suffix` columns exist on `public.user_accounts`.
     *
     * @return array{middle: bool, suffix: bool}
     */
    private function getUserAccountNameExtColumns(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $cached = ['middle' => false, 'suffix' => false];
        try {
            $db = \Config\Database::connect();
            $rows = $db->query(
                "SELECT column_name FROM information_schema.columns
                 WHERE table_schema = 'public' AND table_name = 'user_accounts'
                   AND column_name IN ('Middle_Name', 'Suffix')"
            )->getResultArray();
            foreach ($rows as $r) {
                $col = (string) ($r['column_name'] ?? '');
                if ($col === 'Middle_Name') $cached['middle'] = true;
                if ($col === 'Suffix') $cached['suffix'] = true;
            }
        } catch (\Throwable) {
            // Leave false
        }
        return $cached;
    }

    public function getCoordinatorProfile(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Unauthorized.']);
        }

        $hasStatusCol = $this->ensureCoordinatorStatusColumn();
        $hasCreatedAtCol = $this->hasCoordinatorCreatedAtColumn();
        $email = strtolower(trim((string) ($this->request->getGet('email') ?? '')));
        if ($email === '') {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Coordinator email is required.']);
        }

        $campusQueryValues = $this->getHeadAdminCampusQueryValues();
        if (empty($campusQueryValues)) {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Invalid campus assignment.']);
        }

        $nameExtCols = $this->getUserAccountNameExtColumns();
        $profileCols = ['id', 'First_Name', 'Last_Name', 'Email', 'College', 'Campus'];
        if ($nameExtCols['middle']) {
            $profileCols[] = 'Middle_Name';
        }
        if ($nameExtCols['suffix']) {
            $profileCols[] = 'Suffix';
        }
        if ($hasStatusCol) {
            $profileCols[] = 'status';
        }
        if ($hasCreatedAtCol) {
            $profileCols[] = 'created_at';
        }
        $profileSelect = implode(', ', $profileCols);

        $userAccountModel = new \App\Models\UserAccountModel();
        $coordinator = $userAccountModel
            ->select($profileSelect)
            ->where('LOWER("Email")', $email)
            ->where('LOWER("Role")', 'coordinator')
            ->whereIn('Campus', $campusQueryValues)
            ->first();

        if (! is_array($coordinator)) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => 'Coordinator not found in your campus.']);
        }

        $campusMap = [];
        foreach ((new \App\Models\CampusModel())->findAll() as $c) {
            if (isset($c['Campus_ID']) && isset($c['Campus'])) {
                $campusMap[(string) $c['Campus_ID']] = (string) $c['Campus'];
            }
        }

        $profile = $this->formatCoordinatorForResponse($coordinator, $campusMap);

        // Enrich with personal info from public.staffs if a matching email record exists
        try {
            $db = \Config\Database::connect();
            $staffRow = $db->table('staffs')
                ->where('LOWER("Email")', $email)
                ->get(1)
                ->getRowArray();
            if (is_array($staffRow)) {
                if ($profile['middleName'] === '' && ! empty($staffRow['Middle_Name'])) {
                    $profile['middleName'] = trim((string) $staffRow['Middle_Name']);
                }
                if ($profile['suffix'] === '' && ! empty($staffRow['Suffix'])) {
                    $profile['suffix'] = trim((string) $staffRow['Suffix']);
                }
                $profile['contactNumber'] = trim((string) ($staffRow['Contact_Number'] ?? ''));
                $profile['position'] = trim((string) ($staffRow['Position'] ?? ''));
                $profile['fullName'] = trim(implode(' ', array_filter([
                    $profile['firstName'],
                    $profile['middleName'],
                    $profile['lastName'],
                    $profile['suffix'],
                ], static fn ($v) => $v !== '')));
            }
        } catch (\Throwable) {
            // Non-blocking enrichment
        }

        $fullNameLower = strtolower($profile['fullName']);
        $recentActivities = [];
        $lastLogin = '';

        try {
            $db = \Config\Database::connect();
            $rows = $db->table('activities')
                ->select('action, category, details, created_at, user_name')
                ->where('LOWER(user_type)', 'coordinator')
                ->orderBy('created_at', 'DESC')
                ->limit(400)
                ->get()
                ->getResultArray();

            foreach ($rows as $r) {
                $matched = false;
                $detailsRaw = $r['details'] ?? null;
                if (is_string($detailsRaw) && $detailsRaw !== '') {
                    $decoded = json_decode($detailsRaw, true);
                    if (is_array($decoded) && ! empty($decoded['email']) && strtolower(trim((string) $decoded['email'])) === $email) {
                        $matched = true;
                    }
                }
                if (! $matched && $fullNameLower !== '' && strtolower(trim((string) ($r['user_name'] ?? ''))) === $fullNameLower) {
                    $matched = true;
                }
                if (! $matched) {
                    continue;
                }

                $createdAt = (string) ($r['created_at'] ?? '');
                if ($lastLogin === '' && strtolower((string) ($r['category'] ?? '')) === 'auth' && str_contains(strtolower((string) ($r['action'] ?? '')), 'log')) {
                    $lastLogin = $createdAt;
                }

                if (count($recentActivities) < 10) {
                    $recentActivities[] = [
                        'action'    => (string) ($r['action'] ?? ''),
                        'category'  => (string) ($r['category'] ?? 'general'),
                        'createdAt' => $createdAt,
                    ];
                }
            }
        } catch (\Throwable $e) {
            log_message('debug', 'getCoordinatorProfile activity lookup failed: {msg}', ['msg' => $e->getMessage()]);
        }

        $profile['lastLogin'] = $lastLogin;
        $profile['lastActivity'] = $recentActivities[0]['createdAt'] ?? '';
        $profile['recentActivities'] = $recentActivities;

        return $this->response->setJSON([
            'success' => true,
            'profile' => $profile,
        ]);
    }

    public function createCoordinator(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $hasStatusCol = $this->ensureCoordinatorStatusColumn();

        $input = $this->request->getJSON(true);
        if (! is_array($input)) {
            $input = $this->request->getPost();
        }

        $firstName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($input['firstName'] ?? ''));
        $middleName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($input['middleName'] ?? ''));
        $lastName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($input['lastName'] ?? ''));
        $suffix = \App\Services\TextStandardizer::formatSuffix((string) ($input['suffix'] ?? '')) ?? '';
        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $password = (string) ($input['password'] ?? '');
        $collegeInput = trim((string) ($input['college'] ?? $input['college_id'] ?? ''));
        $status = $this->normalizeCoordinatorStatusValue($input['status'] ?? 'Active');

        // Validate required fields (college-based assignment only; department is not required)
        if ($firstName === '' || $lastName === '' || $email === '' || $password === '') {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Missing required fields.',
            ]);
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Please enter a valid email address.',
            ]);
        }

        $pwdError = \App\Models\UserAccountModel::validatePasswordStrength($password);
        if ($pwdError !== null) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => $pwdError,
            ]);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Your account does not have a valid campus assignment.',
            ]);
        }

        $headAdminCampusId = (int) ($scope['campus_id'] ?? 0);
        $assignedCollegeName = null;
        $assignedCollegeId = null;
        if ($collegeInput !== '') {
            $collegeModel = new \App\Models\CollegeModel();
            $collegeBuilder = $collegeModel->where('Campus_ID', $headAdminCampusId);
            if (ctype_digit($collegeInput) && (int) $collegeInput > 0) {
                $collegeBuilder->where('College_ID', (int) $collegeInput);
            } else {
                $collegeBuilder->where('LOWER("College_Name")', strtolower($collegeInput));
            }
            $collegeRow = $collegeBuilder->first();

            if (! is_array($collegeRow)) {
                \App\Models\Activity_Model::recordSecurity(
                    'Blocked Cross-Campus Coordinator Creation',
                    'coordinators',
                    "Attempted to assign coordinator {$email} to college '{$collegeInput}' outside assigned campus.",
                    ['campus_id' => $headAdminCampusId],
                    $this->request
                );
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Selected college does not belong to your assigned campus.',
                ]);
            }
            $assignedCollegeName = (string) $collegeRow['College_Name'];
            $assignedCollegeId = (int) ($collegeRow['College_ID'] ?? 0) ?: null;
        }

        $userAccountModel = new \App\Models\UserAccountModel();

        // Check if email already exists
        $existingUser = $userAccountModel->findByEmail($email);
        if ($existingUser !== null) {
            return $this->response->setStatusCode(409)->setJSON([
                'success' => false,
                'message' => 'An account with this email already exists.',
            ]);
        }

        // Prepare coordinator data (College is optional when no college exists yet; Department remains NULL; password hashed before insert)
        $coordinatorData = [
            'Email'                => $email,
            'First_Name'           => $firstName,
            'Last_Name'            => $lastName,
            'Password'             => password_hash($password, PASSWORD_DEFAULT),
            'Role'                 => 'coordinator',
            'Campus'               => $headAdminCampusId,
            'Department'           => null,
            'College'              => $assignedCollegeName,
            'must_change_password' => true,
        ];
        $nameExtCols = $this->getUserAccountNameExtColumns();
        if ($nameExtCols['middle']) {
            $coordinatorData['Middle_Name'] = $middleName !== '' ? $middleName : null;
        }
        if ($nameExtCols['suffix']) {
            $coordinatorData['Suffix'] = $suffix !== '' ? $suffix : null;
        }
        if ($hasStatusCol) {
            $coordinatorData['status'] = $status;
        }

        try {
            $userAccountModel->insert($coordinatorData);

            // Sync coordinator record into public.staffs
            $staffExtra = ['college_id' => $assignedCollegeId];
            if (array_key_exists('contactNumber', $input) || array_key_exists('contact_number', $input)) {
                $staffExtra['contact_number'] = trim((string) ($input['contactNumber'] ?? $input['contact_number'] ?? ''));
            }
            if (array_key_exists('position', $input) && trim((string) $input['position']) !== '') {
                $staffExtra['position'] = trim((string) $input['position']);
            }
            (new \App\Services\StaffSyncService())->syncFromUserAccount(
                array_merge($coordinatorData, [
                    'Middle_Name' => $middleName !== '' ? $middleName : null,
                    'Suffix'      => $suffix !== '' ? $suffix : null,
                    'status'      => $status,
                ]),
                null,
                $staffExtra
            );

            // Sync new coordinator account to Supabase Auth with app_metadata role=coordinator
            (new \App\Services\SupabaseAuthService())->syncLocalUserToSupabase($coordinatorData, $password);

            (new \App\Models\Activity_Model())->logActivity(
                session('auth_user'),
                'Created coordinator account: ' . $firstName . ' ' . $lastName,
                'coordinators',
                [
                    'affected_record_id' => $email,
                    'coordinator_email'  => $email,
                    'college'            => $assignedCollegeName ?? 'Unassigned',
                    'campus_id'          => $headAdminCampusId,
                    'account_status'     => $status,
                    'status'             => 'success',
                ],
                'staff',
                (string) $this->request->getIPAddress(),
                (string) $this->request->getUserAgent()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => $assignedCollegeName !== null
                    ? 'Coordinator created successfully.'
                    : 'Coordinator created successfully. You can assign a college later once colleges are added.',
            ]);
        } catch (\Exception $e) {
            log_message('error', 'StaffController::createCoordinator failed: {msg}', ['msg' => $e->getMessage()]);
            \App\Models\Activity_Model::record(
                'Created Coordinator Account',
                'coordinators',
                "Failed to create coordinator account for {$email}.",
                [
                    'affected_record_id' => $email,
                    'campus_id'          => $headAdminCampusId,
                    'error_message'      => $e->getMessage(),
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to create coordinator account right now. Please try again.',
            ]);
        }
    }

    public function updateCoordinator(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Unauthorized.']);
        }

        $hasStatusCol = $this->ensureCoordinatorStatusColumn();

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Your account does not have a valid campus assignment.']);
        }

        $headAdminCampusId = (int) ($scope['campus_id'] ?? 0);
        $input = $this->request->getJSON(true);
        if (! is_array($input)) {
            $input = $this->request->getPost();
        }

        $originalEmail = strtolower(trim((string) ($input['originalEmail'] ?? $input['email'] ?? '')));
        $firstName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($input['firstName'] ?? ''));
        $middleName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($input['middleName'] ?? ''));
        $lastName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($input['lastName'] ?? ''));
        $suffix = \App\Services\TextStandardizer::formatSuffix((string) ($input['suffix'] ?? '')) ?? '';
        $collegeInput = trim((string) ($input['college'] ?? $input['college_id'] ?? ''));
        $status = $this->normalizeCoordinatorStatusValue($input['status'] ?? 'Active');

        if ($originalEmail === '' || $firstName === '' || $lastName === '') {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'First name and last name are required.']);
        }

        $assignedCollegeName = null;
        $assignedCollegeId = null;
        if ($collegeInput !== '') {
            $collegeModel = new \App\Models\CollegeModel();
            $collegeBuilder = $collegeModel->where('Campus_ID', $headAdminCampusId);
            if (ctype_digit($collegeInput) && (int) $collegeInput > 0) {
                $collegeBuilder->where('College_ID', (int) $collegeInput);
            } else {
                $collegeBuilder->where('LOWER("College_Name")', strtolower($collegeInput));
            }
            $collegeRow = $collegeBuilder->first();

            if (! is_array($collegeRow)) {
                \App\Models\Activity_Model::recordSecurity(
                    'Blocked Cross-Campus Coordinator Update',
                    'coordinators',
                    "Attempted to update coordinator {$originalEmail} to college '{$collegeInput}' outside assigned campus.",
                    ['affected_record_id' => $originalEmail, 'campus_id' => $headAdminCampusId],
                    $this->request
                );
                return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Selected college does not belong to your assigned campus.']);
            }
            $assignedCollegeName = (string) $collegeRow['College_Name'];
            $assignedCollegeId = (int) ($collegeRow['College_ID'] ?? 0) ?: null;
        }

        $userAccountModel = new \App\Models\UserAccountModel();
        $existing = $userAccountModel
            ->where('LOWER("Email")', $originalEmail)
            ->where('LOWER("Role")', 'coordinator')
            ->where('Campus', $headAdminCampusId)
            ->first();

        if (! is_array($existing)) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => 'Coordinator account not found in your campus.']);
        }

        try {
            $updatePayload = [
                'First_Name' => $firstName,
                'Last_Name'  => $lastName,
                'College'    => $assignedCollegeName,
                'Department' => null,
            ];
            $nameExtCols = $this->getUserAccountNameExtColumns();
            if ($nameExtCols['middle']) {
                $updatePayload['Middle_Name'] = $middleName !== '' ? $middleName : null;
            }
            if ($nameExtCols['suffix']) {
                $updatePayload['Suffix'] = $suffix !== '' ? $suffix : null;
            }
            if ($hasStatusCol) {
                $updatePayload['status'] = $status;
            }
            $userAccountModel
                ->where('LOWER("Email")', $originalEmail)
                ->set($updatePayload)
                ->update();

            // Keep public.staffs synchronized with updated coordinator profile & college assignment
            $staffExtra = ['college_id' => $assignedCollegeId];
            if (array_key_exists('contactNumber', $input) || array_key_exists('contact_number', $input)) {
                $staffExtra['contact_number'] = trim((string) ($input['contactNumber'] ?? $input['contact_number'] ?? ''));
            }
            if (array_key_exists('position', $input) && trim((string) $input['position']) !== '') {
                $staffExtra['position'] = trim((string) $input['position']);
            }
            (new \App\Services\StaffSyncService())->syncFromUserAccount(
                array_merge($existing, $updatePayload, [
                    'Email'       => $originalEmail,
                    'Middle_Name' => $middleName !== '' ? $middleName : null,
                    'Suffix'      => $suffix !== '' ? $suffix : null,
                    'status'      => $status,
                ]),
                $originalEmail,
                $staffExtra
            );

            if ($hasStatusCol) {
                $previousStatus = strtolower(trim((string) ($existing['status'] ?? 'active')));
                $newStatusLower = strtolower(trim($status));
                if ($newStatusLower !== $previousStatus) {
                    $shouldBan = in_array($newStatusLower, ['inactive', 'locked', 'suspended'], true);
                    $supabaseAuth = new \App\Services\SupabaseAuthService();
                    $supabaseAuth->adminSetUserBanStatus($originalEmail, $shouldBan);
                    if ($shouldBan) {
                        $supabaseAuth->revokeLocalSessionsForEmail($originalEmail);
                    }
                }
            }

            $coordDiff = \App\Models\Activity_Model::buildDiff(
                $existing,
                $updatePayload,
                ['First_Name', 'Middle_Name', 'Last_Name', 'Suffix', 'College', 'status']
            );
            (new \App\Models\Activity_Model())->logActivity(
                session('auth_user'),
                'Updated coordinator account: ' . $firstName . ' ' . $lastName,
                'coordinators',
                [
                    'affected_record_id' => $originalEmail,
                    'coordinator_email'  => $originalEmail,
                    'college'            => $assignedCollegeName ?? 'Unassigned',
                    'campus_id'          => $headAdminCampusId,
                    'account_status'     => $status,
                    'before'             => $coordDiff['before'],
                    'after'              => $coordDiff['after'],
                    'status'             => 'success',
                ],
                'staff',
                (string) $this->request->getIPAddress(),
                (string) $this->request->getUserAgent()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Coordinator updated successfully.',
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'StaffController::updateCoordinator failed: {msg}', ['msg' => $e->getMessage()]);
            \App\Models\Activity_Model::record(
                'Updated Coordinator Account',
                'coordinators',
                "Failed to update coordinator account {$originalEmail}.",
                [
                    'affected_record_id' => $originalEmail,
                    'campus_id'          => $headAdminCampusId,
                    'error_message'      => $e->getMessage(),
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON(['success' => false, 'message' => 'Unable to update coordinator right now.']);
        }
    }

    public function toggleCoordinatorStatus(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false, 'message' => 'Unauthorized.']);
        }

        $hasStatusCol = $this->ensureCoordinatorStatusColumn();

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON(['success' => false, 'message' => 'Your account does not have a valid campus assignment.']);
        }

        $headAdminCampusId = (int) ($scope['campus_id'] ?? 0);
        $input = $this->request->getJSON(true);
        if (! is_array($input)) {
            $input = $this->request->getPost();
        }

        $email = strtolower(trim((string) ($input['email'] ?? '')));
        $targetStatus = $this->normalizeCoordinatorStatusValue($input['status'] ?? 'Active');

        if ($email === '') {
            return $this->response->setStatusCode(422)->setJSON(['success' => false, 'message' => 'Coordinator email is required.']);
        }

        $userAccountModel = new \App\Models\UserAccountModel();
        $existing = $userAccountModel
            ->where('LOWER("Email")', $email)
            ->where('LOWER("Role")', 'coordinator')
            ->where('Campus', $headAdminCampusId)
            ->first();

        if (! is_array($existing)) {
            return $this->response->setStatusCode(404)->setJSON(['success' => false, 'message' => 'Coordinator account not found in your campus.']);
        }

        if (! $this->ensureCoordinatorStatusColumn()) {
            return $this->response->setStatusCode(503)->setJSON([
                'success' => false,
                'message' => 'Account status column is not yet configured in the database. Please run the status migration.',
            ]);
        }

        try {
            $userAccountModel
                ->where('LOWER("Email")', $email)
                ->set(['status' => $targetStatus])
                ->update();

            (new \App\Services\StaffSyncService())->syncStatusByEmail($email, $targetStatus);

            $supabaseAuth = new \App\Services\SupabaseAuthService();
            $isInactive = strtolower($targetStatus) !== 'active';
            $supabaseAuth->adminSetUserBanStatus($email, $isInactive);
            if ($isInactive) {
                $supabaseAuth->revokeLocalSessionsForEmail($email);
            }

            $fullName = trim((string) (($existing['First_Name'] ?? '') . ' ' . ($existing['Last_Name'] ?? '')));
            $verb = $targetStatus === 'Active' ? 'Activated' : 'Deactivated';

            (new \App\Models\Activity_Model())->logActivity(
                session('auth_user'),
                "{$verb} coordinator account: {$fullName}",
                'coordinators',
                [
                    'affected_record_id' => $email,
                    'coordinator_email'  => $email,
                    'campus_id'          => $headAdminCampusId,
                    'before'             => ['status' => (string) ($existing['status'] ?? 'Active')],
                    'after'              => ['status' => $targetStatus],
                    'account_status'     => $targetStatus,
                    'status'             => 'success',
                ],
                'staff',
                (string) $this->request->getIPAddress(),
                (string) $this->request->getUserAgent()
            );

            return $this->response->setJSON([
                'success' => true,
                'status'  => $targetStatus,
                'message' => "Coordinator account {$verb}.",
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'StaffController::toggleCoordinatorStatus failed: {msg}', ['msg' => $e->getMessage()]);
            \App\Models\Activity_Model::record(
                'Updated Coordinator Status',
                'coordinators',
                "Failed to change status of coordinator {$email} to {$targetStatus}.",
                [
                    'affected_record_id' => $email,
                    'campus_id'          => $headAdminCampusId,
                    'error_message'      => $e->getMessage(),
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON(['success' => false, 'message' => 'Unable to update coordinator status right now.']);
        }
    }

    public function deleteCoordinator(): ResponseInterface
    {
        $service = new \App\Services\HighRiskDeleteService();
        $auth = $service->requireHeadAdmin();
        if (! $auth['ok']) {
            return $this->response->setStatusCode((int) $auth['status'])->setJSON([
                'success' => false,
                'message' => $auth['message'],
            ]);
        }

        $campusId = (int) $auth['campusId'];
        $input = $this->request->getJSON(true);
        if (! is_array($input)) {
            $input = $this->request->getPost();
        }

        $email = strtolower(trim((string) ($input['email'] ?? $input['recordId'] ?? '')));
        $verificationToken = (string) ($input['verificationToken'] ?? '');
        $confirmationText = (string) ($input['confirmationText'] ?? '');

        if ($email === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Coordinator email is required.',
            ]);
        }

        $userAccountModel = new \App\Models\UserAccountModel();
        $coordinator = $userAccountModel
            ->where('LOWER("Email")', $email)
            ->where('LOWER("Role")', 'coordinator')
            ->where('Campus', $campusId)
            ->first();

        if (! is_array($coordinator)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Coordinator not found in your campus.',
            ]);
        }

        $coordName = trim((string) (($coordinator['First_Name'] ?? '') . ' ' . ($coordinator['Last_Name'] ?? ''))) ?: $email;

        $check = $service->validateFinalConfirmation($auth['user'], $verificationToken, $confirmationText, 'coordinator', $email);
        if (! $check['ok']) {
            return $this->response->setStatusCode((int) $check['status'])->setJSON([
                'success' => false,
                'message' => $check['message'],
            ]);
        }

        $db = \Config\Database::connect();
        $db->transBegin();
        try {
            $db->table('user_accounts')
                ->where('LOWER("Email")', $email)
                ->where('Campus', $campusId)
                ->delete();

            (new \App\Services\StaffSyncService())->removeOrDeactivateByEmail($email);

            if ($db->transStatus() === false) {
                $db->transRollback();
                throw new \RuntimeException('Failed to delete coordinator account.');
            }
            $db->transCommit();

            // Revoke active sessions and remove account from Supabase Auth
            (new \App\Services\SupabaseAuthService())->adminDeleteUserByEmail($email);

            $service->logAttempt(
                $auth['user'],
                'coordinator',
                $email,
                $coordName,
                'confirmed_and_deleted',
                "Deleted coordinator account {$coordName} ({$email}).",
                $this->request
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => "Coordinator {$coordName} has been deleted.",
            ]);
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', 'StaffController::deleteCoordinator failed: {msg}', ['msg' => $e->getMessage()]);
            $service->logAttempt(
                $auth['user'],
                'coordinator',
                $email,
                $coordName,
                'failed',
                'Unable to delete coordinator due to a database error.',
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to delete coordinator due to a database error.',
            ]);
        }
    }

    public function getAssignableAccounts(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $campusQueryValues = $this->getHeadAdminCampusQueryValues();
        if (empty($campusQueryValues)) {
            return $this->response->setJSON([
                'success' => true,
                'accounts' => [],
            ]);
        }

        $userAccountModel = new \App\Models\UserAccountModel();

        // Only show coordinator accounts that have the same campus id as the head admin.
        // Do not show alumni, head admin, or developer accounts.
        $accounts = $userAccountModel
            ->whereIn('Role', ['coordinator', 'Coordinator'])
            ->whereIn('Campus', $campusQueryValues)
            ->orderBy('First_Name', 'ASC')
            ->findAll();

        $formattedAccounts = array_map(function (array $account): array {
            $firstName = trim((string) ($account['First_Name'] ?? ''));
            $lastName = trim((string) ($account['Last_Name'] ?? ''));
            $fullName = trim($firstName . ' ' . $lastName);
            if ($fullName === '') {
                $fullName = (string) ($account['Email'] ?? '');
            }

            return [
                'email' => (string) ($account['Email'] ?? ''),
                'firstName' => $firstName,
                'lastName' => $lastName,
                'fullName' => $fullName,
                'role' => (string) ($account['Role'] ?? 'coordinator'),
                'college' => (string) ($account['College'] ?? ''),
                'department' => (string) ($account['Department'] ?? ''),
                'campus' => (string) ($account['Campus'] ?? ''),
            ];
        }, $accounts);

        return $this->response->setJSON([
            'success' => true,
            'accounts' => $formattedAccounts,
        ]);
    }

    public function assignCoordinator(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $input = $this->request->getJSON(true);
        if (! is_array($input)) {
            $input = $this->request->getPost();
        }

        $email = trim((string) ($input['email'] ?? ''));
        $college = trim((string) ($input['college'] ?? $input['college_id'] ?? ''));

        if ($email === '') {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Email is required.',
            ]);
        }

        if ($college === '') {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Please select a college.',
            ]);
        }

        $userAccountModel = new \App\Models\UserAccountModel();
        $user = $userAccountModel->findByEmail($email);

        if ($user === null) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Account not found for email: ' . $email,
            ]);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Your account does not have a valid campus assignment.',
            ]);
        }

        $headAdminCampusId = (int) $scope['campus_id'];

        // Block privilege escalation / cross-campus account hijacking
        helper('role');
        $targetRole = normalize_role((string) ($user['Role'] ?? ''));
        if ($targetRole !== 'coordinator') {
            \App\Models\Activity_Model::recordSecurity(
                'Blocked Non-Coordinator Role Reassignment',
                'coordinators',
                "Attempted to assign non-coordinator account ({$email}, role={$targetRole}) as coordinator.",
                ['affected_record_id' => strtolower($email), 'campus_id' => $headAdminCampusId],
                $this->request
            );
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden. Only existing coordinator accounts within your campus can be reassigned here.',
            ]);
        }
        $targetCampusId = (int) ($user['Campus'] ?? 0);
        if ($targetCampusId <= 0 || $targetCampusId !== $headAdminCampusId) {
            \App\Models\Activity_Model::recordSecurity(
                'Blocked Cross-Campus Coordinator Assignment',
                'coordinators',
                "Attempted to assign coordinator account ({$email}) belonging to another campus.",
                ['affected_record_id' => strtolower($email), 'campus_id' => $headAdminCampusId],
                $this->request
            );
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden. Cannot assign an account belonging to another campus.',
            ]);
        }

        // Verify the selected college belongs to the Head Admin's campus
        $collegeModel = new \App\Models\CollegeModel();
        $collegeBuilder = $collegeModel->where('Campus_ID', $headAdminCampusId);
        if (ctype_digit($college) && (int) $college > 0) {
            $collegeBuilder->where('College_ID', (int) $college);
        } else {
            $collegeBuilder->where('LOWER("College_Name")', strtolower($college));
        }
        $collegeRow = $collegeBuilder->first();
        if (! is_array($collegeRow)) {
            \App\Models\Activity_Model::recordSecurity(
                'Blocked Cross-Campus College Assignment',
                'coordinators',
                "Attempted to assign coordinator ({$email}) to college '{$college}' outside assigned campus.",
                ['affected_record_id' => strtolower($email), 'campus_id' => $headAdminCampusId],
                $this->request
            );
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Selected college does not belong to your assigned campus.',
            ]);
        }

        $updateData = [
            'Role' => 'coordinator',
            'Campus' => $headAdminCampusId,
            'College' => (string) $collegeRow['College_Name'],
            'Department' => null,
        ];

        try {
            $userAccountModel
                ->where('LOWER("Email")', strtolower($email))
                ->set($updateData)
                ->update();

            $updatedUser = array_merge($user, $updateData);
            (new \App\Services\StaffSyncService())->syncFromUserAccount(
                $updatedUser,
                strtolower($email),
                ['college_id' => (int) ($collegeRow['College_ID'] ?? 0) ?: null]
            );
            (new \App\Services\SupabaseAuthService())->syncLocalUserToSupabase($updatedUser);

            (new \App\Models\Activity_Model())->logActivity(
                session('auth_user'),
                'Assigned coordinator to college: ' . (string) $collegeRow['College_Name'],
                'coordinators',
                [
                    'affected_record_id' => strtolower($email),
                    'coordinator_email'  => strtolower($email),
                    'campus_id'          => $headAdminCampusId,
                    'college_id'         => (int) ($collegeRow['College_ID'] ?? 0),
                    'college'            => (string) $collegeRow['College_Name'],
                    'before'             => ['College' => (string) ($user['College'] ?? 'Unassigned')],
                    'after'              => ['College' => (string) $collegeRow['College_Name']],
                    'status'             => 'success',
                ],
                'staff',
                (string) $this->request->getIPAddress(),
                (string) $this->request->getUserAgent()
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Coordinator assigned successfully.',
            ]);
        } catch (\Exception $e) {
            log_message('error', 'StaffController::assignCoordinator failed: {msg}', ['msg' => $e->getMessage()]);
            \App\Models\Activity_Model::record(
                'Assigned Coordinator',
                'coordinators',
                "Failed to assign coordinator {$email} to college.",
                [
                    'affected_record_id' => strtolower($email),
                    'campus_id'          => $headAdminCampusId,
                    'error_message'      => $e->getMessage(),
                    'status'             => 'failed',
                ],
                $this->request
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to assign coordinator right now. Please try again.',
            ]);
        }
    }

    public function colleges(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/Colleges.html');
    }

    public function getCollegesData(): ResponseInterface
    {
        if (! $this->isStaffAuthorized() && ! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($scope['message'] ?? 'Forbidden.'),
            ]);
        }

        $collegeModel = new \App\Models\CollegeModel();
        $campusModel = new \App\Models\CampusModel();
        
        // Resolve verified campus ID from AssignmentScopeService
        $campusId = $scopeService->isOrgScoped($scope) ? (int) ($scope['campus_id'] ?? 0) : (int) ($this->getHeadAdminCampusId() ?? 0);
        
        if ($campusId <= 0) {
            return $this->response->setJSON([
                'success' => true,
                'colleges' => [],
            ]);
        }
        
        $campus = $campusModel->where('Campus_ID', $campusId)->first();
        $headAdminCampus = $campus['Campus'] ?? '';
        
        // Coordinators see only their assigned college; Head Admins see all colleges in their assigned campus
        $collegeQuery = $collegeModel->where('Campus_ID', $campusId);
        if ($scope !== null && ($scope['role'] ?? '') === 'coordinator') {
            $collegeQuery->where('College_ID', (int) ($scope['college_id'] ?? 0));
        }
        $colleges = $collegeQuery->findAll();
        if ($colleges === []) {
            return $this->response->setJSON([
                'success' => true,
                'colleges' => [],
            ]);
        }

        $collegeIds = array_values(array_unique(array_map(
            static fn (array $row): int => (int) ($row['College_ID'] ?? 0),
            $colleges
        )));

        $db = \Config\Database::connect();

        // 1. Batch-load staff coordinators for all colleges on this campus
        $staffCoordinatorsByCollegeId = [];
        if ($collegeIds !== []) {
            $staffRows = $db->table('staffs')
                ->where('Campus_ID', (int) $campusId)
                ->whereIn('College_ID', $collegeIds)
                ->where('Role', 'Coordinator')
                ->get()
                ->getResultArray();

            foreach ($staffRows as $staffRow) {
                $cid = (int) ($staffRow['College_ID'] ?? 0);
                $staffCoordinatorsByCollegeId[$cid][] = $staffRow;
            }
        }

        // 2. Batch-load coordinator user_accounts for this campus once
        $allAccountCoordinators = $this->getCampusCoordinatorAccounts((string) $campusId, (string) $headAdminCampus);
        $accountCoordinatorsByCollege = [];
        foreach ($allAccountCoordinators as $coordinator) {
            $normCollege = $this->normalizeCollegeName((string) ($coordinator['College'] ?? ''));
            if ($normCollege !== '') {
                $accountCoordinatorsByCollege[$normCollege][] = $coordinator;
            }
        }

        // 3. Batch-load departments per college (list + counts)
        $deptCountsByCollegeId = [];
        $departmentsByCollegeId = [];
        if ($collegeIds !== []) {
            $deptRows = $db->table('departments')
                ->select('"Department_ID", "College_ID", "Department_Name"')
                ->where('Campus_ID', (int) $campusId)
                ->whereIn('College_ID', $collegeIds)
                ->orderBy('"Department_Name"', 'ASC')
                ->get()
                ->getResultArray();

            foreach ($deptRows as $dRow) {
                $cid = (int) ($dRow['College_ID'] ?? 0);
                $deptCountsByCollegeId[$cid] = ($deptCountsByCollegeId[$cid] ?? 0) + 1;
                $departmentsByCollegeId[$cid][] = [
                    'id'   => (int) ($dRow['Department_ID'] ?? 0),
                    'name' => trim((string) ($dRow['Department_Name'] ?? '')),
                ];
            }
        }

        // 4. Batch-load alumni counts per college
        $alumniCountsByCollegeId = [];
        $activeCountsByCollegeId = [];
        if ($collegeIds !== []) {
            try {
                $alumniCountRows = $db->table('alumni')
                    ->select('"College_ID", COUNT(*) AS alumni_count')
                    ->select("SUM(CASE WHEN LOWER(\"Status\"::text) = 'active' THEN 1 ELSE 0 END) AS active_count", false)
                    ->whereIn('College_ID', $collegeIds)
                    ->groupBy('College_ID')
                    ->get()
                    ->getResultArray();

                foreach ($alumniCountRows as $acRow) {
                    $cid = (int) ($acRow['College_ID'] ?? 0);
                    $alumniCountsByCollegeId[$cid] = (int) ($acRow['alumni_count'] ?? 0);
                    $activeCountsByCollegeId[$cid] = (int) ($acRow['active_count'] ?? 0);
                }
            } catch (\Throwable $e) {
                log_message('error', 'Error batch-counting alumni per college: ' . $e->getMessage());
            }
        }

        $collegeData = [];
        foreach ($colleges as $collegeRow) {
            $collegeName = (string) $collegeRow['College_Name'];
            $collegeId = (int) $collegeRow['College_ID'];
            $normCollege = $this->normalizeCollegeName($collegeName);

            $staffCoordinators = $staffCoordinatorsByCollegeId[$collegeId] ?? [];
            $accountCoordinators = $accountCoordinatorsByCollege[$normCollege] ?? [];
            $collegeCoordinators = $this->mergeCoordinatorRows($staffCoordinators, $accountCoordinators);

            $totalAlumni = $alumniCountsByCollegeId[$collegeId] ?? 0;
            $activeAlumni = $activeCountsByCollegeId[$collegeId] ?? 0;
            $totalDepartments = $deptCountsByCollegeId[$collegeId] ?? 0;

            $collegeData[] = [
                'college_id' => $collegeRow['College_ID'],
                'college' => $collegeName,
                'abbreviation' => (string) ($collegeRow['Abbreviation'] ?? ''),
                'totalCourses' => $totalDepartments,
                'totalDepartments' => $totalDepartments,
                'totalAlumni' => $totalAlumni,
                'activeAlumni' => $activeAlumni,
                'departments' => $departmentsByCollegeId[$collegeId] ?? [],
                'coordinators' => $collegeCoordinators,
            ];
        }

        return $this->response->setJSON([
            'success' => true,
            'colleges' => $collegeData,
        ]);
    }

    /**
     * Load all coordinator user_accounts for a campus in a single query.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getCampusCoordinatorAccounts(string $campusId, string $campusName): array
    {
        $campusValues = [];
        if (is_numeric($campusId)) {
            $campusValues[] = (int) $campusId;
        } elseif ($campusName !== '') {
            $campusModel = new \App\Models\CampusModel();
            $campusRow = $campusModel->where('Campus', $campusName)->first();
            if ($campusRow && !empty($campusRow['Campus_ID'])) {
                $campusValues[] = (int) $campusRow['Campus_ID'];
            }
        }

        if ($campusValues === []) {
            return [];
        }

        $userAccountModel = new \App\Models\UserAccountModel();

        return $userAccountModel
            ->where('Role', 'coordinator')
            ->whereIn('Campus', $campusValues)
            ->findAll();
    }

    private function mergeCoordinatorRows(array $staffCoordinators, array $accountCoordinators): array
    {
        $merged = [];
        $seenEmails = [];

        foreach (array_merge($staffCoordinators, $accountCoordinators) as $coordinator) {
            $email = trim((string) ($coordinator['Email'] ?? ''));
            $emailKey = strtolower($email);

            if ($emailKey !== '' && isset($seenEmails[$emailKey])) {
                continue;
            }

            if ($emailKey !== '') {
                $seenEmails[$emailKey] = true;
            }

            $name = trim((string) ($coordinator['First_Name'] ?? '') . ' ' . (string) ($coordinator['Last_Name'] ?? ''));

            $merged[] = [
                'name' => $name !== '' ? $name : $email,
                'email' => $email,
            ];
        }

        return $merged;
    }

    private function normalizeCollegeName(string $collegeName): string
    {
        return preg_replace('/\s+/', ' ', strtolower(trim($collegeName))) ?? '';
    }

    public function departments(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/Departments.html');
    }

    public function getDepartmentsData(): ResponseInterface
    {
        if (! $this->isStaffAuthorized() && ! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($scope['message'] ?? 'Forbidden.'),
            ]);
        }

        $departmentModel = new \App\Models\DepartmentModel();
        $campusModel = new \App\Models\CampusModel();
        $collegeModel = new \App\Models\CollegeModel();
        
        // Resolve verified campus ID from AssignmentScopeService
        $campusId = $scopeService->isOrgScoped($scope) ? (int) ($scope['campus_id'] ?? 0) : (int) ($this->getHeadAdminCampusId() ?? 0);
        
        if ($campusId <= 0) {
            return $this->response->setJSON([
                'success' => true,
                'departments' => [],
            ]);
        }
        
        $campus = $campusModel->where('Campus_ID', $campusId)->first();
        $headAdminCampus = $campus['Campus'] ?? '';
        
        // Coordinators see all departments belonging to their assigned college; Head Admins see all departments in their assigned campus
        $deptQuery = $departmentModel->where('Campus_ID', $campusId);
        if ($scope !== null && ($scope['role'] ?? '') === 'coordinator') {
            $deptQuery->where('College_ID', (int) ($scope['college_id'] ?? 0));
        }
        $departments = $deptQuery->findAll();
        if ($departments === []) {
            return $this->response->setJSON([
                'success' => true,
                'departments' => [],
            ]);
        }

        $collegeIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row): int => (int) ($row['College_ID'] ?? 0),
            $departments
        ))));
        $departmentIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row): int => (int) ($row['Department_ID'] ?? 0),
            $departments
        ))));

        // 1. Batch-load colleges by ID
        $collegeNameById = [];
        if ($collegeIds !== []) {
            $collegeRows = $collegeModel->whereIn('College_ID', $collegeIds)->findAll();
            foreach ($collegeRows as $collegeRow) {
                $collegeNameById[(int) $collegeRow['College_ID']] = (string) ($collegeRow['College_Name'] ?? 'Unknown College');
            }
        }

        // 2. Batch-load staff coordinators for all departments on this campus
        $db = \Config\Database::connect();
        $staffCoordinatorsByDeptId = [];
        if ($departmentIds !== []) {
            $staffRows = $db->table('staffs')
                ->where('Campus_ID', (int) $campusId)
                ->whereIn('Department_ID', $departmentIds)
                ->where('Role', 'Coordinator')
                ->get()
                ->getResultArray();

            foreach ($staffRows as $staffRow) {
                $did = (int) ($staffRow['Department_ID'] ?? 0);
                $staffCoordinatorsByDeptId[$did][] = $staffRow;
            }
        }

        // 3. Batch-load coordinator user_accounts for this campus once
        $allAccountCoordinators = $this->getCampusCoordinatorAccounts((string) $campusId, (string) $headAdminCampus);
        $accountCoordinatorsByCollegeAndDept = [];
        $collegeWideCoordinatorsByCollege = [];
        foreach ($allAccountCoordinators as $coordinator) {
            $normCollege = $this->normalizeCollegeName((string) ($coordinator['College'] ?? ''));
            $normDept = $this->normalizeCollegeName((string) ($coordinator['Department'] ?? ''));
            if ($normCollege !== '' && $normDept !== '') {
                $accountCoordinatorsByCollegeAndDept[$normCollege . '|' . $normDept][] = $coordinator;
            } elseif ($normCollege !== '') {
                $collegeWideCoordinatorsByCollege[$normCollege][] = $coordinator;
            }
        }

        // 4. Batch-count all alumni per department (no batch restriction)
        $alumniCountsByDeptId = [];
        if ($departmentIds !== []) {
            try {
                $alumniCountRows = $db->table('alumni')
                    ->select('"Department_ID", COUNT(*) AS alumni_count')
                    ->whereIn('"Department_ID"', $departmentIds)
                    ->groupBy('"Department_ID"')
                    ->get()
                    ->getResultArray();

                foreach ($alumniCountRows as $acRow) {
                    $did = (int) ($acRow['Department_ID'] ?? 0);
                    $alumniCountsByDeptId[$did] = (int) ($acRow['alumni_count'] ?? 0);
                }
            } catch (\Throwable $e) {
                log_message('error', 'Error batch-counting alumni per department: ' . $e->getMessage());
            }
        }

        $departmentData = [];
        foreach ($departments as $deptRow) {
            $departmentName = (string) $deptRow['Department_Name'];
            $collegeId = (int) $deptRow['College_ID'];
            $departmentId = (int) $deptRow['Department_ID'];
            $collegeName = $collegeNameById[$collegeId] ?? 'Unknown College';

            $normCollegeKey = $this->normalizeCollegeName($collegeName);
            $normKey = $normCollegeKey . '|' . $this->normalizeCollegeName($departmentName);
            $staffCoordinators = $staffCoordinatorsByDeptId[$departmentId] ?? [];
            $accountCoordinators = array_merge(
                $accountCoordinatorsByCollegeAndDept[$normKey] ?? [],
                $collegeWideCoordinatorsByCollege[$normCollegeKey] ?? []
            );
            $deptCoordinators = $this->mergeCoordinatorRows($staffCoordinators, $accountCoordinators);

            $totalUsers = $alumniCountsByDeptId[$departmentId] ?? 0;

            $departmentData[] = [
                'department_id' => $deptRow['Department_ID'],
                'department' => $departmentName,
                'abbreviation' => (string) ($deptRow['Abbreviation'] ?? $deptRow['abbreviation'] ?? ''),
                'college' => $collegeName,
                'totalCoordinators' => count($deptCoordinators),
                'totalUsers' => $totalUsers,
                'totalAlumni' => $totalUsers,
                'coordinators' => $deptCoordinators,
                'members' => array_map(fn (array $coordinator): array => [
                    'name' => $coordinator['name'],
                    'email' => $coordinator['email'],
                    'role' => 'coordinator',
                    'college' => $collegeName,
                    'campus' => $headAdminCampus !== '' ? $headAdminCampus : (string) $campusId,
                ], $deptCoordinators),
            ];
        }

        return $this->response->setJSON([
            'success' => true,
            'departments' => $departmentData,
        ]);
    }

    public function createCollege(): ResponseInterface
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
        $collegeModel = new \App\Models\CollegeModel();
        $collegeName = \App\Services\TextStandardizer::toTitleCase((string) ($this->request->getPost('college_name') ?? ''), true);
        $abbreviation = \App\Services\TextStandardizer::toUppercaseCode((string) ($this->request->getPost('abbreviation') ?? ''));

        if ($collegeName === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'College name is required.',
            ]);
        }

        if (mb_strlen($collegeName) > 150 || mb_strlen($abbreviation) > 20) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'College name or abbreviation exceeds the allowed length.',
            ]);
        }

        try {
            $duplicate = $collegeModel
                ->where('Campus_ID', $campusId)
                ->where('LOWER("College_Name")', strtolower($collegeName))
                ->first();

            if (is_array($duplicate)) {
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false,
                    'message' => 'A college with this name already exists in your campus.',
                ]);
            }

            $collegeId = $collegeModel->insert([
                'Campus_ID'    => $campusId,
                'College_Name' => $collegeName,
                'Abbreviation' => $abbreviation,
            ]);

            if (! $collegeId) {
                return $this->response->setStatusCode(500)->setJSON([
                    'success' => false,
                    'message' => 'Failed to create college.',
                ]);
            }

            $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
            \App\Models\Activity_Model::record(
                'Created College',
                'colleges',
                "{$actorName} created a new college: {$collegeName}.",
                [
                    'affected_record_id' => (string) $collegeId,
                    'campus_id'          => $campusId,
                    'college_id'         => (int) $collegeId,
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response->setJSON([
                'success'    => true,
                'message'    => 'College created successfully.',
                'college_id' => (int) $collegeId,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'StaffController::createCollege failed: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to create college right now. Please try again.',
            ]);
        }
    }

    public function createDepartment(): ResponseInterface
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
        $departmentModel = new \App\Models\DepartmentModel();
        $collegeModel = new \App\Models\CollegeModel();

        $departmentName = \App\Services\TextStandardizer::toTitleCase((string) ($this->request->getPost('department_name') ?? ''), true);
        $abbreviation = \App\Services\TextStandardizer::toUppercaseCode((string) ($this->request->getPost('abbreviation') ?? ''));
        $collegeId = (int) ($this->request->getPost('college_id') ?? 0);
        $coordinatorName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($this->request->getPost('coordinator_name') ?? ''));

        if ($departmentName === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Department name is required.',
            ]);
        }

        if ($collegeId <= 0) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'College is required.',
            ]);
        }

        try {
            $college = $collegeModel->where('College_ID', $collegeId)
                ->where('Campus_ID', $campusId)
                ->first();

            if (! is_array($college)) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'College not found or does not belong to your campus.',
                ]);
            }

            $duplicate = $departmentModel
                ->where('Campus_ID', $campusId)
                ->where('College_ID', $collegeId)
                ->where('LOWER("Department_Name")', strtolower($departmentName))
                ->first();

            if (is_array($duplicate)) {
                return $this->response->setStatusCode(409)->setJSON([
                    'success' => false,
                    'message' => 'A department with this name already exists under this college.',
                ]);
            }

            $departmentData = [
                'Campus_ID' => $campusId,
                'College_ID' => $collegeId,
                'Department_Name' => $departmentName,
                'Abbreviation' => $abbreviation,
                'Coordinator_Name' => $coordinatorName,
            ];

            $departmentId = $departmentModel->insert($departmentData);

            if (! $departmentId) {
                return $this->response->setStatusCode(500)->setJSON([
                    'success' => false,
                    'message' => 'Failed to create department.',
                ]);
            }

            $actorName = trim((string) (session('auth_user.name') ?? 'Head Admin'));
            \App\Models\Activity_Model::record(
                'Created Department',
                'departments',
                "{$actorName} created a new department: {$departmentName}.",
                [
                    'affected_record_id' => (string) $departmentId,
                    'campus_id'          => $campusId,
                    'college_id'         => (int) ($collegeId ?? 0) ?: null,
                    'department_id'      => (int) $departmentId,
                    'status'             => 'success',
                ],
                $this->request
            );

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Department created successfully.',
                'department_id' => (int) $departmentId,
            ]);
        } catch (\Throwable $e) {
            log_message('error', 'StaffController::createDepartment failed: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to create department right now. Please try again.',
            ]);
        }
    }

    public function payments(): ResponseInterface
    {
        return $this->renderProtectedView('HTML/Staff/Payments.html');
    }

    public function getPaymentsData(): ResponseInterface
    {
        if (! $this->isStaffAuthorized() && ! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        try {
            $paymentModel = new \App\Models\PaymentModel();
            $collegeModel = new \App\Models\CollegeModel();
            $alumniModel = new \App\Models\AlumniModel();
            $purposeModel = new \App\Models\PaymentPurposeModel();

            $scopeService = new \App\Services\AssignmentScopeService();
            $scope = $scopeService->resolveCurrentUserScope();
            if (! $scopeService->isAdminOrGlobalScope($scope)) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => (string) ($scope['message'] ?? 'Forbidden.'),
                ]);
            }

            helper('role');
            $userRole = normalize_role((string) (session('auth_user.role') ?? ''));
            $isCoordinator = ($userRole === 'coordinator');
            $campusId = $scopeService->isOrgScoped($scope) ? (int) ($scope['campus_id'] ?? 0) : $this->getHeadAdminCampusId();
            $db = \Config\Database::connect();

            $coordCollegeId = $isCoordinator && $scopeService->isOrgScoped($scope) ? (int) ($scope['college_id'] ?? 0) : 0;
            $coordCollegeName = $isCoordinator && $scopeService->isOrgScoped($scope) ? trim((string) ($scope['college_name'] ?? '')) : '';
            $coordUserId = (int) (session('auth_user.id') ?? session('auth_user.ID') ?? 0);

            if ($isCoordinator) {
                if ($coordUserId <= 0) {
                    $coordEmail = strtolower(trim((string) (session('auth_user.email') ?? '')));
                    $accModel = new \App\Models\UserAccountModel();
                    $coordAcc = $coordEmail !== '' ? $accModel->findByEmail($coordEmail) : null;
                    if (! empty($coordAcc['id'])) {
                        $coordUserId = (int) $coordAcc['id'];
                    }
                }

                // A coordinator without an assigned college must not receive campus-wide payment or alumni records
                if ($coordCollegeId <= 0 && $coordCollegeName === '') {
                    return $this->response->setJSON([
                        'success'    => true,
                        'payments'   => [],
                        'purposes'   => $purposeModel->getActivePurposes(),
                        'statistics' => [
                            'total_revenue' => 0,
                            'pending_revenue' => 0,
                            'total_transactions' => 0,
                            'verified_count' => 0,
                            'pending_count' => 0,
                            'rejected_count' => 0,
                            'alumni_id_count' => 0,
                        ],
                        'colleges'   => [],
                        'campuses'   => [],
                        'alumni'     => [],
                    ]);
                }
            }

            $filters = [
                'status' => $this->request->getGet('status') ?? 'all',
                'payment_purpose_id' => $this->request->getGet('payment_purpose_id') ?? 'all',
                'payment_type' => $this->request->getGet('payment_type') ?? 'all',
                'payment_method' => $this->request->getGet('payment_method') ?? 'all',
                'college_id' => $isCoordinator ? 'all' : ($this->request->getGet('college_id') ?? 'all'),
                'search' => $this->request->getGet('search') ?? '',
                'date_from' => $this->request->getGet('date_from') ?? '',
                'date_to' => $this->request->getGet('date_to') ?? '',
            ];

            if ($campusId !== null && is_numeric($campusId) && (int) $campusId > 0) {
                $filters['campus_id'] = (int) $campusId;
            }

            $collegeScope = [];
            if ($isCoordinator) {
                $collegeScope = [
                    'coordinator_college_id'   => $coordCollegeId,
                    'coordinator_college_name' => $coordCollegeName,
                    'coordinator_user_id'      => $coordUserId,
                ];
                $filters['coordinator_college_id'] = $coordCollegeId;
                $filters['coordinator_college_name'] = $coordCollegeName;
                $filters['coordinator_user_id'] = $coordUserId;
            }

            $payments = $paymentModel->getFilteredPayments($filters);
            $statistics = $paymentModel->getPaymentStatistics($campusId !== null && is_numeric($campusId) && (int) $campusId > 0 ? (int) $campusId : null, $collegeScope);
            $purposes = $purposeModel->getActivePurposes();

            // Colleges list for filter
            $collegeBuilder = $collegeModel;
            if ($campusId !== null && is_numeric($campusId) && (int) $campusId > 0) {
                $collegeBuilder = $collegeBuilder->where('Campus_ID', (int) $campusId);
            }
            if ($isCoordinator && $coordCollegeId > 0) {
                $collegeBuilder = $collegeBuilder->where('College_ID', $coordCollegeId);
            }
            $colleges = $collegeBuilder->orderBy('College_Name', 'ASC')->findAll();

            // Campuses list for filter (scoped to Head Admin / Coordinator campus)
            $campusModel = new \App\Models\CampusModel();
            if ($campusId !== null && is_numeric($campusId) && (int) $campusId > 0) {
                $campusModel = $campusModel->where('Campus_ID', (int) $campusId);
            }
            $campuses = $campusModel->orderBy('Campus', 'ASC')->findAll();

            // Alumni list strictly from user_accounts (Role = 'alumni') scoped to campus (and college for Coordinator)
            $recentAlumni = [];
            $hasCampusScope = ($campusId !== null && is_numeric($campusId) && (int) $campusId > 0);
            if ($hasCampusScope || $isCoordinator) {
                $campusIdInt = $hasCampusScope ? (int) $campusId : 0;
                $collegeNameJoin = $hasCampusScope
                    ? 'LOWER(c."College_Name") = LOWER(ua."College") AND c."Campus_ID" = ' . $campusIdInt
                    : 'LOWER(c."College_Name") = LOWER(ua."College")';

                $alumniQuery = $db->table('user_accounts ua')
                    ->select('a.id AS id, ua.id AS user_account_id, COALESCE(NULLIF(ua.account_id, \'\'), a.alumni_id) AS alumni_id, ua."First_Name" AS "FirstName", ua."Last_Name" AS "LastName", ua."Email", COALESCE(a."College_ID", c."College_ID") AS "College_ID", ua."College", ua."Department"')
                    ->join('alumni a', 'LOWER(a."Email") = LOWER(ua."Email")', 'left')
                    ->join('colleges ac', 'ac."College_ID" = a."College_ID"', 'left')
                    ->join('colleges c', $collegeNameJoin, 'left')
                    ->where('LOWER(ua."Role"::text)', 'alumni');

                if ($hasCampusScope) {
                    $alumniQuery->groupStart()
                        ->where('ac."Campus_ID"', $campusIdInt)
                        ->orWhere('ua."Campus"', $campusIdInt)
                        ->orGroupStart()
                            ->where('a."College_ID" IS NULL', null, false)
                            ->where('ua."Campus" IS NULL', null, false)
                            ->where('c."Campus_ID"', $campusIdInt)
                        ->groupEnd()
                        ->groupEnd();
                }

                if ($isCoordinator) {
                    $alumniQuery->groupStart();
                    if ($coordCollegeId > 0) {
                        $alumniQuery->where('a."College_ID"', $coordCollegeId);
                        $alumniQuery->orWhere('c."College_ID"', $coordCollegeId);
                    }
                    if ($coordCollegeName !== '') {
                        $alumniQuery->orWhere('LOWER(ua."College")', strtolower($coordCollegeName));
                    }
                    $alumniQuery->groupEnd();
                }

                $recentAlumni = $alumniQuery
                    ->orderBy('ua."Last_Name"', 'ASC')
                    ->orderBy('ua."First_Name"', 'ASC')
                    ->get()
                    ->getResultArray();
            }

            return $this->response->setJSON([
                'success' => true,
                'payments' => $payments,
                'purposes' => $purposes,
                'statistics' => $statistics,
                'colleges' => $colleges,
                'campuses' => $campuses,
                'alumni' => $recentAlumni,
            ]);
        } catch (\Throwable $e) {
            $this->logPaymentMonitoringError(
                str_contains(strtolower($e->getMessage()), 'sql') || str_contains(strtolower($e->getMessage()), 'database') ? 'database_error' : 'application_error',
                'high',
                'Error fetching payments: ' . $e->getMessage(),
                'staff/getPaymentsData',
                500,
                $e
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to load payment records right now. Please try again.',
            ]);
        }
    }

    /**
     * Record a Head Admin / Coordinator payment activity into `activities` so it appears
     * in Developer System Monitoring -> Account Activities under module `payments`.
     *
     * @param array<string, mixed> $details
     */
    private function logPaymentMonitoringActivity(string $action, array $details = [], string $status = 'success'): void
    {
        try {
            $authUser = session('auth_user') ?? ['name' => 'Head Admin', 'role' => 'head_admin'];
            $details['module'] = 'payments';
            $details['status'] = $status;

            $activityModel = new \App\Models\Activity_Model();
            $activityModel->logActivity(
                $authUser,
                $action,
                'payments',
                $details,
                (string) ($authUser['role'] ?? 'staff'),
                $this->request ? $this->request->getIPAddress() : '',
                $this->request ? (string) $this->request->getUserAgent() : ''
            );
        } catch (\Throwable) {
            // Never interrupt payment workflows if monitoring insert fails
        }
    }

    /**
     * Record a Head Admin / Coordinator payment error into `system_error_logs` so it appears
     * in Developer System Monitoring -> Application / API & Database Errors under module `payments`.
     *
     * @param array<string, mixed> $extraDetails
     */
    private function logPaymentMonitoringError(
        string $errorType,
        string $severity,
        string $message,
        string $endpoint,
        ?int $httpStatus = null,
        ?\Throwable $ex = null,
        array $extraDetails = []
    ): void {
        try {
            $monitor = new \App\Services\SystemMonitoringService();
            $context = [
                'endpoint'          => $endpoint,
                'http_status'       => $httpStatus,
                'technical_details' => $extraDetails,
            ];
            if ($ex !== null) {
                $context['stack_trace'] = $ex->getTraceAsString();
                $context['technical_details']['exception_class'] = get_class($ex);
                $context['technical_details']['file'] = $ex->getFile();
                $context['technical_details']['line'] = $ex->getLine();
            }
            $monitor->recordError($errorType, $severity, $message, 'payments', $context);
        } catch (\Throwable) {
            // Never interrupt payment workflows if monitoring error log fails
        }
    }

    /**
     * Authenticated endpoint for Payments.html to report client-side / network / validation
     * errors into Developer System Monitoring (both `activities` and `system_error_logs`).
     */
    public function logPaymentClientEvent(): ResponseInterface
    {
        if (! $this->isStaffAuthorized() && ! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON(['success' => false]);
        }

        $input = $this->request->getJSON(true) ?? $this->request->getPost();
        $action = trim((string) ($input['action'] ?? 'payment_client_error'));
        $message = trim((string) ($input['message'] ?? 'Payment UI error encountered.'));
        $severity = strtolower(trim((string) ($input['severity'] ?? 'medium')));
        $errorType = strtolower(trim((string) ($input['error_type'] ?? 'application_error')));
        $endpoint = trim((string) ($input['endpoint'] ?? 'staff/Payments.html'));
        $details = is_array($input['details'] ?? null) ? $input['details'] : [];

        $this->logPaymentMonitoringActivity($action !== '' ? $action : 'payment_client_error', array_merge($details, [
            'reason' => $message,
        ]), 'failed');

        $this->logPaymentMonitoringError(
            in_array($errorType, ['application_error', 'api_error', 'database_error', 'auth_error'], true) ? $errorType : 'application_error',
            in_array($severity, ['critical', 'high', 'medium', 'low'], true) ? $severity : 'medium',
            $message,
            $endpoint !== '' ? $endpoint : 'staff/Payments.html',
            isset($input['http_status']) && is_numeric($input['http_status']) ? (int) $input['http_status'] : null,
            null,
            $details
        );

        return $this->response->setJSON(['success' => true]);
    }

    public function createPayment(): ResponseInterface
    {
        if (! $this->isStaffAuthorized() && ! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $input = $this->request->getJSON(true) ?? $this->request->getPost();

        $payerName = trim((string) ($input['payer_name'] ?? ''));
        $amount = (float) ($input['amount'] ?? 0);
        $paymentMethod = strtolower(trim((string) ($input['payment_method'] ?? 'cash')));
        $channelRef = trim((string) ($input['channel_reference'] ?? $input['reference_number'] ?? ''));

        try {
            if ($payerName === '' || $amount <= 0) {
                $msg = 'Payer name and a valid amount greater than 0 are required.';
                $this->logPaymentMonitoringActivity('create_payment', [
                    'payer_name' => $payerName,
                    'amount'     => $amount,
                    'reason'     => $msg,
                ], 'failed');
                $this->logPaymentMonitoringError('application_error', 'low', $msg, 'staff/createPayment', 400, null, [
                    'payer_name' => $payerName,
                    'amount'     => $amount,
                ]);
                return $this->response->setStatusCode(400)->setJSON([
                    'success' => false,
                    'message' => $msg,
                ]);
            }

            $refError = $this->validatePaymentChannelReference($paymentMethod, $channelRef);
            if ($refError !== null) {
                $statusCode = str_contains($refError, 'already been used') ? 409 : 422;
                $this->logPaymentMonitoringActivity('create_payment', [
                    'payer_name'        => $payerName,
                    'amount'            => $amount,
                    'payment_method'    => $paymentMethod,
                    'channel_reference' => $channelRef,
                    'reason'            => $refError,
                ], 'failed');
                $this->logPaymentMonitoringError('application_error', $statusCode === 409 ? 'medium' : 'low', $refError, 'staff/createPayment', $statusCode, null, [
                    'payer_name'        => $payerName,
                    'payment_method'    => $paymentMethod,
                    'channel_reference' => $channelRef,
                ]);
                return $this->response->setStatusCode($statusCode)->setJSON([
                    'success' => false,
                    'message' => $refError,
                ]);
            }

            // Validate payment purpose on the server: reject an ID that does not exist or is inactive
            $purposeModel = new \App\Models\PaymentPurposeModel();
            $purposeId = (int) ($input['payment_purpose_id'] ?? 0);
            $purpose = null;

            if ($purposeId > 0) {
                $purpose = $purposeModel->findActiveById($purposeId);
                if (! $purpose) {
                    return $this->response->setStatusCode(400)->setJSON([
                        'success' => false,
                        'message' => 'The selected payment purpose does not exist or is inactive.',
                    ]);
                }
            } elseif (!empty($input['payment_type'])) {
                // Fallback for requests supplying type/code
                $code = trim((string) $input['payment_type']);
                if (is_numeric($code)) {
                    $purpose = $purposeModel->findActiveById((int) $code);
                } else {
                    $purpose = $purposeModel->findActiveByCode($code);
                }

                if (! $purpose) {
                    return $this->response->setStatusCode(400)->setJSON([
                        'success' => false,
                        'message' => 'The selected payment purpose does not exist or is inactive.',
                    ]);
                }
            } else {
                return $this->response->setStatusCode(400)->setJSON([
                    'success' => false,
                    'message' => 'A valid payment purpose is required.',
                ]);
            }

            // If "Other" is selected, require and persist the custom purpose + its amount
            // so it automatically appears in the purpose dropdown for future payments.
            if (strtolower(trim((string) ($purpose['code'] ?? ''))) === 'other') {
                $customPurposeName = trim((string) ($input['custom_purpose_name'] ?? ''));
                if ($customPurposeName === '') {
                    return $this->response->setStatusCode(400)->setJSON([
                        'success' => false,
                        'message' => 'Please enter the payment purpose when "Other" is selected.',
                    ]);
                }

                $savedCustomPurpose = $purposeModel->findOrCreateCustomPurpose($customPurposeName, $amount);
                if (! is_array($savedCustomPurpose) || empty($savedCustomPurpose['id'])) {
                    return $this->response->setStatusCode(500)->setJSON([
                        'success' => false,
                        'message' => 'Unable to save the new payment purpose. Please try again.',
                    ]);
                }
                $purpose = $savedCustomPurpose;
            }

            // Dual-column saving: save both payment_purpose_id and a valid payment_type enum code
            $paymentPurposeId = (int) $purpose['id'];
            $paymentType = $purposeModel->resolvePaymentTypeEnum((string) $purpose['code']);

            // Prevent duplicate Alumni ID payment for an alumnus who has already paid
            $purposeNameLower = strtolower(trim((string) ($purpose['name'] ?? '')));
            $isAlumniIdPurpose = strtolower(trim($paymentType)) === 'alumni_id'
                || str_contains($purposeNameLower, 'alumni id');

            if ($isAlumniIdPurpose) {
                $dbCheck = \Config\Database::connect();
                $alumniFkCheck = ! empty($input['alumni_id']) ? (int) $input['alumni_id'] : 0;
                $payerEmailCheck = strtolower(trim((string) ($input['payer_email'] ?? '')));
                $studentNumCheck = strtolower(trim((string) ($input['student_number'] ?? '')));
                $payerNameLower = strtolower(trim($payerName));

                $dupBuilder = $dbCheck->table('payments')
                    ->select('id, transaction_ref, payer_name, status')
                    ->where("LOWER(COALESCE(status::text, '')) !=", 'rejected')
                    ->groupStart()
                        ->where('payment_purpose_id', $paymentPurposeId)
                        ->orWhere("LOWER(COALESCE(payment_type::text, ''))", 'alumni_id')
                    ->groupEnd();

                $hasIdentityFilter = false;
                $dupBuilder->groupStart();
                if ($alumniFkCheck > 0) {
                    $dupBuilder->where('alumni_id', $alumniFkCheck);
                    $hasIdentityFilter = true;
                }
                if ($payerEmailCheck !== '') {
                    $hasIdentityFilter
                        ? $dupBuilder->orWhere("LOWER(TRIM(COALESCE(payer_email::text, '')))", $payerEmailCheck)
                        : $dupBuilder->where("LOWER(TRIM(COALESCE(payer_email::text, '')))", $payerEmailCheck);
                    $hasIdentityFilter = true;
                }
                if ($studentNumCheck !== '') {
                    $hasIdentityFilter
                        ? $dupBuilder->orWhere("LOWER(TRIM(COALESCE(student_number::text, '')))", $studentNumCheck)
                        : $dupBuilder->where("LOWER(TRIM(COALESCE(student_number::text, '')))", $studentNumCheck);
                    $hasIdentityFilter = true;
                }
                if (! $hasIdentityFilter && $payerNameLower !== '') {
                    $dupBuilder->where("LOWER(TRIM(COALESCE(payer_name::text, '')))", $payerNameLower);
                    $hasIdentityFilter = true;
                }
                $dupBuilder->groupEnd();

                if ($hasIdentityFilter) {
                    $existingIdPay = $dupBuilder->get(1)->getRowArray();
                    if (is_array($existingIdPay)) {
                        $refNote = trim((string) ($existingIdPay['transaction_ref'] ?? ''));
                        $dupMsg = $payerName . ' has already paid for their Alumni ID' . ($refNote !== '' ? " (Ref: {$refNote})." : '.');
                        $this->logPaymentMonitoringActivity('create_payment', [
                            'payer_name'   => $payerName,
                            'amount'       => $amount,
                            'payment_type' => $paymentType,
                            'existing_ref' => $refNote,
                            'reason'       => $dupMsg,
                        ], 'failed');
                        $this->logPaymentMonitoringError('application_error', 'low', $dupMsg, 'staff/createPayment', 409, null, [
                            'payer_name'   => $payerName,
                            'existing_ref' => $refNote,
                        ]);
                        return $this->response->setStatusCode(409)->setJSON([
                            'success'                => false,
                            'already_paid_alumni_id' => true,
                            'existing_ref'           => $refNote,
                            'message'                => $dupMsg,
                        ]);
                    }
                }
            }

            $paymentModel = new \App\Models\PaymentModel();
            $scopeService = new \App\Services\AssignmentScopeService();
            $callerScope = $scopeService->resolveCurrentUserScope();
            if (! $scopeService->isAdminOrGlobalScope($callerScope)) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => (string) ($callerScope['message'] ?? 'Forbidden. Account scope could not be verified.'),
                ]);
            }

            $ref = trim((string) ($input['transaction_ref'] ?? ''));
            if ($ref === '') {
                $ref = $paymentModel->generateTransactionRef();
            }

            $currentUserId = session('auth_user.id') ?? session('auth_user.ID') ?? 1;
            helper('role');
            $userRole = normalize_role((string) (session('auth_user.role') ?? 'head_admin'));
            $isCoordinator = ($userRole === 'coordinator');

            $status = $isCoordinator ? 'pending' : strtolower(trim((string) ($input['status'] ?? 'verified')));
            if (! in_array($status, ['verified', 'pending', 'rejected', 'refunded'], true)) {
                $status = $isCoordinator ? 'pending' : 'verified';
            }
            $submittedByRole = $isCoordinator ? 'coordinator' : 'head_admin';
            $coordinatorId = $isCoordinator ? (int) $currentUserId : null;

            // Derive campus strictly from verified server-side scope (ignore client-supplied campus_id)
            $verifiedCampusId = (int) ($callerScope['campus_id'] ?? 0);
            if ($scopeService->isOrgScoped($callerScope) && $verifiedCampusId <= 0) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Your account does not have a valid campus assignment.',
                ]);
            }
            if ($scopeService->isGlobalScope($callerScope)) {
                $verifiedCampusId = (int) ($this->getHeadAdminCampusId() ?? 1);
            }

            $forcedCollegeId = ! empty($input['college_id']) ? (int) $input['college_id'] : null;
            if ($isCoordinator) {
                if ((int) ($callerScope['college_id'] ?? 0) <= 0) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => (string) ($callerScope['message'] ?? 'Your coordinator account is not assigned to a college.'),
                    ]);
                }
                $forcedCollegeId = (int) $callerScope['college_id'];
            } elseif ($forcedCollegeId !== null && $scopeService->isOrgScoped($callerScope)) {
                if (! $scopeService->isCollegeInScope($forcedCollegeId, $callerScope)) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'Selected college does not belong to your assigned campus.',
                    ]);
                }
            }

            if (! empty($input['alumni_id']) && $scopeService->isOrgScoped($callerScope)) {
                $db = \Config\Database::connect();
                $targetAlum = $db->table('alumni')
                    ->select('id, "College_ID", "Department_ID"')
                    ->where('id', (int) $input['alumni_id'])
                    ->get()
                    ->getRowArray();
                if (! is_array($targetAlum) || ! $scopeService->isAlumniInScope($targetAlum, $callerScope)) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => $isCoordinator
                            ? 'You can only record payments for alumni in your assigned college.'
                            : 'You can only record payments for alumni in your assigned campus.',
                    ]);
                }
                if ($forcedCollegeId === null && ! empty($targetAlum['College_ID'])) {
                    $forcedCollegeId = (int) $targetAlum['College_ID'];
                }
            }

            $data = [
                'transaction_ref'    => $ref,
                'alumni_id'          => !empty($input['alumni_id']) ? (int) $input['alumni_id'] : null,
                'student_number'     => !empty($input['student_number']) ? trim((string) $input['student_number']) : null,
                'payer_name'         => $payerName,
                'payer_email'        => !empty($input['payer_email']) ? trim((string) $input['payer_email']) : null,
                'payer_contact'      => !empty($input['payer_contact']) ? trim((string) $input['payer_contact']) : null,
                'campus_id'          => $verifiedCampusId,
                'college_id'         => $forcedCollegeId,
                'payment_purpose_id' => $paymentPurposeId,
                'payment_type'       => $paymentType,
                'description'        => !empty($input['description']) ? trim((string) $input['description']) : null,
                'amount'             => $amount,
                'payment_method'     => $paymentMethod,
                'channel_reference'  => $channelRef !== '' ? $channelRef : null,
                'status'             => $status,
                'proof_file'         => null,
                'submitted_by_role'  => $submittedByRole,
                'coordinator_id'     => $coordinatorId,
                'notes'              => !empty($input['notes']) ? trim((string) $input['notes']) : ($isCoordinator ? 'Recorded by College Coordinator.' : 'Recorded directly by Head Admin cashier.'),
                'verified_by'        => ($status === 'verified' && ! $isCoordinator) ? (int) $currentUserId : null,
                'verified_at'        => ($status === 'verified' && ! $isCoordinator) ? date('Y-m-d H:i:s') : null,
            ];

            $this->ensurePaymentChannelRefUniqueIndex();
            try {
                $insertId = $paymentModel->insert($data);
            } catch (\Throwable $insertEx) {
                $msg = $insertEx->getMessage();
                if (str_contains($msg, '23505') || str_contains(strtolower($msg), 'unique') || str_contains(strtolower($msg), 'duplicate')) {
                    return $this->response->setStatusCode(409)->setJSON([
                        'success' => false,
                        'message' => 'This reference number has already been used.',
                    ]);
                }
                throw $insertEx;
            }

            if (! $insertId) {
                $dbFailMsg = 'Failed to record payment in database.';
                $this->logPaymentMonitoringActivity('create_payment', [
                    'transaction_ref' => $ref,
                    'payer_name'      => $payerName,
                    'amount'          => $amount,
                    'reason'          => $dbFailMsg,
                ], 'failed');
                $this->logPaymentMonitoringError('database_error', 'high', $dbFailMsg, 'staff/createPayment', 500, null, [
                    'transaction_ref' => $ref,
                    'payer_name'      => $payerName,
                    'amount'          => $amount,
                ]);
                return $this->response->setStatusCode(500)->setJSON([
                    'success' => false,
                    'message' => $dbFailMsg,
                ]);
            }

            // Log activity for Developer System Monitoring
            $this->logPaymentMonitoringActivity('create_payment', [
                'affected_record_id' => (string) $insertId,
                'transaction_ref'    => $ref,
                'payer_name'         => $payerName,
                'amount'             => $amount,
                'payment_method'     => $paymentMethod,
                'payment_purpose_id' => $paymentPurposeId,
                'payment_type'       => $paymentType,
                'payment_status'     => $status,
                'campus_id'          => $data['campus_id'] ?? null,
                'college_id'         => $data['college_id'] ?? null,
            ], 'success');

            $createdPayment = $paymentModel->find($insertId);

            // If payment purpose is alumni_id and status is verified, automatically generate Alumni ID
            $generatedAlumniId = $this->handleAlumniIdGenerationForVerifiedPayment($createdPayment);
            if ($generatedAlumniId !== null) {
                $createdPayment = $paymentModel->find($insertId);
            }

            $successMsg = $generatedAlumniId !== null
                ? "Payment recorded and verified. Generated Alumni ID: {$generatedAlumniId}."
                : 'Payment recorded successfully.';

            return $this->response->setJSON([
                'success' => true,
                'message' => $successMsg,
                'payment' => $createdPayment,
                'purposes' => $purposeModel->getActivePurposes(),
                'generated_alumni_id' => $generatedAlumniId,
            ]);
        } catch (\Throwable $e) {
            $errMsg = 'Error recording payment: ' . $e->getMessage();
            $this->logPaymentMonitoringActivity('create_payment', [
                'payer_name' => $payerName,
                'amount'     => $amount,
                'reason'     => $errMsg,
            ], 'failed');
            $this->logPaymentMonitoringError(
                str_contains(strtolower($e->getMessage()), 'sql') || str_contains(strtolower($e->getMessage()), 'database') ? 'database_error' : 'application_error',
                'high',
                $errMsg,
                'staff/createPayment',
                500,
                $e,
                ['payer_name' => $payerName, 'amount' => $amount]
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to record payment right now. Please try again.',
            ]);
        }
    }

    public function updatePayment(): ResponseInterface
    {
        if (! $this->isStaffAuthorized() && ! $this->isCoordinatorAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        $input = $this->request->getJSON(true) ?? $this->request->getPost();
        $paymentId = (int) ($input['payment_id'] ?? $input['id'] ?? 0);

        if ($paymentId <= 0) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Invalid payment ID.',
            ]);
        }

        try {
            $scopeService = new \App\Services\AssignmentScopeService();
            $callerScope = $scopeService->resolveCurrentUserScope();
            if (! $scopeService->isAdminOrGlobalScope($callerScope)) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => (string) ($callerScope['message'] ?? 'Forbidden.'),
                ]);
            }

            $paymentModel = new \App\Models\PaymentModel();
            $payment = $paymentModel->find($paymentId);

            if (!$payment) {
                return $this->response->setStatusCode(404)->setJSON([
                    'success' => false,
                    'message' => 'Payment record not found.',
                ]);
            }

            $isCoordinator = (($callerScope['scopeType'] ?? '') === 'college');
            if ($scopeService->isOrgScoped($callerScope)) {
                $callerCampusId = (int) ($callerScope['campus_id'] ?? 0);
                $paymentCampusId = (int) ($payment['campus_id'] ?? 0);
                if ($callerCampusId <= 0 || $paymentCampusId !== $callerCampusId) {
                    \App\Models\Activity_Model::recordSecurity(
                        'Blocked Cross-Campus Payment Modification',
                        'payments',
                        "Attempted to modify Payment #{$paymentId} belonging to another campus.",
                        ['affected_record_id' => (string) $paymentId, 'campus_id' => $callerCampusId ?: null],
                        $this->request
                    );
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'Forbidden. You cannot modify payments outside your assigned campus.',
                    ]);
                }

                if ($isCoordinator) {
                    $callerCollegeId = (int) ($callerScope['college_id'] ?? 0);
                    $paymentCollegeId = (int) ($payment['college_id'] ?? 0);
                    if ($callerCollegeId <= 0 || $paymentCollegeId !== $callerCollegeId) {
                        \App\Models\Activity_Model::recordSecurity(
                            'Blocked Cross-College Payment Modification',
                            'payments',
                            "Coordinator attempted to modify Payment #{$paymentId} belonging to another college.",
                            ['affected_record_id' => (string) $paymentId, 'campus_id' => $callerCampusId, 'college_id' => $callerCollegeId ?: null],
                            $this->request
                        );
                        return $this->response->setStatusCode(403)->setJSON([
                            'success' => false,
                            'message' => 'Forbidden. You can only modify payments belonging to your assigned college.',
                        ]);
                    }
                    if (array_key_exists('status', $input) || array_key_exists('campus_id', $input) || array_key_exists('college_id', $input)) {
                        \App\Models\Activity_Model::recordSecurity(
                            'Blocked Unauthorized Payment Field Update',
                            'payments',
                            "Coordinator attempted to modify restricted field(s) (status/campus/college) on Payment #{$paymentId}.",
                            ['affected_record_id' => (string) $paymentId, 'campus_id' => $callerCampusId, 'college_id' => $callerCollegeId],
                            $this->request
                        );
                        return $this->response->setStatusCode(403)->setJSON([
                            'success' => false,
                            'message' => 'Forbidden. Coordinators cannot modify payment status, campus, or college.',
                        ]);
                    }
                }
            }

            $updateData = [];

            // If updating payment purpose, validate server-side and update both columns
            if (isset($input['payment_purpose_id']) || isset($input['payment_type'])) {
                $purposeModel = new \App\Models\PaymentPurposeModel();
                $purposeId = (int) ($input['payment_purpose_id'] ?? 0);
                $purpose = null;

                if ($purposeId > 0) {
                    $purpose = $purposeModel->findActiveById($purposeId);
                } elseif (!empty($input['payment_type'])) {
                    $code = trim((string) $input['payment_type']);
                    $purpose = is_numeric($code)
                        ? $purposeModel->findActiveById((int) $code)
                        : $purposeModel->findActiveByCode($code);
                }

                if (! $purpose) {
                    return $this->response->setStatusCode(400)->setJSON([
                        'success' => false,
                        'message' => 'The selected payment purpose does not exist or is inactive.',
                    ]);
                }

                $updateData['payment_purpose_id'] = (int) $purpose['id'];
                $updateData['payment_type'] = $purposeModel->resolvePaymentTypeEnum((string) $purpose['code']);
            }

            if (isset($input['payer_name']) && trim((string) $input['payer_name']) !== '') {
                $updateData['payer_name'] = trim((string) $input['payer_name']);
            }
            if (isset($input['amount']) && (float) $input['amount'] > 0) {
                $updateData['amount'] = (float) $input['amount'];
            }
            if (isset($input['payment_method'])) {
                $updateData['payment_method'] = trim((string) $input['payment_method']);
            }
            if (isset($input['student_number'])) {
                $updateData['student_number'] = trim((string) $input['student_number']);
            }
            if (isset($input['payer_email'])) {
                $updateData['payer_email'] = trim((string) $input['payer_email']);
            }
            if (isset($input['payer_contact'])) {
                $updateData['payer_contact'] = trim((string) $input['payer_contact']);
            }
            if (isset($input['college_id']) && ! $isCoordinator) {
                $newCollegeId = ! empty($input['college_id']) ? (int) $input['college_id'] : null;
                if ($newCollegeId !== null && $scopeService->isOrgScoped($callerScope) && ! $scopeService->isCollegeInScope($newCollegeId, $callerScope)) {
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'Selected college does not belong to your assigned campus.',
                    ]);
                }
                $updateData['college_id'] = $newCollegeId;
            }
            // Campus ownership is immutable for campus/college scoped users
            if (isset($input['campus_id']) && $scopeService->isGlobalScope($callerScope)) {
                $updateData['campus_id'] = ! empty($input['campus_id']) ? (int) $input['campus_id'] : null;
            }
            if (isset($input['description'])) {
                $updateData['description'] = trim((string) $input['description']);
            }
            if (isset($input['channel_reference']) || isset($input['reference_number'])) {
                $newChannelRef = trim((string) ($input['channel_reference'] ?? $input['reference_number'] ?? ''));
                $updateData['channel_reference'] = $newChannelRef !== '' ? $newChannelRef : null;
            }
            $effectiveMethod = strtolower(trim((string) ($updateData['payment_method'] ?? $payment['payment_method'] ?? 'cash')));
            $effectiveChannelRef = array_key_exists('channel_reference', $updateData)
                ? (string) ($updateData['channel_reference'] ?? '')
                : trim((string) ($payment['channel_reference'] ?? ''));
            $updateRefError = $this->validatePaymentChannelReference($effectiveMethod, $effectiveChannelRef, $paymentId);
            if ($updateRefError !== null) {
                $statusCode = str_contains($updateRefError, 'already been used') ? 409 : 422;
                return $this->response->setStatusCode($statusCode)->setJSON([
                    'success' => false,
                    'message' => $updateRefError,
                ]);
            }
            if (isset($input['notes'])) {
                $updateData['notes'] = trim((string) $input['notes']);
            }
            if (isset($input['status']) && ! $isCoordinator) {
                $newStatus = strtolower(trim((string) $input['status']));
                if (in_array($newStatus, ['verified', 'rejected', 'pending', 'refunded'], true)) {
                    $updateData['status'] = $newStatus;
                    if ($newStatus === 'verified' && empty($payment['verified_at'])) {
                        $currentUserId = session('auth_user.id') ?? session('auth_user.ID') ?? 1;
                        $updateData['verified_by'] = (int) $currentUserId;
                        $updateData['verified_at'] = date('Y-m-d H:i:s');
                    }
                }
            }

            if (!empty($updateData)) {
                $paymentModel->update($paymentId, $updateData);
            }

            $updatedPayment = $paymentModel->find($paymentId);
            $generatedAlumniId = null;

            if (($updatedPayment['status'] ?? '') === 'verified') {
                $generatedAlumniId = $this->handleAlumniIdGenerationForVerifiedPayment($updatedPayment);
                if ($generatedAlumniId !== null) {
                    $updatedPayment = $paymentModel->find($paymentId);
                }
            }

            $paymentDiff = \App\Models\Activity_Model::buildDiff(
                $payment,
                $updateData,
                ['payer_name', 'amount', 'payment_method', 'payment_type', 'status', 'college_id', 'channel_reference', 'description']
            );
            $this->logPaymentMonitoringActivity('update_payment', [
                'affected_record_id' => (string) $paymentId,
                'payment_id'         => $paymentId,
                'transaction_ref'    => $updatedPayment['transaction_ref'] ?? '',
                'payer_name'         => $updatedPayment['payer_name'] ?? '',
                'amount'             => $updatedPayment['amount'] ?? null,
                'payment_status'     => $updatedPayment['status'] ?? null,
                'campus_id'          => $updatedPayment['campus_id'] ?? null,
                'college_id'         => $updatedPayment['college_id'] ?? null,
                'before'             => $paymentDiff['before'],
                'after'              => $paymentDiff['after'],
            ], 'success');

            return $this->response->setJSON([
                'success' => true,
                'message' => 'Payment updated successfully.',
                'payment' => $updatedPayment,
                'generated_alumni_id' => $generatedAlumniId,
            ]);
        } catch (\Throwable $e) {
            $errMsg = 'Error updating payment: ' . $e->getMessage();
            $this->logPaymentMonitoringActivity('update_payment', [
                'affected_record_id' => (string) $paymentId,
                'payment_id'         => $paymentId,
                'reason'             => $errMsg,
            ], 'failed');
            $this->logPaymentMonitoringError(
                str_contains(strtolower($e->getMessage()), 'sql') || str_contains(strtolower($e->getMessage()), 'database') ? 'database_error' : 'application_error',
                'high',
                $errMsg,
                'staff/updatePayment',
                500,
                $e,
                ['payment_id' => $paymentId]
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to update payment right now. Please try again.',
            ]);
        }
    }

    public function updatePaymentStatus(): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized.',
            ]);
        }

        if (! $this->isStaffAuthorized()) {
            \App\Models\Activity_Model::recordSecurity(
                'Blocked Payment Verification Attempt',
                'payments',
                'Non-Head-Admin user attempted to update payment verification status.',
                [],
                $this->request
            );
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => 'Forbidden. Only Head Admins can update payment verification status.',
            ]);
        }

        $input = $this->request->getJSON(true) ?? $this->request->getPost();
        $paymentId = (int) ($input['payment_id'] ?? 0);
        $newStatus = strtolower(trim((string) ($input['status'] ?? '')));
        $notes = trim((string) ($input['notes'] ?? ''));

        if ($paymentId <= 0 || !in_array($newStatus, ['verified', 'rejected', 'pending', 'refunded'], true)) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Invalid payment ID or status.',
            ]);
        }

        try {
            $scopeService = new \App\Services\AssignmentScopeService();
            $callerScope = $scopeService->resolveCurrentUserScope();
            if (! $scopeService->isAdminOrGlobalScope($callerScope) || ($callerScope['scopeType'] ?? '') === 'college') {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Forbidden. Only Head Admins can update payment verification status.',
                ]);
            }

            $paymentModel = new \App\Models\PaymentModel();
            $payment = $paymentModel->find($paymentId);

            if (!$payment) {
                return $this->response->setStatusCode(404)->setJSON([
                    'success' => false,
                    'message' => 'Payment record not found.',
                ]);
            }

            if ($scopeService->isOrgScoped($callerScope)) {
                $callerCampusId = (int) ($callerScope['campus_id'] ?? 0);
                $paymentCampusId = (int) ($payment['campus_id'] ?? 0);
                if ($callerCampusId <= 0 || $paymentCampusId !== $callerCampusId) {
                    \App\Models\Activity_Model::recordSecurity(
                        'Blocked Cross-Campus Payment Verification',
                        'payments',
                        "Attempted to update verification status of Payment #{$paymentId} belonging to another campus.",
                        ['affected_record_id' => (string) $paymentId, 'campus_id' => $callerCampusId ?: null],
                        $this->request
                    );
                    return $this->response->setStatusCode(403)->setJSON([
                        'success' => false,
                        'message' => 'Forbidden. You cannot update payment status for another campus.',
                    ]);
                }
            }

            $currentUserId = session('auth_user.id') ?? session('auth_user.ID') ?? 1;

            $updateData = [
                'status' => $newStatus,
                'verified_by' => (int) $currentUserId,
                'verified_at' => date('Y-m-d H:i:s'),
            ];

            // If updating payment purpose alongside status update
            if (isset($input['payment_purpose_id']) || isset($input['payment_type'])) {
                $purposeModel = new \App\Models\PaymentPurposeModel();
                $purposeId = (int) ($input['payment_purpose_id'] ?? 0);
                $purpose = null;

                if ($purposeId > 0) {
                    $purpose = $purposeModel->findActiveById($purposeId);
                } elseif (!empty($input['payment_type'])) {
                    $code = trim((string) $input['payment_type']);
                    $purpose = is_numeric($code)
                        ? $purposeModel->findActiveById((int) $code)
                        : $purposeModel->findActiveByCode($code);
                }

                if (! $purpose) {
                    return $this->response->setStatusCode(400)->setJSON([
                        'success' => false,
                        'message' => 'The selected payment purpose does not exist or is inactive.',
                    ]);
                }

                $updateData['payment_purpose_id'] = (int) $purpose['id'];
                $updateData['payment_type'] = $purposeModel->resolvePaymentTypeEnum((string) $purpose['code']);
            }

            if ($notes !== '') {
                $existingNotes = (string) ($payment['notes'] ?? '');
                $updateData['notes'] = $existingNotes ? ($existingNotes . "\n" . "[Update]: " . $notes) : $notes;
            }

            $paymentModel->update($paymentId, $updateData);

            // Log activity for Developer System Monitoring
            $this->logPaymentMonitoringActivity('update_payment_status', [
                'affected_record_id' => (string) $paymentId,
                'payment_id'         => $paymentId,
                'transaction_ref'    => $payment['transaction_ref'] ?? '',
                'payer_name'         => $payment['payer_name'] ?? '',
                'before'             => ['status' => (string) ($payment['status'] ?? '')],
                'after'              => ['status' => $newStatus],
                'old_status'         => $payment['status'] ?? '',
                'new_status'         => $newStatus,
                'notes'              => $notes,
                'campus_id'          => $payment['campus_id'] ?? null,
                'college_id'         => $payment['college_id'] ?? null,
            ], 'success');

            $updatedPayment = $paymentModel->find($paymentId);

            // If payment purpose is alumni_id and status is verified, automatically generate Alumni ID
            $generatedAlumniId = $this->handleAlumniIdGenerationForVerifiedPayment($updatedPayment);
            if ($generatedAlumniId !== null) {
                $updatedPayment = $paymentModel->find($paymentId);
            }

            $message = 'Payment status updated to ' . ucfirst($newStatus) . '.';
            if ($generatedAlumniId !== null) {
                $message .= " Automatically generated Alumni ID: {$generatedAlumniId}.";
            }

            return $this->response->setJSON([
                'success' => true,
                'message' => $message,
                'payment' => $updatedPayment,
                'generated_alumni_id' => $generatedAlumniId,
            ]);
        } catch (\Throwable $e) {
            $errMsg = 'Error updating payment status: ' . $e->getMessage();
            $this->logPaymentMonitoringActivity('update_payment_status', [
                'affected_record_id' => (string) $paymentId,
                'payment_id'         => $paymentId,
                'new_status'         => $newStatus,
                'reason'             => $errMsg,
            ], 'failed');
            $this->logPaymentMonitoringError(
                str_contains(strtolower($e->getMessage()), 'sql') || str_contains(strtolower($e->getMessage()), 'database') ? 'database_error' : 'application_error',
                'high',
                $errMsg,
                'staff/updatePaymentStatus',
                500,
                $e,
                ['payment_id' => $paymentId, 'new_status' => $newStatus]
            );
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to update payment status right now. Please try again.',
            ]);
        }
    }

    /**
     * Check payment purpose and status:
     * Requires a linked purpose with code 'alumni_id' and payment status of 'verified'.
     * Does NOT generate an ID merely because a payment record was created.
     * Preserves existing controls that prevent duplicate ID generation.
     */
    private function handleAlumniIdGenerationForVerifiedPayment(array $payment): ?string
    {
        $status = strtolower(trim((string) ($payment['status'] ?? '')));

        // 1. Eligibility Rule: strictly require verified payment status
        if ($status !== 'verified') {
            return null;
        }

        // 2. Eligibility Rule: strictly require linked purpose with code 'alumni_id'
        $purposeCode = '';
        $purposeId = (int) ($payment['payment_purpose_id'] ?? 0);
        $purposeModel = new \App\Models\PaymentPurposeModel();

        if ($purposeId > 0) {
            $purpose = $purposeModel->find($purposeId);
            if ($purpose) {
                $purposeCode = strtolower(trim((string) $purpose['code']));
            }
        } elseif (!empty($payment['id'])) {
            $paymentModel = new \App\Models\PaymentModel();
            $dbPayment = $paymentModel->find((int) $payment['id']);
            if (!empty($dbPayment['payment_purpose_id'])) {
                $purpose = $purposeModel->find((int) $dbPayment['payment_purpose_id']);
                if ($purpose) {
                    $purposeCode = strtolower(trim((string) $purpose['code']));
                }
            }
        }

        // If purpose was not found via payment_purpose_id, check payment_type fallback
        if ($purposeCode === '' && !empty($payment['payment_type'])) {
            $purposeCode = strtolower(trim((string) $payment['payment_type']));
        }

        if ($purposeCode !== 'alumni_id') {
            return null;
        }

        $alumniModel = new \App\Models\AlumniModel();
        $db = \Config\Database::connect();
        $paymentCampusId = isset($payment['campus_id']) && is_numeric($payment['campus_id']) ? (int) $payment['campus_id'] : 0;
        $alumni = null;

        $findScopedAlumni = static function (callable $applyFilter) use ($db, $paymentCampusId): ?array {
            $b = $db->table('alumni a')
                ->select('a.*')
                ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left');
            if ($paymentCampusId > 0) {
                $b->where('c."Campus_ID"', $paymentCampusId);
            }
            $applyFilter($b);
            $row = $b->get()->getRowArray();
            return is_array($row) ? $row : null;
        };

        // Try matching by alumni_id foreign key (points to alumni.id) strictly within payment campus
        if (!empty($payment['alumni_id']) && is_numeric($payment['alumni_id'])) {
            $alumni = $findScopedAlumni(static fn ($b) => $b->where('a.id', (int) $payment['alumni_id']));
        }

        // Fallback: match by payer email strictly within payment campus
        if (!$alumni && !empty($payment['payer_email'])) {
            $payerEmailNorm = strtolower(trim((string) $payment['payer_email']));
            $alumni = $findScopedAlumni(static fn ($b) => $b->where('LOWER(a."Email")', $payerEmailNorm));
        }

        // Fallback: match by student number / alumni_id string strictly within payment campus
        if (!$alumni && !empty($payment['student_number'])) {
            $studentNum = trim((string) $payment['student_number']);
            $alumni = $findScopedAlumni(static fn ($b) => $b->where('a.alumni_id', $studentNum));
        }

        // Fallback: match by payer name strictly within payment campus
        if (!$alumni && !empty($payment['payer_name'])) {
            $payerName = strtolower(trim((string) $payment['payer_name']));
            $alumni = $findScopedAlumni(static fn ($b) => $b->where("LOWER(CONCAT(TRIM(a.\"FirstName\"), ' ', TRIM(a.\"LastName\")))", $payerName));
        }

        if (!$alumni) {
            // Fallback: check user_accounts (Role = 'alumni') strictly within payment campus
            $uaBuilder = $db->table('user_accounts')->where('LOWER("Role"::text)', 'alumni');
            if ($paymentCampusId > 0) {
                $uaBuilder->where('Campus', $paymentCampusId);
            }
            if (!empty($payment['payer_email'])) {
                $uaBuilder->where('LOWER("Email")', strtolower(trim((string) $payment['payer_email'])));
            } elseif (!empty($payment['payer_name'])) {
                $payerName = strtolower(trim((string) $payment['payer_name']));
                $uaBuilder->where("LOWER(CONCAT(TRIM(\"First_Name\"), ' ', TRIM(\"Last_Name\")))", $payerName);
            } else {
                return null;
            }
            $uaRow = $uaBuilder->get()->getRowArray();
            if (!$uaRow) {
                return null;
            }

            $currentAccId = trim((string) ($uaRow['account_id'] ?? ''));
            $generatedAlumniId = $currentAccId !== '' ? $currentAccId : $alumniModel->generateUniqueAlumniId();

            if ($currentAccId === '') {
                $db->table('user_accounts')
                    ->where('id', $uaRow['id'])
                    ->update(['account_id' => $generatedAlumniId]);
            }

            if (!empty($payment['id'])) {
                $paymentModel = new \App\Models\PaymentModel();
                $paymentUpdates = ['student_number' => $generatedAlumniId];
                $notes = (string) ($payment['notes'] ?? '');
                if (!str_contains($notes, "Alumni ID: {$generatedAlumniId}")) {
                    $paymentUpdates['notes'] = ($notes !== '' ? ($notes . "\n") : '') . "[System]: Verified Alumni ID Fee payment. Automatically generated and assigned Alumni ID: {$generatedAlumniId}.";
                }
                $paymentModel->update((int) $payment['id'], $paymentUpdates);
            }

            return $generatedAlumniId;
        }

        $alumniDbId = (int) $alumni['id'];

        // assignAlumniId preserves existing controls preventing duplicate ID generation
        $generatedAlumniId = $alumniModel->assignAlumniId($alumniDbId);

        if ($generatedAlumniId !== null && !empty($payment['id'])) {
            $paymentModel = new \App\Models\PaymentModel();
            $paymentId = (int) $payment['id'];

            // Update payment record to link directly to this alumni and store the generated ID
            $paymentUpdates = [
                'alumni_id' => $alumniDbId,
                'student_number' => $generatedAlumniId,
            ];

            $notes = (string) ($payment['notes'] ?? '');
            if (!str_contains($notes, "Alumni ID: {$generatedAlumniId}")) {
                $paymentUpdates['notes'] = ($notes !== '' ? ($notes . "\n") : '') . "[System]: Verified Alumni ID Fee payment. Automatically generated and assigned Alumni ID: {$generatedAlumniId}.";
            }

            $paymentModel->update($paymentId, $paymentUpdates);

            // Log activity
            try {
                $activityModel = new \App\Models\Activity_Model();
                $alumniName = trim(($alumni['FirstName'] ?? '') . ' ' . ($alumni['LastName'] ?? ''));
                $activityModel->logActivity(
                    session('auth_user') ?? ['name' => 'Head Admin', 'role' => 'head_admin'],
                    'generate_alumni_id',
                    'alumni',
                    [
                        'action' => 'generate_alumni_id',
                        'category' => 'alumni',
                        'description' => "Automatically generated Alumni ID {$generatedAlumniId} for {$alumniName} upon verified payment.",
                        'alumni_id' => $alumniDbId,
                        'generated_id_number' => $generatedAlumniId,
                        'transaction_ref' => $payment['transaction_ref'] ?? '',
                    ]
                );
            } catch (\Exception $e) {
                // Silently continue
            }
        }

        return $generatedAlumniId;
    }

    public function exportPayments(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setBody('Unauthorized.');
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            return $this->response->setStatusCode(403)->setBody('Forbidden.');
        }

        $paymentModel = new \App\Models\PaymentModel();
        $requestedCollegeId = $this->request->getGet('college_id') ?? 'all';

        $filters = [
            'status' => $this->request->getGet('status') ?? 'all',
            'payment_purpose_id' => $this->request->getGet('payment_purpose_id') ?? 'all',
            'payment_type' => $this->request->getGet('payment_type') ?? 'all',
            'payment_method' => $this->request->getGet('payment_method') ?? 'all',
            'college_id' => 'all',
            'search' => $this->request->getGet('search') ?? '',
            'date_from' => $this->request->getGet('date_from') ?? '',
            'date_to' => $this->request->getGet('date_to') ?? '',
        ];

        if (! $scopeService->isGlobalScope($scope)) {
            $scopedCampusId = (int) ($scope['campus_id'] ?? 0);
            if ($scopedCampusId <= 0) {
                return $this->response->setStatusCode(403)->setBody('Forbidden. Missing campus assignment.');
            }
            $filters['campus_id'] = $scopedCampusId;
            if (($scope['scopeType'] ?? '') === 'college') {
                $filters['college_id'] = (int) ($scope['college_id'] ?? 0);
            } elseif ($requestedCollegeId !== 'all' && is_numeric($requestedCollegeId) && (int) $requestedCollegeId > 0) {
                if (! $scopeService->isCollegeInScope((int) $requestedCollegeId, $scope)) {
                    \App\Models\Activity_Model::recordSecurity(
                        'Blocked Cross-Campus Payment Export',
                        'payments',
                        "Attempted to export payments for College #{$requestedCollegeId} outside assigned campus.",
                        ['campus_id' => $scopedCampusId, 'college_id' => (int) $requestedCollegeId],
                        $this->request
                    );
                    return $this->response->setStatusCode(403)->setBody('Forbidden. Selected college is outside your campus scope.');
                }
                $filters['college_id'] = (int) $requestedCollegeId;
            }
        } elseif ($requestedCollegeId !== 'all' && is_numeric($requestedCollegeId) && (int) $requestedCollegeId > 0) {
            $filters['college_id'] = (int) $requestedCollegeId;
        }

        $payments = $paymentModel->getFilteredPayments($filters);

        $filename = 'payments_report_' . date('Ymd_His') . '.csv';
        $output = fopen('php://temp', 'r+');

        // Report Header
        fputcsv($output, ['UNIVERSITY OF SCIENCE AND TECHNOLOGY OF SOUTHERN PHILIPPINES']);
        fputcsv($output, ['Payment Transactions Report']);
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        if ($dateFrom !== '' && $dateTo !== '') {
            fputcsv($output, ["Reporting Period: {$dateFrom} to {$dateTo}"]);
        }
        fputcsv($output, ['Generated on: ' . date('F d, Y h:i:s A')]);
        fputcsv($output, []);

        // Group payments by College
        $paymentsByCollege = [];
        foreach ($payments as $p) {
            $collegeName = trim((string) ($p['college_name'] ?? ($p['college_abbr'] ?? '')));
            if ($collegeName === '') {
                $collegeName = 'Unassigned / General';
            }
            $paymentsByCollege[$collegeName][] = $p;
        }
        ksort($paymentsByCollege);

        foreach ($paymentsByCollege as $collegeName => $collegePayments) {
            fputcsv($output, [\App\Services\ExportSanitizer::neutralizeFormula(strtoupper($collegeName))]);
            fputcsv($output, [
                'Alumni ID',
                'Full Name',
                'Payment Purpose',
                'Payment Method',
                'Amount',
            ]);

            foreach ($collegePayments as $p) {
                $purposeDisplay = !empty($p['payment_purpose_name'])
                    ? $p['payment_purpose_name']
                    : ucwords(str_replace('_', ' ', (string) ($p['payment_type'] ?? '')));

                $alumniIdDisplay = trim((string) ($p['resolved_student_number'] ?? ($p['student_number'] ?? ($p['alumni_id'] ?? ''))));

                fputcsv($output, [
                    \App\Services\ExportSanitizer::neutralizeFormula($alumniIdDisplay !== '' ? $alumniIdDisplay : 'N/A'),
                    \App\Services\ExportSanitizer::neutralizeFormula($p['payer_name'] ?? 'N/A'),
                    \App\Services\ExportSanitizer::neutralizeFormula($purposeDisplay),
                    \App\Services\ExportSanitizer::neutralizeFormula(strtoupper(str_replace('_', ' ', (string) ($p['payment_method'] ?? '')))),
                    number_format((float) ($p['amount'] ?? 0), 2, '.', ''),
                ]);
            }

            fputcsv($output, []);
        }

        rewind($output);
        $csvContent = stream_get_contents($output);
        fclose($output);

        $this->logPaymentMonitoringActivity('export_payments_csv', [
            'filename'               => $filename,
            'format'                 => 'csv',
            'exported_records_count' => count($payments),
            'records_processed'      => count($payments),
            'campus_id'              => $filters['campus_id'] ?? null,
            'college_id'             => is_numeric($filters['college_id'] ?? null) ? (int) $filters['college_id'] : null,
            'filters'                => $filters,
        ], 'success');

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->setBody($csvContent);
    }

    /**
     * Check if payment records exist for the selected filters before exporting to Excel.
     * Prevents misleading empty reports and keeps the modal open.
     */
    public function checkPaymentExcelCount(): ResponseInterface
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setJSON([
                'success' => false,
                'message' => 'Unauthorized access.',
            ]);
        }

        $filters = $this->extractAndSanitizePaymentFilters();

        if (empty($filters['date_from']) || empty($filters['date_to'])) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'count' => 0,
                'message' => 'Please select both "From Date" and "To Date" before exporting.',
            ]);
        }

        $paymentModel = new \App\Models\PaymentModel();
        $payments = $paymentModel->getPaymentsForExcelReport($filters);
        $count = count($payments);

        if ($count === 0) {
            return $this->response->setJSON([
                'success' => false,
                'count' => 0,
                'message' => 'No payment records were found for the selected date range and filters.',
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'count' => $count,
            'message' => "Found {$count} matching payment record(s).",
        ]);
    }

    /**
     * Generate and stream formatted Excel payment report using PhpSpreadsheet.
     */
    public function exportPaymentExcel()
    {
        if (! $this->isStaffAuthorized()) {
            return $this->response->setStatusCode(401)->setBody('Unauthorized access.');
        }

        $filters = $this->extractAndSanitizePaymentFilters();

        if (empty($filters['date_from']) || empty($filters['date_to'])) {
            return $this->response->setStatusCode(400)->setJSON([
                'success' => false,
                'message' => 'Please select both "From Date" and "To Date" before exporting.',
            ]);
        }

        $paymentModel = new \App\Models\PaymentModel();
        $payments = $paymentModel->getPaymentsForExcelReport($filters);

        // Empty result handling
        if (empty($payments)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'No payment records were found for the selected filters.',
            ]);
        }

        try {
            // Generate Excel file via PaymentReportService
            $service = new \App\Services\PaymentReportService();
            $spreadsheet = $service->generate($payments, $filters);
            $filename = $service->generateFilename($filters);

            // Log export activity for Developer System Monitoring under module `payments`
            $this->logPaymentMonitoringActivity('export_payment_report', [
                'filename'               => $filename,
                'exported_records_count' => count($payments),
                'filters'                => [
                    'date_from'         => $filters['date_from'] ?? 'all',
                    'date_to'           => $filters['date_to'] ?? 'all',
                    'campus_id'         => $filters['campus_id'] ?? 'all',
                    'college_id'        => $filters['college_id'] ?? 'all',
                    'payment_type'      => $filters['payment_type'] ?? 'all',
                    'payment_method'    => $filters['payment_method'] ?? 'all',
                    'status'            => $filters['status'] ?? 'all',
                    'submitted_by_role' => $filters['submitted_by_role'] ?? 'all',
                ],
            ], 'success');

            $stream = fopen('php://temp', 'r+');
            if ($stream === false) {
                throw new \RuntimeException('Unable to open temporary stream for Excel export.');
            }
            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save($stream);
            rewind($stream);
            $xlsxBinary = (string) stream_get_contents($stream);
            fclose($stream);

            $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) $filename) ?: 'payment_report.xlsx';

            return $this->response
                ->setStatusCode(200)
                ->setHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
                ->setHeader('Content-Disposition', 'attachment; filename="' . $safeFilename . '"')
                ->setHeader('Cache-Control', 'max-age=0, no-cache, no-store, must-revalidate')
                ->setHeader('Pragma', 'public')
                ->setHeader('Expires', '0')
                ->setBody($xlsxBinary);
        } catch (\Throwable $e) {
            $errMsg = 'Error exporting payment Excel report: ' . $e->getMessage();
            $this->logPaymentMonitoringActivity('export_payment_report', [
                'reason'  => $errMsg,
                'filters' => $filters,
            ], 'failed');
            $this->logPaymentMonitoringError('application_error', 'high', $errMsg, 'staff/exportPaymentExcel', 500, $e, [
                'filters' => $filters,
            ]);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to export payment report right now. Please try again.',
            ]);
        }
    }

    /**
     * Extract and sanitize payment report filter parameters from GET or POST requests.
     */
    private function extractAndSanitizePaymentFilters(): array
    {
        $input = array_merge($this->request->getGet(), $this->request->getPost(), $this->request->getJSON(true) ?? []);

        $dateFrom = trim((string) ($input['date_from'] ?? ''));
        $dateTo = trim((string) ($input['date_to'] ?? ''));
        $collegeId = trim((string) ($input['college_id'] ?? 'all'));
        $paymentPurposeId = trim((string) ($input['payment_purpose_id'] ?? 'all'));
        $paymentType = trim((string) ($input['payment_type'] ?? 'all'));
        $paymentMethod = trim((string) ($input['payment_method'] ?? 'all'));
        $status = trim((string) ($input['status'] ?? 'all'));

        // Strictly enforce verified AssignmentScopeService scope (never fail open on empty/non-numeric campus)
        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();

        $filters = [];

        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $filters['date_from'] = $dateFrom;
        }

        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $filters['date_to'] = $dateTo;
        }

        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            $filters['campus_id'] = -1;
        } elseif (! $scopeService->isGlobalScope($scope)) {
            $scopedCampusId = (int) ($scope['campus_id'] ?? 0);
            $filters['campus_id'] = $scopedCampusId > 0 ? $scopedCampusId : -1;
            if (($scope['scopeType'] ?? '') === 'college') {
                $filters['college_id'] = (int) ($scope['college_id'] ?? -1);
            } elseif ($collegeId !== 'all' && is_numeric($collegeId) && (int) $collegeId > 0) {
                $filters['college_id'] = $scopeService->isCollegeInScope((int) $collegeId, $scope)
                    ? (int) $collegeId
                    : -1;
            }
        } elseif ($collegeId !== 'all' && is_numeric($collegeId) && (int) $collegeId > 0) {
            $filters['college_id'] = (int) $collegeId;
        }

        if ($paymentPurposeId !== 'all' && is_numeric($paymentPurposeId) && (int) $paymentPurposeId > 0) {
            $filters['payment_purpose_id'] = (int) $paymentPurposeId;
        }

        $allowedTypes = ['alumni_id', 'event_fee', 'membership', 'graduation_fee', 'donation', 'document_cert', 'other'];
        if ($paymentType !== 'all') {
            if (is_numeric($paymentType) && (int) $paymentType > 0) {
                $filters['payment_purpose_id'] = (int) $paymentType;
            } elseif (in_array($paymentType, $allowedTypes, true)) {
                $filters['payment_type'] = $paymentType;
            }
        }

        $allowedMethods = ['cash', 'gcash', 'maya', 'bank_transfer', 'online_portal', 'over_the_counter'];
        if ($paymentMethod !== 'all' && in_array($paymentMethod, $allowedMethods, true)) {
            $filters['payment_method'] = $paymentMethod;
        }

        $allowedStatuses = ['pending', 'verified', 'rejected', 'refunded'];
        if ($status !== 'all' && in_array($status, $allowedStatuses, true)) {
            $filters['status'] = $status;
        }

        return $filters;

    }

    public function verifyHighRiskDeletePassword(): ResponseInterface
    {
        $service = new \App\Services\HighRiskDeleteService();
        $auth = $service->requireHeadAdmin();
        if (! $auth['ok']) {
            return $this->response->setStatusCode((int) $auth['status'])->setJSON([
                'success' => false,
                'message' => $auth['message'],
            ]);
        }

        $input = $this->request->getJSON(true) ?? $this->request->getPost();
        $password = (string) ($input['password'] ?? '');
        $recordType = strtolower(trim((string) ($input['recordType'] ?? '')));
        $recordId = trim((string) ($input['recordId'] ?? ''));
        $recordName = trim((string) ($input['recordName'] ?? $recordId));

        if (! in_array($recordType, ['college', 'department', 'batch', 'coordinator'], true) || $recordId === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Invalid deletion target.',
            ]);
        }

        $result = $service->verifyPasswordAndIssueGrant(
            $auth['user'],
            $password,
            $recordType,
            $recordId,
            $recordName,
            $this->request
        );

        if (! $result['ok']) {
            return $this->response->setStatusCode((int) $result['status'])->setJSON([
                'success' => false,
                'message' => $result['message'],
            ]);
        }

        return $this->response->setJSON([
            'success'           => true,
            'verificationToken' => $result['verificationToken'],
        ]);
    }

    public function logHighRiskDeleteCancelled(): ResponseInterface
    {
        $service = new \App\Services\HighRiskDeleteService();
        $auth = $service->requireHeadAdmin();
        if (! $auth['ok']) {
            return $this->response->setStatusCode((int) $auth['status'])->setJSON([
                'success' => false,
                'message' => $auth['message'],
            ]);
        }

        $input = $this->request->getJSON(true) ?? $this->request->getPost();
        $recordType = strtolower(trim((string) ($input['recordType'] ?? 'record')));
        $recordId = trim((string) ($input['recordId'] ?? ''));
        $recordName = trim((string) ($input['recordName'] ?? $recordId));

        $service->consumeGrant();
        $service->logAttempt($auth['user'], $recordType, $recordId, $recordName, 'cancelled', 'Head Admin cancelled deletion confirmation.', $this->request);

        return $this->response->setJSON(['success' => true]);
    }

    public function deleteCollege(int $collegeId): ResponseInterface
    {
        $service = new \App\Services\HighRiskDeleteService();
        $auth = $service->requireHeadAdmin();
        if (! $auth['ok']) {
            return $this->response->setStatusCode((int) $auth['status'])->setJSON([
                'success' => false,
                'message' => $auth['message'],
            ]);
        }

        $campusId = (int) $auth['campusId'];
        $input = $this->request->getJSON(true) ?? $this->request->getPost();
        $verificationToken = (string) ($input['verificationToken'] ?? '');
        $confirmationText = (string) ($input['confirmationText'] ?? '');

        $collegeModel = new \App\Models\CollegeModel();
        $college = $collegeModel
            ->where('College_ID', $collegeId)
            ->where('Campus_ID', $campusId)
            ->first();

        if (! is_array($college)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'College not found in your campus.',
            ]);
        }

        $collegeName = (string) ($college['College_Name'] ?? ('College #' . $collegeId));

        $check = $service->validateFinalConfirmation($auth['user'], $verificationToken, $confirmationText, 'college', (string) $collegeId);
        if (! $check['ok']) {
            return $this->response->setStatusCode((int) $check['status'])->setJSON([
                'success' => false,
                'message' => $check['message'],
            ]);
        }

        $db = \Config\Database::connect();
        $dependencies = [];

        $deptCount = (int) $db->table('departments')->where('"College_ID"', $collegeId)->countAllResults();
        if ($deptCount > 0) {
            $dependencies[] = "{$deptCount} department(s)";
        }
        $alumniCount = (int) $db->table('alumni')->where('"College_ID"', $collegeId)->countAllResults();
        if ($alumniCount > 0) {
            $dependencies[] = "{$alumniCount} alumni record(s)";
        }
        $staffCount = (int) $db->table('staffs')->where('"College_ID"', $collegeId)->countAllResults();
        if ($staffCount > 0) {
            $dependencies[] = "{$staffCount} coordinator/staff assignment(s)";
        }
        $paymentCount = (int) $db->table('payments')->where('college_id', $collegeId)->countAllResults();
        if ($paymentCount > 0) {
            $dependencies[] = "{$paymentCount} payment record(s)";
        }
        $accountCount = (int) $db->table('user_accounts')
            ->where('LOWER("College")', strtolower($collegeName))
            ->where('"Campus"', $campusId)
            ->countAllResults();
        if ($accountCount > 0) {
            $dependencies[] = "{$accountCount} user account(s)";
        }

        if ($dependencies !== []) {
            $depSummary = implode(', ', $dependencies);
            $msg = "Cannot delete {$collegeName} because it is still referenced by: {$depSummary}. Please remove or reassign dependent records first.";
            $service->logAttempt($auth['user'], 'college', (string) $collegeId, $collegeName, 'blocked_due_to_dependencies', $msg, $this->request);
            return $this->response->setStatusCode(422)->setJSON([
                'success'      => false,
                'blocked'      => true,
                'dependencies' => $dependencies,
                'message'      => $msg,
            ]);
        }

        $db->transBegin();
        try {
            $db->table('alumni_batch_colleges')->where('"College_ID"', $collegeId)->delete();
            $db->table('alumni_batch_departments')->where('"College_ID"', $collegeId)->delete();
            $db->table('colleges')->where('"College_ID"', $collegeId)->where('"Campus_ID"', $campusId)->delete();

            if ($db->transStatus() === false) {
                $db->transRollback();
                throw new \RuntimeException('Database transaction failed while deleting college.');
            }
            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', 'StaffController::deleteCollege failed: {msg}', ['msg' => $e->getMessage()]);
            $service->logAttempt($auth['user'], 'college', (string) $collegeId, $collegeName, 'failed', 'Unable to delete college due to a database error.', $this->request);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to delete college due to a database error.',
            ]);
        }

        $service->consumeGrant();
        $service->logAttempt($auth['user'], 'college', (string) $collegeId, $collegeName, 'successful_deletion', 'College permanently deleted.', $this->request);

        return $this->response->setJSON([
            'success' => true,
            'message' => "College \"{$collegeName}\" deleted successfully.",
        ]);
    }

    public function deleteDepartment(int $departmentId): ResponseInterface
    {
        $service = new \App\Services\HighRiskDeleteService();
        $auth = $service->requireHeadAdmin();
        if (! $auth['ok']) {
            return $this->response->setStatusCode((int) $auth['status'])->setJSON([
                'success' => false,
                'message' => $auth['message'],
            ]);
        }

        $campusId = (int) $auth['campusId'];
        $input = $this->request->getJSON(true) ?? $this->request->getPost();
        $verificationToken = (string) ($input['verificationToken'] ?? '');
        $confirmationText = (string) ($input['confirmationText'] ?? '');

        $deptModel = new \App\Models\DepartmentModel();
        $department = $deptModel
            ->where('Department_ID', $departmentId)
            ->where('Campus_ID', $campusId)
            ->first();

        if (! is_array($department)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Department not found in your campus.',
            ]);
        }

        $deptName = (string) ($department['Department_Name'] ?? ('Department #' . $departmentId));

        $check = $service->validateFinalConfirmation($auth['user'], $verificationToken, $confirmationText, 'department', (string) $departmentId);
        if (! $check['ok']) {
            return $this->response->setStatusCode((int) $check['status'])->setJSON([
                'success' => false,
                'message' => $check['message'],
            ]);
        }

        $db = \Config\Database::connect();
        $dependencies = [];

        $alumniCount = (int) $db->table('alumni')->where('"Department_ID"', $departmentId)->countAllResults();
        if ($alumniCount > 0) {
            $dependencies[] = "{$alumniCount} alumni record(s)";
        }
        $staffCount = (int) $db->table('staffs')->where('"Department_ID"', $departmentId)->countAllResults();
        if ($staffCount > 0) {
            $dependencies[] = "{$staffCount} coordinator/staff assignment(s)";
        }
        $accountCount = (int) $db->table('user_accounts')
            ->where('LOWER("Department")', strtolower($deptName))
            ->where('"Campus"', $campusId)
            ->countAllResults();
        if ($accountCount > 0) {
            $dependencies[] = "{$accountCount} user account(s)";
        }

        if ($dependencies !== []) {
            $depSummary = implode(', ', $dependencies);
            $msg = "Cannot delete {$deptName} because it is still referenced by: {$depSummary}. Please remove or reassign dependent records first.";
            $service->logAttempt($auth['user'], 'department', (string) $departmentId, $deptName, 'blocked_due_to_dependencies', $msg, $this->request);
            return $this->response->setStatusCode(422)->setJSON([
                'success'      => false,
                'blocked'      => true,
                'dependencies' => $dependencies,
                'message'      => $msg,
            ]);
        }

        $db->transBegin();
        try {
            $db->table('alumni_batch_departments')->where('"Department_ID"', $departmentId)->delete();
            $db->table('departments')->where('"Department_ID"', $departmentId)->where('"Campus_ID"', $campusId)->delete();

            if ($db->transStatus() === false) {
                $db->transRollback();
                throw new \RuntimeException('Database transaction failed while deleting department.');
            }
            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', 'StaffController::deleteDepartment failed: {msg}', ['msg' => $e->getMessage()]);
            $service->logAttempt($auth['user'], 'department', (string) $departmentId, $deptName, 'failed', 'Unable to delete department due to a database error.', $this->request);
            return $this->response->setStatusCode(500)->setJSON([
                'success' => false,
                'message' => 'Unable to delete department due to a database error.',
            ]);
        }

        $service->consumeGrant();
        $service->logAttempt($auth['user'], 'department', (string) $departmentId, $deptName, 'successful_deletion', 'Department permanently deleted.', $this->request);

        return $this->response->setJSON([
            'success' => true,
            'message' => "Department \"{$deptName}\" deleted successfully.",
        ]);
    }

    private function paymentMethodRequiresReference(string $paymentMethod): bool
    {
        $method = strtolower(trim($paymentMethod));
        return in_array($method, ['gcash', 'bank_transfer', 'maya', 'online_portal'], true)
            || str_contains($method, 'bank');
    }

    private function ensurePaymentChannelRefUniqueIndex(): void
    {
        // No-op: idx_payments_method_channel_ref_unique is managed via SQL migrations.
    }

    private function validatePaymentChannelReference(string $paymentMethod, string $channelRef, ?int $excludePaymentId = null): ?string
    {
        $cleanRef = trim($channelRef);
        if ($this->paymentMethodRequiresReference($paymentMethod) && $cleanRef === '') {
            return 'A valid reference number is required for GCash and bank/online payments.';
        }

        if ($cleanRef !== '') {
            $db = \Config\Database::connect();
            $builder = $db->table('payments')
                ->select('id')
                ->where('LOWER(payment_method::text)', strtolower(trim($paymentMethod)))
                ->where('LOWER(TRIM(channel_reference))', strtolower($cleanRef));
            if ($excludePaymentId !== null && $excludePaymentId > 0) {
                $builder->where('id !=', $excludePaymentId);
            }
            $duplicate = $builder->limit(1)->get()->getRowArray();
            if (is_array($duplicate)) {
                return 'This reference number has already been used.';
            }
        }

        return null;
    }

    public function commonCss(): ResponseInterface
    {
        $css = file_get_contents(APPPATH . 'Views/HTML/Staff/StaffCommon.css');
        $skeletonCss = is_file(FCPATH . 'CSS/SkeletonLoader.css') ? (string) file_get_contents(FCPATH . 'CSS/SkeletonLoader.css') : '';
        $themePath = APPPATH . 'Views/HTML/Staff/HeadAdminTheme.css';
        $theme = is_file($themePath) ? (string) file_get_contents($themePath) : '';

        return $this->response
            ->setContentType('text/css')
            ->setHeader('Cache-Control', 'no-cache, must-revalidate')
            ->setBody(($css === false ? '' : $css) . "\n" . $skeletonCss . "\n" . $theme);
    }

    public function commonJs(): ResponseInterface
    {
        $csrf = is_file(FCPATH . 'JS/CsrfFetch.js') ? (string) file_get_contents(FCPATH . 'JS/CsrfFetch.js') : '';
        $cache = is_file(FCPATH . 'JS/AppCache.js') ? (string) file_get_contents(FCPATH . 'JS/AppCache.js') : '';
        $navGuard = is_file(FCPATH . 'JS/NavGuard.js') ? (string) file_get_contents(FCPATH . 'JS/NavGuard.js') : '';
        $textStd = is_file(FCPATH . 'JS/TextStandardizer.js') ? (string) file_get_contents(FCPATH . 'JS/TextStandardizer.js') : '';
        $skeleton = is_file(FCPATH . 'JS/SkeletonLoader.js') ? (string) file_get_contents(FCPATH . 'JS/SkeletonLoader.js') : '';
        $timeAgo = is_file(FCPATH . 'JS/TimeAgo.js') ? (string) file_get_contents(FCPATH . 'JS/TimeAgo.js') : '';
        $highRiskModal = is_file(FCPATH . 'JS/HighRiskDeleteModal.js') ? (string) file_get_contents(FCPATH . 'JS/HighRiskDeleteModal.js') : '';
        $js = file_get_contents(APPPATH . 'Views/HTML/Staff/StaffCommon.js');
        $uxPath = APPPATH . 'Views/HTML/Staff/HeadAdminUX.js';
        $ux = is_file($uxPath) ? (string) file_get_contents($uxPath) : '';

        return $this->response
            ->setContentType('application/javascript')
            ->setHeader('Cache-Control', 'no-cache, must-revalidate')
            ->setBody($csrf . "\n" . $cache . "\n" . $navGuard . "\n" . $textStd . "\n" . $skeleton . "\n" . $timeAgo . "\n" . $highRiskModal . "\n" . ($js === false ? '' : $js) . "\n" . $ux);
    }

    private function renderProtectedView(string $view): ResponseInterface
    {
        if (! session()->has('auth_user')) {
            return redirect()->to(base_url('/'));
        }

        $role = strtolower((string) (session('auth_user.role') ?? ''));
        if ($role !== 'head_admin') {
            return redirect()->to(base_url('alumni/Main.html'));
        }

        return $this->response
            ->setContentType('text/html', 'UTF-8')
            ->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->setHeader('Pragma', 'no-cache')
            ->setBody(view($view));
    }
}
