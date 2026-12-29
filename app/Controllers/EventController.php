<?php

namespace App\Controllers;

use App\Models\Activity_Model;
use App\Models\EventModel;
use App\Services\AssignmentScopeService;
use CodeIgniter\HTTP\ResponseInterface;

class EventController extends BaseController
{
    private EventModel $eventModel;

    public function __construct()
    {
        $this->eventModel = new EventModel();
    }

    private function resolvePosterFromSession(): array
    {
        $user = session('auth_user');
        $user = is_array($user) ? $user : [];

        $postedById = null;
        $rawId = isset($user['id']) && is_numeric($user['id']) ? (int) $user['id'] : 0;
        if ($rawId > 0) {
            try {
                $row = \Config\Database::connect()
                    ->table('user_accounts')
                    ->select('id')
                    ->where('id', $rawId)
                    ->get(1)
                    ->getRowArray();
                if (! empty($row['id'])) {
                    $postedById = (int) $row['id'];
                }
            } catch (\Throwable) {
                $postedById = null;
            }
        }

        $fullName = trim((string) (($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')));
        if ($fullName === '') {
            $fullName = trim((string) ($user['name'] ?? ''));
        }
        if ($fullName === '') {
            $fullName = 'USTP Alumni Office';
        }

        $rawRole = trim((string) ($user['role'] ?? ''));
        $roleLabel = match (strtolower($rawRole)) {
            'head_admin', 'head admin', 'admin', 'staff' => 'Head Admin',
            'coordinator', 'college_coordinator' => 'Coordinator',
            'developer' => 'Developer',
            default => $rawRole !== '' ? ucwords(str_replace('_', ' ', $rawRole)) : 'Head Admin',
        };

        return [
            'posted_by' => $postedById,
            'posted_by_name' => mb_substr($fullName, 0, 255),
            'posted_by_role' => mb_substr($roleLabel, 0, 50),
        ];
    }

    /**
     * Resolve the viewer's audience scope for filtering visible events.
     * - Developer: null (unrestricted)
     * - Alumni: ['type' => 'alumni', 'campus_id', 'college_id', 'department_id']
     * - Coordinator: ['type' => 'coordinator', 'campus_id', 'college_id', 'department_id']
     * - Head Admin: ['type' => 'head_admin', 'campus_id', 'college_id' => null, 'department_id' => null]
     */
    private function resolveViewerScope(): ?array
    {
        helper('role');

        $authUser = session('auth_user');
        if (! is_array($authUser)) {
            return null;
        }

        $role = normalize_role((string) ($authUser['role'] ?? ''));
        if (is_developer_role($role)) {
            return null;
        }
        if ($role === '') {
            return [
                'type'          => 'denied',
                'campus_id'     => null,
                'college_id'    => null,
                'department_id' => null,
            ];
        }

        if ($role === 'alumni') {
            $db = \Config\Database::connect();
            $email = strtolower(trim((string) ($authUser['email'] ?? '')));
            $alumniCode = trim((string) ($authUser['alumni_id'] ?? ''));

            $row = null;
            if ($email !== '' || $alumniCode !== '') {
                $builder = $db->table('alumni a')
                    ->select('a."College_ID", a."Department_ID", c."Campus_ID" AS college_campus_id, d."Campus_ID" AS dept_campus_id')
                    ->join('colleges c', 'c."College_ID" = a."College_ID"', 'left')
                    ->join('departments d', 'd."Department_ID" = a."Department_ID"', 'left')
                    ->groupStart();

                if ($email !== '') {
                    $builder->where('LOWER(a."Email")', $email);
                }
                if ($alumniCode !== '') {
                    if ($email !== '') {
                        $builder->orWhere('a.alumni_id', $alumniCode);
                    } else {
                        $builder->where('a.alumni_id', $alumniCode);
                    }
                }

                $row = $builder->groupEnd()->get(1)->getRowArray();
            }

            $campusId = 0;
            $collegeId = 0;
            $departmentId = 0;

            if (is_array($row)) {
                $campusId = (int) ($row['college_campus_id'] ?? $row['dept_campus_id'] ?? 0);
                $collegeId = (int) ($row['College_ID'] ?? 0);
                $departmentId = (int) ($row['Department_ID'] ?? 0);
            }

            return [
                'type' => 'alumni',
                'campus_id' => $campusId,
                'college_id' => $collegeId,
                'department_id' => $departmentId,
            ];
        }

        $scopeService = new AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if ($scopeService->isGlobalScope($scope)) {
            return null;
        }
        if (! $scopeService->isOrgScoped($scope)) {
            return [
                'type' => 'denied',
                'campus_id' => -1,
                'college_id' => -1,
                'department_id' => -1,
            ];
        }

        return [
            'type' => (string) ($scope['role'] ?? $role),
            'campus_id' => (int) ($scope['campus_id'] ?? 0),
            'college_id' => isset($scope['college_id']) ? (int) $scope['college_id'] : 0,
            'department_id' => 0,
        ];
    }

    private function isCoordinatorUser(): bool
    {
        helper('role');
        $authUser = session('auth_user');
        $role = normalize_role((string) (is_array($authUser) ? ($authUser['role'] ?? '') : ''));

        return $role === 'coordinator';
    }

    public function list(): ResponseInterface
    {
        $viewerScope = $this->resolveViewerScope();
        $filter = $this->request->getGet('filter');
        $search = trim((string) $this->request->getGet('search'));

        if ($search !== '') {
            $events = $this->eventModel->searchEvents($search, 200, $viewerScope);
        } elseif ($filter === 'upcoming') {
            $events = $this->eventModel->getEventsByStatus('upcoming', $viewerScope);
        } elseif ($filter === 'ongoing') {
            $events = $this->eventModel->getEventsByStatus('ongoing', $viewerScope);
        } elseif ($filter === 'completed' || $filter === 'past') {
            $events = $this->eventModel->getEventsByStatus('completed', $viewerScope);
        } elseif ($filter === 'cancelled') {
            $events = $this->eventModel->getEventsByStatus('cancelled', $viewerScope);
        } elseif ($filter === 'active') {
            $events = $this->eventModel->getEventsByStatus('active', $viewerScope);
        } else {
            $events = $this->eventModel->getAllEventsOrdered($viewerScope);
        }

        $poster = $this->resolvePosterFromSession();
        $currentUserId = (int) ($poster['posted_by'] ?? 0);
        $mineParam = strtolower(trim((string) ($this->request->getGet('mine') ?? '')));
        if (in_array($mineParam, ['1', 'true', 'yes'], true) || $filter === 'mine') {
            $events = $currentUserId > 0
                ? array_values(array_filter(
                    $events,
                    static fn (array $ev): bool => (int) ($ev['posted_by'] ?? 0) === $currentUserId
                ))
                : [];
        }

        return $this->response->setJSON([
            'success' => true,
            'current_user_id' => $poster['posted_by'],
            'data' => $events,
        ]);
    }

    public function get(int $id): ResponseInterface
    {
        $viewerScope = $this->resolveViewerScope();
        $event = $this->eventModel->findEventScoped($id, $viewerScope);
        if (! $event) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Event not found.',
            ]);
        }

        return $this->response->setJSON([
            'success' => true,
            'data' => $event,
        ]);
    }

    public function create(): ResponseInterface
    {
        $rawDescription = $this->request->getPost('short_description');
        if ($rawDescription === null) {
            $rawDescription = $this->request->getPost('description');
        }

        $payload = [
            'name' => trim((string) $this->request->getPost('name')),
            'date' => (string) $this->request->getPost('date'),
            'time' => trim((string) $this->request->getPost('time')),
            'time_end' => trim((string) ($this->request->getPost('time_end') ?? '')),
            'location' => trim((string) $this->request->getPost('location')),
            'status' => trim((string) ($this->request->getPost('status') ?: 'Active')),
            'short_description' => trim((string) ($rawDescription ?? '')),
        ];

        $rules = [
            'name' => 'required|min_length[1]|max_length[200]',
            'date' => 'required',
            'time' => 'required',
            'time_end' => 'permit_empty',
            'location' => 'required|min_length[1]|max_length[200]',
            'status' => 'permit_empty|max_length[200]',
            'short_description' => 'permit_empty|max_length[2000]',
        ];

        if (! $this->validateData($payload, $rules)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => implode(' ', array_values($this->validator?->getErrors() ?? ['Validation failed.'])),
                'errors' => $this->validator?->getErrors() ?? [],
            ]);
        }

        if ($payload['time_end'] !== '' && strcmp(substr($payload['time_end'], 0, 5), substr($payload['time'], 0, 5)) <= 0) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'End time must be later than start time.',
            ]);
        }

        $campusId = null;
        $collegeId = null;
        $departmentId = null;

        $scopeService = new AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            Activity_Model::recordSecurity(
                'Blocked Event Creation',
                'events',
                'Denied event creation due to unverified account scope.',
                ['status' => 'blocked', 'http_status' => 403],
                $this->request
            );
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($scope['message'] ?? 'Forbidden. Your account scope could not be verified.'),
            ]);
        }

        if ($this->isCoordinatorUser()) {
            $campusId = (int) ($scope['campus_id'] ?? 0) ?: null;
            $collegeId = (int) ($scope['college_id'] ?? 0) ?: null;

            // College-level coordinator: can target all departments in their college (null)
            // or a specific department belonging to their assigned college.
            $rawDeptId = $this->request->getPost('department_id');
            if ($rawDeptId !== null && trim((string) $rawDeptId) !== '' && ctype_digit(trim((string) $rawDeptId))) {
                $requestedDeptId = (int) trim((string) $rawDeptId);
                if ($requestedDeptId > 0) {
                    if (! $scopeService->isDepartmentInScope($requestedDeptId, $scope, $collegeId)) {
                        Activity_Model::recordSecurity(
                            'Blocked Cross-College Event Creation',
                            'events',
                            "Coordinator attempted to create an event for out-of-scope department #{$requestedDeptId}.",
                            ['status' => 'blocked', 'http_status' => 403, 'requested_department_id' => $requestedDeptId, 'campus_id' => $campusId, 'college_id' => $collegeId],
                            $this->request
                        );
                        return $this->response->setStatusCode(403)->setJSON([
                            'success' => false,
                            'message' => 'Selected department does not belong to your assigned college.',
                        ]);
                    }
                    $departmentId = $requestedDeptId;
                }
            }
        } elseif (($scope['scopeType'] ?? '') === 'campus') {
            $campusId = (int) ($scope['campus_id'] ?? 0) ?: null;
            if ($campusId === null) {
                Activity_Model::recordSecurity(
                    'Blocked Event Creation',
                    'events',
                    'Denied event creation: Head Admin has no assigned campus.',
                    ['status' => 'blocked', 'http_status' => 403],
                    $this->request
                );
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Your account does not have a valid campus assignment.',
                ]);
            }
        }

        $poster = $this->resolvePosterFromSession();
        $requestedCancel = strtolower(trim($payload['status'])) === 'cancelled';
        $computedStatus = EventModel::computeEventStatus(
            $payload['date'],
            $payload['time'],
            $requestedCancel ? 'Cancelled' : null,
            $payload['time_end'] !== '' ? $payload['time_end'] : null
        );

        $insertData = [
            'Name' => $payload['name'],
            'Date' => $payload['date'],
            'time' => $payload['time'],
            'time_end' => $payload['time_end'] !== '' ? $payload['time_end'] : null,
            'Location' => $payload['location'],
            'Status' => $computedStatus,
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format(\DateTimeInterface::ATOM),
            'short_description' => $payload['short_description'] !== '' ? $payload['short_description'] : null,
            'posted_by' => $poster['posted_by'],
            'posted_by_name' => $poster['posted_by_name'],
            'posted_by_role' => $poster['posted_by_role'],
            'campus_id' => $campusId,
            'college_id' => $collegeId,
            'department_id' => $departmentId,
        ];

        $this->eventModel->insert($insertData);
        $newId = (int) $this->eventModel->getInsertID();
        $saved = $this->eventModel->findEventScoped($newId, null);

        Activity_Model::record(
            'Created Event',
            'events',
            sprintf('Created event "%s" scheduled on %s at %s', $insertData['Name'], $insertData['Date'], $insertData['Location']),
            [
                'affected_record_id' => (string) $newId,
                'campus_id'          => $campusId,
                'college_id'         => $collegeId,
                'department_id'      => $departmentId,
                'event_name'         => $insertData['Name'],
                'date'               => $insertData['Date'],
                'location'           => $insertData['Location'],
                'event_status'       => $insertData['Status'],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setStatusCode(201)->setJSON([
            'success' => true,
            'message' => 'Event created successfully.',
            'data' => $saved ?? [
                'id' => $newId,
                'name' => $insertData['Name'],
                'date' => $insertData['Date'],
                'time' => $insertData['time'],
                'location' => $insertData['Location'],
                'status' => $insertData['Status'],
                'short_description' => $insertData['short_description'],
                'description' => $insertData['short_description'],
                'posted_by' => $insertData['posted_by'],
                'posted_by_name' => $insertData['posted_by_name'],
                'posted_by_role' => $insertData['posted_by_role'],
                'campus_id' => $campusId,
                'college_id' => $collegeId,
                'department_id' => $departmentId,
                'datetime' => $insertData['Date'] . 'T' . $insertData['time'],
                'created_at' => $insertData['created_at'],
            ],
        ]);
    }

    public function update(int $id): ResponseInterface
    {
        $existing = $this->eventModel->find($id);
        if (! $existing) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Event not found.',
            ]);
        }

        // Completed / finished events cannot be edited or cancelled (only deleted)
        $computedExistingStatus = strtolower(trim((string) EventModel::computeEventStatus(
            (string) ($existing['Date'] ?? ''),
            (string) ($existing['time'] ?? ''),
            (string) ($existing['Status'] ?? ''),
            isset($existing['time_end']) ? (string) $existing['time_end'] : null
        )));
        if ($computedExistingStatus === 'completed') {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'Completed events can no longer be edited or cancelled.',
            ]);
        }

        $raw = null;
        try {
            $raw = $this->request->getJSON(true);
        } catch (\Throwable) {
            $raw = null;
        }
        if (! is_array($raw) || $raw === []) {
            $raw = $this->request->getRawInput();
        }
        if (! is_array($raw)) {
            $raw = [];
        }
        $poster = $this->resolvePosterFromSession();

        $scopeService = new AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($scope['message'] ?? 'Forbidden. Your account scope could not be verified.'),
            ]);
        }

        if ($this->isCoordinatorUser()) {
            $currentUserId = (int) ($poster['posted_by'] ?? 0);
            $eventOwnerId = (int) ($existing['posted_by'] ?? 0);
            if ($currentUserId <= 0 || $eventOwnerId !== $currentUserId) {
                Activity_Model::recordSecurity(
                    'Blocked Unauthorized Event Edit',
                    'events',
                    "Coordinator attempted to edit event #{$id} owned by another user.",
                    ['affected_record_id' => (string) $id, 'status' => 'blocked', 'http_status' => 403],
                    $this->request
                );
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'You can only edit events that you created.',
                ]);
            }
        } elseif (($scope['scopeType'] ?? '') === 'campus') {
            $headAdminCampusId = (int) ($scope['campus_id'] ?? 0);
            $eventCampusId = isset($existing['campus_id']) && $existing['campus_id'] !== null ? (int) $existing['campus_id'] : 0;
            if ($headAdminCampusId <= 0 || $eventCampusId <= 0 || $eventCampusId !== $headAdminCampusId) {
                Activity_Model::recordSecurity(
                    'Blocked Cross-Campus Event Edit',
                    'events',
                    "Head Admin attempted to edit cross-campus/global event #{$id}.",
                    ['affected_record_id' => (string) $id, 'campus_id' => $headAdminCampusId ?: null, 'target_campus_id' => $eventCampusId ?: null, 'status' => 'blocked', 'http_status' => 403],
                    $this->request
                );
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'You do not have permission to edit global or cross-campus events.',
                ]);
            }
        }

        $hasDescKey = array_key_exists('short_description', $raw) || array_key_exists('description', $raw);
        $incomingDesc = $raw['short_description'] ?? $raw['description'] ?? ($existing['short_description'] ?? '');
        $hasTimeEndKey = array_key_exists('time_end', $raw);
        $incomingTimeEnd = $hasTimeEndKey ? trim((string) ($raw['time_end'] ?? '')) : trim((string) ($existing['time_end'] ?? ''));

        $payload = [
            'name' => trim((string) ($raw['name'] ?? $existing['Name'] ?? '')),
            'date' => (string) ($raw['date'] ?? $existing['Date'] ?? ''),
            'time' => trim((string) ($raw['time'] ?? $existing['time'] ?? '')),
            'time_end' => $incomingTimeEnd,
            'location' => trim((string) ($raw['location'] ?? $existing['Location'] ?? '')),
            'status' => trim((string) ($raw['status'] ?? $existing['Status'] ?? 'Active')),
            'short_description' => trim((string) $incomingDesc),
        ];

        $rules = [
            'name' => 'required|min_length[1]|max_length[200]',
            'date' => 'required',
            'time' => 'required',
            'time_end' => 'permit_empty',
            'location' => 'required|min_length[1]|max_length[200]',
            'status' => 'permit_empty|max_length[200]',
            'short_description' => 'permit_empty|max_length[2000]',
        ];

        if (! $this->validateData($payload, $rules)) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => implode(' ', array_values($this->validator?->getErrors() ?? ['Validation failed.'])),
                'errors' => $this->validator?->getErrors() ?? [],
            ]);
        }

        if ($payload['time_end'] !== '' && strcmp(substr($payload['time_end'], 0, 5), substr($payload['time'], 0, 5)) <= 0) {
            return $this->response->setStatusCode(422)->setJSON([
                'success' => false,
                'message' => 'End time must be later than start time.',
            ]);
        }

        $existingIsCancelled = strtolower(trim((string) ($existing['Status'] ?? ''))) === 'cancelled';
        $hasStatusInRequest = array_key_exists('status', $raw) && trim((string) $raw['status']) !== '';
        $incomingStatus = $hasStatusInRequest ? strtolower(trim((string) $raw['status'])) : '';

        $wantsCancelToggle = ($incomingStatus === 'cancelled' && ! $existingIsCancelled)
            || ($hasStatusInRequest && $incomingStatus !== 'cancelled' && $existingIsCancelled);

        if ($wantsCancelToggle) {
            $currentUserId = (int) ($poster['posted_by'] ?? 0);
            $eventOwnerId = (int) ($existing['posted_by'] ?? 0);
            if ($currentUserId <= 0 || $eventOwnerId !== $currentUserId) {
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'Only the creator of this event can cancel or restore it.',
                ]);
            }
        }

        $targetCancelled = $hasStatusInRequest
            ? ($incomingStatus === 'cancelled')
            : $existingIsCancelled;

        $computedStatus = EventModel::computeEventStatus(
            $payload['date'],
            $payload['time'],
            $targetCancelled ? 'Cancelled' : null,
            $payload['time_end'] !== '' ? $payload['time_end'] : null
        );

        $updateData = [
            'Name' => $payload['name'],
            'Date' => $payload['date'],
            'time' => $payload['time'],
            'Location' => $payload['location'],
            'Status' => $computedStatus,
        ];

        if ($hasTimeEndKey) {
            $updateData['time_end'] = $payload['time_end'] !== '' ? $payload['time_end'] : null;
        }

        if ($hasDescKey) {
            $updateData['short_description'] = $payload['short_description'] !== '' ? $payload['short_description'] : null;
        }

        if ($this->isCoordinatorUser() && isset($scope, $scopeService)) {
            $collegeId = (int) ($scope['college_id'] ?? 0) ?: null;
            if (array_key_exists('department_id', $raw)) {
                $rawDept = trim((string) ($raw['department_id'] ?? ''));
                if ($rawDept === '' || $rawDept === '0') {
                    $updateData['department_id'] = null;
                } elseif (ctype_digit($rawDept)) {
                    $requestedDeptId = (int) $rawDept;
                    if (! $scopeService->isDepartmentInScope($requestedDeptId, $scope, $collegeId)) {
                        return $this->response->setStatusCode(403)->setJSON([
                            'success' => false,
                            'message' => 'Selected department does not belong to your assigned college.',
                        ]);
                    }
                    $updateData['department_id'] = $requestedDeptId;
                }
            }
        }

        if (empty($existing['posted_by_name'])) {
            $updateData['posted_by'] = $existing['posted_by'] ?? $poster['posted_by'];
            $updateData['posted_by_name'] = $poster['posted_by_name'];
            $updateData['posted_by_role'] = $existing['posted_by_role'] ?? $poster['posted_by_role'];
        }

        $this->eventModel->update($id, $updateData);
        $saved = $this->eventModel->findEventScoped($id, null);

        $diff = Activity_Model::buildDiff($existing, $updateData, ['Name', 'Date', 'time', 'time_end', 'Location', 'Status', 'short_description', 'department_id']);
        $actionLabel = $wantsCancelToggle
            ? ($targetCancelled ? 'Cancelled Event' : 'Restored Event')
            : 'Updated Event';
        Activity_Model::record(
            $actionLabel,
            'events',
            sprintf('%s "%s" (#%d)', $actionLabel, $updateData['Name'], $id),
            [
                'affected_record_id' => (string) $id,
                'campus_id'          => isset($existing['campus_id']) && is_numeric($existing['campus_id']) ? (int) $existing['campus_id'] : null,
                'college_id'         => isset($existing['college_id']) && is_numeric($existing['college_id']) ? (int) $existing['college_id'] : null,
                'department_id'      => $updateData['department_id'] ?? ($existing['department_id'] ?? null),
                'before'             => $diff['before'],
                'after'              => $diff['after'],
                'changed_fields'     => $diff['changed_fields'],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Event updated successfully.',
            'data' => $saved ?? [
                'id' => $id,
                'name' => $updateData['Name'],
                'date' => $updateData['Date'],
                'time' => $updateData['time'],
                'location' => $updateData['Location'],
                'status' => $updateData['Status'],
                'short_description' => $updateData['short_description'] ?? ($existing['short_description'] ?? null),
                'description' => $updateData['short_description'] ?? ($existing['short_description'] ?? null),
                'posted_by' => $updateData['posted_by'] ?? ($existing['posted_by'] ?? null),
                'posted_by_name' => $updateData['posted_by_name'] ?? ($existing['posted_by_name'] ?? null),
                'posted_by_role' => $updateData['posted_by_role'] ?? ($existing['posted_by_role'] ?? null),
                'datetime' => $updateData['Date'] . 'T' . $updateData['time'],
            ],
        ]);
    }

    public function delete(int $id): ResponseInterface
    {
        $existing = $this->eventModel->find($id);
        if (! $existing) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Event not found.',
            ]);
        }

        $scopeService = new AssignmentScopeService();
        $scope = $scopeService->resolveCurrentUserScope();
        if (! $scopeService->isAdminOrGlobalScope($scope)) {
            return $this->response->setStatusCode(403)->setJSON([
                'success' => false,
                'message' => (string) ($scope['message'] ?? 'Forbidden. Your account scope could not be verified.'),
            ]);
        }

        if ($this->isCoordinatorUser()) {
            $poster = $this->resolvePosterFromSession();
            $currentUserId = (int) ($poster['posted_by'] ?? 0);
            $eventOwnerId = (int) ($existing['posted_by'] ?? 0);
            if ($currentUserId <= 0 || $eventOwnerId !== $currentUserId) {
                Activity_Model::recordSecurity(
                    'Blocked Unauthorized Event Deletion',
                    'events',
                    "Coordinator attempted to delete event #{$id} owned by another user.",
                    ['affected_record_id' => (string) $id, 'status' => 'blocked', 'http_status' => 403],
                    $this->request
                );
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'You can only delete events that you created.',
                ]);
            }
        } elseif (($scope['scopeType'] ?? '') === 'campus') {
            $headAdminCampusId = (int) ($scope['campus_id'] ?? 0);
            $eventCampusId = isset($existing['campus_id']) && $existing['campus_id'] !== null ? (int) $existing['campus_id'] : 0;
            if ($headAdminCampusId <= 0 || $eventCampusId <= 0 || $eventCampusId !== $headAdminCampusId) {
                Activity_Model::recordSecurity(
                    'Blocked Cross-Campus Event Deletion',
                    'events',
                    "Head Admin attempted to delete cross-campus/global event #{$id}.",
                    ['affected_record_id' => (string) $id, 'campus_id' => $headAdminCampusId ?: null, 'target_campus_id' => $eventCampusId ?: null, 'status' => 'blocked', 'http_status' => 403],
                    $this->request
                );
                return $this->response->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => 'You do not have permission to delete global or cross-campus events.',
                ]);
            }
        }

        $this->eventModel->delete($id);

        Activity_Model::record(
            'Deleted Event',
            'events',
            sprintf('Deleted event "%s" (#%d)', (string) ($existing['Name'] ?? 'Untitled'), $id),
            [
                'affected_record_id' => (string) $id,
                'campus_id'          => isset($existing['campus_id']) && is_numeric($existing['campus_id']) ? (int) $existing['campus_id'] : null,
                'college_id'         => isset($existing['college_id']) && is_numeric($existing['college_id']) ? (int) $existing['college_id'] : null,
                'before'             => [
                    'Name'     => (string) ($existing['Name'] ?? ''),
                    'Date'     => (string) ($existing['Date'] ?? ''),
                    'Location' => (string) ($existing['Location'] ?? ''),
                    'Status'   => (string) ($existing['Status'] ?? ''),
                ],
                'status'             => 'success',
            ],
            $this->request
        );

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Event deleted successfully.',
        ]);
    }

    public function getUpcoming(): ResponseInterface
    {
        $viewerScope = $this->resolveViewerScope();

        return $this->response->setJSON([
            'success' => true,
            'data' => $this->eventModel->getUpcomingEvents(null, $viewerScope),
        ]);
    }

    public function getPast(): ResponseInterface
    {
        $viewerScope = $this->resolveViewerScope();

        return $this->response->setJSON([
            'success' => true,
            'data' => $this->eventModel->getPastEvents(null, $viewerScope),
        ]);
    }

    public function getStatistics(): ResponseInterface
    {
        $viewerScope = $this->resolveViewerScope();

        return $this->response->setJSON([
            'success' => true,
            'data' => [
                'total' => $this->eventModel->getTotalEventsCount($viewerScope),
                'upcoming' => $this->eventModel->getUpcomingEventsCount($viewerScope),
                'past' => $this->eventModel->getPastEventsCount($viewerScope),
            ],
        ]);
    }
}
