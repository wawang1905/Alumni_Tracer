<?php

namespace App\Controllers;

use App\Models\Activity_Model;
use CodeIgniter\HTTP\ResponseInterface;
use DateTime;

class Activity extends BaseController
{
    private Activity_Model $activityModel;

    public function __construct()
    {
        $this->activityModel = new Activity_Model();
    }

    public function getRecent(): ResponseInterface
    {
        $scopeCheck = $this->resolveAdminScopeFilters();
        if ($scopeCheck['error'] !== null) {
            return $scopeCheck['error'];
        }

        $limit = (int) ($this->request->getGet('limit') ?? 10);
        $limit = max(1, min($limit, 50));

        $filters = array_merge($scopeCheck['filters'], [
            'category'  => $this->request->getGet('category'),
            'user_type' => $this->request->getGet('user_type'),
            'search'    => $this->request->getGet('search'),
        ]);

        $activities = $this->activityModel->getRecentActivities($limit, 0, $filters);

        return $this->response->setJSON([
            'success'    => true,
            'activities' => array_map(fn (array $activity): array => $this->formatActivity($activity), $activities),
        ]);
    }

    public function getStats(): ResponseInterface
    {
        $scopeCheck = $this->resolveAdminScopeFilters();
        if ($scopeCheck['error'] !== null) {
            return $scopeCheck['error'];
        }

        return $this->response->setJSON([
            'success' => true,
            'stats'   => $this->activityModel->getActivityStats($scopeCheck['filters']),
        ]);
    }

    public function getActivities(): ResponseInterface
    {
        $scopeCheck = $this->resolveAdminScopeFilters();
        if ($scopeCheck['error'] !== null) {
            return $scopeCheck['error'];
        }

        $page = max(1, (int) ($this->request->getGet('page') ?? 1));
        $limit = max(1, min((int) ($this->request->getGet('limit') ?? 20), 100));
        $offset = ($page - 1) * $limit;

        $filters = array_merge($scopeCheck['filters'], [
            'category'  => $this->request->getGet('category'),
            'user_type' => $this->request->getGet('user_type'),
            'date_from' => $this->request->getGet('date_from'),
            'date_to'   => $this->request->getGet('date_to'),
            'search'    => $this->request->getGet('search'),
        ]);

        $activities = $this->activityModel->getRecentActivities($limit, $offset, $filters);
        $total = $this->activityModel->getTotalCount($filters);

        return $this->response->setJSON([
            'success'     => true,
            'activities'  => array_map(fn (array $activity): array => $this->formatActivity($activity), $activities),
            'total'       => $total,
            'page'        => $page,
            'limit'       => $limit,
            'total_pages' => (int) ceil($total / $limit),
        ]);
    }

    /**
     * Authorize non-alumni administrative roles and build DB-level scope filters
     * applied BEFORE pagination and aggregation.
     *
     * @return array{error: ?ResponseInterface, filters: array<string, mixed>, scope?: array<string, mixed>, user?: array<string, mixed>}
     */
    private function resolveAdminScopeFilters(): array
    {
        helper('role');

        $user = $this->requireAuthUser();
        if ($user === null) {
            return [
                'error' => $this->response->setStatusCode(401)->setJSON([
                    'success' => false,
                    'message' => 'Unauthorized.',
                ]),
                'filters' => ['deny_all' => true],
            ];
        }

        $scopeService = new \App\Services\AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();

        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            Activity_Model::recordSecurity(
                'Blocked Activity Log Access',
                'security',
                'Unauthorized role attempted to access activity log endpoint.',
                [],
                $this->request
            );
            return [
                'error' => $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Forbidden. You do not have permission to access activity logs.',
                ]),
                'filters' => ['deny_all' => true],
            ];
        }

        if ($scopeService->isGlobalScope($scope)) {
            return ['error' => null, 'filters' => [], 'scope' => $scope, 'user' => $user];
        }

        $currentEmail = strtolower(trim((string) ($user['email'] ?? '')));
        $campusId = (int) ($scope['campus_id'] ?? 0);
        $collegeId = (int) ($scope['college_id'] ?? 0);
        $allowedEmails = [];

        $db = \Config\Database::connect();
        if (($scope['scopeType'] ?? '') === 'campus' && $campusId > 0) {
            $userRows = $db->table('user_accounts')
                ->select('"Email"')
                ->where('"Campus"', $campusId)
                ->get()
                ->getResultArray();
            foreach ($userRows as $row) {
                $em = strtolower(trim((string) ($row['Email'] ?? '')));
                if ($em !== '') {
                    $allowedEmails[$em] = true;
                }
            }
            $alumniRows = $db->table('alumni a')
                ->select('a."Email"')
                ->join('colleges c', 'c."College_ID" = a."College_ID"', 'inner')
                ->where('c."Campus_ID"', $campusId)
                ->get()
                ->getResultArray();
            foreach ($alumniRows as $row) {
                $em = strtolower(trim((string) ($row['Email'] ?? '')));
                if ($em !== '') {
                    $allowedEmails[$em] = true;
                }
            }
        } elseif (($scope['scopeType'] ?? '') === 'college' && $collegeId > 0) {
            $alumniRows = $db->table('alumni')
                ->select('"Email"')
                ->where('"College_ID"', $collegeId)
                ->get()
                ->getResultArray();
            foreach ($alumniRows as $row) {
                $em = strtolower(trim((string) ($row['Email'] ?? '')));
                if ($em !== '') {
                    $allowedEmails[$em] = true;
                }
            }
        }

        if ($currentEmail !== '') {
            $allowedEmails[$currentEmail] = true;
        }

        return [
            'error'   => null,
            'scope'   => $scope,
            'user'    => $user,
            'filters' => [
                'scope_campus_id'          => $campusId > 0 ? $campusId : null,
                'scope_college_id'         => $collegeId > 0 ? $collegeId : null,
                'scope_emails'             => array_keys($allowedEmails),
                'exclude_security_and_dev' => true,
            ],
        ];
    }

    public function log(): ResponseInterface
    {
        helper('role');

        $scopeCheck = $this->resolveAdminScopeFilters();
        if ($scopeCheck['error'] !== null) {
            return $scopeCheck['error'];
        }

        $user = $scopeCheck['user'];
        $scope = $scopeCheck['scope'];

        $action = mb_substr(trim((string) $this->request->getPost('action')), 0, 150);
        $rawCategory = strtolower(trim((string) ($this->request->getPost('category') ?? 'general')));
        $allowedCategories = ['general', 'alumni', 'events', 'news', 'surveys', 'reports', 'payments', 'colleges', 'departments', 'coordinators', 'profile'];
        $category = in_array($rawCategory, $allowedCategories, true) ? $rawCategory : 'general';

        $detailsRaw = $this->request->getPost('details');
        $clientDetails = [];
        if ($detailsRaw !== null && $detailsRaw !== '') {
            $decoded = json_decode((string) $detailsRaw, true);
            $clientDetails = is_array($decoded) ? $decoded : ['note' => mb_substr((string) $detailsRaw, 0, 500)];
        }

        // Strip all spoofing-sensitive keys; actor, tenant, status, and timestamps are derived server-side only
        unset(
            $clientDetails['user_type'],
            $clientDetails['user_role'],
            $clientDetails['user_email'],
            $clientDetails['user_name'],
            $clientDetails['user_first_name'],
            $clientDetails['user_last_name'],
            $clientDetails['head_admin_name'],
            $clientDetails['head_admin_user_id'],
            $clientDetails['campus_id'],
            $clientDetails['college_id'],
            $clientDetails['department_id'],
            $clientDetails['status'],
            $clientDetails['result'],
            $clientDetails['event_type'],
            $clientDetails['activity_date'],
            $clientDetails['activity_time'],
            $clientDetails['activity_datetime']
        );

        if ($action === '') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Activity action is required.',
            ]);
        }

        $serverRole = normalize_role((string) ($user['role'] ?? ''));
        $serverUserType = activity_user_type_for_role($serverRole);
        $verifiedDetails = array_merge($clientDetails, [
            'campus_id'     => ! empty($scope['campus_id']) ? (int) $scope['campus_id'] : null,
            'college_id'    => ! empty($scope['college_id']) ? (int) $scope['college_id'] : null,
            'department_id' => ! empty($scope['department_id']) ? (int) $scope['department_id'] : null,
            'status'        => 'success',
            'source'        => 'client_event',
        ]);

        $logged = $this->activityModel->logActivity(
            $user,
            $action,
            $category,
            $verifiedDetails,
            $serverUserType,
            (string) $this->request->getIPAddress(),
            (string) $this->request->getUserAgent()
        );

        return $this->response->setJSON([
            'success' => $logged,
        ]);
    }

    public function delete(): ResponseInterface
    {
        Activity_Model::recordSecurity(
            'Blocked Activity Log Deletion Attempt',
            'security',
            'Attempted to delete historical activity logs via activity/delete.',
            [],
            $this->request
        );
        return $this->response->setStatusCode(403)->setJSON([
            'success' => false,
            'message' => 'Historical activity logs are immutable and cannot be deleted.',
        ]);
    }

    public function export(): ResponseInterface
    {
        $scopeCheck = $this->resolveAdminScopeFilters();
        if ($scopeCheck['error'] !== null) {
            return $scopeCheck['error'];
        }

        $filters = array_merge($scopeCheck['filters'], [
            'date_from' => $this->request->getGet('date_from'),
            'date_to'   => $this->request->getGet('date_to'),
        ]);

        $rawActivities = $this->activityModel->exportToCsv($filters);
        $activities = array_map(
            fn (array $activity): array => $this->formatActivity($activity),
            $rawActivities
        );

        $filename = 'activities_' . date('Y-m-d') . '.csv';
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return $this->response->setStatusCode(500)->setBody('Unable to export activities.');
        }

        fputcsv($handle, ['ID', 'Action', 'Category', 'Description', 'User', 'Email', 'IP Address', 'Date']);

        $safeCell = static fn (mixed $value): string => \App\Services\ExportSanitizer::neutralizeFormula($value);

        foreach ($activities as $activity) {
            fputcsv($handle, [
                $safeCell($activity['id']),
                $safeCell($activity['action']),
                $safeCell($activity['category']),
                $safeCell($activity['description']),
                $safeCell($activity['user_name']),
                $safeCell($activity['user_email']),
                $safeCell($activity['ip_address']),
                $safeCell($activity['created_at']),
            ]);
        }

        rewind($handle);
        $csv = stream_get_contents($handle) ?: '';
        fclose($handle);

        $actorName = trim((string) (session('auth_user.name') ?? 'User'));
        Activity_Model::record(
            'Exported Activity Logs (CSV)',
            'monitoring',
            "{$actorName} exported " . count($activities) . ' activity log row(s) to CSV.',
            [
                'format'            => 'csv',
                'filename'          => $filename,
                'records_processed' => count($activities),
                'status'            => 'success',
            ],
            $this->request
        );

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=utf-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->setBody($csv);
    }

    private function requireAuthUser(): ?array
    {
        $user = session('auth_user');
        return is_array($user) ? $user : null;
    }

    private function formatActivity(array $activity): array
    {
        $details = [];
        if (! empty($activity['details'])) {
            $decoded = json_decode((string) $activity['details'], true);
            $details = is_array($decoded) ? $decoded : [];
        }

        $firstName = trim((string) ($details['user_first_name'] ?? ''));
        $lastName = trim((string) ($details['user_last_name'] ?? ''));
        $userName = trim($firstName . ' ' . $lastName) ?: ((string) ($details['user_name'] ?? 'System'));
        $createdAt = (string) ($activity['created_at'] ?? '');
        $activityDate = (string) ($details['activity_date'] ?? '');
        $activityTime = (string) ($details['activity_time'] ?? '');

        if (($activityDate === '' || $activityTime === '') && $createdAt !== '') {
            $timestamp = strtotime($createdAt);
            if ($timestamp !== false) {
                $activityDate = $activityDate !== '' ? $activityDate : date('Y-m-d', $timestamp);
                $activityTime = $activityTime !== '' ? $activityTime : date('H:i:s', $timestamp);
            }
        }

        return [
            'id'            => (int) ($activity['id'] ?? 0),
            'action'        => (string) ($activity['action'] ?? ''),
            'category'      => (string) ($activity['category'] ?? ''),
            'description'   => (string) ($activity['description'] ?? ''),
            'created_at'    => $createdAt,
            'activity_date' => $activityDate,
            'activity_time' => $activityTime,
            'readable_time' => $this->timeElapsedString($createdAt),
            'user_name'     => $userName,
            'user_email'    => (string) ($details['user_email'] ?? ''),
            'details'       => $details,
            'ip_address'    => (string) ($activity['ip_address'] ?? ''),
            'user_type'     => (string) ($activity['user_type'] ?? 'staff'),
        ];
    }

    private function timeElapsedString(string $datetime): string
    {
        if ($datetime === '') {
            return 'just now';
        }

        $now = new DateTime();
        $ago = new DateTime($datetime);
        $diff = $now->diff($ago);

        $weeks = (int) floor($diff->d / 7);
        $days = $diff->d - ($weeks * 7);

        $parts = [
            'y' => [$diff->y, 'year'],
            'm' => [$diff->m, 'month'],
            'w' => [$weeks, 'week'],
            'd' => [$days, 'day'],
            'h' => [$diff->h, 'hour'],
            'i' => [$diff->i, 'minute'],
            's' => [$diff->s, 'second'],
        ];

        $string = [];
        foreach ($parts as [$count, $label]) {
            if ($count > 0) {
                $string[] = $count . ' ' . $label . ($count > 1 ? 's' : '');
                break;
            }
        }

        return $string ? $string[0] . ' ago' : 'just now';
    }
}
