<?php

namespace App\Services;

use App\Models\CampusModel;
use App\Models\CollegeModel;
use App\Models\DepartmentModel;
use App\Models\UserAccountModel;
use CodeIgniter\Database\BaseBuilder;

/**
 * Centralized Campus, College, and Department assignment verification and
 * data-scoping service for Head Admins and Coordinators.
 *
 * Hierarchy (discriminated scopeType returned by resolveCurrentUserScope):
 * - Developer:   scopeType = 'global'  (unrestricted)
 * - Head Admin:  scopeType = 'campus'  (Assigned Campus -> All Colleges -> All Departments)
 * - Coordinator: scopeType = 'college' (Assigned Campus -> Assigned College -> All Departments in College)
 * - Alumni:      scopeType = 'self'    (Strictly own alumni record only — NEVER null/global)
 * - Invalid/Unauth: scopeType = 'denied' (fail-closed)
 */
class AssignmentScopeService
{
    private CampusModel $campusModel;
    private CollegeModel $collegeModel;
    private DepartmentModel $departmentModel;
    private UserAccountModel $userAccountModel;

    public function __construct()
    {
        $this->campusModel = new CampusModel();
        $this->collegeModel = new CollegeModel();
        $this->departmentModel = new DepartmentModel();
        $this->userAccountModel = new UserAccountModel();
    }

    /**
     * Validate a Head Admin's campus assignment against the database.
     *
     * @param array<string, mixed> $userRow
     * @return array<string, mixed>
     */
    public function validateHeadAdminAssignment(array $userRow): array
    {
        $rawCampus = trim((string) ($userRow['Campus'] ?? ''));
        if ($rawCampus === '') {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => 'head_admin',
                'code'      => 'missing_campus',
                'message'   => 'Your account has not been assigned to a campus. Please contact the Developer.',
            ];
        }

        $campusRow = $this->findCampusRecord($rawCampus);
        if (! is_array($campusRow)) {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => 'head_admin',
                'code'      => 'invalid_campus',
                'message'   => 'Your assigned campus is invalid or no longer exists. Please contact the Developer.',
            ];
        }

        $campusId = (int) ($campusRow['Campus_ID'] ?? 0);
        if ($campusId <= 0) {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => 'head_admin',
                'code'      => 'invalid_campus',
                'message'   => 'Your assigned campus is invalid or no longer exists. Please contact the Developer.',
            ];
        }

        $colleges = $this->collegeModel->findByCampusId($campusId);
        $collegeIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row): int => (int) ($row['College_ID'] ?? 0),
            $colleges
        ))));

        $departments = $this->departmentModel->findByCampusId($campusId);
        $departmentIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row): int => (int) ($row['Department_ID'] ?? 0),
            $departments
        ))));

        return [
            'scopeType'       => 'campus',
            'valid'           => true,
            'role'            => 'head_admin',
            'campus_id'       => $campusId,
            'campus_name'     => trim((string) ($campusRow['Campus'] ?? '')),
            'college_id'      => null,
            'college_name'    => '',
            'department_id'   => null,
            'department_name' => '',
            'college_ids'     => $collegeIds,
            'department_ids'  => $departmentIds,
        ];
    }

    /**
     * Validate a Coordinator's Campus -> College -> Department assignment hierarchy.
     *
     * @param array<string, mixed> $userRow
     * @return array<string, mixed>
     */
    public function validateCoordinatorAssignment(array $userRow): array
    {
        $rawCampus = trim((string) ($userRow['Campus'] ?? ''));
        if ($rawCampus === '') {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => 'coordinator',
                'code'      => 'missing_campus',
                'message'   => 'Your account has not been assigned to a campus. Please contact your Head Admin or Developer.',
            ];
        }

        $campusRow = $this->findCampusRecord($rawCampus);
        if (! is_array($campusRow) || (int) ($campusRow['Campus_ID'] ?? 0) <= 0) {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => 'coordinator',
                'code'      => 'invalid_campus',
                'message'   => 'Your assigned campus is invalid or no longer exists. Please contact your Head Admin or Developer.',
            ];
        }
        $campusId = (int) $campusRow['Campus_ID'];

        $rawCollege = trim((string) ($userRow['College'] ?? ''));
        if ($rawCollege === '') {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => 'coordinator',
                'code'      => 'missing_college',
                'message'   => 'Your account has not been assigned to a college. Please contact your Head Admin.',
            ];
        }

        // First look for the college within the assigned campus; if not found, check globally to give a precise hierarchy error
        $collegeRow = $this->findCollegeRecord($rawCollege, $campusId);
        if (! is_array($collegeRow)) {
            $anyCollege = $this->findCollegeRecord($rawCollege, null);
            if (is_array($anyCollege)) {
                return [
                    'scopeType' => 'denied',
                    'valid'     => false,
                    'role'      => 'coordinator',
                    'code'      => 'college_campus_mismatch',
                    'message'   => 'Your assigned college does not belong to your assigned campus. Please contact your Head Admin.',
                ];
            }

            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => 'coordinator',
                'code'      => 'invalid_college',
                'message'   => 'Your assigned college is invalid or no longer exists. Please contact your Head Admin.',
            ];
        }

        $collegeId = (int) ($collegeRow['College_ID'] ?? 0);
        if ($collegeId <= 0 || (int) ($collegeRow['Campus_ID'] ?? 0) !== $campusId) {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => 'coordinator',
                'code'      => 'college_campus_mismatch',
                'message'   => 'Your assigned college does not belong to your assigned campus. Please contact your Head Admin.',
            ];
        }

        // Gather all departments belonging to the coordinator's assigned college on this campus.
        $deptRows = $this->departmentModel->builder()
            ->where('"Campus_ID"', $campusId)
            ->where('"College_ID"', $collegeId)
            ->get()
            ->getResultArray();

        $departmentIds = array_values(array_unique(array_filter(array_map(
            static fn (array $row): int => (int) ($row['Department_ID'] ?? 0),
            $deptRows
        ))));

        // Coordinators are scoped by Campus -> College and oversee ALL departments under their assigned college.
        return [
            'scopeType'       => 'college',
            'valid'           => true,
            'role'            => 'coordinator',
            'campus_id'       => $campusId,
            'campus_name'     => trim((string) ($campusRow['Campus'] ?? '')),
            'college_id'      => $collegeId,
            'college_name'    => trim((string) ($collegeRow['College_Name'] ?? '')),
            'department_id'   => null,
            'department_name' => '',
            'college_ids'     => [$collegeId],
            'department_ids'  => $departmentIds,
        ];
    }

    /**
     * Resolve and revalidate the current logged-in user's organizational scope
     * from the database. Always returns an explicit discriminated scope array
     * (never null) so callers fail closed on alumni or invalid sessions.
     *
     * Discriminated `scopeType` values:
     * - 'global'  (Developer only)
     * - 'campus'  (Head Admin / Staff)
     * - 'college' (Coordinator)
     * - 'self'    (Alumni — strictly own record only)
     * - 'denied'  (Unauthenticated, missing account, unknown role, or invalid assignment)
     *
     * @return array<string, mixed>
     */
    public function resolveCurrentUserScope(): array
    {
        helper('role');

        $authUser = session('auth_user');
        if (! is_array($authUser)) {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => '',
                'code'      => 'unauthenticated',
                'message'   => 'Unauthorized. Please log in.',
            ];
        }

        $role = normalize_role((string) ($authUser['role'] ?? ''));
        $email = strtolower(trim((string) ($authUser['email'] ?? '')));

        if (is_developer_role($role)) {
            return [
                'scopeType'       => 'global',
                'valid'           => true,
                'role'            => 'developer',
                'email'           => $email,
                'campus_id'       => null,
                'campus_name'     => '',
                'college_id'      => null,
                'college_name'    => '',
                'department_id'   => null,
                'department_name' => '',
                'college_ids'     => [],
                'department_ids'  => [],
            ];
        }

        if ($role === 'alumni') {
            $accountId = trim((string) ($authUser['account_id'] ?? $authUser['alumni_id'] ?? ''));
            if ($email === '' && $accountId === '') {
                return [
                    'scopeType' => 'denied',
                    'valid'     => false,
                    'role'      => 'alumni',
                    'code'      => 'missing_identity',
                    'message'   => 'Unable to verify your alumni identity. Please log in again.',
                ];
            }

            return [
                'scopeType'       => 'self',
                'valid'           => true,
                'role'            => 'alumni',
                'email'           => $email,
                'account_id'      => $accountId,
                'campus_id'       => null,
                'campus_name'     => '',
                'college_id'      => null,
                'college_name'    => '',
                'department_id'   => null,
                'department_name' => '',
                'college_ids'     => [],
                'department_ids'  => [],
            ];
        }

        if ($email === '') {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => $role,
                'code'      => 'missing_account',
                'message'   => 'Unable to verify your account assignment. Please log in again.',
            ];
        }

        $userRow = $this->userAccountModel->findByEmail($email);
        if (! is_array($userRow)) {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => $role,
                'code'      => 'missing_account',
                'message'   => 'Your account could not be found. Please contact the Developer.',
            ];
        }

        $accountStatus = strtolower(trim((string) ($userRow['status'] ?? 'active')));
        if (in_array($accountStatus, ['locked', 'inactive', 'suspended', 'disabled'], true)) {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => $role,
                'code'      => 'account_inactive',
                'message'   => 'Your account has been locked or deactivated. Please contact an administrator.',
            ];
        }

        $dbRole = normalize_role((string) ($userRow['Role'] ?? $role));
        if (is_developer_role($dbRole)) {
            return [
                'scopeType'       => 'global',
                'valid'           => true,
                'role'            => 'developer',
                'email'           => $email,
                'campus_id'       => null,
                'campus_name'     => '',
                'college_id'      => null,
                'college_name'    => '',
                'department_id'   => null,
                'department_name' => '',
                'college_ids'     => [],
                'department_ids'  => [],
            ];
        }

        if ($dbRole === 'coordinator') {
            $scope = $this->validateCoordinatorAssignment($userRow);
        } elseif (is_staff_role($dbRole)) {
            $scope = $this->validateHeadAdminAssignment($userRow);
        } elseif ($dbRole === 'alumni') {
            return [
                'scopeType'       => 'self',
                'valid'           => true,
                'role'            => 'alumni',
                'email'           => $email,
                'account_id'      => trim((string) ($userRow['account_id'] ?? '')),
                'campus_id'       => null,
                'campus_name'     => '',
                'college_id'      => null,
                'college_name'    => '',
                'department_id'   => null,
                'department_name' => '',
                'college_ids'     => [],
                'department_ids'  => [],
            ];
        } else {
            return [
                'scopeType' => 'denied',
                'valid'     => false,
                'role'      => $dbRole,
                'code'      => 'unsupported_role',
                'message'   => 'Your account role does not have permission to access this resource.',
            ];
        }

        if (($scope['valid'] ?? false) === true) {
            $this->syncScopeToSession($authUser, $scope);
        }

        return $scope;
    }

    public function isGlobalScope(?array $scope): bool
    {
        return is_array($scope)
            && ($scope['valid'] ?? false) === true
            && ($scope['scopeType'] ?? '') === 'global';
    }

    public function isOrgScoped(?array $scope): bool
    {
        return is_array($scope)
            && ($scope['valid'] ?? false) === true
            && in_array((string) ($scope['scopeType'] ?? ''), ['campus', 'college'], true);
    }

    public function isSelfScope(?array $scope): bool
    {
        return is_array($scope)
            && ($scope['valid'] ?? false) === true
            && ($scope['scopeType'] ?? '') === 'self';
    }

    public function isDeniedScope(?array $scope): bool
    {
        return ! is_array($scope)
            || ($scope['valid'] ?? false) !== true
            || ($scope['scopeType'] ?? 'denied') === 'denied';
    }

    public function isAdminOrGlobalScope(?array $scope): bool
    {
        return $this->isGlobalScope($scope) || $this->isOrgScoped($scope);
    }

    /**
     * Apply organizational or self scope to an alumni Query Builder.
     * Assumes $alumniAlias is the alumni table alias, and optional $collegeAlias / $deptAlias
     * are joined when provided. Fails closed on denied/unknown scopes.
     *
     * @param array<string, mixed> $scope
     */
    public function applyAlumniScope(
        BaseBuilder $builder,
        array $scope,
        string $alumniAlias = 'alumni',
        ?string $collegeAlias = 'c',
        ?string $deptAlias = 'd'
    ): void {
        if ($this->isDeniedScope($scope)) {
            $builder->where('1 = 0', null, false);
            return;
        }

        $scopeType = (string) ($scope['scopeType'] ?? '');
        if ($scopeType === 'global') {
            return;
        }

        if ($scopeType === 'self') {
            $email = strtolower(trim((string) ($scope['email'] ?? '')));
            $accountId = trim((string) ($scope['account_id'] ?? ''));
            if ($email !== '') {
                $builder->where("LOWER(TRIM(COALESCE({$alumniAlias}.\"Email\", '')))", $email);
            } elseif ($accountId !== '') {
                $builder->where("{$alumniAlias}.alumni_id", $accountId);
            } else {
                $builder->where('1 = 0', null, false);
            }
            return;
        }

        $campusId = (int) ($scope['campus_id'] ?? 0);

        if ($scopeType === 'college' || ($scope['role'] ?? '') === 'coordinator') {
            $collegeId = (int) ($scope['college_id'] ?? 0);

            if ($campusId <= 0 || $collegeId <= 0) {
                $builder->where('1 = 0', null, false);
                return;
            }

            $builder->where("{$alumniAlias}.\"College_ID\"", $collegeId);
            if ($collegeAlias !== null && $collegeAlias !== '') {
                $builder->where("{$collegeAlias}.\"Campus_ID\"", $campusId);
            }
            return;
        }

        if ($scopeType === 'campus' || ($scope['role'] ?? '') === 'head_admin') {
            if ($campusId <= 0) {
                $builder->where('1 = 0', null, false);
                return;
            }

            $collegeIds = $scope['college_ids'] ?? [];
            if ($collegeAlias !== null && $collegeAlias !== '') {
                $builder->where("{$collegeAlias}.\"Campus_ID\"", $campusId);
            } elseif (is_array($collegeIds) && $collegeIds !== []) {
                $builder->whereIn("{$alumniAlias}.\"College_ID\"", $collegeIds);
            } else {
                $builder->where('1 = 0', null, false);
            }
            return;
        }

        // Fail closed for any unrecognized scopeType
        $builder->where('1 = 0', null, false);
    }

    /**
     * Check whether an alumni record belongs to the given verified scope.
     *
     * @param array<string, mixed> $alumniRow
     * @param array<string, mixed> $scope
     */
    public function isAlumniInScope(array $alumniRow, array $scope): bool
    {
        if ($this->isDeniedScope($scope)) {
            return false;
        }

        $scopeType = (string) ($scope['scopeType'] ?? '');
        if ($scopeType === 'global') {
            return true;
        }

        if ($scopeType === 'self') {
            $scopeEmail = strtolower(trim((string) ($scope['email'] ?? '')));
            $rowEmail = strtolower(trim((string) ($alumniRow['Email'] ?? $alumniRow['email'] ?? '')));
            if ($scopeEmail !== '' && $rowEmail !== '' && $scopeEmail === $rowEmail) {
                return true;
            }
            $scopeAccountId = trim((string) ($scope['account_id'] ?? ''));
            $rowAccountId = trim((string) ($alumniRow['alumni_id'] ?? ''));
            return $scopeAccountId !== '' && $rowAccountId !== '' && $scopeAccountId === $rowAccountId;
        }

        $alumniCollegeId = (int) ($alumniRow['College_ID'] ?? $alumniRow['college_id'] ?? 0);
        $alumniDeptId = (int) ($alumniRow['Department_ID'] ?? $alumniRow['department_id'] ?? 0);

        if ($scopeType === 'college' || ($scope['role'] ?? '') === 'coordinator') {
            return $alumniCollegeId > 0
                && $alumniCollegeId === (int) ($scope['college_id'] ?? 0);
        }

        if ($scopeType === 'campus' || ($scope['role'] ?? '') === 'head_admin') {
            $allowedColleges = $scope['college_ids'] ?? [];
            $allowedDepts = $scope['department_ids'] ?? [];

            if ($alumniCollegeId > 0 && in_array($alumniCollegeId, $allowedColleges, true)) {
                return true;
            }
            if ($alumniDeptId > 0 && in_array($alumniDeptId, $allowedDepts, true)) {
                return true;
            }

            return false;
        }

        return false;
    }

    /**
     * Check whether a college ID is within the verified scope.
     *
     * @param array<string, mixed> $scope
     */
    public function isCollegeInScope(int $collegeId, array $scope): bool
    {
        if ($this->isDeniedScope($scope) || $collegeId <= 0) {
            return false;
        }

        if ($this->isGlobalScope($scope)) {
            return true;
        }

        return in_array($collegeId, $scope['college_ids'] ?? [], true);
    }

    /**
     * Check whether a department ID (and optionally college ID) is within the verified scope.
     *
     * @param array<string, mixed> $scope
     */
    public function isDepartmentInScope(int $departmentId, array $scope, ?int $collegeId = null): bool
    {
        if ($this->isDeniedScope($scope) || $departmentId <= 0) {
            return false;
        }

        if ($this->isGlobalScope($scope)) {
            return true;
        }

        if (! in_array($departmentId, $scope['department_ids'] ?? [], true)) {
            return false;
        }

        if ($collegeId !== null && ! $this->isCollegeInScope($collegeId, $scope)) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findCampusRecord(string $rawCampus): ?array
    {
        if (ctype_digit($rawCampus) && (int) $rawCampus > 0) {
            return $this->campusModel->findById((int) $rawCampus);
        }

        $row = $this->campusModel
            ->where('LOWER("Campus")', strtolower($rawCampus))
            ->first();

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findCollegeRecord(string $rawCollege, ?int $campusId): ?array
    {
        $builder = $this->collegeModel->builder();
        if (ctype_digit($rawCollege) && (int) $rawCollege > 0) {
            $builder->where('"College_ID"', (int) $rawCollege);
        } else {
            $builder->where('LOWER("College_Name")', strtolower($rawCollege));
        }

        if ($campusId !== null && $campusId > 0) {
            $builder->where('"Campus_ID"', $campusId);
        }

        $row = $builder->get()->getRowArray();

        return is_array($row) ? $row : null;
    }

    /**
     * Keep session assignment metadata synced with verified database values.
     *
     * @param array<string, mixed> $authUser
     * @param array<string, mixed> $scope
     */
    private function syncScopeToSession(array $authUser, array $scope): void
    {
        $updated = $authUser;
        $updated['campus'] = (string) ($scope['campus_id'] ?? '');
        $updated['campus_id'] = (int) ($scope['campus_id'] ?? 0);
        $updated['campus_name'] = (string) ($scope['campus_name'] ?? '');

        if (($scope['role'] ?? '') === 'coordinator') {
            $updated['college'] = (string) ($scope['college_name'] ?? '');
            $updated['college_id'] = (int) ($scope['college_id'] ?? 0);
            $updated['department'] = (string) ($scope['department_name'] ?? '');
            $updated['department_id'] = ! empty($scope['department_id']) ? (int) $scope['department_id'] : null;
        } else {
            $updated['college_id'] = null;
            $updated['department_id'] = null;
        }

        if ($updated !== $authUser) {
            session()->set('auth_user', $updated);
        }
    }
}
