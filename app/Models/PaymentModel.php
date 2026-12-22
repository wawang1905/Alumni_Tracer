<?php

namespace App\Models;

use CodeIgniter\Model;

class PaymentModel extends Model
{
    protected $table = 'payments';
    protected $primaryKey = 'id';
    protected $useAutoIncrement = true;
    protected $returnType = 'array';
    protected $useSoftDeletes = false;
    protected $protectFields = true;
    protected $allowedFields = [
        'transaction_ref',
        'alumni_id',
        'student_number',
        'payer_name',
        'payer_email',
        'payer_contact',
        'campus_id',
        'college_id',
        'payment_type',
        'payment_purpose_id',
        'description',
        'amount',
        'payment_method',
        'channel_reference',
        'status',
        'proof_file',
        'submitted_by_role',
        'coordinator_id',
        'notes',
        'verified_by',
        'verified_at',
        'created_at',
        'updated_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat = 'datetime';
    protected $createdField = 'created_at';
    protected $updatedField = 'updated_at';

    protected $validationRules = [
        'payer_name'     => 'required|max_length[200]',
        'amount'         => 'required|numeric|greater_than_equal_to[0]',
        'payment_method' => 'required|max_length[50]',
        'status'         => 'permit_empty|in_list[pending,verified,rejected,refunded]',
    ];

    protected $beforeInsert = ['standardizeFields'];
    protected $beforeUpdate = ['standardizeFields'];

    protected function standardizeFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }
        // Standardize human-readable fields only; preserve transaction_ref, channel_reference, student_number, payer_email, proof_file untouched
        if (array_key_exists('payer_name', $data['data']) && is_string($data['data']['payer_name']) && trim($data['data']['payer_name']) !== '') {
            $data['data']['payer_name'] = \App\Services\TextStandardizer::toPersonTitleCase($data['data']['payer_name']);
        }
        if (array_key_exists('description', $data['data']) && is_string($data['data']['description']) && trim($data['data']['description']) !== '') {
            $data['data']['description'] = \App\Services\TextStandardizer::toSentenceCase($data['data']['description']);
        }
        if (array_key_exists('notes', $data['data']) && is_string($data['data']['notes']) && trim($data['data']['notes']) !== '') {
            $data['data']['notes'] = \App\Services\TextStandardizer::toSentenceCase($data['data']['notes']);
        }

        return $data;
    }

    /**
     * Get payments with optional filters
     */
    public function getFilteredPayments(array $filters = []): array
    {
        $builder = $this->db->table($this->table . ' p');
        $builder->select('
            p.*,
            COALESCE(NULLIF(p.student_number, \'\'), a.alumni_id, NULLIF(ua_payer.account_id, \'\')) AS resolved_student_number,
            pp.name AS payment_purpose_name,
            pp.code AS payment_purpose_code,
            COALESCE(c."College_Name", ac."College_Name", NULLIF(ua_payer."College", \'\')) AS college_name,
            c.Abbreviation AS college_abbr,
            COALESCE(ad."Department_Name", NULLIF(ua_payer."Department", \'\')) AS department_name,
            cmp.Campus AS campus_name,
            ua.First_Name AS verifier_first_name,
            ua.Last_Name AS verifier_last_name
        ');
        $builder->join('payment_purposes pp', 'pp.id = p.payment_purpose_id', 'left');
        $builder->join('colleges c', 'c.College_ID = p.college_id', 'left');
        $builder->join('alumni a', 'a.id = p.alumni_id', 'left');
        $builder->join('colleges ac', 'ac.College_ID = a.College_ID', 'left');
        $builder->join('departments ad', 'ad.Department_ID = a.Department_ID', 'left');
        $builder->join('user_accounts ua_payer', 'LOWER(ua_payer."Email") = LOWER(p.payer_email)', 'left');
        $builder->join('campuses cmp', 'cmp.Campus_ID = p.campus_id', 'left');
        $builder->join('user_accounts ua', 'ua.id = p.verified_by', 'left');

        // Status filter
        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $builder->where('p.status', $filters['status']);
        }

        // Payment Purpose ID filter
        if (!empty($filters['payment_purpose_id']) && $filters['payment_purpose_id'] !== 'all') {
            $builder->where('p.payment_purpose_id', (int) $filters['payment_purpose_id']);
        }

        // Payment Type filter (supports purpose ID if numeric or code string)
        if (!empty($filters['payment_type']) && $filters['payment_type'] !== 'all') {
            if (is_numeric($filters['payment_type'])) {
                $builder->where('p.payment_purpose_id', (int) $filters['payment_type']);
            } else {
                $builder->where('p.payment_type', $filters['payment_type']);
            }
        }

        // College filter
        if (!empty($filters['college_id']) && $filters['college_id'] !== 'all') {
            $builder->where('p.college_id', (int) $filters['college_id']);
        }

        // Campus filter
        if (!empty($filters['campus_id']) && $filters['campus_id'] !== 'all') {
            $builder->where('p.campus_id', (int) $filters['campus_id']);
        }

        // Strict Coordinator organizational filter (supports college-wide coordinator scoping and legacy department scope)
        $coordCollegeIdFilter = !empty($filters['coordinator_college_id']) ? (int) $filters['coordinator_college_id'] : 0;
        $coordCollegeNameFilter = trim((string) ($filters['coordinator_college_name'] ?? ''));
        $deptIdFilter = !empty($filters['department_id']) ? (int) $filters['department_id'] : 0;
        $deptNameFilter = trim((string) ($filters['department_name'] ?? ''));
        $coordUserIdFilter = !empty($filters['coordinator_user_id']) ? (int) $filters['coordinator_user_id'] : 0;
        if ($coordCollegeIdFilter > 0 || $coordCollegeNameFilter !== '') {
            $builder->groupStart();
            if ($coordCollegeIdFilter > 0) {
                $builder->where('p.college_id', $coordCollegeIdFilter);
                $builder->orWhere('a."College_ID"', $coordCollegeIdFilter);
            }
            if ($coordCollegeNameFilter !== '') {
                $builder->orWhere('LOWER(c."College_Name")', strtolower($coordCollegeNameFilter));
                $builder->orWhere('LOWER(ac."College_Name")', strtolower($coordCollegeNameFilter));
                $builder->orWhere('LOWER(ua_payer."College")', strtolower($coordCollegeNameFilter));
            }
            if ($coordUserIdFilter > 0) {
                $builder->orGroupStart()
                    ->where('p.alumni_id IS NULL', null, false)
                    ->where('p.coordinator_id', $coordUserIdFilter)
                    ->groupEnd();
            }
            $builder->groupEnd();
        } elseif ($deptIdFilter > 0 || $deptNameFilter !== '') {
            $builder->groupStart();
            if ($deptIdFilter > 0) {
                $builder->where('a."Department_ID"', $deptIdFilter);
            }
            if ($deptNameFilter !== '') {
                $builder->orWhere('LOWER(ad."Department_Name")', strtolower($deptNameFilter));
                $builder->orWhere('LOWER(ua_payer."Department")', strtolower($deptNameFilter));
            }
            if ($coordUserIdFilter > 0) {
                $builder->orGroupStart()
                    ->where('p.alumni_id IS NULL', null, false)
                    ->where('p.coordinator_id', $coordUserIdFilter)
                    ->groupEnd();
            }
            $builder->groupEnd();
        }

        // Payment method filter
        if (!empty($filters['payment_method']) && $filters['payment_method'] !== 'all') {
            $builder->where('p.payment_method', $filters['payment_method']);
        }

        // Search query
        if (!empty($filters['search'])) {
            $search = mb_substr(trim((string) $filters['search']), 0, 100);
            if ($search !== '') {
                $builder->groupStart()
                    ->like('p.transaction_ref', $search)
                    ->orLike('p.payer_name', $search)
                    ->orLike('p.student_number', $search)
                    ->orLike('p.payer_email', $search)
                    ->orLike('p.channel_reference', $search)
                    ->orLike('p.description', $search)
                    ->orLike('pp.name', $search)
                    ->orLike('pp.code', $search)
                    ->groupEnd();
            }
        }

        // Date filters (strictly validated YYYY-MM-DD, sargable range predicates)
        $dateFrom = $this->normalizeIsoDate($filters['date_from'] ?? null);
        if ($dateFrom !== null) {
            $builder->where('p.created_at >=', $dateFrom . ' 00:00:00');
        }
        $dateTo = $this->normalizeIsoDate($filters['date_to'] ?? null);
        if ($dateTo !== null) {
            $nextDay = date('Y-m-d', strtotime($dateTo . ' +1 day'));
            $builder->where('p.created_at <', $nextDay . ' 00:00:00');
        }

        $builder->orderBy('p.created_at', 'DESC');

        if (!empty($filters['limit'])) {
            $builder->limit((int) $filters['limit'], (int) ($filters['offset'] ?? 0));
        }

        return $builder->get()->getResultArray();
    }

    /**
     * Get payments formatted specifically for Excel Report generation
     * Includes joined payment purposes, campus, college, and staff/user verifier names.
     */
    public function getPaymentsForExcelReport(array $filters = []): array
    {
        $builder = $this->db->table($this->table . ' p');
        $builder->select('
            p.transaction_ref,
            p.created_at,
            p.payer_name,
            COALESCE(NULLIF(p.student_number, \'\'), a.alumni_id, NULLIF(ua_payer.account_id, \'\')) AS student_number,
            p.alumni_id,
            cmp.Campus AS campus_name,
            COALESCE(c."College_Name", ac."College_Name", NULLIF(ua_payer."College", \'\')) AS college_name,
            p.payment_type,
            p.payment_purpose_id,
            pp.name AS payment_purpose_name,
            pp.code AS payment_purpose_code,
            p.amount,
            p.payment_method,
            p.channel_reference,
            p.status,
            p.submitted_by_role,
            p.verified_by,
            p.verified_at,
            p.notes,
            ua.First_Name AS ua_first_name,
            ua.Last_Name AS ua_last_name,
            st.First_Name AS st_first_name,
            st.Last_Name AS st_last_name
        ');

        // Joins with payment_purposes, campuses, colleges, alumni, user_accounts, and staffs
        $builder->join('payment_purposes pp', 'pp.id = p.payment_purpose_id', 'left');
        $builder->join('campuses cmp', 'cmp.Campus_ID = p.campus_id', 'left');
        $builder->join('colleges c', 'c.College_ID = p.college_id', 'left');
        $builder->join('alumni a', 'a.id = p.alumni_id', 'left');
        $builder->join('colleges ac', 'ac.College_ID = a.College_ID', 'left');
        $builder->join('user_accounts ua_payer', 'LOWER(ua_payer."Email") = LOWER(p.payer_email)', 'left');
        $builder->join('user_accounts ua', 'ua.id = p.verified_by', 'left');
        $builder->join('staffs st', 'st.Staff_ID = p.verified_by', 'left');

        // Date Range: From (sargable timestamp bound)
        $dateFrom = $this->normalizeIsoDate($filters['date_from'] ?? null);
        if ($dateFrom !== null) {
            $builder->where('p.created_at >=', $dateFrom . ' 00:00:00');
        }

        // Date Range: To (sargable exclusive upper bound)
        $dateTo = $this->normalizeIsoDate($filters['date_to'] ?? null);
        if ($dateTo !== null) {
            $nextDay = date('Y-m-d', strtotime($dateTo . ' +1 day'));
            $builder->where('p.created_at <', $nextDay . ' 00:00:00');
        }

        // Campus Filter
        if (!empty($filters['campus_id']) && $filters['campus_id'] !== 'all' && is_numeric($filters['campus_id'])) {
            $builder->where('p.campus_id', (int) $filters['campus_id']);
        }

        // College Filter
        if (!empty($filters['college_id']) && $filters['college_id'] !== 'all' && is_numeric($filters['college_id'])) {
            $builder->where('p.college_id', (int) $filters['college_id']);
        }

        // Payment Purpose ID Filter
        if (!empty($filters['payment_purpose_id']) && $filters['payment_purpose_id'] !== 'all') {
            $builder->where('p.payment_purpose_id', (int) $filters['payment_purpose_id']);
        }

        // Payment Type Filter
        if (!empty($filters['payment_type']) && $filters['payment_type'] !== 'all') {
            if (is_numeric($filters['payment_type'])) {
                $builder->where('p.payment_purpose_id', (int) $filters['payment_type']);
            } else {
                $builder->where('p.payment_type', trim((string) $filters['payment_type']));
            }
        }

        // Payment Method Filter
        if (!empty($filters['payment_method']) && $filters['payment_method'] !== 'all') {
            $builder->where('p.payment_method', trim((string) $filters['payment_method']));
        }

        // Payment Status Filter
        if (!empty($filters['status']) && $filters['status'] !== 'all') {
            $builder->where('p.status', trim((string) $filters['status']));
        }

        // Submitted / Recorded By Role Filter
        if (!empty($filters['submitted_by_role']) && $filters['submitted_by_role'] !== 'all') {
            $roleFilter = trim((string) $filters['submitted_by_role']);
            if ($roleFilter === 'head_admin') {
                $builder->groupStart()
                    ->where('p.submitted_by_role', 'head_admin')
                    ->orWhere('p.submitted_by_role', 'admin')
                    ->groupEnd();
            } else {
                $builder->where('p.submitted_by_role', $roleFilter);
            }
        }

        $builder->orderBy('p.created_at', 'DESC');

        return $builder->get()->getResultArray();
    }

    /**
     * Get aggregate statistics for payments
     */
    public function getPaymentStatistics(?int $campus_id = null, array $departmentScope = []): array
    {
        $builder = $this->db->table($this->table . ' p');
        $builder->join('payment_purposes pp', 'pp.id = p.payment_purpose_id', 'left');

        if ($campus_id !== null) {
            $builder->where('p.campus_id', $campus_id);
        }

        $coordCollegeIdFilter = (int) ($departmentScope['coordinator_college_id'] ?? 0);
        $coordCollegeNameFilter = trim((string) ($departmentScope['coordinator_college_name'] ?? ''));
        $deptIdFilter = (int) ($departmentScope['department_id'] ?? 0);
        $deptNameFilter = trim((string) ($departmentScope['department_name'] ?? ''));
        $coordUserIdFilter = (int) ($departmentScope['coordinator_user_id'] ?? 0);
        if ($coordCollegeIdFilter > 0 || $coordCollegeNameFilter !== '') {
            $builder->join('colleges c', 'c.College_ID = p.college_id', 'left');
            $builder->join('alumni a', 'a.id = p.alumni_id', 'left');
            $builder->join('colleges ac', 'ac.College_ID = a.College_ID', 'left');
            $builder->groupStart();
            if ($coordCollegeIdFilter > 0) {
                $builder->where('p.college_id', $coordCollegeIdFilter);
                $builder->orWhere('a."College_ID"', $coordCollegeIdFilter);
            }
            if ($coordCollegeNameFilter !== '') {
                $escapedCollege = $this->db->escape(strtolower($coordCollegeNameFilter));
                $builder->orWhere('LOWER(c."College_Name")', strtolower($coordCollegeNameFilter));
                $builder->orWhere('LOWER(ac."College_Name")', strtolower($coordCollegeNameFilter));
                $builder->orWhere(
                    'EXISTS (SELECT 1 FROM user_accounts ua_payer WHERE LOWER(ua_payer."Email") = LOWER(p.payer_email) AND LOWER(ua_payer."College") = ' . $escapedCollege . ')',
                    null,
                    false
                );
            }
            if ($coordUserIdFilter > 0) {
                $builder->orGroupStart()
                    ->where('p.alumni_id IS NULL', null, false)
                    ->where('p.coordinator_id', $coordUserIdFilter)
                    ->groupEnd();
            }
            $builder->groupEnd();
        } elseif ($deptIdFilter > 0 || $deptNameFilter !== '') {
            $builder->join('alumni a', 'a.id = p.alumni_id', 'left');
            $builder->join('departments ad', 'ad.Department_ID = a.Department_ID', 'left');
            $builder->groupStart();
            if ($deptIdFilter > 0) {
                $builder->where('a."Department_ID"', $deptIdFilter);
            }
            if ($deptNameFilter !== '') {
                $escapedDept = $this->db->escape(strtolower($deptNameFilter));
                $builder->orWhere('LOWER(ad."Department_Name")', strtolower($deptNameFilter));
                $builder->orWhere(
                    'EXISTS (SELECT 1 FROM user_accounts ua_payer WHERE LOWER(ua_payer."Email") = LOWER(p.payer_email) AND LOWER(ua_payer."Department") = ' . $escapedDept . ')',
                    null,
                    false
                );
            }
            if ($coordUserIdFilter > 0) {
                $builder->orGroupStart()
                    ->where('p.alumni_id IS NULL', null, false)
                    ->where('p.coordinator_id', $coordUserIdFilter)
                    ->groupEnd();
            }
            $builder->groupEnd();
        }

        $builder->select("
            COALESCE(SUM(CASE WHEN p.status = 'verified' THEN p.amount ELSE 0 END), 0) AS total_revenue,
            COALESCE(SUM(CASE WHEN p.status = 'pending' THEN p.amount ELSE 0 END), 0) AS pending_revenue,
            COUNT(*)::int AS total_transactions,
            SUM(CASE WHEN p.status = 'verified' THEN 1 ELSE 0 END)::int AS verified_count,
            SUM(CASE WHEN p.status = 'pending' THEN 1 ELSE 0 END)::int AS pending_count,
            SUM(CASE WHEN p.status = 'rejected' THEN 1 ELSE 0 END)::int AS rejected_count,
            SUM(CASE WHEN COALESCE(NULLIF(pp.code, ''), p.payment_type::text) = 'alumni_id' THEN 1 ELSE 0 END)::int AS alumni_id_count,
            SUM(CASE WHEN COALESCE(NULLIF(pp.code, ''), p.payment_type::text) = 'event_fee' THEN 1 ELSE 0 END)::int AS events_count,
            SUM(CASE WHEN COALESCE(NULLIF(pp.code, ''), p.payment_type::text) = 'membership' THEN 1 ELSE 0 END)::int AS memberships_count,
            SUM(CASE WHEN COALESCE(NULLIF(pp.code, ''), p.payment_type::text) NOT IN ('alumni_id', 'event_fee', 'membership') THEN 1 ELSE 0 END)::int AS services_count
        ", false);
        $agg = $builder->get()->getRowArray() ?? [];

        return [
            'total_revenue'      => (float) ($agg['total_revenue'] ?? 0),
            'pending_revenue'    => (float) ($agg['pending_revenue'] ?? 0),
            'total_transactions' => (int) ($agg['total_transactions'] ?? 0),
            'verified_count'     => (int) ($agg['verified_count'] ?? 0),
            'pending_count'      => (int) ($agg['pending_count'] ?? 0),
            'rejected_count'     => (int) ($agg['rejected_count'] ?? 0),
            'alumni_id_count'    => (int) ($agg['alumni_id_count'] ?? 0),
            'events_count'       => (int) ($agg['events_count'] ?? 0),
            'memberships_count'  => (int) ($agg['memberships_count'] ?? 0),
            'services_count'     => (int) ($agg['services_count'] ?? 0),
        ];
    }

    /**
     * Generate cryptographically unique transaction reference with collision retry.
     */
    public function generateTransactionRef(): string
    {
        $year = date('Y');
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $suffix = strtoupper(bin2hex(random_bytes(4)));
            $ref = "TXN-{$year}-{$suffix}";
            if ($this->where('transaction_ref', $ref)->countAllResults() === 0) {
                return $ref;
            }
        }

        return 'TXN-' . $year . '-' . strtoupper(bin2hex(random_bytes(6)));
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
}
