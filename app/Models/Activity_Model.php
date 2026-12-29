<?php

namespace App\Models;

use App\Services\SystemMonitoringService;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\Model;
use Config\Services;

class Activity_Model extends Model
{
    protected $table = 'activities';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $allowedFields = [
        'user_id',
        'user_type',
        'user_name',
        'user_role',
        'campus_id',
        'college_id',
        'department_id',
        'action',
        'category',
        'module',
        'event_type',
        'http_method',
        'route',
        'page',
        'description',
        'affected_record_id',
        'status',
        'details',
        'ip_address',
        'user_agent',
        'correlation_id',
        'created_date',
        'created_time',
    ];

    /**
     * Module alias normalization map so logs remain consistent across controllers.
     *
     * @var array<string, string>
     */
    private const MODULE_ALIASES = [
        'auth'          => 'authentication',
        'login'         => 'authentication',
        'event'         => 'events',
        'survey'        => 'surveys',
        'payment'       => 'payments',
        'report'        => 'reports',
        'batch'         => 'batches',
        'college'       => 'colleges',
        'department'    => 'departments',
        'coordinator'   => 'coordinators',
        'campus'            => 'campuses',
        'backup'            => 'backups',
        'system_backup'     => 'backups',
        'digital_alumni_id' => 'digital_id',
        'user_management'   => 'users',
        'announcement'      => 'news',
        'announcements'     => 'news',
    ];

    /** @var array<string, bool> */
    private static array $extendedColsCache = [];

    /**
     * Check once per DB connection/schema whether the extended audit columns exist,
     * allowing graceful operation both before and after running the migration.
     */
    public static function hasExtendedAuditColumns(?\CodeIgniter\Database\BaseConnection $db = null): bool
    {
        $conn = $db ?? \Config\Database::connect();
        $schemaKey = (string) ($conn->getDatabase() . '|' . ($conn->schema ?? 'public'));
        if (array_key_exists($schemaKey, self::$extendedColsCache)) {
            return self::$extendedColsCache[$schemaKey];
        }

        try {
            $exists = $conn->fieldExists('event_type', 'activities');
        } catch (\Throwable) {
            $exists = false;
        }

        self::$extendedColsCache[$schemaKey] = $exists;

        return $exists;
    }

    public static function resetSchemaCache(): void
    {
        self::$extendedColsCache = [];
    }

    public function logActivity(
        ?array $user,
        string $action,
        string $category = 'general',
        ?array $details = null,
        string $userType = 'staff',
        string $ipAddress = '',
        string $userAgent = ''
    ): bool {
        $details = SystemMonitoringService::sanitizeData($details ?? []);
        if (! is_array($details)) {
            $details = [];
        }

        $activityDate = (string) ($details['activity_date'] ?? date('Y-m-d'));
        $activityTime = (string) ($details['activity_time'] ?? date('H:i:s'));
        $activityDateTime = (string) ($details['activity_datetime'] ?? ($activityDate . ' ' . $activityTime));
        $details['activity_date'] = $activityDate;
        $details['activity_time'] = $activityTime;
        $details['activity_datetime'] = $activityDateTime;

        // Auto-populate request context when omitted by callers
        $httpMethod = strtoupper(trim((string) ($details['http_method'] ?? '')));
        $route = trim((string) ($details['route'] ?? ''));
        $page = trim((string) ($details['page'] ?? ''));

        if ($ipAddress === '' || $userAgent === '' || $httpMethod === '' || $route === '') {
            $reqContext = self::extractCurrentRequestContext();
            if ($ipAddress === '') {
                $ipAddress = $reqContext['ip_address'];
            }
            if ($userAgent === '') {
                $userAgent = $reqContext['user_agent'];
            }
            if ($httpMethod === '') {
                $httpMethod = $reqContext['http_method'];
            }
            if ($route === '') {
                $route = $reqContext['route'];
            }
        }

        $route = SystemMonitoringService::sanitizeString($route, 300);
        $userAgent = SystemMonitoringService::sanitizeString($userAgent, 500);
        $ipAddress = mb_substr(trim($ipAddress), 0, 45);
        $httpMethod = mb_substr($httpMethod, 0, 16);

        $userName = trim((string) (($user['name'] ?? '') ?: (($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''))));
        if ($userName === '' && ! empty($details['head_admin_name'])) {
            $userName = (string) $details['head_admin_name'];
        }
        if ($userName === '' && ! empty($user['email'])) {
            $userName = (string) $user['email'];
        }

        $rawRole = strtolower(trim((string) ($user['role'] ?? $userType)));
        $userRole = self::normalizeAuditRole($rawRole !== '' ? $rawRole : $userType);
        $normalizedUserType = self::normalizeActivityUserType($userType !== '' ? $userType : $userRole);
        $userId = (int) ($user['id'] ?? $user['ID'] ?? ($details['head_admin_user_id'] ?? 0));

        $campusId = $this->resolveNumericScope($details, $user, 'campus_id', 'campus');
        $collegeId = $this->resolveNumericScope($details, $user, 'college_id', 'college');
        $departmentId = $this->resolveNumericScope($details, $user, 'department_id', 'department');

        $status = strtolower(trim((string) ($details['status'] ?? $details['result'] ?? 'success')));
        if (str_contains($status, 'fail') || str_contains($status, 'error')) {
            $status = 'failed';
        } elseif (str_contains($status, 'block') || str_contains($status, 'deni') || str_contains($status, 'forbid') || str_contains($status, 'unauth')) {
            $status = 'blocked';
        } elseif (str_contains($status, 'warn') || str_contains($status, 'cancel')) {
            $status = 'warning';
        } elseif (! in_array($status, ['success', 'failed', 'blocked', 'warning'], true)) {
            $status = 'success';
        }

        $rawModule = strtolower(trim((string) ($details['module'] ?? $category)));
        $module = self::normalizeModuleName($rawModule !== '' ? $rawModule : 'general');
        $normalizedCategory = self::normalizeModuleName(strtolower(trim($category)) ?: $module);

        $eventType = self::resolveEventType(
            (string) ($details['event_type'] ?? ''),
            $module,
            $action,
            $status,
            $userRole
        );

        $affectedRecordId = isset($details['affected_record_id'])
            ? (string) $details['affected_record_id']
            : (isset($details['record_id']) ? (string) $details['record_id'] : null);

        $details['user_name'] = $userName !== '' ? $userName : ($userRole === 'guest' ? 'Guest' : 'System');
        $details['user_first_name'] = (string) ($user['first_name'] ?? '');
        $details['user_last_name'] = (string) ($user['last_name'] ?? '');
        $details['user_email'] = (string) ($user['email'] ?? ($details['email'] ?? ''));
        $details['user_role'] = $userRole;
        $details['module'] = $module;
        $details['event_type'] = $eventType;
        if ($httpMethod !== '') {
            $details['http_method'] = $httpMethod;
        }
        if ($route !== '') {
            $details['route'] = $route;
        }
        if ($page !== '') {
            $details['page'] = $page;
        }

        // Capture a non-sensitive session fingerprint (never raw session ID)
        try {
            if (session_status() === PHP_SESSION_ACTIVE && session_id() !== '') {
                $details['session_fingerprint'] = substr(hash('sha256', session_id()), 0, 16);
            }
        } catch (\Throwable) {
            // Non-blocking
        }

        $sanitizedAction = SystemMonitoringService::sanitizeString(trim($action), 250);
        $sanitizedDescription = SystemMonitoringService::sanitizeString($this->generateDescription($sanitizedAction, $details), 1000);

        $data = [
            'user_id'            => $userId,
            'user_type'          => $normalizedUserType,
            'user_name'          => $details['user_name'],
            'user_role'          => $userRole,
            'campus_id'          => $campusId,
            'college_id'         => $collegeId,
            'department_id'      => $departmentId,
            'action'             => $sanitizedAction,
            'category'           => $normalizedCategory,
            'module'             => $module,
            'description'        => $sanitizedDescription,
            'affected_record_id' => $affectedRecordId,
            'status'             => $status,
            'details'            => json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'ip_address'         => $ipAddress,
            'user_agent'         => $userAgent,
            'correlation_id'     => SystemMonitoringService::getCorrelationId(),
            'created_date'       => $activityDate,
            'created_time'       => $activityTime,
        ];

        if (self::hasExtendedAuditColumns($this->db)) {
            $data['event_type'] = $eventType;
            $data['http_method'] = $httpMethod !== '' ? $httpMethod : null;
            $data['route'] = $route !== '' ? $route : null;
            $data['page'] = $page !== '' ? $page : null;
        }

        try {
            return $this->insert($data) !== false;
        } catch (\Throwable $e) {
            // Backward-compatibility: if an unmigrated PostgreSQL ENUM rejects 'guest' or 'system',
            // fall back cleanly to 'staff' user_type while preserving exact user_role & event_type.
            if (
                in_array($data['user_type'], ['guest', 'system'], true)
                && stripos($e->getMessage(), 'activity_user_type') !== false
            ) {
                try {
                    $data['user_type'] = 'staff';
                    return $this->insert($data) !== false;
                } catch (\Throwable $retryErr) {
                    log_message('error', 'Activity_Model::logActivity retry failed: {msg}', ['msg' => $retryErr->getMessage()]);
                    return false;
                }
            }

            log_message('error', 'Activity_Model::logActivity insert failed: {msg}', ['msg' => $e->getMessage()]);
            return false;
        }
    }

    public function getRecentActivities(int $limit = 10, int $offset = 0, array $filters = []): array
    {
        $builder = $this->builder();
        $builder->select('*');
        $this->applyFilters($builder, $filters);
        $builder->orderBy('created_at', 'DESC');
        $builder->orderBy('id', 'DESC');
        $builder->limit($limit, $offset);

        return $builder->get()->getResultArray();
    }

    public function getTotalCount(array $filters = []): int
    {
        $builder = $this->builder();
        $this->applyFilters($builder, $filters);

        return $builder->countAllResults();
    }

    public function getActivitiesByDateRange(string $startDate, string $endDate): array
    {
        $builder = $this->builder();

        $cleanStart = $this->normalizeIsoDate($startDate);
        if ($cleanStart !== null) {
            $builder->where('created_at >=', $cleanStart . ' 00:00:00');
        }

        $cleanEnd = $this->normalizeIsoDate($endDate);
        if ($cleanEnd !== null) {
            $builder->where('created_at <=', $cleanEnd . ' 23:59:59');
        }

        return $builder
            ->orderBy('created_at', 'DESC')
            ->get()
            ->getResultArray();
    }

    public function getActivityStats(array $filters = []): array
    {
        $stats = [];

        $totalBuilder = $this->builder();
        $this->applyFilters($totalBuilder, $filters);
        $stats['total'] = $totalBuilder->countAllResults();

        $catBuilder = $this->builder()->select('category, COUNT(*) as count');
        $this->applyFilters($catBuilder, $filters);
        $stats['by_category'] = $catBuilder->groupBy('category')->get()->getResultArray();

        $date7DaysAgo = date('Y-m-d 00:00:00', strtotime('-7 days'));
        $weekBuilder = $this->builder()->where('created_at >=', $date7DaysAgo);
        $this->applyFilters($weekBuilder, $filters);
        $stats['last_7_days'] = $weekBuilder->countAllResults();

        $todayStart = date('Y-m-d 00:00:00');
        $tomorrowStart = date('Y-m-d 00:00:00', strtotime('+1 day'));
        $todayBuilder = $this->builder()
            ->where('created_at >=', $todayStart)
            ->where('created_at <', $tomorrowStart);
        $this->applyFilters($todayBuilder, $filters);
        $stats['today'] = $todayBuilder->countAllResults();

        $typeBuilder = $this->builder()->select('user_type, COUNT(*) as count');
        $this->applyFilters($typeBuilder, $filters);
        $stats['by_user_type'] = $typeBuilder->groupBy('user_type')->get()->getResultArray();

        return $stats;
    }

    /**
     * Audit logs are append-only and immutable; destructive purges are disabled.
     */
    public function deleteOldActivities(int $days = 90): bool
    {
        log_message('warning', 'Blocked attempt to purge historical activities older than {days} days (audit logs are immutable).', ['days' => $days]);
        return false;
    }

    public function getActivity(int $id): ?array
    {
        $activity = $this->find($id);
        return is_array($activity) ? $activity : null;
    }

    /**
     * Audit logs are append-only and immutable; single-row deletions are disabled.
     */
    public function deleteActivity(int $id): bool
    {
        log_message('warning', 'Blocked attempt to delete activity #{id} (audit logs are immutable).', ['id' => $id]);
        return false;
    }

    public function exportToCsv(array $filters = []): array
    {
        $builder = $this->builder();
        $builder->select('*');
        $this->applyFilters($builder, $filters);

        return $builder
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getResultArray();
    }

    /**
     * Convenience helper for controllers, filters, services, and CLI commands to record
     * a structured, human-readable activity log safely without interrupting the primary request.
     *
     * @param array<string, mixed> $extra
     */
    public static function record(
        string $action,
        string $module,
        string $description,
        array $extra = [],
        ?RequestInterface $request = null
    ): void {
        try {
            $authUser = null;
            try {
                $authUser = session()->has('auth_user') ? session('auth_user') : null;
            } catch (\Throwable) {
                $authUser = null;
            }

            if (isset($extra['user']) && is_array($extra['user'])) {
                $user = $extra['user'];
            } elseif (is_array($authUser)) {
                $user = $authUser;
            } else {
                $user = ['id' => 0, 'name' => 'System', 'role' => 'system'];
            }
            unset($extra['user']);

            $role = self::normalizeAuditRole((string) ($user['role'] ?? 'staff'));
            $userType = self::normalizeActivityUserType($role);

            $details = array_merge($extra, [
                'module'      => self::normalizeModuleName($module),
                'description' => $description,
            ]);

            $ip = '';
            $ua = '';
            if ($request instanceof IncomingRequest) {
                $ip = $request->getIPAddress();
                $ua = (string) $request->getUserAgent();
                if (empty($details['http_method'])) {
                    $details['http_method'] = strtoupper($request->getMethod());
                }
                if (empty($details['route'])) {
                    $details['route'] = '/' . ltrim($request->getUri()->getPath(), '/');
                }
            } elseif ($request !== null) {
                $ip = $request->getIPAddress();
                if (empty($details['http_method'])) {
                    $details['http_method'] = strtoupper($request->getMethod());
                }
                if (empty($details['route'])) {
                    $details['route'] = '/' . ltrim($request->getUri()->getPath(), '/');
                }
            }

            (new self())->logActivity($user, $action, self::normalizeModuleName($module), $details, $userType, $ip, $ua);
        } catch (\Throwable $e) {
            log_message('error', 'Activity_Model::record failed: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    /**
     * Convenience helper for security / authorization violations (401, 403, BOLA/IDOR denials, lockouts).
     *
     * @param array<string, mixed> $extra
     */
    public static function recordSecurity(
        string $action,
        string $module,
        string $description,
        array $extra = [],
        ?RequestInterface $request = null
    ): void {
        $payload = array_merge([
            'event_type' => 'security',
            'status'     => 'blocked',
        ], $extra);

        if (! isset($payload['user'])) {
            $authUser = null;
            try {
                $authUser = session()->has('auth_user') ? session('auth_user') : null;
            } catch (\Throwable) {
                $authUser = null;
            }
            if (! is_array($authUser)) {
                $payload['user'] = ['id' => 0, 'name' => 'Guest', 'role' => 'guest'];
            }
        }

        self::record($action, $module, $description, $payload, $request);
    }

    /**
     * Compute a concise, sanitized `before` / `after` field diff for UPDATE audit entries.
     *
     * @param array<string, mixed> $beforeRow
     * @param array<string, mixed> $afterRow
     * @param list<string> $trackedFields
     * @return array{before: array<string, mixed>, after: array<string, mixed>, changed_fields: list<string>}
     */
    public static function buildDiff(array $beforeRow, array $afterRow, array $trackedFields): array
    {
        $before = [];
        $after = [];
        $changed = [];

        foreach ($trackedFields as $field) {
            $oldVal = $beforeRow[$field] ?? null;
            $newVal = $afterRow[$field] ?? null;

            $normOld = is_bool($oldVal) ? ($oldVal ? 'true' : 'false') : trim((string) ($oldVal ?? ''));
            $normNew = is_bool($newVal) ? ($newVal ? 'true' : 'false') : trim((string) ($newVal ?? ''));

            if ($normOld !== $normNew) {
                $before[$field] = SystemMonitoringService::sanitizeData($oldVal);
                $after[$field] = SystemMonitoringService::sanitizeData($newVal);
                $changed[] = $field;
            }
        }

        return [
            'before'         => $before,
            'after'          => $after,
            'changed_fields' => $changed,
        ];
    }

    public static function normalizeModuleName(string $raw): string
    {
        $clean = strtolower(trim($raw));
        if ($clean === '') {
            return 'general';
        }

        return self::MODULE_ALIASES[$clean] ?? $clean;
    }

    public static function normalizeAuditRole(string $rawRole): string
    {
        $r = strtolower(trim($rawRole));
        if ($r === '') {
            return 'system';
        }

        return match ($r) {
            'head admin', 'head_admin', 'admin', 'staff', 'department staff' => 'head_admin',
            'college_coordinator', 'coordinator'                              => 'coordinator',
            'system_admin', 'developer'                                       => 'developer',
            'alumni'                                                          => 'alumni',
            'guest', 'anonymous'                                              => 'guest',
            'system', 'cli'                                                   => 'system',
            default                                                           => $r,
        };
    }

    public static function normalizeActivityUserType(string $rawType): string
    {
        $t = strtolower(trim($rawType));

        return match ($t) {
            'alumni'                                                          => 'alumni',
            'coordinator', 'college_coordinator'                              => 'coordinator',
            'developer', 'system_admin'                                       => 'developer',
            'admin'                                                           => 'admin',
            'guest', 'anonymous'                                              => 'guest',
            'system', 'cli'                                                   => 'system',
            default                                                           => 'staff',
        };
    }

    private static function resolveEventType(
        string $explicitType,
        string $module,
        string $action,
        string $status,
        string $userRole
    ): string {
        $clean = strtolower(trim($explicitType));
        if (in_array($clean, ['auth', 'navigation', 'action', 'security', 'system'], true)) {
            return $clean;
        }

        $actionLower = strtolower($action);
        if (
            $status === 'blocked'
            || in_array($module, ['security', 'high_risk_deletion'], true)
            || str_contains($actionLower, 'unauthorized')
            || str_contains($actionLower, 'forbidden')
            || str_contains($actionLower, 'blocked')
        ) {
            return 'security';
        }

        if ($module === 'navigation' || str_starts_with($actionLower, 'accessed ') || str_starts_with($actionLower, 'visited ')) {
            return 'navigation';
        }

        if ($module === 'authentication') {
            return 'auth';
        }

        if ($userRole === 'system' || in_array($module, ['system', 'inactivity'], true)) {
            return 'system';
        }

        return 'action';
    }

    /**
     * @param array<string, mixed> $details
     * @param array<string, mixed>|null $user
     */
    private function resolveNumericScope(array $details, ?array $user, string $idKey, string $fallbackKey): ?int
    {
        if (isset($details[$idKey]) && is_numeric($details[$idKey]) && (int) $details[$idKey] > 0) {
            return (int) $details[$idKey];
        }
        if (is_array($user)) {
            if (isset($user[$idKey]) && is_numeric($user[$idKey]) && (int) $user[$idKey] > 0) {
                return (int) $user[$idKey];
            }
            if (isset($user[$fallbackKey]) && is_numeric($user[$fallbackKey]) && (int) $user[$fallbackKey] > 0) {
                return (int) $user[$fallbackKey];
            }
        }

        return null;
    }

    /**
     * @return array{ip_address: string, user_agent: string, http_method: string, route: string}
     */
    private static function extractCurrentRequestContext(): array
    {
        try {
            if (is_cli()) {
                return [
                    'ip_address'  => '127.0.0.1',
                    'user_agent'  => 'CLI',
                    'http_method' => 'CLI',
                    'route'       => 'cli',
                ];
            }

            $req = Services::request();
            if ($req instanceof IncomingRequest) {
                return [
                    'ip_address'  => $req->getIPAddress(),
                    'user_agent'  => (string) $req->getUserAgent(),
                    'http_method' => strtoupper($req->getMethod()),
                    'route'       => '/' . ltrim($req->getUri()->getPath(), '/'),
                ];
            }
        } catch (\Throwable) {
            // Non-blocking
        }

        return [
            'ip_address'  => '',
            'user_agent'  => '',
            'http_method' => '',
            'route'       => '',
        ];
    }

    private function generateDescription(string $action, array $details): string
    {
        if (! empty($details['description']) && is_string($details['description'])) {
            return trim($details['description']);
        }

        if (! empty($details['name'])) {
            return $action . ': ' . $details['name'];
        }

        if (! empty($details['email'])) {
            return $action . ': ' . $details['email'];
        }

        return $action;
    }

    private function normalizeIsoDate(mixed $input): ?string
    {
        $raw = trim((string) ($input ?? ''));
        if ($raw === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return null;
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        return ($dt !== false && $dt->format('Y-m-d') === $raw) ? $raw : null;
    }

    private function applyFilters($builder, array $filters): void
    {
        if (! empty($filters['deny_all'])) {
            $builder->where('1 = 0', null, false);
            return;
        }

        // Non-developer scoped widgets must never expose Developer-only security or system-wide logs
        if (! empty($filters['exclude_security_and_dev'])) {
            $builder->where("LOWER(COALESCE(user_role, user_type::text, '')) <> 'developer'", null, false);
            if (self::hasExtendedAuditColumns($this->db)) {
                $builder->where("LOWER(COALESCE(event_type, 'action')) NOT IN ('security', 'navigation')", null, false);
            } else {
                $builder->where("LOWER(COALESCE(details->>'event_type', 'action')) NOT IN ('security', 'navigation')", null, false);
            }
        }

        if (isset($filters['scope_campus_id']) || isset($filters['scope_college_id']) || isset($filters['scope_emails'])) {
            $scopeCampusId = (int) ($filters['scope_campus_id'] ?? 0);
            $scopeCollegeId = (int) ($filters['scope_college_id'] ?? 0);
            $scopeEmails = is_array($filters['scope_emails'] ?? null) ? array_values(array_filter($filters['scope_emails'])) : [];

            $builder->groupStart();
            $hasCondition = false;

            if ($scopeCollegeId > 0 && $scopeCampusId > 0) {
                $builder->groupStart()
                    ->where('campus_id', $scopeCampusId)
                    ->where('college_id', $scopeCollegeId)
                    ->groupEnd();
                $hasCondition = true;
            } elseif ($scopeCampusId > 0) {
                $builder->where('campus_id', $scopeCampusId);
                $hasCondition = true;
            }

            if ($scopeEmails !== []) {
                $emailExpr = "LOWER(TRIM(COALESCE(details::jsonb->>'user_email', details::jsonb->>'email', '')))";
                $quotedEmails = array_map(
                    fn ($emailVal): string => $this->db->escape(strtolower(trim((string) $emailVal))),
                    $scopeEmails
                );
                $inCondition = $emailExpr . ' IN (' . implode(', ', $quotedEmails) . ')';
                if ($hasCondition) {
                    $builder->orWhere($inCondition, null, false);
                } else {
                    $builder->where($inCondition, null, false);
                }
                $hasCondition = true;
            }

            if (! $hasCondition) {
                $builder->where('1 = 0', null, false);
            }
            $builder->groupEnd();
        }

        if (! empty($filters['category']) && $filters['category'] !== 'all') {
            $cat = self::normalizeModuleName(trim((string) $filters['category']));
            if ($cat === 'authentication') {
                $builder->whereIn('category', ['auth', 'authentication']);
            } else {
                $builder->where('category', $cat);
            }
        }

        if (! empty($filters['user_type']) && $filters['user_type'] !== 'all') {
            $builder->where('user_type', trim((string) $filters['user_type']));
        }

        $dateFrom = $this->normalizeIsoDate($filters['date_from'] ?? null);
        if ($dateFrom !== null) {
            $builder->where('created_at >=', $dateFrom . ' 00:00:00');
        }

        $dateTo = $this->normalizeIsoDate($filters['date_to'] ?? null);
        if ($dateTo !== null) {
            $builder->where('created_at <=', $dateTo . ' 23:59:59');
        }

        if (! empty($filters['search'])) {
            $search = mb_substr(trim((string) $filters['search']), 0, 100);
            if ($search !== '') {
                $builder->groupStart()
                    ->like('action', $search)
                    ->orLike('description', $search)
                    ->orLike('user_name', $search)
                    ->orLike('CAST(details AS TEXT)', $search, 'both', null, true)
                    ->groupEnd();
            }
        }
    }
}
