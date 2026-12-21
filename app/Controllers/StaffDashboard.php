<?php

namespace App\Controllers;

use App\Models\AlumniModel;
use App\Models\EventModel;

class StaffDashboard extends BaseController
{
    protected $alumniModel;
    protected $eventModel;

    public function __construct()
    {
        $this->alumniModel = new AlumniModel();
        $this->eventModel = new EventModel();
    }

    public function index()
    {
        $role = normalize_role((string) (session('auth_user.role') ?? ''));
        if ($role === 'coordinator') {
            return redirect()->to(base_url('coordinator/Dashboard.html'));
        }
        if ($role === 'developer') {
            return redirect()->to(base_url('developer/Dashboard.html'));
        }
        if ($role === 'alumni') {
            return redirect()->to(base_url('alumni/Main.html'));
        }

        return redirect()->to(base_url('staff/Dashboard.html'));
    }

    // API endpoint to get dashboard data
    public function getDashboardData()
    {
        try {
            $scopeService = new \App\Services\AssignmentScopeService();
            $scope = $scopeService->resolveCurrentUserScope();

            if (! $scopeService->isAdminOrGlobalScope($scope)) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => (string) ($scope['message'] ?? 'Forbidden.'),
                ]);
            }

            $rawBatchYear = trim((string) ($this->request ? $this->request->getGet('batchYear') : ''));
            $batchYear = ($rawBatchYear !== '' && strtolower($rawBatchYear) !== 'all' && preg_match('/^\d{4}$/', $rawBatchYear) === 1)
                ? $rawBatchYear
                : null;

            $db = \Config\Database::connect();
            if ($scopeService->isOrgScoped($scope) || $batchYear !== null) {
                $totalBuilder = $db->table('alumni')
                    ->join('colleges c', 'c."College_ID" = alumni."College_ID"', 'left')
                    ->join('departments d', 'd."Department_ID" = alumni."Department_ID"', 'left')
                    ->where("LOWER(COALESCE(alumni.\"Status\"::text, '')) !=", 'inactive');
                if ($scopeService->isOrgScoped($scope)) {
                    $scopeService->applyAlumniScope($totalBuilder, $scope, 'alumni', 'c', 'd');
                }
                if ($batchYear !== null) {
                    $totalBuilder->where('TRIM(alumni."GraduationYear"::text)', $batchYear);
                }
                $totalAlumni = $totalBuilder->countAllResults();

                $activeBuilder = $db->table('alumni')
                    ->join('colleges c', 'c."College_ID" = alumni."College_ID"', 'left')
                    ->join('departments d', 'd."Department_ID" = alumni."Department_ID"', 'left')
                    ->where('LOWER(alumni."Status"::text)', 'active');
                if ($scopeService->isOrgScoped($scope)) {
                    $scopeService->applyAlumniScope($activeBuilder, $scope, 'alumni', 'c', 'd');
                }
                if ($batchYear !== null) {
                    $activeBuilder->where('TRIM(alumni."GraduationYear"::text)', $batchYear);
                }
                $activeAlumni = $activeBuilder->countAllResults();
            } else {
                $totalAlumni = $this->alumniModel->getTotalAlumni();
                $activeAlumni = $this->alumniModel->getActiveAlumni();
            }

            $tracedGraduates = $this->calculateTracedGraduates($scope, $totalAlumni, $batchYear);
            $employmentRate = $this->calculateEmploymentRate($scope, $totalAlumni, $batchYear);
            $curriculumAlignment = $this->calculateCurriculumAlignment($scope, $batchYear);
            $timeToFirstEmployment = $this->calculateTimeToFirstEmployment($scope, $batchYear);
            $distributionEmployment = $this->calculateDistributionEmployment($scope, $batchYear);
            $demographicAndSector = $this->calculateDemographicAndSectorAnalytics($scope, $batchYear);

            $data = [
                'totalAlumni'            => $totalAlumni,
                'activeAlumni'           => $activeAlumni,
                'upcomingEvents'         => $this->eventModel->getUpcomingEventsCount($scope),
                'tracedGraduates'        => $tracedGraduates,
                'employmentRate'         => $employmentRate,
                'curriculumAlignment'    => $curriculumAlignment,
                'timeToFirstEmployment'  => $timeToFirstEmployment,
                'distributionEmployment' => $distributionEmployment,
                'genderAnalytics'        => $demographicAndSector['genderAnalytics'],
                'sectorAnalytics'        => $demographicAndSector['sectorAnalytics'],
                'industryAnalytics'      => $demographicAndSector['industryAnalytics'],
            ];

            return $this->response->setJSON($data);

        } catch (\Throwable $e) {
            log_message('error', 'StaffDashboard::getDashboardData failed: {msg}', ['msg' => $e->getMessage()]);
            return $this->response->setStatusCode(500)->setJSON([
                'error' => 'Unable to load dashboard data.'
            ]);
        }
    }

    /**
     * Normalize a raw curriculum alignment answer value without modifying stored data.
     * Returns 'related', 'moderately_related', 'unrelated', or null if unanswered/invalid.
     */
    public static function normalizeCurriculumAlignmentAnswer(?string $rawValue): ?string
    {
        if ($rawValue === null) {
            return null;
        }

        $normalized = strtolower(trim((string) preg_replace('/\s+/', ' ', $rawValue)));
        if ($normalized === '') {
            return null;
        }

        if ($normalized === 'related') {
            return 'related';
        }
        if ($normalized === 'moderately related') {
            return 'moderately_related';
        }
        if ($normalized === 'unrelated') {
            return 'unrelated';
        }

        return null;
    }

    /**
     * Compute Curriculum Alignment percentage and response distribution from valid counts.
     *
     * Scoring:
     * - Related = 3
     * - Moderately Related = 2
     * - Unrelated = 1
     *
     * Formula: (Total Actual Score / (Total Valid Responses * 3)) * 100
     *
     * @return array<string, mixed>
     */
    public static function computeCurriculumAlignmentMetrics(
        int $relatedCount,
        int $moderatelyRelatedCount,
        int $unrelatedCount
    ): array {
        $related = max(0, $relatedCount);
        $moderatelyRelated = max(0, $moderatelyRelatedCount);
        $unrelated = max(0, $unrelatedCount);

        $totalValid = $related + $moderatelyRelated + $unrelated;
        $totalActualScore = ($related * 3) + ($moderatelyRelated * 2) + ($unrelated * 1);
        $totalPossibleScore = $totalValid * 3;

        $alignmentPercentage = $totalValid > 0
            ? round(($totalActualScore / $totalPossibleScore) * 100, 2)
            : 0.0;

        $relatedPct = $totalValid > 0 ? round(($related / $totalValid) * 100, 2) : 0.0;
        $moderatelyRelatedPct = $totalValid > 0 ? round(($moderatelyRelated / $totalValid) * 100, 2) : 0.0;
        $unrelatedPct = $totalValid > 0 ? round(($unrelated / $totalValid) * 100, 2) : 0.0;

        return [
            'hasData'             => $totalValid > 0,
            'alignmentPercentage' => $alignmentPercentage,
            'totalValidResponses' => $totalValid,
            'totalActualScore'    => $totalActualScore,
            'totalPossibleScore'  => $totalPossibleScore,
            'distribution'        => [
                'related' => [
                    'label'      => 'Related',
                    'score'      => 3,
                    'count'      => $related,
                    'percentage' => $relatedPct,
                ],
                'moderatelyRelated' => [
                    'label'      => 'Moderately Related',
                    'score'      => 2,
                    'count'      => $moderatelyRelated,
                    'percentage' => $moderatelyRelatedPct,
                ],
                'unrelated' => [
                    'label'      => 'Unrelated',
                    'score'      => 1,
                    'count'      => $unrelated,
                    'percentage' => $unrelatedPct,
                ],
            ],
        ];
    }

    /**
     * Join `responses r` to `alumni al` via a hash-joinable UNION ALL subquery
     * (email match OR legacy user_id match) instead of an OR-join that forces
     * O(N*M) nested-loop scans in PostgreSQL at scale.
     *
     * @param \CodeIgniter\Database\BaseBuilder $builder
     */
    private function applyResponseAlumniJoin($builder, string $joinType = 'inner'): void
    {
        $subquery = '(SELECT r_e.id AS response_id, al_e.id AS alumni_pk '
            . 'FROM responses r_e '
            . 'INNER JOIN alumni al_e ON LOWER(al_e."Email") = LOWER(r_e.user_email) '
            . "WHERE r_e.user_email IS NOT NULL AND r_e.user_email <> '' "
            . 'UNION ALL '
            . 'SELECT r_u.id AS response_id, al_u.id AS alumni_pk '
            . 'FROM responses r_u '
            . 'INNER JOIN alumni al_u ON al_u.alumni_id = r_u.user_id '
            . "WHERE (r_u.user_email IS NULL OR r_u.user_email = '') AND r_u.user_id IS NOT NULL AND r_u.user_id <> ''"
            . ') mra';

        $builder
            ->join($subquery, 'mra.response_id = r.id', $joinType, false)
            ->join('alumni al', 'al.id = mra.alumni_pk', $joinType);
    }

    /**
     * Calculate Curriculum Alignment metrics from actual Supabase survey responses,
     * enforcing Head Admin campus / Coordinator college scope on the backend.
     *
     * @param array<string, mixed>|null $scope
     * @return array<string, mixed>
     */
    public function calculateCurriculumAlignment(?array $scope, ?string $batchYear = null): array
    {
        $db = \Config\Database::connect();
        $scopeService = new \App\Services\AssignmentScopeService();

        $isOrgScoped = $scopeService->isOrgScoped($scope);
        $builder = $db->table('answers a')
            ->select("COALESCE(NULLIF(TRIM(ch.choice_text), ''), NULLIF(TRIM(a.answer_text), '')) AS raw_answer", false)
            ->join('questions q', 'q.id = a.question_id', 'inner')
            ->join('responses r', 'r.id = a.response_id', 'inner')
            ->join('choices ch', 'ch.id = a.choice_id', 'left');
        $this->applyResponseAlumniJoin($builder, $isOrgScoped ? 'inner' : 'left');
        $builder
            ->join('colleges col', 'col."College_ID" = al."College_ID"', $isOrgScoped ? 'inner' : 'left')
            ->join('departments d', 'd."Department_ID" = al."Department_ID"', 'left')
            ->groupStart()
                ->where("LOWER(REGEXP_REPLACE(TRIM(q.question_text), '\\s+', ' ', 'g')) IN ('is your job related to your degree?', 'is your job related to your degree')", null, false)
                ->orWhere("LOWER(TRIM(COALESCE(q.analytics_key, ''))) IN ('curriculum_alignment', 'job_related_to_degree')", null, false)
            ->groupEnd();

        if ($scope !== null) {
            $scopeService->applyAlumniScope($builder, $scope, 'al', 'col', 'd');
        }

        if ($batchYear !== null && $batchYear !== '') {
            $builder->where('TRIM(al."GraduationYear"::text)', $batchYear);
        }

        $rows = $builder->get()->getResultArray();

        $relatedCount = 0;
        $moderatelyRelatedCount = 0;
        $unrelatedCount = 0;

        foreach ($rows as $row) {
            $bucket = self::normalizeCurriculumAlignmentAnswer(
                isset($row['raw_answer']) ? (string) $row['raw_answer'] : null
            );

            if ($bucket === 'related') {
                $relatedCount++;
            } elseif ($bucket === 'moderately_related') {
                $moderatelyRelatedCount++;
            } elseif ($bucket === 'unrelated') {
                $unrelatedCount++;
            }
        }

        return self::computeCurriculumAlignmentMetrics(
            $relatedCount,
            $moderatelyRelatedCount,
            $unrelatedCount
        );
    }

    /**
     * Count distinct alumni in scope who have submitted at least one tracer survey response.
     *
     * @param array<string, mixed>|null $scope
     * @return array<string, mixed>
     */
    public function calculateTracedGraduates(?array $scope, int $totalAlumni, ?string $batchYear = null): array
    {
        $db = \Config\Database::connect();
        $scopeService = new \App\Services\AssignmentScopeService();

        $isOrgScoped = $scopeService->isOrgScoped($scope);
        $builder = $db->table('responses r')
            ->select("COUNT(DISTINCT COALESCE(NULLIF(LOWER(TRIM(al.\"Email\")), ''), NULLIF(TRIM(al.alumni_id::text), ''))) AS traced_count", false);
        $this->applyResponseAlumniJoin($builder, 'inner');
        $builder
            ->join('colleges col', 'col."College_ID" = al."College_ID"', $isOrgScoped ? 'inner' : 'left')
            ->join('departments d', 'd."Department_ID" = al."Department_ID"', 'left');

        if ($scope !== null) {
            $scopeService->applyAlumniScope($builder, $scope, 'al', 'col', 'd');
        }

        if ($batchYear !== null && $batchYear !== '') {
            $builder->where('TRIM(al."GraduationYear"::text)', $batchYear);
        }

        $row = $builder->get()->getRowArray();
        $tracedCount = max(0, (int) ($row['traced_count'] ?? 0));
        $safeTotal = max(0, $totalAlumni);
        $responseRate = $safeTotal > 0 ? round(($tracedCount / $safeTotal) * 100, 2) : 0.0;

        return [
            'tracedCount'  => $tracedCount,
            'totalAlumni'  => $safeTotal,
            'responseRate' => $responseRate,
        ];
    }

    /**
     * Calculate Employment Rate as (distinct alumni whose latest status is Employed / total alumni) * 100.
     *
     * @param array<string, mixed>|null $scope
     * @return array<string, mixed>
     */
    public function calculateEmploymentRate(?array $scope, int $totalAlumni, ?string $batchYear = null): array
    {
        $db = \Config\Database::connect();
        $scopeService = new \App\Services\AssignmentScopeService();

        $isOrgScoped = $scopeService->isOrgScoped($scope);
        $builder = $db->table('answers a')
            ->select(
                "COALESCE(NULLIF(LOWER(TRIM(al.\"Email\")), ''), NULLIF(TRIM(al.alumni_id::text), '')) AS alumni_key, "
                . "COALESCE(NULLIF(TRIM(ch.choice_text), ''), NULLIF(TRIM(a.answer_text), '')) AS raw_answer",
                false
            )
            ->join('questions q', 'q.id = a.question_id', 'inner')
            ->join('responses r', 'r.id = a.response_id', 'inner')
            ->join('choices ch', 'ch.id = a.choice_id', 'left');
        $this->applyResponseAlumniJoin($builder, 'inner');
        $builder
            ->join('colleges col', 'col."College_ID" = al."College_ID"', $isOrgScoped ? 'inner' : 'left')
            ->join('departments d', 'd."Department_ID" = al."Department_ID"', 'left')
            ->where("LOWER(COALESCE(al.\"Status\"::text, '')) !=", 'inactive')
            ->groupStart()
                ->where("LOWER(REGEXP_REPLACE(TRIM(q.question_text), '\\s+', ' ', 'g')) IN ('what is your employment status?', 'what is your employment status')", null, false)
                ->orWhere("LOWER(TRIM(COALESCE(q.analytics_key, ''))) = 'employment_status'", null, false)
            ->groupEnd()
            ->orderBy('r.submitted_at', 'DESC')
            ->orderBy('r.id', 'DESC');

        if ($scope !== null) {
            $scopeService->applyAlumniScope($builder, $scope, 'al', 'col', 'd');
        }

        if ($batchYear !== null && $batchYear !== '') {
            $builder->where('TRIM(al."GraduationYear"::text)', $batchYear);
        }

        $rows = $builder->get()->getResultArray();

        $latestStatusByAlumni = [];
        foreach ($rows as $row) {
            $alumniKey = trim((string) ($row['alumni_key'] ?? ''));
            if ($alumniKey === '' || array_key_exists($alumniKey, $latestStatusByAlumni)) {
                continue;
            }

            $classified = \App\Services\AnalyticsService::classifyEmploymentAnswer(
                isset($row['raw_answer']) ? (string) $row['raw_answer'] : null
            );
            if ($classified !== null) {
                $latestStatusByAlumni[$alumniKey] = $classified;
            }
        }

        $employedOnly = 0;
        $selfEmployed = 0;
        $unemployed = 0;
        foreach ($latestStatusByAlumni as $status) {
            if ($status === 'employed') {
                $employedOnly++;
            } elseif ($status === 'self_employed') {
                $selfEmployed++;
            } elseif ($status === 'unemployed') {
                $unemployed++;
            }
        }

        $notTracked = max(0, $totalAlumni - ($employedOnly + $selfEmployed + $unemployed));
        $metrics = \App\Services\AnalyticsService::computeMetrics($employedOnly, $selfEmployed, $unemployed, $notTracked);

        return [
            'employedCount'         => $metrics['gainfullyEmployed'],
            'employedOnlyCount'     => $metrics['employedCount'],
            'selfEmployedCount'     => $metrics['selfEmployedCount'],
            'unemployedCount'       => $metrics['unemployedCount'],
            'trackedCount'          => $metrics['trackedCount'],
            'totalAlumni'           => $metrics['totalActiveAlumni'],
            'employmentRate'        => $metrics['employmentRate'],
            'overallEmploymentRate' => $metrics['overallEmploymentRate'],
        ];
    }

    /**
     * Calculate per-College and per-Department/Course employment counts using the latest
     * posted survey that has been live for at least 1 week (7 days). Newly posted surveys
     * under 1 week old are skipped in favor of the previous eligible survey.
     *
     * @param array<string, mixed>|null $scope
     * @return array<string, mixed>
     */
    public function calculateDistributionEmployment(?array $scope, ?string $batchYear = null): array
    {
        $db = \Config\Database::connect();
        $scopeService = new \App\Services\AssignmentScopeService();

        $surveyBuilder = $db->table('surveys')
            ->select('id, title, open_datetime, created_at, survey_state, status, campus_id')
            ->where("LOWER(TRIM(COALESCE(survey_state, ''))) != 'not posted'", null, false)
            ->where("LOWER(TRIM(COALESCE(status, ''))) != 'draft'", null, false)
            ->orderBy('COALESCE(open_datetime, created_at)', 'DESC', false)
            ->orderBy('id', 'DESC');

        if ($scope !== null && ! empty($scope['campus_id'])) {
            $campusId = (int) $scope['campus_id'];
            $surveyBuilder->groupStart()
                ->where('campus_id', $campusId)
                ->orWhere('campus_id IS NULL', null, false)
            ->groupEnd();
        }

        $surveys = $surveyBuilder->get()->getResultArray();

        $oneWeekCutoff = time() - (7 * 86400);
        $eligibleSurvey = null;
        $eligiblePostedAt = null;
        $skippedNewerSurvey = null;

        foreach ($surveys as $s) {
            $postedRaw = trim((string) ($s['open_datetime'] ?? '')) !== ''
                ? (string) $s['open_datetime']
                : (string) ($s['created_at'] ?? '');
            $postedTs = $postedRaw !== '' ? strtotime($postedRaw) : false;

            if ($postedTs !== false && $postedTs <= $oneWeekCutoff) {
                $eligibleSurvey = $s;
                $eligiblePostedAt = $postedRaw;
                break;
            }

            if ($skippedNewerSurvey === null) {
                $skippedNewerSurvey = $s;
            }
        }

        if ($eligibleSurvey === null) {
            return [
                'hasEligibleSurvey' => false,
                'survey'            => null,
                'byCollege'         => [],
                'byCourse'          => [],
            ];
        }

        $surveyId = (int) ($eligibleSurvey['id'] ?? 0);

        $builder = $db->table('answers a')
            ->select(
                "COALESCE(NULLIF(LOWER(TRIM(al.\"Email\")), ''), NULLIF(TRIM(al.alumni_id::text), '')) AS alumni_key, "
                . "COALESCE(NULLIF(TRIM(ch.choice_text), ''), NULLIF(TRIM(a.answer_text), '')) AS raw_answer, "
                . "COALESCE(NULLIF(TRIM(col.\"College_Name\"), ''), NULLIF(TRIM(col.\"Abbreviation\"), ''), 'Unassigned') AS college_name, "
                . "NULLIF(TRIM(col.\"Abbreviation\"), '') AS college_abbr, "
                . "COALESCE(NULLIF(TRIM(d.\"Department_Name\"), ''), NULLIF(TRIM(d.\"Abbreviation\"), ''), 'Unassigned') AS department_name, "
                . "NULLIF(TRIM(d.\"Abbreviation\"), '') AS department_abbr",
                false
            )
            ->join('questions q', 'q.id = a.question_id', 'inner')
            ->join('responses r', 'r.id = a.response_id', 'inner')
            ->join('choices ch', 'ch.id = a.choice_id', 'left');
        $this->applyResponseAlumniJoin($builder, 'inner');
        $builder
            ->join('colleges col', 'col."College_ID" = al."College_ID"', $scopeService->isOrgScoped($scope) ? 'inner' : 'left')
            ->join('departments d', 'd."Department_ID" = al."Department_ID"', 'left')
            ->where('r.survey_id', $surveyId)
            ->where("LOWER(COALESCE(al.\"Status\"::text, '')) !=", 'inactive')
            ->groupStart()
                ->where("LOWER(REGEXP_REPLACE(TRIM(q.question_text), '\\s+', ' ', 'g')) IN ('what is your employment status?', 'what is your employment status')", null, false)
                ->orWhere("LOWER(TRIM(COALESCE(q.analytics_key, ''))) = 'employment_status'", null, false)
            ->groupEnd()
            ->orderBy('r.submitted_at', 'DESC')
            ->orderBy('r.id', 'DESC');

        if ($scope !== null) {
            $scopeService->applyAlumniScope($builder, $scope, 'al', 'col', 'd');
        }

        if ($batchYear !== null && $batchYear !== '') {
            $builder->where('TRIM(al."GraduationYear"::text)', $batchYear);
        }

        $rows = $builder->get()->getResultArray();

        $seenAlumni = [];
        $byCollege = [];
        $byCourse = [];

        $incrementBucket = static function (array &$map, string $key, string $status): void {
            $norm = strtolower(trim($key));
            if ($norm === '') {
                return;
            }
            if (!isset($map[$norm])) {
                $map[$norm] = ['employed' => 0, 'unemployed' => 0, 'responded' => 0];
            }
            $map[$norm]['responded']++;
            if ($status === 'employed') {
                $map[$norm]['employed']++;
            } else {
                $map[$norm]['unemployed']++;
            }
        };

        foreach ($rows as $row) {
            $alumniKey = trim((string) ($row['alumni_key'] ?? ''));
            if ($alumniKey === '' || isset($seenAlumni[$alumniKey])) {
                continue;
            }

            $classified = \App\Services\AnalyticsService::classifyEmploymentAnswer(
                isset($row['raw_answer']) ? (string) $row['raw_answer'] : null
            );
            if ($classified === null) {
                continue;
            }
            $normalized = \App\Services\AnalyticsService::isGainfullyEmployed($classified) ? 'employed' : 'unemployed';

            $seenAlumni[$alumniKey] = true;

            $collegeName = (string) ($row['college_name'] ?? 'Unassigned');
            $collegeAbbr = trim((string) ($row['college_abbr'] ?? ''));
            $deptName = (string) ($row['department_name'] ?? 'Unassigned');
            $deptAbbr = trim((string) ($row['department_abbr'] ?? ''));

            $incrementBucket($byCollege, $collegeName, $normalized);
            if ($collegeAbbr !== '' && strtolower($collegeAbbr) !== strtolower(trim($collegeName))) {
                $incrementBucket($byCollege, $collegeAbbr, $normalized);
            }

            $incrementBucket($byCourse, $deptName, $normalized);
            if ($deptAbbr !== '' && strtolower($deptAbbr) !== strtolower(trim($deptName))) {
                $incrementBucket($byCourse, $deptAbbr, $normalized);
            }
        }

        return [
            'hasEligibleSurvey' => true,
            'survey'            => [
                'id'                                   => $surveyId,
                'title'                                => (string) ($eligibleSurvey['title'] ?? 'Previous Survey'),
                'postedAt'                             => $eligiblePostedAt,
                'usedPreviousBecauseNewIsUnderOneWeek' => $skippedNewerSurvey !== null,
                'skippedNewerSurveyTitle'              => $skippedNewerSurvey ? (string) ($skippedNewerSurvey['title'] ?? '') : null,
            ],
            'byCollege'         => $byCollege,
            'byCourse'          => $byCourse,
        ];
    }

    /**
     * Normalize a raw Time to First Employment survey answer into a canonical bucket key
     * without modifying stored database values.
     */
    public static function normalizeTimeToFirstEmploymentAnswer(?string $rawValue): ?string
    {
        if ($rawValue === null) {
            return null;
        }

        $normalized = strtolower(trim((string) preg_replace('/\s+/', ' ', $rawValue)));
        if ($normalized === '') {
            return null;
        }

        // Normalize en-dash / em-dash to hyphen for consistent matching
        $normalized = str_replace(["\u{2013}", "\u{2014}"], '-', $normalized);
        $normalized = (string) preg_replace('/\s*-\s*/', '-', $normalized);

        if (in_array($normalized, ['less than a month', 'less than 1 month', '< 1 month', 'under 1 month'], true)) {
            return 'less_than_a_month';
        }
        if (in_array($normalized, ['1-3 months', '1 to 3 months'], true)) {
            return 'one_to_three_months';
        }
        if (in_array($normalized, ['3-6 months', '3 to 6 months'], true)) {
            return 'three_to_six_months';
        }
        if (in_array($normalized, ['6-12 months', '6 to 12 months'], true)) {
            return 'six_to_twelve_months';
        }
        if (in_array($normalized, ['more than a year', 'more than 1 year', 'over a year', 'over 1 year'], true)) {
            return 'more_than_a_year';
        }

        return null;
    }

    /**
     * Compute estimated average Time to First Employment (in months) and category distribution.
     *
     * Assigned values:
     * - Less than a month: 0.5 months
     * - 1-3 months: 2 months
     * - 3-6 months: 4.5 months
     * - 6-12 months: 9 months
     * - More than a year: 15 months
     *
     * @param array<string, int> $counts
     * @return array<string, mixed>
     */
    public static function computeTimeToFirstEmploymentMetrics(array $counts): array
    {
        $definitions = [
            'less_than_a_month'    => ['label' => 'Less than a month', 'months' => 0.5],
            'one_to_three_months'  => ['label' => '1–3 months',        'months' => 2.0],
            'three_to_six_months'  => ['label' => '3–6 months',        'months' => 4.5],
            'six_to_twelve_months' => ['label' => '6–12 months',       'months' => 9.0],
            'more_than_a_year'     => ['label' => 'More than a year',  'months' => 15.0],
        ];

        $totalValid = 0;
        $weightedTotal = 0.0;
        $normalizedCounts = [];

        foreach ($definitions as $key => $meta) {
            $count = max(0, (int) ($counts[$key] ?? 0));
            $normalizedCounts[$key] = $count;
            $totalValid += $count;
            $weightedTotal += $count * $meta['months'];
        }

        $averageMonths = $totalValid > 0 ? round($weightedTotal / $totalValid, 2) : null;
        $withinThreeMonthsCount = $normalizedCounts['less_than_a_month'] + $normalizedCounts['one_to_three_months'];
        $withinThreeMonthsPct = $totalValid > 0 ? round(($withinThreeMonthsCount / $totalValid) * 100, 2) : 0.0;

        $distribution = [];
        foreach ($definitions as $key => $meta) {
            $count = $normalizedCounts[$key];
            $distribution[$key] = [
                'label'          => $meta['label'],
                'assignedMonths' => $meta['months'],
                'count'          => $count,
                'percentage'     => $totalValid > 0 ? round(($count / $totalValid) * 100, 2) : 0.0,
            ];
        }

        return [
            'hasData'                     => $totalValid > 0,
            'averageMonths'               => $averageMonths,
            'weightedTotalMonths'         => round($weightedTotal, 2),
            'totalValidResponses'         => $totalValid,
            'withinThreeMonthsCount'      => $withinThreeMonthsCount,
            'withinThreeMonthsPercentage' => $withinThreeMonthsPct,
            'distribution'                => $distribution,
        ];
    }

    /**
     * Calculate Time to First Employment metrics from actual Supabase survey responses,
     * deduplicated per alumni (latest valid response) and scoped to Head Admin campus / Coordinator college.
     *
     * @param array<string, mixed>|null $scope
     * @return array<string, mixed>
     */
    public function calculateTimeToFirstEmployment(?array $scope, ?string $batchYear = null): array
    {
        $db = \Config\Database::connect();
        $scopeService = new \App\Services\AssignmentScopeService();

        $builder = $db->table('answers a')
            ->select(
                "COALESCE(NULLIF(LOWER(TRIM(al.\"Email\")), ''), NULLIF(TRIM(al.alumni_id::text), ''), NULLIF(LOWER(TRIM(r.user_email)), ''), CONCAT('resp:', r.id::text)) AS respondent_key, "
                . "COALESCE(NULLIF(TRIM(ch.choice_text), ''), NULLIF(TRIM(a.answer_text), '')) AS raw_answer",
                false
            )
            ->join('questions q', 'q.id = a.question_id', 'inner')
            ->join('responses r', 'r.id = a.response_id', 'inner')
            ->join('choices ch', 'ch.id = a.choice_id', 'left');
        $this->applyResponseAlumniJoin($builder, $scopeService->isOrgScoped($scope) ? 'inner' : 'left');
        $builder
            ->join('colleges col', 'col."College_ID" = al."College_ID"', $scopeService->isOrgScoped($scope) ? 'inner' : 'left')
            ->join('departments d', 'd."Department_ID" = al."Department_ID"', 'left')
            ->groupStart()
                ->where("LOWER(REGEXP_REPLACE(TRIM(q.question_text), '\\s+', ' ', 'g')) IN ('how long did it take you to find your first job after graduation?', 'how long did it take you to find your first job after graduation')", null, false)
                ->orWhere("LOWER(TRIM(COALESCE(q.analytics_key, ''))) IN ('time_to_first_job', 'time_to_first_employment')", null, false)
            ->groupEnd()
            ->orderBy('r.submitted_at', 'DESC')
            ->orderBy('r.id', 'DESC');

        if ($scope !== null) {
            $scopeService->applyAlumniScope($builder, $scope, 'al', 'col', 'd');
        }

        if ($batchYear !== null && $batchYear !== '') {
            $builder->where('TRIM(al."GraduationYear"::text)', $batchYear);
        }

        $rows = $builder->get()->getResultArray();

        $counts = [
            'less_than_a_month'    => 0,
            'one_to_three_months'  => 0,
            'three_to_six_months'  => 0,
            'six_to_twelve_months' => 0,
            'more_than_a_year'     => 0,
        ];

        $seenRespondents = [];
        foreach ($rows as $row) {
            $respondentKey = trim((string) ($row['respondent_key'] ?? ''));
            if ($respondentKey === '' || isset($seenRespondents[$respondentKey])) {
                continue;
            }

            $bucket = self::normalizeTimeToFirstEmploymentAnswer(
                isset($row['raw_answer']) ? (string) $row['raw_answer'] : null
            );

            if ($bucket === null) {
                continue;
            }

            $seenRespondents[$respondentKey] = true;
            $counts[$bucket]++;
        }

        return self::computeTimeToFirstEmploymentMetrics($counts);
    }

    /**
     * Calculate Gender Distribution & Employment Parity, Public vs. Private Sector,
     * and Industry Sector analytics for active alumni in scope using the latest response
     * per alumnus via indexed PostgreSQL queries (zero N+1).
     *
     * @param array<string, mixed>|null $scope
     * @return array{genderAnalytics: array<string, mixed>, sectorAnalytics: array<string, mixed>, industryAnalytics: array<string, mixed>}
     */
    public function calculateDemographicAndSectorAnalytics(?array $scope, ?string $batchYear = null): array
    {
        $db = \Config\Database::connect();
        $scopeService = new \App\Services\AssignmentScopeService();
        $isOrgScoped = $scopeService->isOrgScoped($scope);

        // Query 1: Scoped active alumni (with sex)
        $alumniBuilder = $db->table('alumni al')
            ->select('al.id, al.alumni_id, al."Email", al.sex, al."Status"')
            ->join('colleges col', 'col."College_ID" = al."College_ID"', $isOrgScoped ? 'inner' : 'left')
            ->join('departments d', 'd."Department_ID" = al."Department_ID"', 'left')
            ->where("LOWER(COALESCE(al.\"Status\"::text, '')) !=", 'inactive');

        if ($scope !== null) {
            $scopeService->applyAlumniScope($alumniBuilder, $scope, 'al', 'col', 'd');
        }

        if ($batchYear !== null && $batchYear !== '') {
            $alumniBuilder->where('TRIM(al."GraduationYear"::text)', $batchYear);
        }

        $activeAlumniRows = $alumniBuilder->get()->getResultArray();
        if ($activeAlumniRows === []) {
            return [
                'genderAnalytics'   => \App\Services\AnalyticsService::buildGenderAnalytics([], []),
                'sectorAnalytics'   => \App\Services\AnalyticsService::buildSectorAnalytics([]),
                'industryAnalytics' => \App\Services\AnalyticsService::buildIndustryAnalytics([]),
            ];
        }

        $alumniRecords = [];
        $activeIds = [];
        foreach ($activeAlumniRows as $row) {
            $pk = (int) ($row['id'] ?? 0);
            if ($pk <= 0) {
                continue;
            }
            $activeIds[] = $pk;
            $alumniRecords[] = [
                'key'    => 'id:' . $pk,
                'sex'    => isset($row['sex']) ? (string) $row['sex'] : null,
                'status' => (string) ($row['Status'] ?? ''),
            ];
        }

        // Query 2: Latest response per scoped active alumnus (PostgreSQL DISTINCT ON + hash-joinable subquery)
        $respBuilder = $db->table('responses r')
            ->select('DISTINCT ON (al.id) al.id AS alumni_pk, r.id AS response_id', false);
        $this->applyResponseAlumniJoin($respBuilder, 'inner');
        $respBuilder
            ->join('colleges col', 'col."College_ID" = al."College_ID"', $isOrgScoped ? 'inner' : 'left')
            ->join('departments d', 'd."Department_ID" = al."Department_ID"', 'left')
            ->where("LOWER(COALESCE(al.\"Status\"::text, '')) !=", 'inactive')
            ->orderBy('al.id', 'ASC')
            ->orderBy('r.submitted_at', 'DESC')
            ->orderBy('r.id', 'DESC');

        if ($scope !== null) {
            $scopeService->applyAlumniScope($respBuilder, $scope, 'al', 'col', 'd');
        }

        if ($batchYear !== null && $batchYear !== '') {
            $respBuilder->where('TRIM(al."GraduationYear"::text)', $batchYear);
        }

        $latestRespRows = $respBuilder->get()->getResultArray();
        $latestRespIdByAlumniPk = [];
        $latestRespIds = [];
        foreach ($latestRespRows as $lr) {
            $pk = (int) ($lr['alumni_pk'] ?? 0);
            $rId = (int) ($lr['response_id'] ?? 0);
            if ($pk > 0 && $rId > 0) {
                $latestRespIdByAlumniPk[$pk] = $rId;
                $latestRespIds[$rId] = $rId;
            }
        }

        $dimsByRespId = [];
        if ($latestRespIds !== []) {
            $respIdListSql = implode(',', array_map('intval', array_values($latestRespIds)));
            $ansRows = $db->table('answers a')
                ->select('a.response_id, a.answer_text, c.choice_text, q.question_text, q.analytics_key')
                ->join('choices c', 'c.id = a.choice_id', 'left')
                ->join('questions q', 'q.id = a.question_id', 'left')
                ->where("a.response_id = ANY(ARRAY[{$respIdListSql}]::int[])", null, false)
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

        $employmentByAlumniKey = [];
        $sectorCounts = [];
        $industryCounts = [];

        foreach ($activeIds as $pk) {
            $rId = $latestRespIdByAlumniPk[$pk] ?? 0;
            if ($rId <= 0 || ! isset($dimsByRespId[$rId])) {
                continue;
            }

            $dims = $dimsByRespId[$rId];
            $emp = $dims['employment'] ?? null;
            if ($emp !== null) {
                $employmentByAlumniKey['id:' . $pk] = $emp;
            }

            if ($emp !== 'unemployed') {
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

        return [
            'genderAnalytics'   => \App\Services\AnalyticsService::buildGenderAnalytics($alumniRecords, $employmentByAlumniKey),
            'sectorAnalytics'   => \App\Services\AnalyticsService::buildSectorAnalytics($sectorCounts),
            'industryAnalytics' => \App\Services\AnalyticsService::buildIndustryAnalytics($industryCounts, 10),
        ];
    }
}