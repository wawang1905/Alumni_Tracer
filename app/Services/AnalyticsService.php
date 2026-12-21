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
