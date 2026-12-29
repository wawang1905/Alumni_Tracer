<?php

namespace App\Commands;

use App\Services\StaffSyncService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class SyncStaffsTable extends BaseCommand
{
    protected $group       = 'Database';
    protected $name        = 'staffs:sync';
    protected $description = 'Backfills and synchronizes campus-assigned Head Admin, Coordinator, and Department Staff records from user_accounts into public.staffs.';

    public function run(array $params)
    {
        $service = new StaffSyncService();
        $result = $service->backfillFromUserAccounts();

        foreach ($result['details'] as $line) {
            CLI::write($line, str_starts_with($line, 'Synced') ? 'green' : 'yellow');
        }

        CLI::write(
            sprintf('Done. Synced: %d, Skipped: %d.', $result['synced'], $result['skipped']),
            'cyan'
        );

        return EXIT_SUCCESS;
    }
}
