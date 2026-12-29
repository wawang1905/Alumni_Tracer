<?php

namespace App\Services;

use App\Models\Activity_Model;
use App\Models\UserAccountModel;
use CodeIgniter\HTTP\IncomingRequest;

/**
 * Shared server-side security service for Head Admin high-risk deletions
 * (Colleges, Departments, and Graduation Batches).
 *
 * Enforces:
 * - Authenticated Head Admin role with valid campus assignment
 * - Account password verification via existing hashing mechanism
 * - One-time, session-bound, record-bound, short-lived verification token
 * - Exact case-sensitive "DELETE" typed confirmation
 * - Structured audit logging for every outcome (never logs passwords)
 */
class HighRiskDeleteService
{
    public const SESSION_GRANT_KEY = 'high_risk_delete_grant';
    public const GRANT_TTL_SECONDS = 180; // 3 minutes
    private const MAX_PASSWORD_ATTEMPTS = 5;
    private const LOCKOUT_SECONDS = 300; // 5 minutes

    /**
     * Resolve and validate that the current session belongs strictly to an authenticated Head Admin.
     *
     * @return array{ok: bool, status?: int, message?: string, user?: array<string, mixed>, scope?: array<string, mixed>, campusId?: int}
     */
    public function requireHeadAdmin(): array
    {
        if (! session()->has('auth_user')) {
            return ['ok' => false, 'status' => 401, 'message' => 'Unauthorized. Please log in.'];
        }

        $authUser = session('auth_user');
        $role = strtolower(trim((string) ($authUser['role'] ?? '')));
        if ($role !== 'head_admin') {
            return ['ok' => false, 'status' => 403, 'message' => 'Forbidden. Only Head Admin accounts can perform this deletion.'];
        }

        $scope = (new AssignmentScopeService())->resolveCurrentUserScope();
        if ($scope === null || ($scope['valid'] ?? false) !== true || ($scope['role'] ?? '') !== 'head_admin') {
            return ['ok' => false, 'status' => 403, 'message' => 'Your account does not have a valid campus assignment.'];
        }

        $campusId = (int) ($scope['campus_id'] ?? 0);
        if ($campusId <= 0) {
            return ['ok' => false, 'status' => 403, 'message' => 'Your account does not have a valid campus assignment.'];
        }

        return [
            'ok'       => true,
            'user'     => is_array($authUser) ? $authUser : [],
            'scope'    => $scope,
            'campusId' => $campusId,
        ];
    }

    /**
     * Verify the Head Admin's current password against user_accounts and issue a one-time scoped token.
     *
     * @param array<string, mixed> $authUser
     * @return array{ok: bool, status?: int, message?: string, verificationToken?: string}
     */
    public function verifyPasswordAndIssueGrant(
        array $authUser,
        string $plainPassword,
        string $recordType,
        string $recordId,
        string $recordName,
        ?IncomingRequest $request = null
    ): array {
        if ($plainPassword === '') {
            $this->logAttempt($authUser, $recordType, $recordId, $recordName, 'failed_password_verification', 'Empty password submitted.', $request);
            return ['ok' => false, 'status' => 422, 'message' => 'Please enter your current account password.'];
        }

        $email = strtolower(trim((string) ($authUser['email'] ?? '')));
        $userId = (int) ($authUser['id'] ?? $authUser['ID'] ?? 0);
        $clientIp = $request ? trim((string) $request->getIPAddress()) : 'unknown';
        $rateKey = 'hrd_rl_' . substr(hash('sha256', $clientIp . '|' . $email), 0, 32);

        $bucket = null;
        try {
            $bucket = cache()->get($rateKey);
        } catch (\Throwable) {
            $bucket = null;
        }
        $now = time();
        if (is_array($bucket) && (int) ($bucket['locked_until'] ?? 0) > $now) {
            $remaining = (int) $bucket['locked_until'] - $now;
            $this->logAttempt($authUser, $recordType, $recordId, $recordName, 'failed_password_verification', "Rate limited ({$remaining}s remaining).", $request);
            return [
                'ok'      => false,
                'status'  => 429,
                'message' => "Too many failed password verification attempts. Please wait {$remaining} seconds before trying again.",
            ];
        }

        $accountModel = new UserAccountModel();
        $account = null;
        if ($email !== '') {
            $account = $accountModel->findByEmail($email);
        }
        if (! is_array($account) && $userId > 0) {
            $account = $accountModel->find($userId);
        }

        $storedHash = is_array($account) ? (string) ($account['Password'] ?? '') : '';
        if (! $this->passwordMatches($plainPassword, $storedHash)) {
            $attempts = (is_array($bucket) && ($now - (int) ($bucket['window_start'] ?? 0)) < self::LOCKOUT_SECONDS)
                ? ((int) ($bucket['attempts'] ?? 0) + 1)
                : 1;
            $newBucket = [
                'attempts'     => $attempts,
                'window_start' => is_array($bucket) && $attempts > 1 ? (int) ($bucket['window_start'] ?? $now) : $now,
                'locked_until' => $attempts >= self::MAX_PASSWORD_ATTEMPTS ? ($now + self::LOCKOUT_SECONDS) : 0,
            ];
            try {
                cache()->save($rateKey, $newBucket, self::LOCKOUT_SECONDS);
            } catch (\Throwable) {
                // Non-blocking
            }

            $this->logAttempt($authUser, $recordType, $recordId, $recordName, 'failed_password_verification', 'Incorrect password entered.', $request);
            if ($newBucket['locked_until'] > $now) {
                return [
                    'ok'      => false,
                    'status'  => 429,
                    'message' => 'Too many failed password verification attempts. Please wait 5 minutes before trying again.',
                ];
            }
            return ['ok' => false, 'status' => 401, 'message' => 'Incorrect password. Please try again.'];
        }

        try {
            cache()->delete($rateKey);
        } catch (\Throwable) {
            // Non-blocking
        }

        $token = bin2hex(random_bytes(24));
        session()->set(self::SESSION_GRANT_KEY, [
            'token'       => $token,
            'user_id'     => $userId,
            'user_email'  => $email,
            'record_type' => $recordType,
            'record_id'   => $recordId,
            'expires_at'  => time() + self::GRANT_TTL_SECONDS,
        ]);

        return [
            'ok'                => true,
            'verificationToken' => $token,
        ];
    }

    /**
     * Validate the one-time verification token AND exact case-sensitive "DELETE" confirmation text.
     *
     * @param array<string, mixed> $authUser
     * @return array{ok: bool, status?: int, message?: string}
     */
    public function validateFinalConfirmation(
        array $authUser,
        string $verificationToken,
        string $confirmationText,
        string $recordType,
        string $recordId
    ): array {
        // Exact, case-sensitive match with NO extra leading/trailing spaces
        if ($confirmationText !== 'DELETE') {
            return [
                'ok'      => false,
                'status'  => 422,
                'message' => 'You must type DELETE in all uppercase letters with no extra spaces to confirm deletion.',
            ];
        }

        $grant = session(self::SESSION_GRANT_KEY);
        if (! is_array($grant) || empty($grant['token'])) {
            return [
                'ok'      => false,
                'status'  => 403,
                'message' => 'Password verification is required before deleting this record.',
            ];
        }

        if ((int) ($grant['expires_at'] ?? 0) < time()) {
            session()->remove(self::SESSION_GRANT_KEY);
            return [
                'ok'      => false,
                'status'  => 403,
                'message' => 'Password verification expired. Please verify your password again.',
            ];
        }

        $email = strtolower(trim((string) ($authUser['email'] ?? '')));
        $tokenMatches = hash_equals((string) $grant['token'], $verificationToken);
        $userMatches = ((string) ($grant['user_email'] ?? '') === $email);
        $recordMatches = ((string) ($grant['record_type'] ?? '') === $recordType)
            && ((string) ($grant['record_id'] ?? '') === $recordId);

        if (! $tokenMatches || ! $userMatches || ! $recordMatches) {
            return [
                'ok'      => false,
                'status'  => 403,
                'message' => 'Invalid or mismatched deletion verification token. Please restart the confirmation process.',
            ];
        }

        // Atomically consume the one-time grant immediately upon successful verification
        session()->remove(self::SESSION_GRANT_KEY);

        return ['ok' => true];
    }

    public function consumeGrant(): void
    {
        session()->remove(self::SESSION_GRANT_KEY);
    }

    /**
     * Log every high-risk deletion attempt in the existing Activity_Model.
     * NEVER logs any password.
     *
     * @param array<string, mixed> $authUser
     */
    public function logAttempt(
        array $authUser,
        string $recordType,
        string $recordId,
        string $recordName,
        string $result,
        string $reason = '',
        ?IncomingRequest $request = null
    ): void {
        try {
            $activityModel = new Activity_Model();
            $headAdminId = (int) ($authUser['id'] ?? $authUser['ID'] ?? 0);
            $headAdminName = trim((string) ($authUser['name'] ?? (($authUser['first_name'] ?? '') . ' ' . ($authUser['last_name'] ?? ''))));
            if ($headAdminName === '') {
                $headAdminName = (string) ($authUser['email'] ?? 'Head Admin');
            }

            $actionLabel = match ($result) {
                'successful_deletion', 'confirmed_and_deleted' => "Deleted {$recordType}: {$recordName}",
                'failed_password_verification'                 => "Failed password check for deleting {$recordType}: {$recordName}",
                'blocked_due_to_dependencies'                  => "Blocked deletion of {$recordType} ({$recordName}) due to dependencies",
                'cancelled'                                    => "Cancelled deletion of {$recordType}: {$recordName}",
                'failed'                                       => "Failed deletion of {$recordType}: {$recordName}",
                default                                        => "Deletion attempt ({$result}) on {$recordType}: {$recordName}",
            };

            $status = match ($result) {
                'successful_deletion', 'confirmed_and_deleted' => 'success',
                'blocked_due_to_dependencies'                  => 'blocked',
                'cancelled'                                    => 'warning',
                default                                        => 'failed',
            };
            $eventType = in_array($result, ['failed_password_verification', 'blocked_due_to_dependencies'], true)
                ? 'security'
                : 'action';

            $details = [
                'event_type'         => $eventType,
                'status'             => $status,
                'affected_record_id' => $recordId,
                'description'        => $reason !== '' ? $reason : $actionLabel,
                'campus_id'          => isset($authUser['campus']) && is_numeric($authUser['campus']) ? (int) $authUser['campus'] : null,
                'head_admin_user_id' => $headAdminId,
                'head_admin_name'    => $headAdminName,
                'record_type'        => $recordType,
                'record_id'          => $recordId,
                'record_name'        => $recordName,
                'result'             => $result,
                'reason'             => $reason,
                'timestamp'          => date('Y-m-d H:i:s'),
            ];
            if ($status === 'failed' && $reason !== '') {
                $details['error_message'] = $reason;
            }

            $ip = $request ? $request->getIPAddress() : '';
            $ua = $request ? (string) $request->getUserAgent() : '';

            $activityModel->logActivity($authUser, $actionLabel, 'high_risk_deletion', $details, 'staff', $ip, $ua);
        } catch (\Throwable $e) {
            log_message('warning', 'HighRiskDeleteService::logAttempt failed: {msg}', ['msg' => $e->getMessage()]);
        }
    }

    private function passwordMatches(string $plainPassword, string $storedPassword): bool
    {
        if ($storedPassword === '') {
            return false;
        }
        // Strictly reject pass-the-hash attempts against hashed credentials
        if (UserAccountModel::isHashedPassword($storedPassword)) {
            return password_verify($plainPassword, $storedPassword);
        }

        return hash_equals($storedPassword, $plainPassword);
    }
}
