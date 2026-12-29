<?php

namespace App\Models;

use CodeIgniter\Model;

class AlumniModel extends Model
{
    protected $table = 'alumni';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $allowedFields = [
        'alumni_id',
        'FirstName',
        'LastName',
        'suffix',
        'Email',
        'GraduationYear',
        'Status',
        'College_ID',
        'Department_ID',
        'Province',
        'Municipality',
        'Barangay',
        'Contact_Number',
        'sex',
        'birth_month',
        'birth_date',
        'birth_year',
        'emergency_contact',
        'emergency_contact_name',
        'consent_accepted_at',
        'consecutive_missed_surveys',
        'last_inactivity_check_at',
    ];

    protected $validationRules = [
        'FirstName'      => 'required|max_length[100]',
        'LastName'       => 'required|max_length[100]',
        'GraduationYear' => 'permit_empty|is_natural|exact_length[4]',
        'Email'          => 'permit_empty|valid_email|max_length[255]',
    ];

    protected $beforeInsert      = ['standardizeFields'];
    protected $beforeUpdate      = ['standardizeFields'];
    protected $beforeInsertBatch = ['standardizeFieldsBatch'];
    protected $beforeUpdateBatch = ['standardizeFieldsBatch'];
    protected $afterFind         = ['standardizeDisplayFields'];

    /**
     * Standardize a single alumni record payload before insert/update.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function standardizeRow(array $row): array
    {
        if (array_key_exists('FirstName', $row) && is_string($row['FirstName']) && trim($row['FirstName']) !== '') {
            $row['FirstName'] = \App\Services\TextStandardizer::toPersonTitleCase($row['FirstName']);
        }
        if (array_key_exists('LastName', $row) && is_string($row['LastName']) && trim($row['LastName']) !== '') {
            $row['LastName'] = \App\Services\TextStandardizer::toAlumniSurname($row['LastName']);
        }
        if (array_key_exists('suffix', $row) && is_string($row['suffix'])) {
            $row['suffix'] = \App\Services\TextStandardizer::formatSuffix($row['suffix']);
        }
        foreach (['Province', 'Municipality', 'Barangay'] as $locCol) {
            if (array_key_exists($locCol, $row) && is_string($row[$locCol]) && trim($row[$locCol]) !== '') {
                $row[$locCol] = \App\Services\TextStandardizer::toTitleCase($row[$locCol], true);
            }
        }
        if (array_key_exists('emergency_contact_name', $row) && is_string($row['emergency_contact_name']) && trim($row['emergency_contact_name']) !== '') {
            $row['emergency_contact_name'] = \App\Services\TextStandardizer::toPersonTitleCase($row['emergency_contact_name']);
        }

        return $row;
    }

    protected function standardizeFields(array $data): array
    {
        if (isset($data['data']) && is_array($data['data'])) {
            $data['data'] = self::standardizeRow($data['data']);
        }

        return $data;
    }

    protected function standardizeFieldsBatch(array $data): array
    {
        if (isset($data['data']) && is_array($data['data'])) {
            foreach ($data['data'] as $idx => $row) {
                if (is_array($row)) {
                    $data['data'][$idx] = self::standardizeRow($row);
                }
            }
        }

        return $data;
    }

    protected function standardizeDisplayFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        if (! empty($data['singleton'])) {
            $data['data'] = self::standardizeRow($data['data']);
        } else {
            foreach ($data['data'] as $idx => $row) {
                if (is_array($row)) {
                    $data['data'][$idx] = self::standardizeRow($row);
                }
            }
        }

        return $data;
    }

    private static ?bool $suffixColumnExists = null;

    public static function hasSuffixColumn(): bool
    {
        if (self::$suffixColumnExists !== null) {
            return self::$suffixColumnExists;
        }
        $db = \Config\Database::connect();
        try {
            self::$suffixColumnExists = $db->fieldExists('suffix', 'alumni');
        } catch (\Throwable $e) {
            log_message('debug', 'AlumniModel::hasSuffixColumn notice: {msg}', ['msg' => $e->getMessage()]);
            self::$suffixColumnExists = false;
        }
        return self::$suffixColumnExists;
    }

    /**
     * Validate and normalize an optional alumni name suffix.
     *
     * @return array{ok: bool, value: ?string, error?: string}
     */
    public static function normalizeSuffix(?string $raw, ?string $custom = null): array
    {
        $val = trim((string) ($raw ?? ''));
        if ($val === '' || strcasecmp($val, 'none') === 0) {
            return ['ok' => true, 'value' => null];
        }

        if (strcasecmp($val, 'other') === 0) {
            $val = trim((string) ($custom ?? ''));
            if ($val === '') {
                return ['ok' => false, 'value' => null, 'error' => 'Please enter a custom suffix or select None.'];
            }
        }

        $val = preg_replace('/\s+/', ' ', $val) ?? $val;
        if (mb_strlen($val) > 20) {
            return ['ok' => false, 'value' => null, 'error' => 'Suffix must be 20 characters or fewer.'];
        }
        if (! preg_match('/^[\p{L}\p{N}.\-\s]{1,20}$/u', $val)) {
            return ['ok' => false, 'value' => null, 'error' => 'Suffix may only contain letters, numbers, periods, hyphens, and spaces.'];
        }

        $val = \App\Services\TextStandardizer::formatSuffix($val);

        return ['ok' => true, 'value' => $val];
    }

    /**
     * Format full alumni name with optional suffix (First Name Title Case, Surname FULL UPPERCASE).
     */
    public static function formatFullName(string $firstName, string $lastName, ?string $suffix = null): string
    {
        $fmtFirst = \App\Services\TextStandardizer::toPersonTitleCase($firstName);
        $fmtLast = \App\Services\TextStandardizer::toAlumniSurname($lastName);
        $base = trim($fmtFirst . ' ' . $fmtLast);
        $cleanSuffix = \App\Services\TextStandardizer::formatSuffix($suffix) ?? '';
        if ($cleanSuffix === '' || strcasecmp($cleanSuffix, 'none') === 0) {
            return $base;
        }
        if ($base === '') {
            return $cleanSuffix;
        }
        if (preg_match('/\s+' . preg_quote($cleanSuffix, '/') . '$/i', $base)) {
            return $base;
        }
        return $base . ' ' . $cleanSuffix;
    }

    /**
     * @param array<string, mixed> $filters
     * @param array<string, mixed>|null $scope Verified scope from AssignmentScopeService
     */
    public function getSortedList(string $sort = 'last_name_asc', array $filters = [], ?array $scope = null): array
    {
        [$column, $direction] = $this->mapSort($sort);
        $suffixSelect = self::hasSuffixColumn() ? 'alumni.suffix, ' : '';

        $builder = $this->builder()
            ->select('alumni.id, alumni.alumni_id, alumni.FirstName, alumni.LastName, ' . $suffixSelect . 'alumni.Email, alumni.GraduationYear, alumni.Status, alumni.College_ID, alumni.Department_ID, alumni.Province, alumni.Municipality, alumni.Barangay, alumni.Contact_Number, c.College_Name AS College, d.Department_Name AS Course')
            ->join('colleges c', 'c.College_ID = alumni.College_ID', 'left')
            ->join('departments d', 'd.Department_ID = alumni.Department_ID', 'left');

        if ($scope !== null) {
            (new \App\Services\AssignmentScopeService())->applyAlumniScope($builder, $scope, 'alumni', 'c', 'd');
        }

        $year = trim((string) ($filters['year'] ?? $filters['graduationYear'] ?? ''));
        if ($year !== '' && strtolower($year) !== 'all') {
            $builder->where('alumni.GraduationYear', $year);
        }

        $college = trim((string) ($filters['college'] ?? ''));
        if ($college !== '' && strtolower($college) !== 'all') {
            $builder->where('LOWER(c."College_Name")', strtolower($college));
        }

        $course = trim((string) ($filters['course'] ?? ''));
        if ($course !== '' && strtolower($course) !== 'all') {
            $builder->where('LOWER(d."Department_Name")', strtolower($course));
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && strtolower($status) !== 'all') {
            $builder->where('LOWER(alumni."Status"::text)', strtolower($status));
        }

        return $builder
            ->orderBy($column, $direction)
            ->get()
            ->getResultArray();
    }

    /**
     * @param array<string, mixed>|null $scope Verified scope from AssignmentScopeService
     * @return array{totalAlumni: int, totalColleges: int, totalCourses: int, totalBatches: int}
     */
    public function getOverallCounts(?array $scope = null): array
    {
        $builder = $this->builder()
            ->select('COUNT(alumni.id) AS total_alumni, COUNT(DISTINCT alumni."College_ID") AS total_colleges, COUNT(DISTINCT alumni."Department_ID") AS total_courses, COUNT(DISTINCT alumni."GraduationYear") AS total_batches', false)
            ->join('colleges c', 'c."College_ID" = alumni."College_ID"', 'left')
            ->join('departments d', 'd."Department_ID" = alumni."Department_ID"', 'left');

        if ($scope !== null) {
            (new \App\Services\AssignmentScopeService())->applyAlumniScope($builder, $scope, 'alumni', 'c', 'd');
        }

        $row = $builder->get()->getRowArray();

        return [
            'totalAlumni'   => (int) ($row['total_alumni'] ?? 0),
            'totalColleges' => (int) ($row['total_colleges'] ?? 0),
            'totalCourses'  => (int) ($row['total_courses'] ?? 0),
            'totalBatches'  => (int) ($row['total_batches'] ?? 0),
        ];
    }

    public function findByEmail(string $email): ?array
    {
        $suffixSelect = self::hasSuffixColumn() ? 'alumni.suffix, ' : '';
        $record = $this->builder()
            ->select('alumni.id, alumni.alumni_id, alumni.FirstName, alumni.LastName, ' . $suffixSelect . 'alumni.Email, alumni.GraduationYear, alumni.Status, alumni.College_ID, alumni.Department_ID, alumni.Province, alumni.Municipality, alumni.Barangay, alumni.Contact_Number, alumni.sex, alumni.birth_month, alumni.birth_date, alumni.birth_year, alumni.emergency_contact, alumni.emergency_contact_name, alumni.created_at, alumni.updated_at, c.College_Name AS College, d.Department_Name AS Course, cam.Campus AS Campus, cam.School_Name AS School_Name')
            ->join('colleges c', 'c.College_ID = alumni.College_ID', 'left')
            ->join('departments d', 'd.Department_ID = alumni.Department_ID', 'left')
            ->join('campuses cam', 'cam.Campus_ID = c.Campus_ID', 'left')
            ->where('LOWER(alumni."Email")', strtolower(trim($email)))
            ->get()
            ->getRowArray();

        return is_array($record) ? $record : null;
    }

    public function findDuplicateProfile(
        string $firstName,
        string $lastName,
        ?string $email,
        int $collegeId,
        int $departmentId,
        ?string $graduationYear = null
    ): ?array {
        $builder = $this->builder()
            ->select('alumni.id, alumni.alumni_id, alumni.FirstName, alumni.LastName, alumni.Email, alumni.GraduationYear, alumni.Status, alumni.College_ID, alumni.Department_ID, alumni.Province, alumni.Municipality, alumni.Barangay, alumni.Contact_Number, c.College_Name AS College, d.Department_Name AS Course')
            ->join('colleges c', 'c.College_ID = alumni.College_ID', 'left')
            ->join('departments d', 'd.Department_ID = alumni.Department_ID', 'left')
            ->where('LOWER("FirstName")', strtolower(trim($firstName)))
            ->where('LOWER("LastName")', strtolower(trim($lastName)))
            ->where('alumni.College_ID', $collegeId)
            ->where('alumni.Department_ID', $departmentId);

        if ($graduationYear !== null && trim($graduationYear) !== '') {
            $builder->where('TRIM(alumni."GraduationYear"::text)', trim($graduationYear));
        }

        if ($email === null || trim($email) === '') {
            $builder->where('"Email" IS NULL', null, false);
        } else {
            $builder->where('LOWER("Email")', strtolower(trim($email)));
        }

        $record = $builder->get()->getRowArray();

        return is_array($record) ? $record : null;
    }

    /**
     * @param array<string, mixed>|null $scope Verified scope from AssignmentScopeService
     */
    public function getBatchSummaries(?array $scope = null): array
    {
        $builder = $this->builder()
            ->select('alumni."GraduationYear"')
            ->selectCount('alumni.id', 'alumni_count')
            ->select("SUM(CASE WHEN LOWER(alumni.\"Status\"::text) = 'active' THEN 1 ELSE 0 END) AS active_count", false)
            ->join('colleges c', 'c."College_ID" = alumni."College_ID"', 'left')
            ->join('departments d', 'd."Department_ID" = alumni."Department_ID"', 'left')
            ->where('alumni."GraduationYear" IS NOT NULL', null, false);

        if ($scope !== null) {
            (new \App\Services\AssignmentScopeService())->applyAlumniScope($builder, $scope, 'alumni', 'c', 'd');
        }

        return $builder
            ->groupBy('alumni."GraduationYear"')
            ->orderBy('alumni."GraduationYear"', 'DESC')
            ->get()
            ->getResultArray();
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function getSignupOptions(): array
    {
        $rows = $this->builder()
            ->distinct()
            ->select('cam."Campus_ID", cam."Campus", cam."School_Name", c."College_Name" AS College, d."Department_Name" AS Course')
            ->join('colleges c', 'c."College_ID" = alumni."College_ID"', 'inner')
            ->join('campuses cam', 'cam."Campus_ID" = c."Campus_ID"', 'inner')
            ->join('departments d', 'd."Department_ID" = alumni."Department_ID"', 'inner')
            ->where('alumni."College_ID" IS NOT NULL', null, false)
            ->where('alumni."Department_ID" IS NOT NULL', null, false)
            ->get()
            ->getResultArray();

        $campusesById = [];
        $byCampus = [];
        foreach ($rows as $row) {
            $campusId = (int) ($row['Campus_ID'] ?? 0);
            $campusName = trim((string) ($row['Campus'] ?? ''));
            if ($campusName === '') {
                $campusName = trim((string) ($row['School_Name'] ?? ''));
            }
            $college = trim((string) ($row['College'] ?? ''));
            $course = trim((string) ($row['Course'] ?? ''));

            if ($campusId <= 0 || $campusName === '' || $college === '' || $course === '') {
                continue;
            }

            $campusKey = (string) $campusId;
            if (! isset($campusesById[$campusKey])) {
                $campusesById[$campusKey] = [
                    'id'   => $campusId,
                    'name' => $campusName,
                ];
            }

            if (! isset($byCampus[$campusKey])) {
                $byCampus[$campusKey] = [];
            }

            if (! array_key_exists($college, $byCampus[$campusKey])) {
                $byCampus[$campusKey][$college] = [];
            }

            if (! in_array($course, $byCampus[$campusKey][$college], true)) {
                $byCampus[$campusKey][$college][] = $course;
            }
        }

        $campuses = array_values($campusesById);
        usort($campuses, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        foreach ($byCampus as &$collegesMap) {
            ksort($collegesMap, SORT_NATURAL | SORT_FLAG_CASE);
            foreach ($collegesMap as &$courses) {
                sort($courses, SORT_NATURAL | SORT_FLAG_CASE);
            }
            unset($courses);
        }
        unset($collegesMap);

        return [
            'campuses' => $campuses,
            'byCampus' => $byCampus,
        ];
    }

    private function mapSort(string $sort): array
    {
        return match ($sort) {
            'first_name_asc' => ['FirstName', 'ASC'],
            'first_name_desc' => ['FirstName', 'DESC'],
            'year_desc' => ['GraduationYear', 'DESC'],
            'year_asc' => ['GraduationYear', 'ASC'],
            'status_asc' => ['Status', 'ASC'],
            'college_asc' => ['c.College_Name', 'ASC'],
            'course_asc' => ['d.Department_Name', 'ASC'],
            default => ['LastName', 'ASC'],
        };
    }

    /**
     * Generate a unique, official Alumni ID number (e.g. 20250001)
     */
    public function generateUniqueAlumniId(?string $graduationYear = null): string
    {
        $year = (! empty($graduationYear) && preg_match('/^\d{4}$/', $graduationYear)) ? (string) $graduationYear : date('Y');

        // Serialize per-year generation with a PostgreSQL transaction-scoped advisory lock when possible
        try {
            $lockKey = 84000000 + (int) $year;
            $this->db->query('SELECT pg_advisory_xact_lock(?)', [$lockKey]);
        } catch (\Throwable) {
            // Safe fallback to uniqueness retry loop below
        }

        $row = $this->db->query(
            "SELECT MAX(SUBSTRING(REGEXP_REPLACE(alumni_id, '[^0-9]', '', 'g') FROM 5)::bigint) AS max_seq
             FROM alumni
             WHERE alumni_id LIKE ? AND LENGTH(REGEXP_REPLACE(alumni_id, '[^0-9]', '', 'g')) >= 8",
            [$year . '%']
        )->getRowArray();

        $nextSeq = max(0, (int) ($row['max_seq'] ?? 0)) + 1;
        $candidate = $year . sprintf('%04d', $nextSeq);

        while ($this->where('alumni_id', $candidate)->countAllResults() > 0) {
            $nextSeq++;
            $candidate = $year . sprintf('%04d', $nextSeq);
        }

        return $candidate;
    }

    /**
     * Assign a unique Alumni ID number to a specific alumni record
     * Also syncs with user_accounts.account_id if an account exists for their email.
     */
    public function assignAlumniId(int $alumniId): ?string
    {
        $alumni = $this->find($alumniId);
        if (!$alumni) {
            return null;
        }

        // If alumni already has a non-empty alumni_id, return it
        $currentId = trim((string) ($alumni['alumni_id'] ?? ''));
        if ($currentId !== '') {
            return $currentId;
        }

        // Generate new unique ID based on graduation year or current year
        $gradYear = !empty($alumni['GraduationYear']) ? (string) $alumni['GraduationYear'] : null;
        $generatedId = $this->generateUniqueAlumniId($gradYear);

        // Update alumni record with generated alumni ID ONLY — do NOT couple tracer "Status" to Alumni ID fee payment
        $this->update($alumniId, [
            'alumni_id' => $generatedId,
        ]);

        // Keep user_accounts.account_id in sync if an account exists for this email
        if (!empty($alumni['Email'])) {
            $this->db->table('user_accounts')
                ->where('LOWER("Email")', strtolower(trim($alumni['Email'])))
                ->update(['account_id' => $generatedId]);
        }

        return $generatedId;
    }

    /**
     * Get total alumni count.
     */
    public function getTotalAlumni(): int
    {
        return (int) $this->countAll();
    }

    /**
     * Get active alumni count.
     */
    public function getActiveAlumni(): int
    {
        return (int) $this->where('LOWER("Status"::text)', 'active')->countAllResults();
    }
}
