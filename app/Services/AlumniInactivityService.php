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

        $survey = $db->table('surveys')->where('id', $surveyId)->get()->getRowArray();
        if (! is_array($survey)) {
            $summary['reason'] = 'Survey not found.';
            return $summary;
        }

        $surveyState = strtolower(trim((string) ($survey['survey_state'] ?? 'not posted')));
        if ($surveyState !== 'posted') {
            $summary['reason'] = 'Survey was never posted.';
            return $summary;
        }

        $surveyStatus = strtolower(trim((string) ($survey['status'] ?? 'open')));
        $closeRaw = trim((string) ($survey['close_datetime'] ?? ''));
        $isPastClose = $closeRaw !== '' && strtotime($closeRaw) !== false && strtotime($closeRaw) < time();
        if ($surveyStatus !== 'closed' && ! $isPastClose) {
            $summary['reason'] = 'Survey is still open.';
            return $summary;
        }

        if ($hasProcessedCol && ! empty($survey['inactivity_processed_at'])) {
            $summary['reason'] = 'Survey already processed for inactivity.';
            return $summary;
        }

        $currentBatch = max(1, (int) ($survey['current_batch'] ?? 1));
        $campusId = isset($survey['campus_id']) && $survey['campus_id'] !== null ? (int) $survey['campus_id'] : 0;

        // Collect all respondent emails who answered this survey (current cycle)
        $respRows = $db->table('responses')
            ->select('LOWER(TRIM(user_email)) AS email', false)
            ->where('survey_id', $surveyId)
            ->where('survey_number', $currentBatch)
            ->where('user_email IS NOT NULL', null, false)
            ->get()
            ->getResultArray();

        $respondentEmails = [];
        foreach ($respRows as $r) {
            $em = strtolower(trim((string) ($r['email'] ?? '')));
            if ($em !== '') {
                $respondentEmails[$em] = true;
            }
        }

        // Load all alumni in the survey's campus scope
        $alumniBuilder = $db->table('alumni a')
            ->select('a.id, LOWER(TRIM(a."Email")) AS email, LOWER(TRIM(COALESCE(a."Status"::text, \'\'))) AS status, COALESCE(a.consecutive_missed_surveys, 0) AS missed', false)
            ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left');
        if ($campusId > 0) {
            $alumniBuilder->where('c."Campus_ID"', $campusId);
        }
        $alumniRows = $alumniBuilder->get()->getResultArray();

        $now = date('Y-m-d H:i:s');
        $db->transStart();

        foreach ($alumniRows as $al) {
            $alId = (int) ($al['id'] ?? 0);
            if ($alId <= 0) {
                continue;
            }
            $email = strtolower(trim((string) ($al['email'] ?? '')));
            $currentStatus = (string) ($al['status'] ?? '');
            $currentMissed = max(0, (int) ($al['missed'] ?? 0));

            if ($email !== '' && isset($respondentEmails[$email])) {
                $upd = ['consecutive_missed_surveys' => 0];
                if ($hasLastCheckCol) {
                    $upd['last_inactivity_check_at'] = $now;
                }
                if ($currentStatus === 'inactive') {
                    $upd['Status'] = 'active';
                }
                $db->table('alumni')->where('id', $alId)->update($upd);
                $summary['respondents_reset']++;
                continue;
            }

            // Skip alumni already tagged inactive (avoid unbounded counter inflation)
            if ($currentStatus === 'inactive') {
                continue;
            }

            $newMissed = $currentMissed + 1;
            $upd = ['consecutive_missed_surveys' => $newMissed];
            if ($hasLastCheckCol) {
                $upd['last_inactivity_check_at'] = $now;
            }
            if ($newMissed >= self::MISSED_SURVEY_THRESHOLD) {
                $upd['Status'] = 'inactive';
                $summary['marked_inactive']++;
            }
            $db->table('alumni')->where('id', $alId)->update($upd);
            $summary['missed_incremented']++;
        }

        if ($hasProcessedCol) {
            $db->table('surveys')->where('id', $surveyId)->update([
                'inactivity_processed_at' => $now,
            ]);
        }

        $db->transComplete();

        if (! $db->transStatus()) {
            $summary['reason'] = 'Database transaction failed while processing inactivity.';
            return $summary;
        }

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
