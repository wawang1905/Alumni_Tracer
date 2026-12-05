<?php

namespace App\Controllers;

use App\Models\EventModel;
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

    public function list(): ResponseInterface
    {
        $filter = $this->request->getGet('filter');
        $search = trim((string) $this->request->getGet('search'));

        if ($search !== '') {
            $events = $this->eventModel->searchEvents($search);
        } elseif ($filter === 'upcoming') {
            $events = $this->eventModel->getUpcomingEvents();
        } elseif ($filter === 'past') {
            $events = $this->eventModel->getPastEvents();
        } elseif ($filter === 'active') {
            $events = $this->eventModel->getEventsByStatus('active');
        } else {
            $events = $this->eventModel->getAllEventsOrdered();
        }

        return $this->response->setJSON([
            'success' => true,
            'data' => $events,
        ]);
    }

    public function get(int $id): ResponseInterface
    {
        $event = $this->eventModel->find($id);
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
            'time' => (string) $this->request->getPost('time'),
            'location' => trim((string) $this->request->getPost('location')),
            'status' => trim((string) ($this->request->getPost('status') ?: 'Active')),
            'short_description' => trim((string) ($rawDescription ?? '')),
        ];

        $rules = [
            'name' => 'required|min_length[1]|max_length[200]',
            'date' => 'required',
            'time' => 'required',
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

        $poster = $this->resolvePosterFromSession();

        $insertData = [
            'Name' => $payload['name'],
            'Date' => $payload['date'],
            'time' => $payload['time'],
            'Location' => $payload['location'],
            'Status' => $payload['status'] !== '' ? $payload['status'] : 'Active',
            'created_at' => (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Manila')))->format(\DateTimeInterface::ATOM),
            'short_description' => $payload['short_description'] !== '' ? $payload['short_description'] : null,
            'posted_by' => $poster['posted_by'],
            'posted_by_name' => $poster['posted_by_name'],
            'posted_by_role' => $poster['posted_by_role'],
        ];

        $this->eventModel->insert($insertData);
        $newId = (int) $this->eventModel->getInsertID();

        return $this->response->setStatusCode(201)->setJSON([
            'success' => true,
            'message' => 'Event created successfully.',
            'data' => [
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

        $raw = $this->request->getRawInput();
        $hasDescKey = array_key_exists('short_description', $raw) || array_key_exists('description', $raw);
        $incomingDesc = $raw['short_description'] ?? $raw['description'] ?? ($existing['short_description'] ?? '');

        $payload = [
            'name' => trim((string) ($raw['name'] ?? $existing['Name'] ?? '')),
            'date' => (string) ($raw['date'] ?? $existing['Date'] ?? ''),
            'time' => (string) ($raw['time'] ?? $existing['time'] ?? ''),
            'location' => trim((string) ($raw['location'] ?? $existing['Location'] ?? '')),
            'status' => trim((string) ($raw['status'] ?? $existing['Status'] ?? 'Active')),
            'short_description' => trim((string) $incomingDesc),
        ];

        $rules = [
            'name' => 'required|min_length[1]|max_length[200]',
            'date' => 'required',
            'time' => 'required',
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

        $updateData = [
            'Name' => $payload['name'],
            'Date' => $payload['date'],
            'time' => $payload['time'],
            'Location' => $payload['location'],
            'Status' => $payload['status'] !== '' ? $payload['status'] : 'Active',
        ];

        if ($hasDescKey) {
            $updateData['short_description'] = $payload['short_description'] !== '' ? $payload['short_description'] : null;
        }

        if (empty($existing['posted_by_name'])) {
            $poster = $this->resolvePosterFromSession();
            $updateData['posted_by'] = $existing['posted_by'] ?? $poster['posted_by'];
            $updateData['posted_by_name'] = $poster['posted_by_name'];
            $updateData['posted_by_role'] = $existing['posted_by_role'] ?? $poster['posted_by_role'];
        }

        $this->eventModel->update($id, $updateData);

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Event updated successfully.',
            'data' => [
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
        if (! $this->eventModel->find($id)) {
            return $this->response->setStatusCode(404)->setJSON([
                'success' => false,
                'message' => 'Event not found.',
            ]);
        }

        $this->eventModel->delete($id);

        return $this->response->setJSON([
            'success' => true,
            'message' => 'Event deleted successfully.',
        ]);
    }

    public function getUpcoming(): ResponseInterface
    {
        return $this->response->setJSON([
            'success' => true,
            'data' => $this->eventModel->getUpcomingEvents(),
        ]);
    }

    public function getPast(): ResponseInterface
    {
        return $this->response->setJSON([
            'success' => true,
            'data' => $this->eventModel->getPastEvents(),
        ]);
    }

    public function getStatistics(): ResponseInterface
    {
        return $this->response->setJSON([
            'success' => true,
            'data' => [
                'total' => $this->eventModel->getTotalEventsCount(),
                'upcoming' => $this->eventModel->getUpcomingEventsCount(),
                'past' => $this->eventModel->getPastEventsCount(),
            ],
        ]);
    }
}
