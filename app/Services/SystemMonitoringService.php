<?php

namespace App\Services;

use Config\Database;

/**
 * Centralized System Monitoring, Audit Querying, and Error Tracking Service.
 * Strictly for Developer consumption on reads; write helpers are safe to call
 * from any controller/hook with re-entrancy protection and credential redaction.
 */
class SystemMonitoringService
{
    private static ?string $correlationId = null;
    private static bool $recording = false;
    private static bool $schemaChecked = false;

    private const SENSITIVE_KEY_PATTERN = '/(password|passwd|secret|token|jwt|otp|verification_code|recovery_link|action_link|refresh_token|access_token|authorization|cookie|csrf|api_key|apikey|private_key|database_url|db_pass|smtp_pass|session_id|phpsessid|ci_session|x-goog-api-key)/i';

    public static function getCorrelationId(): string
    {
        if (self::$correlationId === null) {
            try {
                self::$correlationId = 'req_' . bin2hex(random_bytes(8));
            } catch (\Throwable) {
                self::$correlationId = 'req_' . uniqid();
            }
        }
        return self::$correlationId;
    }

    /**
     * Schema changes are managed exclusively via versioned PostgreSQL migrations
     * (see database/migrations/). Runtime DDL is disabled to prevent ACCESS EXCLUSIVE table locks.
     */
    public function ensureSchema(): void
    {
        self::$schemaChecked = true;
    }

    /**
     * Recursively redact sensitive keys and values.
     */
    public static function sanitizeData(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 6) {
            return '[truncated]';
        }
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && preg_match(self::SENSITIVE_KEY_PATTERN, $k)) {
                    $clean[$k] = '[REDACTED]';
                    continue;
                }
                $clean[$k] = self::sanitizeData($v, $depth + 1);
            }
            return $clean;
        }
        if (is_string($value)) {
            return self::sanitizeString($value);
        }
        return $value;
    }

    public static function sanitizeString(string $text, int $maxLength = 4000): string
    {
        // Redact postgres/http credential URIs, Bearer tokens, URL API/recovery keys, Supabase keys, JWTs, and sensitive inline key/value pairs
        $clean = preg_replace('/(postgres(?:ql)?:\/\/[^:\s]+:)([^@\s]+)(@)/i', '$1[REDACTED]$3', $text) ?? $text;
        $clean = preg_replace('/(Bearer\s+)[A-Za-z0-9\-._~+\/]+=*/i', '$1[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/([?&](?:key|api_key|apikey|token|token_hash|access_token|refresh_token|code)=)([^&\s"\']+)/i', '$1[REDACTED]', $clean) ?? $clean;
        $clean = preg_replace('/\bsb_(?:secret|publishable)_[A-Za-z0-9_\-]+\b/', '[REDACTED_KEY]', $clean) ?? $clean;
        $clean = preg_replace('/\beyJ[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+\.[A-Za-z0-9\-_]+\b/', '[REDACTED_JWT]', $clean) ?? $clean;
        $clean = preg_replace('/("?(?:password|passwd|new_password|current_password|confirm_password|secret|token|reset_token|recovery_link|action_link|jwt|otp|email_otp|verification_code|refresh_token|access_token|api_key|session_id|phpsessid|ci_session)"?\s*[:=]\s*["\']?)([^"\'\s,}]+)/i', '$1[REDACTED]', $clean) ?? $clean;
        if (mb_strlen($clean) > $maxLength) {
            $clean = mb_substr($clean, 0, $maxLength) . '...[truncated]';
        }
        return $clean;
    }

    /**
     * Compute a stable fingerprint for grouping identical errors without merging unrelated ones.
     */
    public static function computeFingerprint(string $errorType, string $message, string $module, string $endpoint = ''): string
    {
        // Normalize variable IDs/timestamps/emails in message so identical error patterns group together
        $normalized = strtolower(trim($message));
        $normalized = preg_replace('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '<uuid>', $normalized) ?? $normalized;
        $normalized = preg_replace('/\b\d+\b/', '<num>', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
        $normEndpoint = preg_replace('/\/\d+/', '/:id', strtolower(trim($endpoint))) ?? '';

        return hash('sha256', implode('|', [
            strtolower(trim($errorType)),
            strtolower(trim($module)),
            $normEndpoint,
            mb_substr($normalized, 0, 240),
        ]));
    }

    /**
     * Record a technical application error to both Render stderr (error_log) and Supabase.
     * Protected against logging loops via static re-entrancy guard.
     *
     * @param array<string, mixed> $context
     */
    public function recordError(
        string $errorType,
        string $severity,
        string $message,
        string $module = 'general',
        array $context = []
    ): void {
        if (self::$recording) {
            return;
        }
        self::$recording = true;

        try {
            $validSeverities = ['critical', 'high', 'medium', 'low'];
            $sev = strtolower(trim($severity));
            if (! in_array($sev, $validSeverities, true)) {
                $sev = 'medium';
            }

            $sanitizedMessage = self::sanitizeString($message, 1000);
            $endpoint = self::sanitizeString((string) ($context['endpoint'] ?? ''), 300);
            $httpStatus = isset($context['http_status']) && is_numeric($context['http_status']) ? (int) $context['http_status'] : null;
            $stackTrace = isset($context['stack_trace']) ? self::sanitizeString((string) $context['stack_trace'], 6000) : null;
            $technicalDetails = isset($context['technical_details']) && is_array($context['technical_details'])
                ? self::sanitizeData($context['technical_details'])
                : null;

            $authUser = session()->has('auth_user') ? session('auth_user') : null;
            $userId = isset($context['user_id']) ? (int) $context['user_id'] : (is_array($authUser) ? (int) ($authUser['id'] ?? $authUser['ID'] ?? 0) : null);
            $userName = (string) ($context['user_name'] ?? (is_array($authUser) ? ($authUser['name'] ?? '') : ''));
            $userRole = strtolower(trim((string) ($context['user_role'] ?? (is_array($authUser) ? ($authUser['role'] ?? '') : ''))));
            $campusId = isset($context['campus_id']) && is_numeric($context['campus_id'])
                ? (int) $context['campus_id']
                : (is_array($authUser) && ! empty($authUser['campus_id']) ? (int) $authUser['campus_id'] : null);

            $correlationId = self::getCorrelationId();
            $fingerprint = self::computeFingerprint($errorType, $sanitizedMessage, $module, $endpoint);

            // 1. Emit structured JSON line to stderr so Render captures immediate diagnostics
            @error_log(json_encode([
                'source'         => 'gradvision_monitor',
                'level'          => $sev,
                'error_type'     => $errorType,
                'module'         => $module,
                'endpoint'       => $endpoint,
                'http_status'    => $httpStatus,
                'correlation_id' => $correlationId,
                'fingerprint'    => substr($fingerprint, 0, 12),
                'user_role'      => $userRole !== '' ? $userRole : null,
                'message'        => $sanitizedMessage,
                'timestamp'      => gmdate('c'),
            ], JSON_UNESCAPED_SLASHES));

            // 2. Persist sanitized error summary in Supabase PostgreSQL (with local spool fallback if DB is unreachable)
            $rowData = [
                'fingerprint'       => $fingerprint,
                'error_type'        => $errorType,
                'severity'          => $sev,
                'error_message'     => $sanitizedMessage,
                'module'            => $module,
                'endpoint'          => $endpoint !== '' ? $endpoint : null,
                'http_status'       => $httpStatus,
                'user_id'           => ($userId !== null && $userId > 0) ? $userId : null,
                'user_name'         => $userName !== '' ? $userName : null,
                'user_role'         => $userRole !== '' ? $userRole : null,
                'campus_id'         => ($campusId !== null && $campusId > 0) ? $campusId : null,
                'correlation_id'    => $correlationId,
                'technical_details' => $technicalDetails !== null ? json_encode($technicalDetails) : null,
                'stack_trace'       => $stackTrace,
                'resolution_status' => 'unresolved',
            ];

            try {
                $this->ensureSchema();
                $db = Database::connect();
                $db->table('system_error_logs')->insert($rowData);
            } catch (\Throwable $dbEx) {
                $rowData['created_at'] = gmdate('c');
                $this->spoolErrorLocally($rowData);
            }
        } catch (\Throwable) {
            // Never throw from error recorder
        } finally {
            self::$recording = false;
        }
    }

    private function getSpoolFilePath(): string
    {
        return rtrim(WRITEPATH, "\\/") . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'monitoring_error_spool.jsonl';
    }

    /**
     * Spool an error record locally when Supabase PostgreSQL is momentarily unreachable.
     *
     * @param array<string, mixed> $rowData
     */
    private function spoolErrorLocally(array $rowData): void
    {
        try {
            $path = $this->getSpoolFilePath();
            $dir = dirname($path);
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            $line = json_encode($rowData, JSON_UNESCAPED_SLASHES);
            if ($line !== false) {
                @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX);
            }
        } catch (\Throwable) {
            // Never throw
        }
    }

    /**
     * Flush any locally spooled errors into Supabase PostgreSQL once DB connectivity is restored.
     * Protected by an exclusive flock() to prevent duplicate flushing across concurrent workers.
     */
    public function flushSpooledErrors(): void
    {
        $path = $this->getSpoolFilePath();
        if (! is_file($path)) {
            return;
        }

        $fp = @fopen($path, 'c+b');
        if ($fp === false) {
            return;
        }

        if (! @flock($fp, LOCK_EX | LOCK_NB)) {
            @fclose($fp);
            return;
        }

        try {
            $rawContents = stream_get_contents($fp);
            if (! is_string($rawContents) || trim($rawContents) === '') {
                return;
            }

            $lines = preg_split('/\r?\n/', $rawContents, -1, PREG_SPLIT_NO_EMPTY);
            if (! is_array($lines) || $lines === []) {
                return;
            }

            $this->ensureSchema();
            $db = Database::connect();
            $remaining = [];

            foreach ($lines as $line) {
                $row = json_decode($line, true);
                if (! is_array($row) || empty($row['error_message'])) {
                    continue;
                }
                try {
                    $db->table('system_error_logs')->insert([
                        'fingerprint'       => (string) ($row['fingerprint'] ?? ''),
                        'error_type'        => (string) ($row['error_type'] ?? 'application_error'),
                        'severity'          => (string) ($row['severity'] ?? 'medium'),
                        'error_message'     => (string) $row['error_message'],
                        'module'            => (string) ($row['module'] ?? 'general'),
                        'endpoint'          => $row['endpoint'] ?? null,
                        'http_status'       => $row['http_status'] ?? null,
                        'user_id'           => $row['user_id'] ?? null,
                        'user_name'         => $row['user_name'] ?? null,
                        'user_role'         => $row['user_role'] ?? null,
                        'campus_id'         => $row['campus_id'] ?? null,
                        'correlation_id'    => $row['correlation_id'] ?? null,
                        'technical_details' => $row['technical_details'] ?? null,
                        'stack_trace'       => $row['stack_trace'] ?? null,
                        'resolution_status' => (string) ($row['resolution_status'] ?? 'unresolved'),
                    ]);
                } catch (\Throwable) {
                    $remaining[] = $line;
                }
            }

            @ftruncate($fp, 0);
            @rewind($fp);
            if ($remaining !== []) {
                @fwrite($fp, implode("\n", $remaining) . "\n");
            }
            @fflush($fp);
        } catch (\Throwable) {
            // Keep spool intact for next attempt
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    /**
     * Resolve date range bounds from preset or custom dates.
     *
     * @return array{from: ?string, to: ?string}
     */
    public function resolveDateBounds(?string $preset, ?string $dateFrom, ?string $dateTo): array
    {
        $preset = strtolower(trim((string) $preset));
        $today = date('Y-m-d');

        if ($preset === 'today') {
            return ['from' => $today . ' 00:00:00', 'to' => $today . ' 23:59:59'];
        }
        if ($preset === 'yesterday') {
            $y = date('Y-m-d', strtotime('-1 day'));
            return ['from' => $y . ' 00:00:00', 'to' => $y . ' 23:59:59'];
        }
        if ($preset === '7d' || $preset === 'last_7_days') {
            return ['from' => date('Y-m-d', strtotime('-6 days')) . ' 00:00:00', 'to' => $today . ' 23:59:59'];
        }
        if ($preset === '30d' || $preset === 'last_30_days') {
            return ['from' => date('Y-m-d', strtotime('-29 days')) . ' 00:00:00', 'to' => $today . ' 23:59:59'];
        }

        $from = ($dateFrom && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) ? $dateFrom . ' 00:00:00' : null;
        $to = ($dateTo && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) ? $dateTo . ' 23:59:59' : null;
        return ['from' => $from, 'to' => $to];
    }

    /**
     * Compute dynamic overview KPI metrics and chart datasets from real DB logs.
     *
     * @return array<string, mixed>
     */
    public function getOverviewMetrics(?string $datePreset = '30d', ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $this->ensureSchema();
        $this->flushSpooledErrors();
        $db = Database::connect();
        $bounds = $this->resolveDateBounds($datePreset, $dateFrom, $dateTo);

        $actWhere = [];
        $actParams = [];
        if ($bounds['from'] !== null) {
            $actWhere[] = 'created_at >= ?';
            $actParams[] = $bounds['from'];
        }
        if ($bounds['to'] !== null) {
            $actWhere[] = 'created_at <= ?';
            $actParams[] = $bounds['to'];
        }
        $actWhereSql = $actWhere !== [] ? ('WHERE ' . implode(' AND ', $actWhere)) : '';

        $hasExtended = \App\Models\Activity_Model::hasExtendedAuditColumns($db);
        $eventTypeExpr = $hasExtended
            ? "LOWER(COALESCE(NULLIF(event_type, ''), NULLIF(details->>'event_type', ''), 'action'))"
            : "LOWER(COALESCE(NULLIF(details->>'event_type', ''), 'action'))";
        $unauthorizedCond = "(LOWER(COALESCE(status, 'success')) = 'blocked' OR {$eventTypeExpr} = 'security' OR LOWER(COALESCE(module, category, '')) = 'security')";
        $failedLoginCond = "(LOWER(COALESCE(module, category, '')) IN ('auth', 'authentication') AND (LOWER(action) LIKE '%login%' OR LOWER(action) LIKE '%logged in%') AND LOWER(COALESCE(status, 'success')) IN ('failed', 'blocked'))";

        $actStats = $db->query(
            "SELECT
                COUNT(*)::int AS total_activities,
                SUM(CASE WHEN LOWER(COALESCE(status, 'success')) = 'success' THEN 1 ELSE 0 END)::int AS successful_activities,
                SUM(CASE WHEN LOWER(COALESCE(status, 'success')) IN ('failed', 'blocked') THEN 1 ELSE 0 END)::int AS failed_activities,
                SUM(CASE WHEN LOWER(COALESCE(status, 'success')) = 'blocked' THEN 1 ELSE 0 END)::int AS blocked_activities,
                SUM(CASE WHEN LOWER(COALESCE(status, 'success')) = 'warning' THEN 1 ELSE 0 END)::int AS warning_activities,
                SUM(CASE WHEN LOWER(COALESCE(module, category, '')) IN ('auth', 'authentication') AND (LOWER(action) LIKE '%login%' OR LOWER(action) LIKE '%logged in%') AND LOWER(COALESCE(status, 'success')) = 'success' THEN 1 ELSE 0 END)::int AS successful_logins,
                SUM(CASE WHEN {$failedLoginCond} THEN 1 ELSE 0 END)::int AS failed_logins,
                SUM(CASE WHEN {$unauthorizedCond} THEN 1 ELSE 0 END)::int AS unauthorized_attempts,
                COUNT(DISTINCT CASE
                    WHEN LOWER(COALESCE(user_role, user_type, '')) NOT IN ('guest', 'system')
                     AND LOWER(COALESCE(NULLIF(user_name, ''), NULLIF(details->>'user_name', ''), '')) NOT IN ('', 'system', 'guest', 'anonymous')
                    THEN CASE
                        WHEN user_id IS NOT NULL AND user_id > 0 THEN 'id:' || user_id::text
                        ELSE 'name:' || LOWER(COALESCE(NULLIF(details->>'user_email', ''), NULLIF(user_name, ''), NULLIF(details->>'user_name', '')))
                    END
                    ELSE NULL
                END)::int AS recently_active_users
             FROM activities {$actWhereSql}",
            $actParams
        )->getRowArray() ?? [];

        $todayStart = date('Y-m-d') . ' 00:00:00';
        $todayRow = $db->query(
            'SELECT COUNT(*)::int AS cnt FROM activities WHERE created_at >= ?',
            [$todayStart]
        )->getRowArray() ?? [];

        $errStats = $db->query(
            "SELECT
                COUNT(*)::int AS total_errors,
                SUM(CASE WHEN LOWER(error_type) = 'api_error' THEN 1 ELSE 0 END)::int AS api_errors,
                SUM(CASE WHEN LOWER(error_type) = 'database_error' THEN 1 ELSE 0 END)::int AS database_errors,
                SUM(CASE WHEN LOWER(error_type) = 'python_error' THEN 1 ELSE 0 END)::int AS python_errors,
                SUM(CASE WHEN LOWER(severity) = 'critical' THEN 1 ELSE 0 END)::int AS critical_errors
             FROM system_error_logs {$actWhereSql}",
            $actParams
        )->getRowArray() ?? [];

        $activitiesOverTime = $db->query(
            "SELECT TO_CHAR(created_at, 'YYYY-MM-DD') AS day, COUNT(*)::int AS cnt
             FROM activities {$actWhereSql}
             GROUP BY day ORDER BY day ASC",
            $actParams
        )->getResultArray();

        $errorsOverTime = $db->query(
            "SELECT TO_CHAR(created_at, 'YYYY-MM-DD') AS day, COUNT(*)::int AS cnt
             FROM system_error_logs {$actWhereSql}
             GROUP BY day ORDER BY day ASC",
            $actParams
        )->getResultArray();

        $activitiesByRole = $db->query(
            "SELECT COALESCE(NULLIF(LOWER(user_role), ''), NULLIF(LOWER(user_type), ''), 'unknown') AS role_label, COUNT(*)::int AS cnt
             FROM activities {$actWhereSql}
             GROUP BY role_label ORDER BY cnt DESC",
            $actParams
        )->getResultArray();

        $mostAccessedModules = $db->query(
            "SELECT COALESCE(NULLIF(LOWER(module), ''), NULLIF(LOWER(category), ''), 'general') AS module_label, COUNT(*)::int AS cnt
             FROM activities {$actWhereSql}
             GROUP BY module_label ORDER BY cnt DESC LIMIT 10",
            $actParams
        )->getResultArray();

        $mostFrequentActions = $db->query(
            "SELECT COALESCE(NULLIF(action, ''), 'unknown') AS action_label, COUNT(*)::int AS cnt
             FROM activities {$actWhereSql}
             GROUP BY action_label ORDER BY cnt DESC LIMIT 10",
            $actParams
        )->getResultArray();

        $securityTrendsOverTime = $db->query(
            "SELECT
                TO_CHAR(created_at, 'YYYY-MM-DD') AS day,
                SUM(CASE WHEN {$failedLoginCond} THEN 1 ELSE 0 END)::int AS failed_logins,
                SUM(CASE WHEN {$unauthorizedCond} THEN 1 ELSE 0 END)::int AS unauthorized_attempts
             FROM activities {$actWhereSql}
             GROUP BY day ORDER BY day ASC",
            $actParams
        )->getResultArray();

        $errorsByModule = $db->query(
            "SELECT COALESCE(NULLIF(module, ''), 'general') AS module_label, COUNT(*)::int AS cnt
             FROM system_error_logs {$actWhereSql}
             GROUP BY module_label ORDER BY cnt DESC LIMIT 10",
            $actParams
        )->getResultArray();

        // Filter dropdown reference options
        $campuses = $db->table('campuses')->select('"Campus_ID" AS id, "Campus" AS name')->orderBy('"Campus"', 'ASC')->get()->getResultArray();
        $colleges = $db->table('colleges')->select('"College_ID" AS id, "College_Name" AS name, "Campus_ID" AS campus_id')->orderBy('"College_Name"', 'ASC')->get()->getResultArray();
        $departments = $db->table('departments')->select('"Department_ID" AS id, "Department_Name" AS name, "College_ID" AS college_id, "Campus_ID" AS campus_id')->orderBy('"Department_Name"', 'ASC')->get()->getResultArray();

        $moduleRows = $db->query(
            "SELECT DISTINCT COALESCE(NULLIF(LOWER(module), ''), NULLIF(LOWER(category), ''), 'general') AS module_name
             FROM activities
             ORDER BY module_name ASC"
        )->getResultArray();
        $canonicalModules = [
            'authentication', 'navigation', 'security', 'dashboard', 'alumni', 'profile',
            'digital_id', 'batches', 'colleges', 'departments', 'coordinators', 'surveys',
            'payments', 'events', 'news', 'reports', 'campuses', 'users', 'backups',
            'monitoring', 'inactivity', 'high_risk_deletion', 'privacy_audit', 'general',
        ];
        $modulesSet = array_fill_keys($canonicalModules, true);
        foreach ($moduleRows as $mr) {
            $m = strtolower(trim((string) ($mr['module_name'] ?? '')));
            if ($m !== '') {
                $modulesSet[$m] = true;
            }
        }
        $modules = array_keys($modulesSet);
        sort($modules);

        return [
            'kpis' => [
                'totalActivities'      => (int) ($actStats['total_activities'] ?? 0),
                'todayActivities'      => (int) ($todayRow['cnt'] ?? 0),
                'successfulActivities' => (int) ($actStats['successful_activities'] ?? 0),
                'failedActivities'     => (int) ($actStats['failed_activities'] ?? 0),
                'blockedActivities'    => (int) ($actStats['blocked_activities'] ?? 0),
                'warningActivities'    => (int) ($actStats['warning_activities'] ?? 0),
                'unauthorizedAttempts' => (int) ($actStats['unauthorized_attempts'] ?? 0),
                'recentlyActiveUsers'  => (int) ($actStats['recently_active_users'] ?? 0),
                'totalErrors'          => (int) ($errStats['total_errors'] ?? 0),
                'failedLogins'         => (int) ($actStats['failed_logins'] ?? 0),
                'successfulLogins'     => (int) ($actStats['successful_logins'] ?? 0),
                'apiErrors'            => (int) ($errStats['api_errors'] ?? 0),
                'databaseErrors'       => (int) ($errStats['database_errors'] ?? 0),
                'pythonErrors'         => (int) ($errStats['python_errors'] ?? 0),
                'criticalErrors'       => (int) ($errStats['critical_errors'] ?? 0),
            ],
            'charts' => [
                'activitiesOverTime'     => $activitiesOverTime,
                'errorsOverTime'         => $errorsOverTime,
                'activitiesByRole'       => $activitiesByRole,
                'mostAccessedModules'    => $mostAccessedModules,
                'mostFrequentActions'    => $mostFrequentActions,
                'securityTrendsOverTime' => $securityTrendsOverTime,
                'errorsByModule'         => $errorsByModule,
                'statusBreakdown'        => [
                    'success' => (int) ($actStats['successful_activities'] ?? 0),
                    'failed'  => (int) ($actStats['failed_activities'] ?? 0),
                    'blocked' => (int) ($actStats['blocked_activities'] ?? 0),
                    'warning' => (int) ($actStats['warning_activities'] ?? 0),
                ],
            ],
            'lookups' => [
                'campuses'    => $campuses,
                'colleges'    => $colleges,
                'departments' => $departments,
                'modules'     => $modules,
            ],
        ];
    }

    /**
     * Server-side filtered, sorted, paginated account activity logs.
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, perPage: int, totalPages: int}
     */
    public function queryActivities(array $filters, bool $forExport = false): array
    {
        $this->ensureSchema();
        $db = Database::connect();

        $hasExtended = \App\Models\Activity_Model::hasExtendedAuditColumns($db);
        $eventTypeColExpr = $hasExtended
            ? "LOWER(COALESCE(NULLIF(a.event_type, ''), NULLIF(a.details->>'event_type', ''), 'action'))"
            : "LOWER(COALESCE(NULLIF(a.details->>'event_type', ''), 'action'))";

        $where = [];
        $params = [];

        $tab = strtolower(trim((string) ($filters['tab'] ?? 'all')));
        if ($tab === 'login') {
            $where[] = "(LOWER(COALESCE(a.module, a.category, '')) IN ('auth', 'authentication') OR LOWER(a.action) LIKE '%login%' OR LOWER(a.action) LIKE '%logout%' OR LOWER(a.action) LIKE '%password%' OR LOWER(a.action) LIKE '%otp%' OR LOWER(a.action) LIKE '%session%')";
        } elseif ($tab === 'security') {
            $where[] = "({$eventTypeColExpr} = 'security' OR LOWER(COALESCE(a.status, 'success')) = 'blocked' OR LOWER(COALESCE(a.module, a.category, '')) IN ('security', 'high_risk_deletion'))";
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . strtolower($search) . '%';
            if ($hasExtended) {
                $where[] = "(LOWER(COALESCE(a.user_name, a.details->>'user_name', '')) LIKE ? OR LOWER(COALESCE(a.details->>'user_email', '')) LIKE ? OR LOWER(a.action) LIKE ? OR LOWER(COALESCE(a.description, '')) LIKE ? OR LOWER(COALESCE(a.module, a.category, '')) LIKE ? OR LOWER(COALESCE(a.affected_record_id, '')) LIKE ? OR LOWER(COALESCE(a.ip_address, '')) LIKE ? OR LOWER(COALESCE(a.route, '')) LIKE ? OR LOWER(COALESCE(a.correlation_id, '')) LIKE ? OR CAST(a.user_id AS TEXT) LIKE ?)";
                array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
            } else {
                $where[] = "(LOWER(COALESCE(a.user_name, a.details->>'user_name', '')) LIKE ? OR LOWER(COALESCE(a.details->>'user_email', '')) LIKE ? OR LOWER(a.action) LIKE ? OR LOWER(COALESCE(a.description, '')) LIKE ? OR LOWER(COALESCE(a.module, a.category, '')) LIKE ? OR LOWER(COALESCE(a.affected_record_id, '')) LIKE ? OR LOWER(COALESCE(a.ip_address, '')) LIKE ? OR LOWER(COALESCE(a.correlation_id, '')) LIKE ? OR CAST(a.user_id AS TEXT) LIKE ?)";
                array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like);
            }
        }

        $userId = trim((string) ($filters['userId'] ?? ''));
        if ($userId !== '' && is_numeric($userId)) {
            $where[] = 'a.user_id = ?';
            $params[] = (int) $userId;
        }

        $role = strtolower(trim((string) ($filters['role'] ?? '')));
        if ($role !== '' && $role !== 'all') {
            $roleExpr = "LOWER(COALESCE(NULLIF(a.user_role, ''), NULLIF(a.details->>'user_role', ''), a.user_type, ''))";
            if (in_array($role, ['head_admin', 'staff', 'admin'], true)) {
                $where[] = "{$roleExpr} IN ('head_admin', 'staff', 'admin')";
            } else {
                $where[] = "{$roleExpr} = ?";
                $params[] = $role;
            }
        }

        $eventType = strtolower(trim((string) ($filters['eventType'] ?? $filters['activityType'] ?? '')));
        if ($eventType !== '' && $eventType !== 'all') {
            $where[] = "{$eventTypeColExpr} = ?";
            $params[] = $eventType;
        }

        $ipAddress = trim((string) ($filters['ipAddress'] ?? ''));
        if ($ipAddress !== '') {
            $where[] = "LOWER(COALESCE(a.ip_address, '')) LIKE ?";
            $params[] = '%' . strtolower($ipAddress) . '%';
        }

        if (! empty($filters['campusId']) && is_numeric($filters['campusId'])) {
            $where[] = 'a.campus_id = ?';
            $params[] = (int) $filters['campusId'];
        }
        if (! empty($filters['collegeId']) && is_numeric($filters['collegeId'])) {
            $where[] = 'a.college_id = ?';
            $params[] = (int) $filters['collegeId'];
        }
        if (! empty($filters['departmentId']) && is_numeric($filters['departmentId'])) {
            $where[] = 'a.department_id = ?';
            $params[] = (int) $filters['departmentId'];
        }

        $module = strtolower(trim((string) ($filters['module'] ?? '')));
        if ($module !== '' && $module !== 'all') {
            $moduleAliasGroups = [
                'authentication' => ['authentication', 'auth'],
                'events'         => ['events', 'event'],
                'surveys'        => ['surveys', 'survey'],
                'coordinators'   => ['coordinators', 'coordinator'],
                'payments'       => ['payments', 'payment'],
                'digital_id'     => ['digital_id', 'digital_alumni_id'],
                'backups'        => ['backups', 'system_backup'],
                'campuses'       => ['campuses', 'campus'],
                'colleges'       => ['colleges', 'college'],
                'departments'    => ['departments', 'department'],
                'batches'        => ['batches', 'batch'],
                'reports'        => ['reports', 'report'],
                'users'          => ['users', 'user_management'],
            ];
            $matchedModules = $moduleAliasGroups[$module] ?? [$module];
            $placeholders = implode(', ', array_fill(0, count($matchedModules), '?'));
            $where[] = "LOWER(COALESCE(a.module, a.category, '')) IN ({$placeholders})";
            foreach ($matchedModules as $mm) {
                $params[] = $mm;
            }
        }

        $action = strtolower(trim((string) ($filters['action'] ?? '')));
        if ($action !== '' && $action !== 'all') {
            $where[] = 'LOWER(a.action) LIKE ?';
            $params[] = '%' . $action . '%';
        }

        $status = strtolower(trim((string) ($filters['status'] ?? '')));
        if ($status !== '' && $status !== 'all') {
            $where[] = "LOWER(COALESCE(a.status, 'success')) = ?";
            $params[] = $status;
        }

        $bounds = $this->resolveDateBounds($filters['datePreset'] ?? null, $filters['dateFrom'] ?? null, $filters['dateTo'] ?? null);
        if ($bounds['from'] !== null) {
            $where[] = 'a.created_at >= ?';
            $params[] = $bounds['from'];
        }
        if ($bounds['to'] !== null) {
            $where[] = 'a.created_at <= ?';
            $params[] = $bounds['to'];
        }

        $whereSql = $where !== [] ? ('WHERE ' . implode(' AND ', $where)) : '';
        $sortDir = strtolower(trim((string) ($filters['sort'] ?? 'newest'))) === 'oldest' ? 'ASC' : 'DESC';

        $countRow = $db->query("SELECT COUNT(*)::int AS cnt FROM activities a {$whereSql}", $params)->getRowArray();
        $total = (int) ($countRow['cnt'] ?? 0);

        $perPage = $forExport ? 5000 : max(5, min(100, (int) ($filters['perPage'] ?? 20)));
        $page = $forExport ? 1 : max(1, (int) ($filters['page'] ?? 1));
        $offset = ($page - 1) * $perPage;

        $extendedSelect = $hasExtended
            ? "COALESCE(NULLIF(a.event_type, ''), NULLIF(a.details->>'event_type', ''), 'action') AS event_type,
                    COALESCE(NULLIF(a.http_method, ''), NULLIF(a.details->>'http_method', ''), '') AS http_method,
                    COALESCE(NULLIF(a.route, ''), NULLIF(a.details->>'route', ''), '') AS route,
                    COALESCE(NULLIF(a.page, ''), NULLIF(a.details->>'page', ''), '') AS page,"
            : "COALESCE(NULLIF(a.details->>'event_type', ''), 'action') AS event_type,
                    COALESCE(NULLIF(a.details->>'http_method', ''), '') AS http_method,
                    COALESCE(NULLIF(a.details->>'route', ''), '') AS route,
                    COALESCE(NULLIF(a.details->>'page', ''), '') AS page,";

        $sql = "SELECT
                    a.id,
                    a.user_id,
                    COALESCE(NULLIF(a.user_name, ''), NULLIF(a.details->>'user_name', ''), 'System') AS user_name,
                    COALESCE(NULLIF(a.details->>'user_email', ''), '') AS user_email,
                    COALESCE(NULLIF(a.user_role, ''), NULLIF(a.details->>'user_role', ''), a.user_type, 'staff') AS user_role,
                    a.campus_id,
                    cmp.\"Campus\" AS campus_name,
                    a.college_id,
                    col.\"College_Name\" AS college_name,
                    a.department_id,
                    dept.\"Department_Name\" AS department_name,
                    {$extendedSelect}
                    a.action,
                    COALESCE(NULLIF(a.module, ''), a.category, 'general') AS module,
                    a.description,
                    a.affected_record_id,
                    COALESCE(NULLIF(a.status, ''), 'success') AS status,
                    a.ip_address,
                    a.user_agent,
                    a.correlation_id,
                    a.details,
                    a.created_at
                FROM activities a
                LEFT JOIN campuses cmp ON cmp.\"Campus_ID\" = a.campus_id
                LEFT JOIN colleges col ON col.\"College_ID\" = a.college_id
                LEFT JOIN departments dept ON dept.\"Department_ID\" = a.department_id
                {$whereSql}
                ORDER BY a.created_at {$sortDir}, a.id {$sortDir}
                LIMIT ? OFFSET ?";

        $rows = $db->query($sql, array_merge($params, [$perPage, $offset]))->getResultArray();

        return [
            'rows'       => $rows,
            'total'      => $total,
            'page'       => $page,
            'perPage'    => $perPage,
            'totalPages' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /**
     * Server-side filtered, sorted, paginated system error logs (grouped by fingerprint or individual).
     *
     * @param array<string, mixed> $filters
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, perPage: int, totalPages: int, grouped: bool}
     */
    public function queryErrors(array $filters, bool $forExport = false): array
    {
        $this->ensureSchema();
        $this->flushSpooledErrors();
        $db = Database::connect();

        $where = [];
        $params = [];

        $tab = strtolower(trim((string) ($filters['tab'] ?? 'all')));
        if ($tab === 'api_db') {
            $where[] = "LOWER(e.error_type) IN ('api_error', 'database_error')";
        } elseif ($tab === 'python') {
            $where[] = "(LOWER(e.error_type) = 'python_error' OR LOWER(e.module) LIKE '%python%' OR LOWER(COALESCE(e.endpoint, '')) LIKE '%chart%')";
        }

        $severity = strtolower(trim((string) ($filters['severity'] ?? '')));
        if ($severity !== '' && $severity !== 'all') {
            $where[] = 'LOWER(e.severity) = ?';
            $params[] = $severity;
        }

        $errorType = strtolower(trim((string) ($filters['errorType'] ?? '')));
        if ($errorType !== '' && $errorType !== 'all') {
            $where[] = 'LOWER(e.error_type) = ?';
            $params[] = $errorType;
        }

        $resStatus = strtolower(trim((string) ($filters['resolutionStatus'] ?? '')));
        if ($resStatus !== '' && $resStatus !== 'all') {
            $where[] = 'LOWER(e.resolution_status) = ?';
            $params[] = $resStatus;
        }

        $module = strtolower(trim((string) ($filters['module'] ?? '')));
        if ($module !== '' && $module !== 'all') {
            $where[] = 'LOWER(e.module) = ?';
            $params[] = $module;
        }

        if (! empty($filters['campusId']) && is_numeric($filters['campusId'])) {
            $where[] = 'e.campus_id = ?';
            $params[] = (int) $filters['campusId'];
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . strtolower($search) . '%';
            $where[] = "(LOWER(e.error_message) LIKE ? OR LOWER(COALESCE(e.endpoint, '')) LIKE ? OR LOWER(e.module) LIKE ? OR LOWER(COALESCE(e.correlation_id, '')) LIKE ? OR LOWER(COALESCE(e.user_name, '')) LIKE ?)";
            array_push($params, $like, $like, $like, $like, $like);
        }

        $bounds = $this->resolveDateBounds($filters['datePreset'] ?? null, $filters['dateFrom'] ?? null, $filters['dateTo'] ?? null);
        if ($bounds['from'] !== null) {
            $where[] = 'e.created_at >= ?';
            $params[] = $bounds['from'];
        }
        if ($bounds['to'] !== null) {
            $where[] = 'e.created_at <= ?';
            $params[] = $bounds['to'];
        }

        $whereSql = $where !== [] ? ('WHERE ' . implode(' AND ', $where)) : '';
        $sortDir = strtolower(trim((string) ($filters['sort'] ?? 'newest'))) === 'oldest' ? 'ASC' : 'DESC';
        $grouped = ! $forExport && filter_var($filters['grouped'] ?? true, FILTER_VALIDATE_BOOLEAN);

        $perPage = $forExport ? 5000 : max(5, min(100, (int) ($filters['perPage'] ?? 20)));
        $page = $forExport ? 1 : max(1, (int) ($filters['page'] ?? 1));
        $offset = ($page - 1) * $perPage;

        if ($grouped) {
            $countRow = $db->query("SELECT COUNT(DISTINCT e.fingerprint)::int AS cnt FROM system_error_logs e {$whereSql}", $params)->getRowArray();
            $total = (int) ($countRow['cnt'] ?? 0);

            $sql = "SELECT
                        MAX(e.id)::bigint AS id,
                        e.fingerprint,
                        MAX(e.error_type) AS error_type,
                        CASE MAX(
                            CASE LOWER(COALESCE(e.severity, 'low'))
                                WHEN 'critical' THEN 4
                                WHEN 'high' THEN 3
                                WHEN 'medium' THEN 2
                                WHEN 'low' THEN 1
                                ELSE 0
                            END
                        )
                            WHEN 4 THEN 'critical'
                            WHEN 3 THEN 'high'
                            WHEN 2 THEN 'medium'
                            ELSE 'low'
                        END AS severity,
                        MAX(e.error_message) AS error_message,
                        MAX(e.module) AS module,
                        MAX(e.endpoint) AS endpoint,
                        MAX(e.http_status) AS http_status,
                        COUNT(*)::int AS occurrences,
                        MIN(e.created_at) AS first_seen,
                        MAX(e.created_at) AS last_seen,
                        (ARRAY_AGG(e.resolution_status ORDER BY e.created_at DESC))[1] AS resolution_status
                    FROM system_error_logs e
                    {$whereSql}
                    GROUP BY e.fingerprint
                    ORDER BY last_seen {$sortDir}
                    LIMIT ? OFFSET ?";
            $rows = $db->query($sql, array_merge($params, [$perPage, $offset]))->getResultArray();
        } else {
            $countRow = $db->query("SELECT COUNT(*)::int AS cnt FROM system_error_logs e {$whereSql}", $params)->getRowArray();
            $total = (int) ($countRow['cnt'] ?? 0);

            $sql = "SELECT
                        e.id, e.fingerprint, e.error_type, e.severity, e.error_message,
                        e.module, e.endpoint, e.http_status, e.user_id, e.user_name, e.user_role,
                        e.campus_id, cmp.\"Campus\" AS campus_name, e.correlation_id,
                        e.resolution_status, e.created_at
                    FROM system_error_logs e
                    LEFT JOIN campuses cmp ON cmp.\"Campus_ID\" = e.campus_id
                    {$whereSql}
                    ORDER BY e.created_at {$sortDir}, e.id {$sortDir}
                    LIMIT ? OFFSET ?";
            $rows = $db->query($sql, array_merge($params, [$perPage, $offset]))->getResultArray();
        }

        return [
            'rows'       => $rows,
            'total'      => $total,
            'page'       => $page,
            'perPage'    => $perPage,
            'totalPages' => max(1, (int) ceil($total / $perPage)),
            'grouped'    => $grouped,
        ];
    }

    /**
     * Get detailed sanitized error record, matching fingerprint occurrences, and resolution history.
     *
     * @return array<string, mixed>|null
     */
    public function getErrorDetail(int $errorId): ?array
    {
        $this->ensureSchema();
        $db = Database::connect();

        $error = $db->query(
            'SELECT e.*, cmp."Campus" AS campus_name
             FROM system_error_logs e
             LEFT JOIN campuses cmp ON cmp."Campus_ID" = e.campus_id
             WHERE e.id = ?',
            [$errorId]
        )->getRowArray();

        if (! is_array($error)) {
            return null;
        }

        $fingerprint = (string) ($error['fingerprint'] ?? '');
        $occurrences = $db->query(
            'SELECT id, endpoint, http_status, user_name, user_role, correlation_id, resolution_status, created_at
             FROM system_error_logs
             WHERE fingerprint = ?
             ORDER BY created_at DESC
             LIMIT 25',
            [$fingerprint]
        )->getResultArray();

        $notes = $db->query(
            'SELECT id, error_id, previous_status, new_status, note, updated_by_user_id, updated_by_name, created_at
             FROM system_error_resolution_notes
             WHERE error_id = ? OR fingerprint = ?
             ORDER BY created_at DESC
             LIMIT 50',
            [$errorId, $fingerprint]
        )->getResultArray();

        return [
            'error'       => $error,
            'occurrences' => $occurrences,
            'notes'       => $notes,
        ];
    }

    /**
     * Update resolution status and append immutable resolution history note.
     *
     * @param array<string, mixed> $developerUser
     */
    public function updateErrorResolution(int $errorId, string $newStatus, string $note, array $developerUser, bool $applyToGroup = true): bool
    {
        $this->ensureSchema();
        $allowed = ['unresolved', 'investigating', 'resolved'];
        $status = strtolower(trim($newStatus));
        if (! in_array($status, $allowed, true)) {
            return false;
        }

        $db = Database::connect();
        $error = $db->table('system_error_logs')->where('id', $errorId)->get()->getRowArray();
        if (! is_array($error)) {
            return false;
        }

        $prevStatus = (string) ($error['resolution_status'] ?? 'unresolved');
        $fingerprint = (string) ($error['fingerprint'] ?? '');

        $db->transBegin();
        try {
            if ($applyToGroup && $fingerprint !== '') {
                $db->table('system_error_logs')
                    ->where('fingerprint', $fingerprint)
                    ->update(['resolution_status' => $status]);
            } else {
                $db->table('system_error_logs')
                    ->where('id', $errorId)
                    ->update(['resolution_status' => $status]);
            }

            $db->table('system_error_resolution_notes')->insert([
                'error_id'           => $errorId,
                'fingerprint'        => $fingerprint,
                'previous_status'    => $prevStatus,
                'new_status'         => $status,
                'note'               => self::sanitizeString(trim($note), 2000),
                'updated_by_user_id' => (int) ($developerUser['id'] ?? $developerUser['ID'] ?? 0),
                'updated_by_name'    => (string) ($developerUser['name'] ?? $developerUser['email'] ?? 'Developer'),
            ]);

            if ($db->transStatus() === false) {
                $db->transRollback();
                return false;
            }
            $db->transCommit();
            return true;
        } catch (\Throwable) {
            $db->transRollback();
            return false;
        }
    }

    /**
     * Format rows as safe CSV (neutralizes spreadsheet formula injection).
     *
     * @param array<int, string> $headers
     * @param array<int, array<int, mixed>> $rows
     */
    public static function buildSafeCsv(array $headers, array $rows): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, $headers);
        foreach ($rows as $row) {
            $safeRow = array_map(
                static fn ($cell): string => ExportSanitizer::neutralizeFormula($cell),
                $row
            );
            fputcsv($stream, $safeRow);
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }
}
