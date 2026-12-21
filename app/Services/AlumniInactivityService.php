<?php

namespace App\Services;

use Config\Database;

/**
 * Automated Active / Inactive alumni tracer status tracking service.
 *
 * Policy:
 * - Tracer "Active" / "Inactive" status is strictly decoupled from Alumni ID fee payment.
 * - Each closed, posted survey increments `consecutive_missed_surveys` for alumni in scope
 *   who did not submit a response for that survey cycle.
 * - After 4 consecutive missed surveys, an alumnus is tagged `Status = 'inactive'`.
 * - Submitting any tracer survey resets `consecutive_missed_surveys = 0` and reactivates
 *   the alumnus to `'active'`.
 * - Inactive alumni are excluded from current employability rates via AnalyticsService
 *   while all historical survey response records are preserved.
 */
class AlumniInactivityService
{
    public const MISSED_SURVEY_THRESHOLD = 4;

    /**
     * Reset consecutive missed count and reactivate an alumnus upon submitting a survey.
     */
    public function reactivateByEmail(?string $email): void
    {
        $cleanEmail = strtolower(trim((string) ($email ?? '')));
        if ($cleanEmail === '') {
            return;
        }

        try {
            $db = Database::connect();
            $update = [];
            if ($db->fieldExists('consecutive_missed_surveys', 'alumni')) {
                $update['consecutive_missed_surveys'] = 0;
            }
            if ($db->fieldExists('last_inactivity_check_at', 'alumni')) {
                $update['last_inactivity_check_at'] = date('Y-m-d H:i:s');
            }
            $row = $db->table('alumni')
                ->select('id, "Status"')
                ->where('LOWER("Email")', $cleanEmail)
                ->get()
                ->getRowArray();
            if (! is_array($row) || empty($row['id'])) {
                return;
            }
            if (strtolower(trim((string) ($row['Status'] ?? ''))) === 'inactive') {
                $update['Status'] = 'active';
            }
            if ($update !== []) {
                $db->table('alumni')->where('id', (int) $row['id'])->update($update);
            }
        } catch (\Throwable $e) {
            log_message('warning', 'AlumniInactivityService::reactivateByEmail skipped: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    /**
     * Process a single closed, posted survey for consecutive missed survey tracking.
     * Safe & idempotent: skips surveys already marked `inactivity_processed_at`.
     *
     * @return array{processed: bool, survey_id: int, respondents_reset: int, missed_incremented: int, marked_inactive: int, reason?: string}
     */
    public function processClosedSurvey(int $surveyId): array
    {
        $summary = [
            'processed'          => false,
            'survey_id'          => $surveyId,
            'respondents_reset'  => 0,
            'missed_incremented' => 0,
            'marked_inactive'    => 0,
        ];

        if ($surveyId <= 0) {
            $summary['reason'] = 'Invalid survey ID.';
            return $summary;
        }

        $db = Database::connect();
        if (! $db->fieldExists('consecutive_missed_surveys', 'alumni')) {
            $summary['reason'] = 'Column alumni.consecutive_missed_surveys does not exist yet. Run database/migrations/2026-12-20_phase3_features.sql.';
            return $summary;
        }

        $hasProcessedCol = $db->fieldExists('inactivity_processed_at', 'surveys');
        $hasLastCheckCol = $db->fieldExists('last_inactivity_check_at', 'alumni');

        $now = date('Y-m-d H:i:s');
        $db->transBegin();

        // Acquire row-level lock on the survey to prevent concurrent double-processing (TOCTOU)
        $survey = $db->query('SELECT * FROM surveys WHERE id = ? FOR UPDATE', [$surveyId])->getRowArray();
        if (! is_array($survey)) {
            $db->transRollback();
            $summary['reason'] = 'Survey not found.';
            return $summary;
        }

        $surveyState = strtolower(trim((string) ($survey['survey_state'] ?? 'not posted')));
        if ($surveyState !== 'posted') {
            $db->transRollback();
            $summary['reason'] = 'Survey was never posted.';
            return $summary;
        }

        $surveyStatus = strtolower(trim((string) ($survey['status'] ?? 'open')));
        $closeRaw = trim((string) ($survey['close_datetime'] ?? ''));
        $isPastClose = $closeRaw !== '' && strtotime($closeRaw) !== false && strtotime($closeRaw) < time();
        if ($surveyStatus !== 'closed' && ! $isPastClose) {
            $db->transRollback();
            $summary['reason'] = 'Survey is still open.';
            return $summary;
        }

        if ($hasProcessedCol && ! empty($survey['inactivity_processed_at'])) {
            $db->transRollback();
            $summary['reason'] = 'Survey already processed for inactivity.';
            return $summary;
        }

        $currentBatch = max(1, (int) ($survey['current_batch'] ?? 1));
        $campusId = isset($survey['campus_id']) && $survey['campus_id'] !== null ? (int) $survey['campus_id'] : 0;

        $scopeJoin = $campusId > 0
            ? ' AND EXISTS (SELECT 1 FROM colleges c WHERE c."College_ID" = a."College_ID" AND c."Campus_ID" = ' . $campusId . ')'
            : '';
        $lastCheckSql = $hasLastCheckCol ? ', last_inactivity_check_at = ' . $db->escape($now) : '';
        $respondedExistsSql = 'EXISTS (
            SELECT 1 FROM responses r
            WHERE r.survey_id = ' . $surveyId . '
              AND COALESCE(r.survey_number, 1) = ' . $currentBatch . '
              AND r.user_email IS NOT NULL
              AND LOWER(TRIM(r.user_email)) = LOWER(TRIM(a."Email"))
        )';

        // 1. Set-based reset + auto-reactivate for alumni who responded in this cycle
        $resetQuery = $db->query(
            'UPDATE alumni a
             SET consecutive_missed_surveys = 0,
                 "Status" = CASE WHEN LOWER(TRIM(COALESCE(a."Status"::text, \'\'))) = \'inactive\' THEN \'active\'::alumni_status ELSE a."Status" END'
            . $lastCheckSql . '
             WHERE a."Email" IS NOT NULL AND TRIM(a."Email") <> \'\''
            . $scopeJoin . '
               AND ' . $respondedExistsSql . '
             RETURNING a.id'
        );
        $summary['respondents_reset'] = $resetQuery ? count($resetQuery->getResultArray()) : 0;

        // 2. Set-based increment for registered, non-inactive, non-pending alumni who missed this survey
        $threshold = self::MISSED_SURVEY_THRESHOLD;
        $missedQuery = $db->query(
            'UPDATE alumni a
             SET consecutive_missed_surveys = COALESCE(a.consecutive_missed_surveys, 0) + 1,
                 "Status" = CASE WHEN (COALESCE(a.consecutive_missed_surveys, 0) + 1) >= ' . $threshold . ' THEN \'inactive\'::alumni_status ELSE a."Status" END'
            . $lastCheckSql . '
             WHERE a."Email" IS NOT NULL AND TRIM(a."Email") <> \'\'
               AND LOWER(TRIM(COALESCE(a."Status"::text, \'\'))) NOT IN (\'inactive\', \'pending\')'
            . $scopeJoin . '
               AND NOT ' . $respondedExistsSql . '
             RETURNING (COALESCE(a.consecutive_missed_surveys, 0) >= ' . $threshold . ') AS became_inactive'
        );
        if ($missedQuery) {
            foreach ($missedQuery->getResultArray() as $row) {
                $summary['missed_incremented']++;
                if ($row['became_inactive'] === true || $row['became_inactive'] === 't' || $row['became_inactive'] === 1) {
                    $summary['marked_inactive']++;
                }
            }
        }

        if ($hasProcessedCol) {
            $db->table('surveys')->where('id', $surveyId)->update([
                'inactivity_processed_at' => $now,
            ]);
        }

        if ($db->transStatus() === false) {
            $db->transRollback();
            $summary['reason'] = 'Database transaction failed while processing inactivity.';
            return $summary;
        }

        $db->transCommit();
        $summary['processed'] = true;
        return $summary;
    }

    /**
     * Scan all closed, posted surveys not yet processed and update consecutive missed counts.
     *
     * @return array<int, array<string, mixed>>
     */
    public function scanAllClosedSurveys(): array
    {
        $db = Database::connect();
        $builder = $db->table('surveys')
            ->select('id')
            ->where("LOWER(TRIM(COALESCE(survey_state, '')))", 'posted')
            ->groupStart()
                ->where("LOWER(TRIM(COALESCE(status, '')))", 'closed')
                ->orWhere('close_datetime <', date('Y-m-d H:i:s'))
            ->groupEnd()
            ->orderBy('id', 'ASC');

        if ($db->fieldExists('inactivity_processed_at', 'surveys')) {
            $builder->where('inactivity_processed_at IS NULL', null, false);
        }

        $rows = $builder->get()->getResultArray();
        $results = [];
        foreach ($rows as $r) {
            $results[] = $this->processClosedSurvey((int) $r['id']);
        }

        return $results;
    }
}
