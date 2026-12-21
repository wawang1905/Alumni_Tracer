<?php

namespace App\Services;

/**
 * Single authoritative employability & alumni tracer analytics service.
 * Consolidates classification, inactive-alumni exclusion, and rate formulas
 * across Staff Dashboard, Coordinator Dashboard, Live Reports, and Exports.
 */
class AnalyticsService
{
    /**
     * Classify a raw employment status answer into a canonical bucket.
     * Never defaults unrecognized or empty answers to 'employed'.
     *
     * @return 'employed'|'self_employed'|'unemployed'|null
     */
    public static function classifyEmploymentAnswer(?string $rawValue): ?string
    {
        if ($rawValue === null) {
            return null;
        }

        $normalized = strtolower(trim((string) preg_replace('/\s+/', ' ', $rawValue)));
        if ($normalized === '') {
            return null;
        }

        // Check negative / unemployed indicators first so "not employed" never matches "employed".
        foreach (['unemployed', 'not employed', 'never employed', 'jobless', 'without work', 'no job', 'not working', 'currently looking', 'seeking employment'] as $neg) {
            if (str_contains($normalized, $neg)) {
                return 'unemployed';
            }
        }

        // Check self-employed before generic employed.
        foreach (['self-employed', 'self employed', 'selfemployed', 'freelanc', 'business owner', 'entrepreneur', 'sole proprietor'] as $self) {
            if (str_contains($normalized, $self)) {
                return 'self_employed';
            }
        }

        foreach (['employed', 'currently working', 'full-time', 'full time', 'part-time', 'part time', 'regular', 'permanent', 'contractual', 'job order', 'casual'] as $pos) {
            if (str_contains($normalized, $pos)) {
                return 'employed';
            }
        }

        return null;
    }

    /**
     * Determine whether a question represents the canonical employment status question.
     * Prefers explicit `questions.analytics_key` over text heuristics.
     */
    public static function isEmploymentStatusQuestion(?string $questionText, ?string $analyticsKey = null): bool
    {
        $key = strtolower(trim((string) ($analyticsKey ?? '')));
        if ($key !== '') {
            return $key === 'employment_status';
        }

        $qText = strtolower(trim((string) preg_replace('/\s+/', ' ', (string) ($questionText ?? ''))));
        if ($qText === '') {
            return false;
        }

        $qClean = trim((string) preg_replace('/[^a-z0-9\s]/', '', $qText));
        if (in_array($qClean, ['what is your employment status', 'employment status', 'current employment status'], true)) {
            return true;
        }

        return (str_contains($qClean, 'employment status') || (str_contains($qClean, 'employ') && str_contains($qClean, 'status')));
    }

    public static function isGainfullyEmployed(?string $classification): bool
    {
        return $classification === 'employed' || $classification === 'self_employed';
    }

    /**
     * Format a canonical classification for display & reporting.
     *
     * @return 'Employed'|'Self-Employed'|'Unemployed'|'Not Tracked'
     */
    public static function displayStatus(?string $classification): string
    {
        return match ($classification) {
            'employed'      => 'Employed',
            'self_employed' => 'Self-Employed',
            'unemployed'    => 'Unemployed',
            default         => 'Not Tracked',
        };
    }

    /**
     * Returns true when an alumni record should be included in current employability denominators.
     * Inactive alumni are excluded from current employability metrics while preserving historical responses.
     */
    public static function isActiveForCurrentAnalytics(string $statusValue): bool
    {
        return strtolower(trim($statusValue)) !== 'inactive';
    }

    /**
     * Resolve the canonical employment classification for a set of answers belonging to one response.
     * Strictly prioritizes `analytics_key = 'employment_status'` and never defaults to 'employed'.
     *
     * @param array<int, array<string, mixed>> $answers
     * @return 'employed'|'self_employed'|'unemployed'|null
     */
    public static function classifyResponseAnswers(array $answers): ?string
    {
        // Pass 1: explicit analytics_key match
        foreach ($answers as $ans) {
            $key = strtolower(trim((string) ($ans['analytics_key'] ?? '')));
            if ($key !== 'employment_status') {
                continue;
            }
            $val = trim((string) ($ans['choice_text'] ?? $ans['answer_text'] ?? ''));
            $cls = self::classifyEmploymentAnswer($val);
            if ($cls !== null) {
                return $cls;
            }
        }

        // Pass 2: canonical employment status question text
        foreach ($answers as $ans) {
            if (! self::isEmploymentStatusQuestion((string) ($ans['question_text'] ?? ''), (string) ($ans['analytics_key'] ?? ''))) {
                continue;
            }
            $val = trim((string) ($ans['choice_text'] ?? $ans['answer_text'] ?? ''));
            $cls = self::classifyEmploymentAnswer($val);
            if ($cls !== null) {
                return $cls;
            }
        }

        return null;
    }

    /**
     * Canonical pre-made survey question texts (normalized lowercase alphanumeric) mapped to analytics_key.
     *
     * @var array<string, string>
     */
    private const PREMADE_TEXT_TO_KEY = [
        'what is your employment status'                                => 'employment_status',
        'how long did it take you to find your first job after graduation' => 'time_to_first_job',
        'is your job related to your degree'                            => 'curriculum_alignment',
        'name of employment business or company'                        => 'company_name',
        'what sector or type of organization are you employed in'       => 'employment_sector',
        'which industry sector does your current work belong to'        => 'industry_sector',
    ];

    /**
     * Canonical CHED / PSIC standardized industry buckets.
     *
     * @var array<string, string>
     */
    private const CANONICAL_INDUSTRIES = [
        'information technology bpo'                 => 'Information Technology & BPO',
        'information technology and bpo'             => 'Information Technology & BPO',
        'it bpo'                                     => 'Information Technology & BPO',
        'it and bpo'                                 => 'Information Technology & BPO',
        'education academe'                          => 'Education & Academe',
        'education and academe'                      => 'Education & Academe',
        'agriculture forestry fisheries'             => 'Agriculture, Forestry & Fisheries',
        'agriculture forestry and fisheries'         => 'Agriculture, Forestry & Fisheries',
        'engineering construction manufacturing'     => 'Engineering, Construction & Manufacturing',
        'engineering construction and manufacturing' => 'Engineering, Construction & Manufacturing',
        'government public administration'           => 'Government & Public Administration',
        'government and public administration'       => 'Government & Public Administration',
        'business finance banking'                   => 'Business, Finance & Banking',
        'business finance and banking'               => 'Business, Finance & Banking',
        'healthcare medical services'                => 'Healthcare & Medical Services',
        'healthcare and medical services'            => 'Healthcare & Medical Services',
        'wholesale retail trade'                     => 'Wholesale, Retail & Trade',
        'wholesale retail and trade'                 => 'Wholesale, Retail & Trade',
        'hospitality tourism food service'           => 'Hospitality, Tourism & Food Service',
        'hospitality tourism and food service'       => 'Hospitality, Tourism & Food Service',
        'transportation logistics'                   => 'Transportation & Logistics',
        'transportation and logistics'               => 'Transportation & Logistics',
        'media arts communications'                  => 'Media, Arts & Communications',
        'media arts and communications'              => 'Media, Arts & Communications',
        'other industry'                             => 'Other Industry',
        'others'                                     => 'Other Industry',
        'other'                                      => 'Other Industry',
    ];

    /**
     * Infer the canonical analytics_key from a pre-made survey question's prompt text.
     */
    public static function inferPreMadeAnalyticsKey(?string $questionText): ?string
    {
        $clean = strtolower(trim((string) (preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\s]/i', '', (string) ($questionText ?? '')) ?? '') ?? '')));
        if ($clean === '') {
            return null;
        }

        return self::PREMADE_TEXT_TO_KEY[$clean] ?? null;
    }

    /**
     * Returns true when a survey question is one of the locked pre-made tracer questions.
     */
    public static function isProtectedPreMadeQuestion(?string $questionText, ?string $analyticsKey = null): bool
    {
        $key = strtolower(trim((string) ($analyticsKey ?? '')));
        if ($key !== '' && in_array($key, array_values(self::PREMADE_TEXT_TO_KEY), true)) {
            return true;
        }

        return self::inferPreMadeAnalyticsKey($questionText) !== null;
    }

    /**
     * Normalize an optional raw sex/gender input into canonical 'Male', 'Female', or null.
     */
    public static function normalizeOptionalSexInput(?string $rawSex): ?string
    {
        if ($rawSex === null) {
            return null;
        }

        $norm = strtolower(trim((string) preg_replace('/\s+/', ' ', $rawSex)));
        if ($norm === '' || in_array($norm, ['n/a', 'na', 'none', 'prefer not to say', 'skip', 'unspecified', 'unknown', '-'], true)) {
            return null;
        }

        if (in_array($norm, ['m', 'male', 'man', 'boy'], true)) {
            return 'Male';
        }

        if (in_array($norm, ['f', 'female', 'woman', 'girl'], true)) {
            return 'Female';
        }

        return null;
    }

    /**
     * Normalize a stored alumni.sex value strictly into 'Male', 'Female', or 'Unspecified'.
     *
     * @return 'Male'|'Female'|'Unspecified'
     */
    public static function normalizeGender(?string $rawSex): string
    {
        return self::normalizeOptionalSexInput($rawSex) ?? 'Unspecified';
    }

    /**
     * Determine whether a question represents the canonical Public vs. Private / organization sector question.
     * Prefers explicit `questions.analytics_key` over text heuristics.
     */
    public static function isEmploymentSectorQuestion(?string $questionText, ?string $analyticsKey = null): bool
    {
        $key = strtolower(trim((string) ($analyticsKey ?? '')));
        if ($key !== '') {
            return $key === 'employment_sector';
        }

        $qClean = strtolower(trim((string) (preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\s]/i', ' ', (string) ($questionText ?? '')) ?? '') ?? '')));
        if ($qClean === '' || str_contains($qClean, 'industry sector')) {
            return false;
        }

        foreach ([
            'what sector or type of organization are you employed in',
            'public or private',
            'public vs private',
            'public private',
            'employment sector',
            'organization sector',
            'type of organization',
            'work sector',
        ] as $pattern) {
            if (str_contains($qClean, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Classify a raw employment/organization sector answer into a canonical bucket.
     *
     * @return array{key: 'public'|'private'|'self_employed'|'ngo'|'other', label: string}|null
     */
    public static function normalizeEmploymentSector(?string $rawValue): ?array
    {
        if ($rawValue === null) {
            return null;
        }

        $normalized = strtolower(trim((string) preg_replace('/\s+/', ' ', $rawValue)));
        if ($normalized === '') {
            return null;
        }

        foreach (['ngo', 'non-profit', 'nonprofit', 'non profit', 'non-government', 'non government', 'foundation', 'civic'] as $kw) {
            if (str_contains($normalized, $kw)) {
                return ['key' => 'ngo', 'label' => 'NGO / Non-Profit'];
            }
        }

        foreach (['self-employed', 'self employed', 'own business', 'freelanc', 'entrepreneur', 'sole proprietor'] as $kw) {
            if (str_contains($normalized, $kw)) {
                return ['key' => 'self_employed', 'label' => 'Self-Employed / Own Business'];
            }
        }

        foreach (['public', 'government', 'gov', 'state', 'lgu', 'suc', 'civil service', 'national agency'] as $kw) {
            if (str_contains($normalized, $kw)) {
                return ['key' => 'public', 'label' => 'Public / Government'];
            }
        }

        foreach (['private', 'corporate', 'company', 'enterprise', 'multinational', 'firm'] as $kw) {
            if (str_contains($normalized, $kw)) {
                return ['key' => 'private', 'label' => 'Private Sector'];
            }
        }

        return ['key' => 'other', 'label' => 'Other Sector'];
    }

    /**
     * Determine whether a question represents the canonical industry sector question.
     * Prefers explicit `questions.analytics_key` over text heuristics.
     */
    public static function isIndustrySectorQuestion(?string $questionText, ?string $analyticsKey = null): bool
    {
        $key = strtolower(trim((string) ($analyticsKey ?? '')));
        if ($key !== '') {
            return $key === 'industry_sector';
        }

        $qClean = strtolower(trim((string) (preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\s]/i', ' ', (string) ($questionText ?? '')) ?? '') ?? '')));
        if ($qClean === '') {
            return false;
        }

        foreach ([
            'which industry sector does your current work belong to',
            'industry sector',
            'nature of industry',
            'line of business',
            'industry type',
            'what industry',
        ] as $pattern) {
            if (str_contains($qClean, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize a raw industry sector answer into a clean canonical label.
     */
    public static function normalizeIndustrySector(?string $rawValue): ?string
    {
        if ($rawValue === null) {
            return null;
        }

        $trimmed = trim((string) preg_replace('/\s+/', ' ', $rawValue));
        if ($trimmed === '') {
            return null;
        }

        $lookup = strtolower(trim((string) (preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9\s]/i', ' ', $trimmed) ?? '') ?? '')));
        if (isset(self::CANONICAL_INDUSTRIES[$lookup])) {
            return self::CANONICAL_INDUSTRIES[$lookup];
        }

        return mb_substr($trimmed, 0, 100);
    }

    /**
     * Resolve employment status, public/private sector, and industry sector from a single response's answers.
     * Prioritizes explicit `analytics_key` over canonical question text matching.
     *
     * @param array<int, array<string, mixed>> $answers
     * @return array{
     *   employment: 'employed'|'self_employed'|'unemployed'|null,
     *   sector: array{key: string, label: string}|null,
     *   industry: string|null
     * }
     */
    public static function classifyResponseDimensions(array $answers): array
    {
        $employment = self::classifyResponseAnswers($answers);
        $sector = null;
        $industry = null;

        // Pass 1: explicit analytics_key matches
        foreach ($answers as $ans) {
            $key = strtolower(trim((string) ($ans['analytics_key'] ?? '')));
            $val = trim((string) ($ans['choice_text'] ?? $ans['answer_text'] ?? ''));
            if ($val === '') {
                continue;
            }

            if ($sector === null && $key === 'employment_sector') {
                $sector = self::normalizeEmploymentSector($val);
            } elseif ($industry === null && $key === 'industry_sector') {
                $industry = self::normalizeIndustrySector($val);
            }
        }

        // Pass 2: canonical question text fallback
        foreach ($answers as $ans) {
            if ($sector !== null && $industry !== null) {
                break;
            }

            $qText = (string) ($ans['question_text'] ?? '');
            $qKey = (string) ($ans['analytics_key'] ?? '');
            $val = trim((string) ($ans['choice_text'] ?? $ans['answer_text'] ?? ''));
            if ($val === '') {
                continue;
            }

            if ($sector === null && self::isEmploymentSectorQuestion($qText, $qKey)) {
                $sector = self::normalizeEmploymentSector($val);
            } elseif ($industry === null && self::isIndustrySectorQuestion($qText, $qKey)) {
                $industry = self::normalizeIndustrySector($val);
            }
        }

        // Exclude sector/industry answers if the respondent explicitly reported being unemployed
        if ($employment === 'unemployed') {
            $sector = null;
            $industry = null;
        }

        return [
            'employment' => $employment,
            'sector'     => $sector,
            'industry'   => $industry,
        ];
    }

    /**
     * Build Gender Distribution & Employment Parity analytics from active alumni records.
     *
     * @param array<int, array{key: string, sex?: ?string, status?: ?string}> $alumniRecords
     * @param array<string, 'employed'|'self_employed'|'unemployed'|null>     $employmentByAlumniKey
     * @return array<string, mixed>
     */
    public static function buildGenderAnalytics(array $alumniRecords, array $employmentByAlumniKey): array
    {
        $buckets = [
            'Male'        => ['total' => 0, 'employed' => 0, 'selfEmployed' => 0, 'unemployed' => 0, 'notTracked' => 0],
            'Female'      => ['total' => 0, 'employed' => 0, 'selfEmployed' => 0, 'unemployed' => 0, 'notTracked' => 0],
            'Unspecified' => ['total' => 0, 'employed' => 0, 'selfEmployed' => 0, 'unemployed' => 0, 'notTracked' => 0],
        ];

        $totalActive = 0;
        foreach ($alumniRecords as $rec) {
            if (isset($rec['status']) && ! self::isActiveForCurrentAnalytics((string) $rec['status'])) {
                continue;
            }

            $key = (string) ($rec['key'] ?? '');
            $gender = self::normalizeGender(isset($rec['sex']) ? (string) $rec['sex'] : null);
            $cls = $employmentByAlumniKey[$key] ?? null;

            $totalActive++;
            $buckets[$gender]['total']++;

            if ($cls === 'employed') {
                $buckets[$gender]['employed']++;
            } elseif ($cls === 'self_employed') {
                $buckets[$gender]['selfEmployed']++;
            } elseif ($cls === 'unemployed') {
                $buckets[$gender]['unemployed']++;
            } else {
                $buckets[$gender]['notTracked']++;
            }
        }

        $groups = [];
        foreach (['Male', 'Female', 'Unspecified'] as $label) {
            $b = $buckets[$label];
            if ($label === 'Unspecified' && $b['total'] === 0) {
                continue;
            }

            $gainfullyEmployed = $b['employed'] + $b['selfEmployed'];
            $tracked = $gainfullyEmployed + $b['unemployed'];

            $groups[] = [
                'label'          => $label,
                'total'          => $b['total'],
                'sharePct'       => $totalActive > 0 ? round(($b['total'] / $totalActive) * 100, 1) : 0.0,
                'employed'       => $gainfullyEmployed,
                'selfEmployed'   => $b['selfEmployed'],
                'unemployed'     => $b['unemployed'],
                'notTracked'     => $b['notTracked'],
                'tracked'        => $tracked,
                'employmentRate' => $tracked > 0 ? round(($gainfullyEmployed / $tracked) * 100, 1) : 0.0,
            ];
        }

        return [
            'totalActive'      => $totalActive,
            'maleCount'        => $buckets['Male']['total'],
            'femaleCount'      => $buckets['Female']['total'],
            'unspecifiedCount' => $buckets['Unspecified']['total'],
            'groups'           => $groups,
        ];
    }

    /**
     * Build Public vs. Private & Organization Sector analytics from aggregated counts.
     *
     * @param array<string, int> $sectorCounts Keyed by canonical sector key ('public'|'private'|'self_employed'|'ngo'|'other')
     * @return array<string, mixed>
     */
    public static function buildSectorAnalytics(array $sectorCounts): array
    {
        $labels = [
            'private'       => 'Private Sector',
            'public'        => 'Public / Government',
            'self_employed' => 'Self-Employed / Own Business',
            'ngo'           => 'NGO / Non-Profit',
            'other'         => 'Other Sector',
        ];

        $normalized = [];
        foreach ($labels as $k => $_label) {
            $normalized[$k] = max(0, (int) ($sectorCounts[$k] ?? 0));
        }

        $totalAnswered = array_sum($normalized);
        $items = [];
        foreach ($labels as $key => $label) {
            $count = $normalized[$key];
            if ($count <= 0) {
                continue;
            }
            $items[] = [
                'key'   => $key,
                'label' => $label,
                'count' => $count,
                'pct'   => $totalAnswered > 0 ? round(($count / $totalAnswered) * 100, 1) : 0.0,
            ];
        }

        usort($items, static function (array $a, array $b): int {
            if ($b['count'] !== $a['count']) {
                return $b['count'] <=> $a['count'];
            }
            return strcmp((string) $a['label'], (string) $b['label']);
        });

        return [
            'totalAnswered'     => $totalAnswered,
            'publicCount'       => $normalized['public'],
            'privateCount'      => $normalized['private'],
            'selfEmployedCount' => $normalized['self_employed'],
            'ngoCount'          => $normalized['ngo'],
            'otherCount'        => $normalized['other'],
            'publicPct'         => $totalAnswered > 0 ? round(($normalized['public'] / $totalAnswered) * 100, 1) : 0.0,
            'privatePct'        => $totalAnswered > 0 ? round(($normalized['private'] / $totalAnswered) * 100, 1) : 0.0,
            'items'             => $items,
        ];
    }

    /**
     * Build ranked Industry Sector analytics with tail roll-up into 'Other Industry'.
     *
     * @param array<string, int> $industryCounts Keyed by canonical industry label
     * @return array<string, mixed>
     */
    public static function buildIndustryAnalytics(array $industryCounts, int $maxBars = 10): array
    {
        $clean = [];
        foreach ($industryCounts as $label => $cnt) {
            $count = max(0, (int) $cnt);
            $normLabel = self::normalizeIndustrySector((string) $label);
            if ($count <= 0 || $normLabel === null) {
                continue;
            }
            $clean[$normLabel] = ($clean[$normLabel] ?? 0) + $count;
        }

        $totalAnswered = array_sum($clean);
        if ($totalAnswered === 0) {
            return [
                'totalAnswered' => 0,
                'items'         => [],
            ];
        }

        $otherCount = (int) ($clean['Other Industry'] ?? 0);
        unset($clean['Other Industry']);

        $ranked = [];
        foreach ($clean as $label => $count) {
            $ranked[] = ['label' => $label, 'count' => $count];
        }

        usort($ranked, static function (array $a, array $b): int {
            if ($b['count'] !== $a['count']) {
                return $b['count'] <=> $a['count'];
            }
            return strcmp((string) $a['label'], (string) $b['label']);
        });

        $limit = max(1, $maxBars);
        if (count($ranked) > $limit) {
            $keepCount = max(1, $limit - 1);
            $tail = array_slice($ranked, $keepCount);
            $ranked = array_slice($ranked, 0, $keepCount);
            foreach ($tail as $t) {
                $otherCount += (int) $t['count'];
            }
        } elseif ($otherCount > 0 && count($ranked) >= $limit) {
            $keepCount = max(1, $limit - 1);
            $tail = array_slice($ranked, $keepCount);
            $ranked = array_slice($ranked, 0, $keepCount);
            foreach ($tail as $t) {
                $otherCount += (int) $t['count'];
            }
        }

        if ($otherCount > 0) {
            $ranked[] = ['label' => 'Other Industry', 'count' => $otherCount];
        }

        $items = array_map(static fn (array $row): array => [
            'label' => $row['label'],
            'count' => (int) $row['count'],
            'pct'   => round(((int) $row['count'] / $totalAnswered) * 100, 1),
        ], $ranked);

        return [
            'totalAnswered' => $totalAnswered,
            'items'         => $items,
        ];
    }

    /**
     * Single canonical employability rate formula shared across dashboards, live reports, and exports.
     *
     * @return array<string, int|float>
     */
    public static function computeMetrics(
        int $employedCount,
        int $selfEmployedCount,
        int $unemployedCount,
        int $notTrackedCount,
        int $inactiveExcludedCount = 0
    ): array {
        $emp = max(0, $employedCount);
        $selfEmp = max(0, $selfEmployedCount);
        $unemp = max(0, $unemployedCount);
        $notTracked = max(0, $notTrackedCount);
        $inactive = max(0, $inactiveExcludedCount);

        $gainfullyEmployed = $emp + $selfEmp;
        $tracked = $gainfullyEmployed + $unemp;
        $totalActive = $tracked + $notTracked;

        // Primary employability rate: Gainfully Employed (Employed + Self-Employed) / Traced Active Respondents
        $employmentRate = $tracked > 0 ? round(($gainfullyEmployed / $tracked) * 100, 1) : 0.0;
        $overallEmploymentRate = $totalActive > 0 ? round(($gainfullyEmployed / $totalActive) * 100, 1) : 0.0;
        $trackingRate = $totalActive > 0 ? round(($tracked / $totalActive) * 100, 1) : 0.0;

        return [
            'totalActiveAlumni'     => $totalActive,
            'inactiveExcluded'      => $inactive,
            'employedCount'         => $emp,
            'selfEmployedCount'     => $selfEmp,
            'gainfullyEmployed'     => $gainfullyEmployed,
            'unemployedCount'       => $unemp,
            'notTrackedCount'       => $notTracked,
            'trackedCount'          => $tracked,
            'employmentRate'        => $employmentRate,
            'overallEmploymentRate' => $overallEmploymentRate,
            'trackingRate'          => $trackingRate,
            'pctEmployed'           => $totalActive > 0 ? round(($gainfullyEmployed / $totalActive) * 100, 1) : 0.0,
            'pctUnemployed'         => $totalActive > 0 ? round(($unemp / $totalActive) * 100, 1) : 0.0,
            'pctNotTracked'         => $totalActive > 0 ? round(($notTracked / $totalActive) * 100, 1) : 0.0,
        ];
    }
}
