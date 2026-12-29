<?php

namespace App\Services;

use App\Models\CampusModel;
use App\Models\CollegeModel;
use App\Models\DepartmentModel;
use App\Models\StaffModel;
use App\Models\UserAccountModel;

/**
 * Keeps `public.staffs` synchronized with staff/admin/coordinator lifecycle
 * changes in `public.user_accounts` and resolves reviewer Staff_ID records
 * cleanly for `response_reviews`.
 */
class StaffSyncService
{
    private StaffModel $staffModel;
    private UserAccountModel $userAccountModel;
    private CampusModel $campusModel;
    private CollegeModel $collegeModel;
    private DepartmentModel $departmentModel;

    public function __construct()
    {
        $this->staffModel       = new StaffModel();
        $this->userAccountModel = new UserAccountModel();
        $this->campusModel      = new CampusModel();
        $this->collegeModel     = new CollegeModel();
        $this->departmentModel  = new DepartmentModel();
    }

    /**
     * Upsert a `staffs` row from a `user_accounts` payload (Head Admin, Coordinator, Department Staff).
     * Skips alumni accounts and campus-less accounts (since `staffs.Campus_ID` is NOT NULL).
     * If a previously-synced staff member is unassigned from their campus, removes or deactivates their row.
     *
     * @param array<string, mixed> $userAccount
     * @param array<string, mixed> $extra Optional explicit overrides (`college_id`, `department_id`, `contact_number`, `position`)
     */
    public function syncFromUserAccount(array $userAccount, ?string $previousEmail = null, array $extra = []): ?int
    {
        helper('role');

        $email = strtolower(trim((string) ($userAccount['Email'] ?? $userAccount['email'] ?? '')));
        $prevEmail = strtolower(trim((string) ($previousEmail ?? '')));
        if ($email === '') {
            return null;
        }

        $rawRole = (string) ($userAccount['Role'] ?? $userAccount['role'] ?? '');
        $staffRole = $this->mapToStaffRoleEnum($rawRole);
        if ($staffRole === null) {
            return null;
        }

        $campusId = $this->resolveCampusId($extra['campus_id'] ?? $userAccount['Campus'] ?? $userAccount['campus'] ?? null);

        // Locate any existing staff row by previous email first (handles email renames in place), then current email
        $existing = null;
        if ($prevEmail !== '' && $prevEmail !== $email) {
            $existing = $this->staffModel->findByEmail($prevEmail);
        }
        if ($existing === null) {
            $existing = $this->staffModel->findByEmail($email);
        }

        // `staffs.Campus_ID` is NOT NULL — skip creating rows for unassigned/global accounts
        if ($campusId === null || $campusId <= 0) {
            if (is_array($existing)) {
                $this->removeOrDeactivateStaffRow($existing);
            }
            return null;
        }

        // Resolve optional College_ID and Department_ID strictly within the assigned campus
        $collegeId = null;
        $departmentId = null;
        if ($staffRole !== 'Head Admin' && $staffRole !== 'Developer') {
            $collegeId = $this->resolveCollegeId(
                $campusId,
                $extra['college_id'] ?? null,
                (string) ($userAccount['College'] ?? $userAccount['college'] ?? '')
            );
            if ($collegeId !== null && $collegeId > 0) {
                $departmentId = $this->resolveDepartmentId(
                    $campusId,
                    $collegeId,
                    $extra['department_id'] ?? null,
                    (string) ($userAccount['Department'] ?? $userAccount['department'] ?? '')
                );
            }
        }

        $firstName = trim((string) ($userAccount['First_Name'] ?? $userAccount['first_name'] ?? ''));
        $lastName = trim((string) ($userAccount['Last_Name'] ?? $userAccount['last_name'] ?? ''));
        if ($firstName === '' && $lastName === '') {
            $fallbackName = trim((string) ($userAccount['name'] ?? ''));
            if ($fallbackName !== '') {
                $parts = preg_split('/\s+/', $fallbackName, 2);
                $firstName = $parts[0] ?? 'Staff';
                $lastName = $parts[1] ?? 'Member';
            } else {
                $firstName = $staffRole === 'Head Admin' ? 'Head' : 'Program';
                $lastName = $staffRole === 'Head Admin' ? 'Admin' : 'Coordinator';
            }
        }
        if ($firstName === '') {
            $firstName = 'Staff';
        }
        if ($lastName === '') {
            $lastName = 'Member';
        }

        $hasMiddleKey = array_key_exists('Middle_Name', $userAccount) || array_key_exists('middle_name', $userAccount);
        $middleName = $hasMiddleKey
            ? trim((string) ($userAccount['Middle_Name'] ?? $userAccount['middle_name'] ?? ''))
            : (is_array($existing) ? trim((string) ($existing['Middle_Name'] ?? '')) : '');

        $hasSuffixKey = array_key_exists('Suffix', $userAccount) || array_key_exists('suffix', $userAccount);
        $suffix = $hasSuffixKey
            ? trim((string) ($userAccount['Suffix'] ?? $userAccount['suffix'] ?? ''))
            : (is_array($existing) ? trim((string) ($existing['Suffix'] ?? '')) : '');

        $contactNumber = array_key_exists('contact_number', $extra)
            ? trim((string) ($extra['contact_number'] ?? ''))
            : (is_array($existing) ? trim((string) ($existing['Contact_Number'] ?? '')) : '');

        $defaultPosition = $this->defaultPositionForRole($staffRole);
        if (array_key_exists('position', $extra) && trim((string) $extra['position']) !== '') {
            $position = trim((string) $extra['position']);
        } elseif (
            is_array($existing)
            && trim((string) ($existing['Position'] ?? '')) !== ''
            && (string) ($existing['Role'] ?? '') === $staffRole
        ) {
            $position = trim((string) $existing['Position']);
        } else {
            $position = $defaultPosition;
        }

        $status = $this->mapToStaffStatusEnum((string) ($userAccount['status'] ?? $userAccount['Status'] ?? 'Active'));

        $payload = [
            'Campus_ID'      => $campusId,
            'College_ID'     => $collegeId,
            'Department_ID'  => $departmentId,
            'First_Name'     => $firstName,
            'Middle_Name'    => $middleName !== '' ? $middleName : null,
            'Last_Name'      => $lastName,
            'Suffix'         => $suffix !== '' ? $suffix : null,
            'Email'          => $email,
            'Contact_Number' => $contactNumber !== '' ? $contactNumber : null,
            'Position'       => $position,
            'Role'           => $staffRole,
            'Status'         => $status,
        ];

        if (is_array($existing) && isset($existing['Staff_ID'])) {
            $staffId = (int) $existing['Staff_ID'];

            // Guard against a conflicting row if renaming to an email that already has a separate staffs row
            if ($prevEmail !== '' && $prevEmail !== $email) {
                $collision = $this->staffModel->findByEmail($email);
                if (is_array($collision) && (int) $collision['Staff_ID'] !== $staffId) {
                    $this->removeOrDeactivateStaffRow($collision);
                }
            }

            $this->staffModel->update($staffId, $payload);

            return $staffId;
        }

        $insertedId = $this->staffModel->insert($payload);

        return $insertedId !== false ? (int) $insertedId : null;
    }

    /**
     * Reload a user from `user_accounts` by email and sync into `staffs`.
     *
     * @param array<string, mixed> $extra
     */
    public function syncByEmail(string $email, ?string $previousEmail = null, array $extra = []): ?int
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return null;
        }

        $userRow = $this->userAccountModel->findByEmail($normalized);
        if (! is_array($userRow)) {
            if ($previousEmail !== null && trim($previousEmail) !== '') {
                $this->removeOrDeactivateByEmail($previousEmail);
            }
            $this->removeOrDeactivateByEmail($normalized);
            return null;
        }

        return $this->syncFromUserAccount($userRow, $previousEmail, $extra);
    }

    /**
     * Sync only the Active/Inactive status of a staff member by email.
     * Creates the `staffs` row from `user_accounts` if it didn't exist yet.
     */
    public function syncStatusByEmail(string $email, string $status): void
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return;
        }

        $existing = $this->staffModel->findByEmail($normalized);
        if (is_array($existing) && isset($existing['Staff_ID'])) {
            $this->staffModel->update((int) $existing['Staff_ID'], [
                'Status' => $this->mapToStaffStatusEnum($status),
            ]);
            return;
        }

        $this->syncByEmail($normalized);
    }

    /**
     * Remove a `staffs` record when the backing account is deleted or unassigned.
     * If `response_reviews` references this `Staff_ID`, marks it Inactive and clears
     * college/department links instead of violating the foreign key constraint.
     */
    public function removeOrDeactivateByEmail(string $email): void
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return;
        }

        $existing = $this->staffModel->findByEmail($normalized);
        if (is_array($existing)) {
            $this->removeOrDeactivateStaffRow($existing);
        }
    }

    /**
     * Ensure a valid `staffs.Staff_ID` exists for a survey response reviewer (Coordinator or Head Admin).
     *
     * @param array<string, mixed> $authUser Session `auth_user` array
     */
    public function ensureReviewerStaffId(array $authUser): int
    {
        helper('role');

        $email = strtolower(trim((string) ($authUser['email'] ?? '')));
        if ($email !== '') {
            $existing = $this->staffModel->findByEmail($email);
            if (is_array($existing) && isset($existing['Staff_ID'])) {
                return (int) $existing['Staff_ID'];
            }

            // Try syncing from authoritative user_accounts first
            $syncedId = $this->syncByEmail($email);
            if ($syncedId !== null && $syncedId > 0) {
                return $syncedId;
            }
        }

        // Fallback when user is authenticated via session without a matching/campus-bound user_accounts row
        $rawRole = (string) ($authUser['role'] ?? 'coordinator');
        $staffRole = $this->mapToStaffRoleEnum($rawRole) ?? 'Coordinator';
        $campusId = $this->resolveCampusId($authUser['campus'] ?? null);
        if ($campusId === null || $campusId <= 0) {
            $firstCampus = $this->campusModel->orderBy('Campus_ID', 'ASC')->first();
            $campusId = is_array($firstCampus) ? (int) ($firstCampus['Campus_ID'] ?? 0) : 0;
        }
        if ($campusId <= 0) {
            throw new \RuntimeException('No valid campus exists to register reviewer in staffs table.');
        }

        $collegeId = ($staffRole === 'Coordinator' || $staffRole === 'Department Staff')
            ? $this->resolveCollegeId($campusId, null, (string) ($authUser['college'] ?? ''))
            : null;

        $firstName = trim((string) ($authUser['first_name'] ?? ''));
        $lastName = trim((string) ($authUser['last_name'] ?? ''));
        if ($firstName === '' && $lastName === '') {
            $name = trim((string) ($authUser['name'] ?? ''));
            $parts = preg_split('/\s+/', $name, 2);
            $firstName = $parts[0] ?? ($staffRole === 'Head Admin' ? 'Head' : 'Coordinator');
            $lastName = $parts[1] ?? 'User';
        }

        $fallbackEmail = $email !== ''
            ? $email
            : ('staff_' . (int) ($authUser['id'] ?? time()) . '@ustp.edu.ph');

        $insertedId = $this->staffModel->insert([
            'Campus_ID'     => $campusId,
            'College_ID'    => $collegeId,
            'Department_ID' => null,
            'First_Name'    => $firstName !== '' ? $firstName : 'Staff',
            'Last_Name'     => $lastName !== '' ? $lastName : 'User',
            'Email'         => $fallbackEmail,
            'Position'      => $this->defaultPositionForRole($staffRole),
            'Role'          => $staffRole,
            'Status'        => 'Active',
        ]);

        if ($insertedId === false || (int) $insertedId <= 0) {
            throw new \RuntimeException('Unable to create reviewer record in staffs table.');
        }

        return (int) $insertedId;
    }

    /**
     * Backfill all campus-assigned Head Admin, Coordinator, and Department Staff
     * accounts from `user_accounts` into `staffs` (idempotent).
     *
     * @return array{synced: int, skipped: int, details: list<string>}
     */
    public function backfillFromUserAccounts(): array
    {
        $rows = $this->userAccountModel
            ->where('LOWER(COALESCE("Role", \'\')) <>', 'alumni')
            ->orderBy('id', 'ASC')
            ->findAll();

        $synced = 0;
        $skipped = 0;
        $details = [];

        foreach ($rows as $row) {
            $email = strtolower(trim((string) ($row['Email'] ?? '')));
            $role = trim((string) ($row['Role'] ?? ''));
            $staffId = $this->syncFromUserAccount($row);
            if ($staffId !== null && $staffId > 0) {
                $synced++;
                $details[] = "Synced {$email} ({$role}) -> Staff_ID #{$staffId}";
            } else {
                $skipped++;
                $details[] = "Skipped {$email} ({$role}) [no campus assignment or non-staff role]";
            }
        }

        return [
            'synced'  => $synced,
            'skipped' => $skipped,
            'details' => $details,
        ];
    }

    /**
     * Clean up `staffs` rows belonging to a campus before campus deletion.
     * Returns false if any staff row in that campus is locked by `response_reviews`.
     */
    public function cleanupForCampusDeletion(int $campusId): bool
    {
        if ($campusId <= 0) {
            return true;
        }

        $db = \Config\Database::connect();
        $staffRows = $db->table('staffs')
            ->select('"Staff_ID"')
            ->where('"Campus_ID"', $campusId)
            ->get()
            ->getResultArray();

        if ($staffRows === []) {
            return true;
        }

        $staffIds = array_map(static fn (array $r): int => (int) $r['Staff_ID'], $staffRows);
        $reviewCount = (int) $db->table('response_reviews')
            ->whereIn('reviewer_id', $staffIds)
            ->countAllResults();

        if ($reviewCount > 0) {
            return false;
        }

        $db->table('staffs')->whereIn('"Staff_ID"', $staffIds)->delete();

        return true;
    }

    /**
     * @param array<string, mixed> $staffRow
     */
    private function removeOrDeactivateStaffRow(array $staffRow): void
    {
        $staffId = (int) ($staffRow['Staff_ID'] ?? 0);
        if ($staffId <= 0) {
            return;
        }

        $db = \Config\Database::connect();
        $hasReviews = (int) $db->table('response_reviews')
            ->where('reviewer_id', $staffId)
            ->countAllResults() > 0;

        if ($hasReviews) {
            $this->staffModel->update($staffId, [
                'College_ID'    => null,
                'Department_ID' => null,
                'Status'        => 'Inactive',
            ]);
            return;
        }

        $this->staffModel->delete($staffId);
    }

    private function mapToStaffRoleEnum(string $rawRole): ?string
    {
        helper('role');

        $cleaned = strtolower(trim($rawRole));
        if (in_array($cleaned, ['department_staff', 'department staff', 'dept_staff'], true)) {
            return 'Department Staff';
        }

        return match (normalize_role($rawRole)) {
            'head_admin'  => 'Head Admin',
            'coordinator' => 'Coordinator',
            'developer'   => 'Developer',
            default       => null,
        };
    }

    private function mapToStaffStatusEnum(string $rawStatus): string
    {
        $lower = strtolower(trim($rawStatus));
        if (in_array($lower, ['inactive', 'locked', 'suspended', 'disabled', 'deactivated'], true)) {
            return 'Inactive';
        }

        return 'Active';
    }

    private function defaultPositionForRole(string $staffRole): string
    {
        return match ($staffRole) {
            'Head Admin'       => 'Alumni Affairs Head',
            'Coordinator'      => 'Program Coordinator',
            'Department Staff' => 'Department Staff',
            'Developer'        => 'System Developer',
            default            => 'Staff',
        };
    }

    private function resolveCampusId(mixed $rawCampus): ?int
    {
        if ($rawCampus === null || $rawCampus === '') {
            return null;
        }

        if (is_int($rawCampus) || (is_string($rawCampus) && ctype_digit(trim($rawCampus)))) {
            $id = (int) $rawCampus;
            if ($id <= 0) {
                return null;
            }
            $row = $this->campusModel->where('Campus_ID', $id)->first();
            return is_array($row) ? (int) $row['Campus_ID'] : null;
        }

        $name = mb_strtolower(trim((string) $rawCampus), 'UTF-8');
        if ($name === '') {
            return null;
        }

        $row = $this->campusModel
            ->where('LOWER("Campus")', $name)
            ->first();

        return is_array($row) ? (int) $row['Campus_ID'] : null;
    }

    private function resolveCollegeId(int $campusId, mixed $explicitCollegeId, string $collegeName): ?int
    {
        if ($explicitCollegeId !== null && $explicitCollegeId !== '' && (int) $explicitCollegeId > 0) {
            $row = $this->collegeModel
                ->where('Campus_ID', $campusId)
                ->where('College_ID', (int) $explicitCollegeId)
                ->first();
            if (is_array($row)) {
                return (int) $row['College_ID'];
            }
        }

        $trimmed = trim($collegeName);
        if ($trimmed === '') {
            return null;
        }

        if (ctype_digit($trimmed) && (int) $trimmed > 0) {
            $row = $this->collegeModel
                ->where('Campus_ID', $campusId)
                ->where('College_ID', (int) $trimmed)
                ->first();
            if (is_array($row)) {
                return (int) $row['College_ID'];
            }
        }

        $row = $this->collegeModel
            ->where('Campus_ID', $campusId)
            ->where('LOWER("College_Name")', mb_strtolower($trimmed, 'UTF-8'))
            ->first();

        return is_array($row) ? (int) $row['College_ID'] : null;
    }

    private function resolveDepartmentId(int $campusId, int $collegeId, mixed $explicitDeptId, string $deptName): ?int
    {
        if ($explicitDeptId !== null && $explicitDeptId !== '' && (int) $explicitDeptId > 0) {
            $row = $this->departmentModel
                ->where('Campus_ID', $campusId)
                ->where('College_ID', $collegeId)
                ->where('Department_ID', (int) $explicitDeptId)
                ->first();
            if (is_array($row)) {
                return (int) $row['Department_ID'];
            }
        }

        $trimmed = trim($deptName);
        if ($trimmed === '') {
            return null;
        }

        if (ctype_digit($trimmed) && (int) $trimmed > 0) {
            $row = $this->departmentModel
                ->where('Campus_ID', $campusId)
                ->where('College_ID', $collegeId)
                ->where('Department_ID', (int) $trimmed)
                ->first();
            if (is_array($row)) {
                return (int) $row['Department_ID'];
            }
        }

        $row = $this->departmentModel
            ->where('Campus_ID', $campusId)
            ->where('College_ID', $collegeId)
            ->where('LOWER("Department_Name")', mb_strtolower($trimmed, 'UTF-8'))
            ->first();

        return is_array($row) ? (int) $row['Department_ID'] : null;
    }
}
