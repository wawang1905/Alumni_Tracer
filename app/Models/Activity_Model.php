<?php

namespace App\Models;

use CodeIgniter\Model;

class Activity_Model extends Model
{
    protected $DBGroup = 'default';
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
        'description',
        'affected_record_id',
        'status',
        'details',
        'ip_address',
        'user_agent',
        'correlation_id',
    ];

    public function logActivity(?array $user, string $action, string $category = 'general', ?array $details = null, string $userType = 'staff', string $ipAddress = '', string $userAgent = ''): bool
    {
        $details = \App\Services\SystemMonitoringService::sanitizeData($details ?? []);
        if (! is_array($details)) {
            $details = [];
        }

        $activityDateTime = date('Y-m-d H:i:s');
        $details['activity_date'] = (string) ($details['activity_date'] ?? date('Y-m-d'));
        $details['activity_time'] = (string) ($details['activity_time'] ?? date('H:i:s'));
        $details['activity_datetime'] = (string) ($details['activity_datetime'] ?? $activityDateTime);

        $userName = trim((string) (($user['name'] ?? '') ?: (($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''))));
        if ($userName === '' && ! empty($details['head_admin_name'])) {
            $userName = (string) $details['head_admin_name'];
        }
        $userRole = strtolower(trim((string) ($user['role'] ?? $userType)));
        $userId = (int) ($user['id'] ?? $user['ID'] ?? ($details['head_admin_user_id'] ?? 0));
        $campusId = isset($details['campus_id']) && is_numeric($details['campus_id'])
            ? (int) $details['campus_id']
            : (! empty($user['campus_id']) ? (int) $user['campus_id'] : null);
        $collegeId = isset($details['college_id']) && is_numeric($details['college_id'])
            ? (int) $details['college_id']
            : (! empty($user['college_id']) ? (int) $user['college_id'] : null);
        $departmentId = isset($details['department_id']) && is_numeric($details['department_id'])
            ? (int) $details['department_id']
            : (! empty($user['department_id']) ? (int) $user['department_id'] : null);

        $status = strtolower(trim((string) ($details['status'] ?? $details['result'] ?? 'success')));
        if (str_contains($status, 'fail')) {
            $status = 'failed';
        } elseif (str_contains($status, 'block')) {
            $status = 'blocked';
        } elseif (str_contains($status, 'warn') || str_contains($status, 'cancel')) {
            $status = 'warning';
        } elseif (! in_array($status, ['success', 'failed', 'blocked', 'warning'], true)) {
            $status = 'success';
        }

        $module = strtolower(trim((string) ($details['module'] ?? $category)));
        $affectedRecordId = isset($details['affected_record_id'])
            ? (string) $details['affected_record_id']
            : (isset($details['record_id']) ? (string) $details['record_id'] : null);

        $details['user_name'] = $userName;
        $details['user_first_name'] = (string) ($user['first_name'] ?? '');
        $details['user_last_name'] = (string) ($user['last_name'] ?? '');
        $details['user_email'] = (string) ($user['email'] ?? '');
        $details['user_role'] = $userRole;

        (new \App\Services\SystemMonitoringService())->ensureSchema();

        $data = [
            'user_id'            => $userId,
            'user_type'          => $userType,
            'user_name'          => $userName !== '' ? $userName : 'System',
            'user_role'          => $userRole !== '' ? $userRole : $userType,
            'campus_id'          => ($campusId !== null && $campusId > 0) ? $campusId : null,
            'college_id'         => ($collegeId !== null && $collegeId > 0) ? $collegeId : null,
            'department_id'      => ($departmentId !== null && $departmentId > 0) ? $departmentId : null,
            'action'             => $action,
            'category'           => $category,
            'module'             => $module !== '' ? $module : 'general',
            'description'        => $this->generateDescription($action, $details),
            'affected_record_id' => $affectedRecordId,
            'status'             => $status,
            'details'            => json_encode($details),
            'ip_address'         => $ipAddress,
            'user_agent'         => $userAgent,
            'correlation_id'     => \App\Services\SystemMonitoringService::getCorrelationId(),
        ];

        return $this->insert($data) !== false;
    }

    public function getRecentActivities(int $limit = 10, int $offset = 0, array $filters = []): array
    {
        $builder = $this->builder();
        $builder->select('*');
        $this->applyFilters($builder, $filters);
        $builder->orderBy('created_at', 'DESC');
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
            $builder->where('DATE(created_at) >=', $cleanStart);
        }

        $cleanEnd = $this->normalizeIsoDate($endDate);
        if ($cleanEnd !== null) {
            $builder->where('DATE(created_at) <=', $cleanEnd);
        }

        return $builder
            ->orderBy('created_at', 'DESC')
            ->get()
            ->getResultArray();
    }

    public function getActivityStats(): array
    {
        $stats = [];

        $stats['total'] = $this->builder()->countAllResults();

        $stats['by_category'] = $this->builder()
            ->select('category, COUNT(*) as count')
            ->groupBy('category')
            ->get()
            ->getResultArray();

        $date7DaysAgo = date('Y-m-d', strtotime('-7 days'));
        $stats['last_7_days'] = $this->builder()
            ->where('DATE(created_at) >=', $date7DaysAgo)
            ->countAllResults();

        $today = date('Y-m-d');
        $stats['today'] = $this->builder()
            ->where('DATE(created_at)', $today)
            ->countAllResults();

        $stats['by_user_type'] = $this->builder()
            ->select('user_type, COUNT(*) as count')
            ->groupBy('user_type')
            ->get()
            ->getResultArray();

        return $stats;
    }

    public function deleteOldActivities(int $days = 90): bool
    {
        $cutoffDate = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        return $this->builder()->where('created_at <', $cutoffDate)->delete();
    }

    public function getActivity(int $id): ?array
    {
        $activity = $this->find($id);
        return is_array($activity) ? $activity : null;
    }

    public function deleteActivity(int $id): bool
    {
        return $this->delete($id);
    }

    public function exportToCsv(array $filters = []): array
    {
        $builder = $this->builder();
        $builder->select('*');

        $dateFrom = $this->normalizeIsoDate($filters['date_from'] ?? null);
        if ($dateFrom !== null) {
            $builder->where('DATE(created_at) >=', $dateFrom);
        }

        $dateTo = $this->normalizeIsoDate($filters['date_to'] ?? null);
        if ($dateTo !== null) {
            $builder->where('DATE(created_at) <=', $dateTo);
        }

        return $builder
            ->orderBy('created_at', 'DESC')
            ->get()
            ->getResultArray();
    }

    /**
     * Convenience helper for controllers to record a structured, human-readable activity log
     * safely without ever interrupting the primary request.
     *
     * @param array<string, mixed> $extra
     */
    public static function record(
        string $action,
        string $module,
        string $description,
        array $extra = [],
        ?\CodeIgniter\HTTP\IncomingRequest $request = null
    ): void {
        try {
            $authUser = session()->has('auth_user') ? session('auth_user') : null;
            $user = is_array($authUser) ? $authUser : ($extra['user'] ?? ['id' => 0, 'name' => 'System', 'role' => 'system']);
            unset($extra['user']);

            $role = strtolower(trim((string) ($user['role'] ?? 'staff')));
            $userType = $role === 'alumni' ? 'alumni' : ($role === 'coordinator' ? 'coordinator' : ($role === 'developer' ? 'developer' : 'staff'));

            $details = array_merge($extra, [
                'module'      => strtolower(trim($module)),
                'description' => $description,
            ]);

            $ip = $request ? $request->getIPAddress() : '';
            $ua = $request ? (string) $request->getUserAgent() : '';

            (new self())->logActivity($user, $action, strtolower(trim($module)), $details, $userType, $ip, $ua);
        } catch (\Throwable) {
            // Never disrupt user-facing operations if logging fails
        }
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
        if (! empty($filters['category']) && $filters['category'] !== 'all') {
            $builder->where('category', trim((string) $filters['category']));
        }

        if (! empty($filters['user_type']) && $filters['user_type'] !== 'all') {
            $builder->where('user_type', trim((string) $filters['user_type']));
        }

        $dateFrom = $this->normalizeIsoDate($filters['date_from'] ?? null);
        if ($dateFrom !== null) {
            $builder->where('DATE(created_at) >=', $dateFrom);
        }

        $dateTo = $this->normalizeIsoDate($filters['date_to'] ?? null);
        if ($dateTo !== null) {
            $builder->where('DATE(created_at) <=', $dateTo);
        }

        if (! empty($filters['search'])) {
            $search = mb_substr(trim((string) $filters['search']), 0, 100);
            if ($search !== '') {
                $builder->groupStart()
                    ->like('action', $search)
                    ->orLike('description', $search)
                    ->orLike('details', $search)
                    ->groupEnd();
            }
        }
    }
}
