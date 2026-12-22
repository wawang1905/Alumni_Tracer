<?php

namespace App\Models;

use CodeIgniter\Model;

class UserAccountModel extends Model
{
    protected $table = 'user_accounts';
    protected $primaryKey = 'id';
    protected $returnType = 'array';
    protected $useAutoIncrement = true;

    protected $validationRules = [
        'Email' => 'required|valid_email|max_length[255]',
        'Role'  => 'required|max_length[50]',
    ];
    protected $allowedFields = [
        'First_Name',
        'Middle_Name',
        'Last_Name',
        'Suffix',
        'Role',
        'Email',
        'College',
        'Department',
        'Campus',
        'account_id',
        'Password',
        'status',
        'must_change_password',
    ];

    protected $beforeInsert = ['standardizeTextFields', 'hashPasswordData'];
    protected $beforeUpdate = ['standardizeTextFields', 'hashPasswordData'];

    /**
     * Standardize user account name and organizational text fields while preserving
     * emails, passwords, account IDs, and status codes untouched.
     * Alumni surnames in user_accounts.Last_Name are enforced in FULL UPPERCASE.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function standardizeTextFields(array $data): array
    {
        if (! isset($data['data']) || ! is_array($data['data'])) {
            return $data;
        }

        $row = &$data['data'];
        if (array_key_exists('First_Name', $row) && is_string($row['First_Name']) && trim($row['First_Name']) !== '') {
            $row['First_Name'] = \App\Services\TextStandardizer::toPersonTitleCase($row['First_Name']);
        }
        if (array_key_exists('Middle_Name', $row) && is_string($row['Middle_Name']) && trim($row['Middle_Name']) !== '') {
            $row['Middle_Name'] = \App\Services\TextStandardizer::toPersonTitleCase($row['Middle_Name']);
        }
        if (array_key_exists('Last_Name', $row) && is_string($row['Last_Name']) && trim($row['Last_Name']) !== '') {
            $roleLower = strtolower(trim((string) ($row['Role'] ?? '')));
            if ($roleLower === 'alumni') {
                $row['Last_Name'] = \App\Services\TextStandardizer::toAlumniSurname($row['Last_Name']);
            } else {
                $row['Last_Name'] = \App\Services\TextStandardizer::toPersonTitleCase($row['Last_Name']);
            }
        }
        if (array_key_exists('Suffix', $row) && is_string($row['Suffix'])) {
            $row['Suffix'] = \App\Services\TextStandardizer::formatSuffix($row['Suffix']);
        }
        if (array_key_exists('College', $row) && is_string($row['College']) && trim($row['College']) !== '') {
            $row['College'] = \App\Services\TextStandardizer::toTitleCase($row['College'], true);
        }
        if (array_key_exists('Department', $row) && is_string($row['Department']) && trim($row['Department']) !== '') {
            $row['Department'] = \App\Services\TextStandardizer::toTitleCase($row['Department'], true);
        }

        return $data;
    }

    /**
     * Check whether a user_accounts row requires a mandatory first-login password change.
     *
     * @param array<string, mixed> $userRow
     */
    public static function requiresPasswordChange(array $userRow): bool
    {
        $val = $userRow['must_change_password'] ?? false;
        if (is_bool($val)) {
            return $val;
        }

        return in_array(strtolower(trim((string) $val)), ['1', 't', 'true', 'yes'], true);
    }

    /**
     * Check whether a string already looks like a standard PHP password hash.
     */
    public static function isHashedPassword(string $value): bool
    {
        return str_starts_with($value, '$2y$')
            || str_starts_with($value, '$2a$')
            || str_starts_with($value, '$2b$')
            || str_starts_with($value, '$argon2i$')
            || str_starts_with($value, '$argon2id$');
    }

    /**
     * Unified server-side password policy: >= 8 chars, at least 1 uppercase letter, at least 1 digit.
     * Returns an error message string if invalid, or null if valid.
     */
    public static function validatePasswordStrength(string $password): ?string
    {
        $len = strlen($password);
        if ($len < 8) {
            return 'Password must be at least 8 characters long and include an uppercase letter and a number.';
        }
        if ($len > 128) {
            return 'Password must not exceed 128 characters.';
        }
        if (! preg_match('/[A-Z]/', $password) || ! preg_match('/[0-9]/', $password)) {
            return 'Password must contain at least one uppercase letter and one number.';
        }

        return null;
    }

    /**
     * Model callback guaranteeing plaintext passwords are never persisted to user_accounts.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function hashPasswordData(array $data): array
    {
        if (isset($data['data']['Password']) && is_string($data['data']['Password'])) {
            $raw = $data['data']['Password'];
            if ($raw !== '' && ! self::isHashedPassword($raw)) {
                $data['data']['Password'] = password_hash($raw, PASSWORD_DEFAULT);
            }
        }

        return $data;
    }

    public function findByEmail(string $email): ?array
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return null;
        }

        $user = $this->where('LOWER(TRIM("Email"))', $normalized)->first();

        return is_array($user) ? $user : null;
    }

    public function findByAccountId(string $accountId): ?array
    {
        $trimmed = trim($accountId);
        if ($trimmed === '') {
            return null;
        }

        $user = $this->where('account_id', $trimmed)->first();

        return is_array($user) ? $user : null;
    }

    public function getDistinctColleges(): array
    {
        $rows = $this->builder()
            ->select('College')
            ->where('"College" IS NOT NULL', null, false)
            ->where('College !=', '')
            ->groupBy('College')
            ->orderBy('College', 'ASC')
            ->get()
            ->getResultArray();

        return array_values(array_unique(array_filter(array_map(fn (array $row): string => trim((string) ($row['College'] ?? '')), $rows))));
    }

    public function createFromSignup(array $data): bool
    {
        $rawPassword = (string) ($data['password'] ?? '');
        $hashedPassword = ($rawPassword !== '' && ! self::isHashedPassword($rawPassword))
            ? password_hash($rawPassword, PASSWORD_DEFAULT)
            : $rawPassword;

        return $this->insert([
            'First_Name' => $data['first_name'],
            'Last_Name'  => $data['last_name'],
            'Role'       => $data['role'] ?? 'alumni',
            'Email'      => $data['email'],
            'Department' => $data['department'],
            'Password'   => $hashedPassword,
        ]) !== false;
    }
}
