<?php

namespace Tests\Feature;

use App\Services\SystemMonitoringService;
use Config\Services;
use Tests\Support\PostgresFeatureTestCase;

/**
 * Monitoring accuracy (`successfulLogins`, severity ranking) and workspace hygiene tests.
 *
 * @internal
 */
final class MonitoringAndHygieneTest extends PostgresFeatureTestCase
{
    public function testSuccessfulLoginsIncrementsOnLogin(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.mon@ustp.edu.ph');
        $password = 'MonitorPass2026!';
        $this->seedUserAccount([
            'First_Name' => 'Mona',
            'Last_Name'  => 'Admin',
            'Email'      => 'head.mon@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
            'Password'   => password_hash($password, PASSWORD_BCRYPT),
            'status'     => 'Active',
        ]);

        $monitoring = new SystemMonitoringService();
        $before = $monitoring->getOverviewMetrics(null);
        $beforeLogins = (int) ($before['kpis']['successfulLogins'] ?? 0);

        $loginRes = $this->callFormWithCsrf('POST', 'auth/login', [
            'identifier' => 'head.mon@ustp.edu.ph',
            'password'   => $password,
        ]);
        $this->assertSame(200, $this->statusOf($loginRes), $this->rawBodyOf($loginRes));

        $after = $monitoring->getOverviewMetrics(null);
        $afterLogins = (int) ($after['kpis']['successfulLogins'] ?? 0);

        $this->assertSame($beforeLogins + 1, $afterLogins, 'successfulLogins KPI must increment by 1 after login');
    }

    public function testSeverityGroupingRanksCriticalHighest(): void
    {
        $fingerprint = 'fp_severity_rank_test_' . bin2hex(random_bytes(4));

        // Alphabetical MAX() would wrongly pick 'medium' over 'low', 'high', and 'critical'.
        foreach (['low', 'medium', 'critical'] as $sev) {
            $this->db->table('system_error_logs')->insert([
                'fingerprint'       => $fingerprint,
                'error_type'        => 'api_error',
                'severity'          => $sev,
                'error_message'     => "Simulated {$sev} error",
                'module'            => 'payments',
                'endpoint'          => '/staff/payments/create',
                'http_status'       => 500,
                'resolution_status' => 'unresolved',
            ]);
        }

        $monitoring = new SystemMonitoringService();
        $result = $monitoring->queryErrors(['grouped' => true]);

        $this->assertSame(1, $result['total']);
        $this->assertCount(1, $result['rows']);
        $this->assertSame('critical', $result['rows'][0]['severity'] ?? null);
        $this->assertSame(3, (int) ($result['rows'][0]['occurrences'] ?? 0));
    }

    public function testWorkspaceHygieneZeroDeadPythonStubRoutesOrTrackedUploads(): void
    {
        $root = rtrim(ROOTPATH, '\\/') . DIRECTORY_SEPARATOR;

        // 1. Zero dead Python / legacy prototype files remain
        $forbiddenFiles = [
            'alumni_charts.py',
            'chart_api.py',
            'alumni_data.db',
            'README_python_charts.md',
            'requirements.txt',
            'python',
            'charts',
            'reports/generate_alumni_reports.py',
            'app/Views/HTML/Staff/StaffChartsAPI.js',
            'public/JS/StaffChartsAPI.js',
            'app/Views/HTML/Staff/ExcelImportAPI.js',
            'app/Views/HTML/Staff/Staff.html',
            'app/Views/HTML/Staff/Settings.html',
            'app/Views/HTML/Developer/SystemSettings.html',
            'app/Views/HTML/Developer/Announcements.html',
            'app/Views/HTML/Developer/EmailSMS.html',
            'app/Views/HTML/Developer/SurveyTemplates.html',
            'app/Views/HTML/Developer/Maintenance.html',
            'app/Models/Alumni_Model.php',
            'app/Models/StaffModel.php',
            'app/Controllers/Home.php',
        ];
        foreach ($forbiddenFiles as $relPath) {
            $this->assertFileDoesNotExist(
                $root . str_replace('/', DIRECTORY_SEPARATOR, $relPath),
                "Dead file or directory still exists: {$relPath}"
            );
        }

        // 2. Zero localStorage stub routes remain registered in Routes
        $routes = Services::routes(true);
        $routes->loadRoutes();
        $registeredGetRoutes = array_keys($routes->getRoutes('get'));
        $forbiddenRoutes = [
            'developer/SystemSettings.html',
            'developer/Announcements.html',
            'developer/EmailSMS.html',
            'developer/SurveyTemplates.html',
            'developer/Maintenance.html',
            'developer/SystemLogs.html',
            'staff/Settings.html',
        ];
        foreach ($forbiddenRoutes as $routePath) {
            $this->assertNotContains(
                $routePath,
                $registeredGetRoutes,
                "Removed stub route is still registered: {$routePath}"
            );
        }

        // 3. Zero git-tracked backups, PII uploads, or .env files
        if (is_dir($root . '.git')) {
            $trackedOutput = [];
            $exitCode = 0;
            exec('git -C ' . escapeshellarg($root) . ' ls-files', $trackedOutput, $exitCode);
            if ($exitCode === 0) {
                $badTracked = [];
                foreach ($trackedOutput as $file) {
                    $norm = str_replace('\\', '/', trim($file));
                    if ($norm === '.env') {
                        $badTracked[] = $norm;
                    }
                    if (str_starts_with($norm, 'writable/backups/') && basename($norm) !== 'index.html') {
                        $badTracked[] = $norm;
                    }
                    if (str_starts_with($norm, 'writable/uploads/') && basename($norm) !== 'index.html') {
                        $badTracked[] = $norm;
                    }
                }
                $this->assertSame(
                    [],
                    $badTracked,
                    'Sensitive backups, uploads, or .env are tracked in Git: ' . implode(', ', $badTracked)
                );
            }
        }
    }
}
