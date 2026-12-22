<?php

namespace App\Models;

use CodeIgniter\Model;

class EventModel extends Model
{
    protected $table = 'events';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $allowedFields = [
        'Name',
        'Date',
        'time',
        'time_end',
        'Location',
        'Status',
        'created_at',
        'short_description',
        'posted_by',
        'posted_by_name',
        'posted_by_role',
        'campus_id',
        'college_id',
        'department_id',
    ];

    protected $beforeInsert = ['standardizeFields'];
    protected $beforeUpdate = ['standardizeFields'];

    protected function standardizeFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (array_key_exists('Name', $data['data']) && is_string($data['data']['Name']) && trim($data['data']['Name']) !== '') {
            $data['data']['Name'] = \App\Services\TextStandardizer::toTitleCase($data['data']['Name'], true);
        }
        if (array_key_exists('Location', $data['data']) && is_string($data['data']['Location']) && trim($data['data']['Location']) !== '') {
            $data['data']['Location'] = \App\Services\TextStandardizer::toTitleCase($data['data']['Location'], true);
        }
        if (array_key_exists('short_description', $data['data']) && is_string($data['data']['short_description']) && trim($data['data']['short_description']) !== '') {
            $data['data']['short_description'] = \App\Services\TextStandardizer::toSentenceCase($data['data']['short_description']);
        }

        return $data;
    }

    private function baseSelect(?array $viewerScope = null)
    {
        $builder = $this->select([
            'events.id',
            'events."Name" AS name',
            'events."Date" AS date',
            'events.time AS time',
            'events.time_end AS time_end',
            'events."Location" AS location',
            'events."Status" AS status',
            'events.created_at',
            'events.short_description',
            'events.short_description AS description',
            'events.posted_by',
            'events.posted_by_name',
            'events.posted_by_role',
            'events.campus_id',
            'events.college_id',
            'events.department_id',
            'cp."Campus" AS campus_name',
            'c."College_Name" AS college_name',
            'd."Department_Name" AS department_name',
            'CONCAT(events."Date", \'T\', events.time) AS datetime',
        ])
        ->join('campuses cp', 'cp."Campus_ID" = events.campus_id', 'left')
        ->join('colleges c', 'c."College_ID" = events.college_id', 'left')
        ->join('departments d', 'd."Department_ID" = events.department_id', 'left');

        return $this->applyVisibilityScope($builder, $viewerScope);
    }

    private function applyVisibilityScope($builder, ?array $viewerScope)
    {
        if ($viewerScope === null) {
            return $builder;
        }

        // Normalize AssignmentScopeService scope arrays (`scopeType`/`role`) into EventModel viewer types
        $type = strtolower(trim((string) ($viewerScope['type'] ?? '')));
        if ($type === '' && isset($viewerScope['scopeType'])) {
            $scopeType = strtolower(trim((string) $viewerScope['scopeType']));
            if ($scopeType === 'global') {
                return $builder;
            }
            if ($scopeType === 'denied') {
                $type = 'denied';
            } elseif ($scopeType === 'campus') {
                $type = 'head_admin';
            } elseif ($scopeType === 'college') {
                $type = 'coordinator';
            } elseif ($scopeType === 'self') {
                $type = 'alumni';
            }
        }

        if ($type === '' || $type === 'denied') {
            $builder->where('1 = 0', null, false);
            return $builder;
        }
        $campusId = (int) ($viewerScope['campus_id'] ?? 0);
        $collegeId = (int) ($viewerScope['college_id'] ?? 0);
        $departmentId = (int) ($viewerScope['department_id'] ?? 0);

        if ($type === 'alumni') {
            if ($campusId > 0) {
                $builder->groupStart()
                    ->where('events.campus_id IS NULL', null, false)
                    ->orWhere('events.campus_id', $campusId)
                ->groupEnd();
            } else {
                $builder->where('events.campus_id IS NULL', null, false);
            }

            if ($collegeId > 0) {
                $builder->groupStart()
                    ->where('events.college_id IS NULL', null, false)
                    ->orWhere('events.college_id', $collegeId)
                ->groupEnd();
            } else {
                $builder->where('events.college_id IS NULL', null, false);
            }

            if ($departmentId > 0) {
                $builder->groupStart()
                    ->where('events.department_id IS NULL', null, false)
                    ->orWhere('events.department_id', $departmentId)
                ->groupEnd();
            } else {
                $builder->where('events.department_id IS NULL', null, false);
            }

            return $builder;
        }

        if ($type === 'coordinator') {
            if ($campusId > 0) {
                $builder->groupStart()
                    ->where('events.campus_id IS NULL', null, false)
                    ->orWhere('events.campus_id', $campusId)
                ->groupEnd();
            }

            if ($collegeId > 0) {
                $builder->groupStart()
                    ->where('events.college_id IS NULL', null, false)
                    ->orWhere('events.college_id', $collegeId)
                ->groupEnd();
            }

            return $builder;
        }

        if ($type === 'head_admin') {
            if ($campusId > 0) {
                $builder->groupStart()
                    ->where('events.campus_id IS NULL', null, false)
                    ->orWhere('events.campus_id', $campusId)
                ->groupEnd();
            } else {
                $builder->where('1 = 0', null, false);
            }
        }

        return $builder;
    }

    public const ONGOING_WINDOW_HOURS = 3;

    /**
     * Automatically derive event status from its scheduled Date + time (Asia/Manila),
     * preserving manual 'Cancelled' overrides.
     */
    public static function computeEventStatus(?string $date, ?string $time, ?string $currentStatus = null, ?string $timeEnd = null): string
    {
        if (strtolower(trim((string) $currentStatus)) === 'cancelled') {
            return 'Cancelled';
        }

        $dateStr = trim((string) $date);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}/', $dateStr, $m)) {
            return 'Upcoming';
        }
        $dateOnly = $m[0];
        $timeStr = trim((string) $time);
        if ($timeStr === '') {
            $timeStr = '00:00:00';
        } elseif (preg_match('/^\d{1,2}:\d{2}$/', $timeStr)) {
            $timeStr .= ':00';
        }

        try {
            $tz = new \DateTimeZone('Asia/Manila');
            $start = new \DateTimeImmutable("{$dateOnly} {$timeStr}", $tz);
            $end = $start->modify('+' . self::ONGOING_WINDOW_HOURS . ' hours');

            $endRaw = trim((string) $timeEnd);
            if ($endRaw !== '') {
                if (preg_match('/^\d{1,2}:\d{2}$/', $endRaw)) {
                    $endRaw .= ':00';
                }
                $parsedEnd = new \DateTimeImmutable("{$dateOnly} {$endRaw}", $tz);
                if ($parsedEnd > $start) {
                    $end = $parsedEnd;
                }
            }

            $now = new \DateTimeImmutable('now', $tz);

            if ($now < $start) {
                return 'Upcoming';
            }
            if ($now >= $start && $now < $end) {
                return 'Ongoing';
            }
            return 'Completed';
        } catch (\Throwable) {
            return 'Upcoming';
        }
    }

    /**
     * Derive live timestamp-based status purely in memory during GET reads
     * (eliminates N+1 UPDATE write queries on read requests).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public function hydrateAutoStatuses(array $rows): array
    {
        foreach ($rows as &$row) {
            $stored = trim((string) ($row['status'] ?? $row['Status'] ?? ''));
            $row['status'] = self::computeEventStatus(
                (string) ($row['date'] ?? $row['Date'] ?? ''),
                (string) ($row['time'] ?? ''),
                $stored,
                isset($row['time_end']) ? (string) $row['time_end'] : null
            );
        }
        unset($row);

        return $rows;
    }

    private function applyUpcomingFilter($builder)
    {
        $tz = new \DateTimeZone('Asia/Manila');
        $now = new \DateTimeImmutable('now', $tz);
        $today = $now->format('Y-m-d');
        $nowTime = $now->format('H:i:s');

        return $builder->where("LOWER(COALESCE(events.\"Status\", '')) != 'cancelled'", null, false)
            ->groupStart()
                ->where('events."Date" >', $today)
                ->orGroupStart()
                    ->where('events."Date"', $today)
                    ->where('events.time >=', $nowTime)
                ->groupEnd()
            ->groupEnd();
    }

    private function applyPastFilter($builder)
    {
        $tz = new \DateTimeZone('Asia/Manila');
        $now = new \DateTimeImmutable('now', $tz);
        $today = $now->format('Y-m-d');
        $nowTime = $now->format('H:i:s');
        $cutoff = $now->modify('-' . self::ONGOING_WINDOW_HOURS . ' hours');
        $cutoffDate = $cutoff->format('Y-m-d');
        $cutoffTime = $cutoff->format('H:i:s');

        return $builder->where("LOWER(COALESCE(events.\"Status\", '')) != 'cancelled'", null, false)
            ->groupStart()
                ->where('events."Date" <', $today)
                ->orGroupStart()
                    ->where('events."Date"', $today)
                    ->where('events.time_end IS NOT NULL', null, false)
                    ->where('events.time_end <', $nowTime)
                ->groupEnd()
                ->orGroupStart()
                    ->where('events.time_end IS NULL', null, false)
                    ->where('events."Date"', $cutoffDate)
                    ->where('events.time <=', $cutoffTime)
                ->groupEnd()
            ->groupEnd();
    }

    public function findEventScoped(int $id, ?array $viewerScope = null): ?array
    {
        $row = $this->baseSelect($viewerScope)
            ->where('events.id', $id)
            ->first();

        if (! is_array($row)) {
            return null;
        }

        return $this->hydrateAutoStatuses([$row])[0];
    }

    public function getUpcomingEventsCount(?array $viewerScope = null)
    {
        return $this->applyUpcomingFilter($this->applyVisibilityScope($this, $viewerScope))->countAllResults();
    }

    public function getAllEventsOrdered(?array $viewerScope = null)
    {
        $rows = $this->baseSelect($viewerScope)
                    ->orderBy('events."Date"', 'ASC')
                    ->orderBy('events.time', 'ASC')
                    ->findAll();

        return $this->hydrateAutoStatuses($rows);
    }

    public function getUpcomingEvents($limit = null, ?array $viewerScope = null)
    {
        $query = $this->applyUpcomingFilter($this->baseSelect($viewerScope))
                      ->orderBy('events."Date"', 'ASC')
                      ->orderBy('events.time', 'ASC');

        if ($limit) {
            $query->limit($limit);
        }

        return $this->hydrateAutoStatuses($query->findAll());
    }

    public function getPastEvents($limit = null, ?array $viewerScope = null)
    {
        $query = $this->applyPastFilter($this->baseSelect($viewerScope))
                      ->orderBy('events."Date"', 'DESC')
                      ->orderBy('events.time', 'DESC');

        if ($limit) {
            $query->limit($limit);
        }

        return $this->hydrateAutoStatuses($query->findAll());
    }

    public function getPastEventsCount(?array $viewerScope = null)
    {
        return $this->applyPastFilter($this->applyVisibilityScope($this, $viewerScope))->countAllResults();
    }

    public function getEventsByStatus($status, ?array $viewerScope = null)
    {
        $target = strtolower(trim((string) $status));
        $builder = $this->baseSelect($viewerScope);

        if ($target === 'cancelled') {
            $rows = $builder->where("LOWER(COALESCE(events.\"Status\", ''))", 'cancelled')
                ->orderBy('events."Date"', 'DESC')
                ->orderBy('events.time', 'DESC')
                ->findAll();
            return $this->hydrateAutoStatuses($rows);
        }

        if ($target === 'upcoming') {
            $rows = $this->applyUpcomingFilter($builder)
                ->orderBy('events."Date"', 'ASC')
                ->orderBy('events.time', 'ASC')
                ->findAll();
            $hydrated = $this->hydrateAutoStatuses($rows);
            return array_values(array_filter($hydrated, static fn (array $ev): bool => strtolower((string) ($ev['status'] ?? '')) === 'upcoming'));
        }

        if ($target === 'active') {
            $rows = $builder->where("LOWER(COALESCE(events.\"Status\", '')) != 'cancelled'", null, false)
                ->orderBy('events."Date"', 'ASC')
                ->orderBy('events.time', 'ASC')
                ->findAll();
            $hydrated = $this->hydrateAutoStatuses($rows);
            return array_values(array_filter($hydrated, static fn (array $ev): bool => in_array(strtolower((string) ($ev['status'] ?? '')), ['upcoming', 'ongoing'], true)));
        }

        if ($target === 'completed') {
            $rows = $this->applyPastFilter($builder)
                ->orderBy('events."Date"', 'DESC')
                ->orderBy('events.time', 'DESC')
                ->findAll();
            $hydrated = $this->hydrateAutoStatuses($rows);
            return array_values(array_filter($hydrated, static fn (array $ev): bool => strtolower((string) ($ev['status'] ?? '')) === 'completed'));
        }

        $all = $this->getAllEventsOrdered($viewerScope);
        return array_values(array_filter($all, static fn (array $ev): bool => strtolower((string) ($ev['status'] ?? '')) === $target));
    }

    public function searchEvents($keyword, int $limit = 200, ?array $viewerScope = null)
    {
        $cleanKeyword = mb_substr(trim((string) $keyword), 0, 100);
        $safeLimit = max(1, min($limit, 500));

        $rows = $this->baseSelect($viewerScope)
                    ->groupStart()
                    ->like('events."Name"', $cleanKeyword)
                    ->orLike('events."Location"', $cleanKeyword)
                    ->groupEnd()
                    ->orderBy('events."Date"', 'ASC')
                    ->orderBy('events.time', 'ASC')
                    ->limit($safeLimit)
                    ->findAll();

        return $this->hydrateAutoStatuses($rows);
    }

    public function getUpcomingEventsForDashboard($limit = 5, ?array $viewerScope = null)
    {
        $rows = $this->applyUpcomingFilter($this->baseSelect($viewerScope))
                    ->orderBy('events."Date"', 'ASC')
                    ->orderBy('events.time', 'ASC')
                    ->limit($limit)
                    ->findAll();

        return $this->hydrateAutoStatuses($rows);
    }

    public function getTotalEventsCount(?array $viewerScope = null)
    {
        return $this->applyVisibilityScope($this, $viewerScope)->countAllResults();
    }
}
