<?php

namespace App\Commands;

use App\Models\Activity_Model;
use App\Services\AlumniInactivityService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class ProcessAlumniInactivity extends BaseCommand
{
    protected $group       = 'Alumni';
    protected $name        = 'alumni:process-inactivity';
    protected $description = 'Evaluates closed posted surveys, updates consecutive_missed_surveys, and tags alumni inactive after 4 consecutive unanswered surveys.';

    public function run(array $params)
    {
        $service = new AlumniInactivityService();
        $results = $service->scanAllClosedSurveys();

        if ($results === []) {
            Activity_Model::record(
                'Alumni Inactivity Scan Completed',
                'inactivity',
                'Evaluated closed posted surveys: no unprocessed surveys found.',
                [
                    'user'              => ['id' => 0, 'name' => 'System Scheduler', 'role' => 'system'],
                    'event_type'        => 'system',
                    'surveys_processed' => 0,
                    'status'            => 'success',
                ]
            );
            CLI::write('No unprocessed closed posted surveys found.', 'yellow');
            return EXIT_SUCCESS;
        }

        $processedCount = 0;
        $totalReset = 0;
        $totalIncremented = 0;
        $totalMarkedInactive = 0;

        foreach ($results as $r) {
            if (! empty($r['processed'])) {
                $processedCount++;
                $totalReset += (int) ($r['respondents_reset'] ?? 0);
                $totalIncremented += (int) ($r['missed_incremented'] ?? 0);
                $totalMarkedInactive += (int) ($r['marked_inactive'] ?? 0);
                CLI::write(sprintf(
                    'Survey #%d processed: reset=%d, incremented=%d, marked_inactive=%d',
                    (int) $r['survey_id'],
                    (int) $r['respondents_reset'],
                    (int) $r['missed_incremented'],
                    (int) $r['marked_inactive']
                ), 'green');
            } else {
                CLI::write(sprintf(
                    'Survey #%d skipped: %s',
                    (int) $r['survey_id'],
                    (string) ($r['reason'] ?? 'unknown')
                ), 'yellow');
            }
        }

        Activity_Model::record(
            'Alumni Inactivity Scan Completed',
            'inactivity',
            sprintf(
                'Processed %d survey(s): %d reset, %d missed incremented, %d marked inactive.',
                $processedCount,
                $totalReset,
                $totalIncremented,
                $totalMarkedInactive
            ),
            [
                'user'               => ['id' => 0, 'name' => 'System Scheduler', 'role' => 'system'],
                'event_type'         => 'system',
                'surveys_processed'  => $processedCount,
                'respondents_reset'  => $totalReset,
                'missed_incremented' => $totalIncremented,
                'marked_inactive'    => $totalMarkedInactive,
                'status'             => 'success',
            ]
        );

        return EXIT_SUCCESS;
    }
}
