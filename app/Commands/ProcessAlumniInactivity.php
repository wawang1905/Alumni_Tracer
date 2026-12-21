<?php

namespace App\Commands;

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
            CLI::write('No unprocessed closed posted surveys found.', 'yellow');
            return EXIT_SUCCESS;
        }

        foreach ($results as $r) {
            if (! empty($r['processed'])) {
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

        return EXIT_SUCCESS;
    }
}
