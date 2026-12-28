<?php

namespace App\Services;

use Config\Supabase as SupabaseConfig;

/**
 * Service for interacting with Supabase Auth (GoTrue /auth/v1 REST API).
 *
 * Security notes:
 * - Authorization attributes (role, account_id, department, campus) are stored in
 *   `app_metadata` (`raw_app_meta_data`), NEVER `user_metadata` (`raw_user_meta_data`),
 *   because `user_metadata` can be modified by end users.
 * - The Supabase `secretKey` (`service_role` / `sb_secret_...`) is used strictly
 *   server-side for Admin API calls and is never exposed to clients.
 */
class SupabaseAuthService
{
    private SupabaseConfig $config;

    public function __construct(?SupabaseConfig $config = null)
    {
        $this->config = $config ?? config(SupabaseConfig::class);
    }

    public function isConfigured(): bool
    {
        return $this->config->isConfigured();
    }

    public function isFallbackAllowed(): bool
    {
        return $this->config->authSyncFallback;
    }

    public function getVerifyIntervalSeconds(): int
    {
        return $this->config->verifyTokenIntervalSeconds;
    }

    /**
     * Authenticate a user with email and password via POST /auth/v1/token?grant_type=password
     *
     * @return array{
     *     success: bool,
     *     status: int,
     *     unreachable?: bool,
     *     session?: array<string, mixed>,
     *     user?: array<string, mixed>,
     *     error?: string
     * }
     */
    public function signInWithPassword(string $email, string $password): array
    {
        if (! $this->isConfigured()) {
            return [
                'success'     => false,
                'status'      => 0,
                'unreachable' => true,
                'error'       => 'Supabase Auth is not configured.',
            ];
        }

        $response = $this->request(
            'POST',
            '/auth/v1/token?grant_type=password',
            [
                'email'    => strtolower(trim($email)),
                'password' => $password,
            ],
            $this->buildClientHeaders()
        );

        if ($response['unreachable']) {
            return [
                'success'     => false,
                'status'      => 0,
                'unreachable' => true,
                'error'       => $response['error'] ?? 'Supabase Auth service is unreachable.',
            ];
        }

        $status = $response['status'];
        $body = $response['data'];

        if ($status >= 200 && $status < 300 && is_array($body) && ! empty($body['access_token'])) {
            return [
                'success' => true,
                'status'  => $status,
                'session' => $this->normalizeSessionPayload($body),
                'user'    => is_array($body['user'] ?? null) ? $body['user'] : [],
            ];
        }

        $errorMessage = (string) ($body['msg'] ?? $body['error_description'] ?? $body['message'] ?? 'Invalid login credentials.');

        return [
            'success' => false,
            'status'  => $status,
            'error'   => $errorMessage,
        ];
    }

    /**
     * Refresh an access token using a refresh_token via POST /auth/v1/token?grant_type=refresh_token
     *
     * @return array{
     *     success: bool,
     *     status: int,
     *     unreachable?: bool,
     *     session?: array<string, mixed>,
     *     user?: array<string, mixed>,
     *     error?: string
     * }
     */
    public function refreshSession(string $refreshToken): array
    {
        if (! $this->isConfigured() || trim($refreshToken) === '') {
            return [
                'success'     => false,
                'status'      => 0,
                'unreachable' => true,
                'error'       => 'Missing refresh token or Supabase configuration.',
            ];
        }

        $response = $this->request(
            'POST',
            '/auth/v1/token?grant_type=refresh_token',
            ['refresh_token' => $refreshToken],
            $this->buildClientHeaders()
        );

        if ($response['unreachable']) {
            return [
                'success'     => false,
                'status'      => 0,
                'unreachable' => true,
                'error'       => $response['error'] ?? 'Supabase Auth service is unreachable.',
            ];
        }

        $status = $response['status'];
        $body = $response['data'];

        if ($status >= 200 && $status < 300 && is_array($body) && ! empty($body['access_token'])) {
            return [
                'success' => true,
                'status'  => $status,
                'session' => $this->normalizeSessionPayload($body),
                'user'    => is_array($body['user'] ?? null) ? $body['user'] : [],
            ];
        }

        return [
            'success' => false,
            'status'  => $status,
            'error'   => (string) ($body['msg'] ?? $body['error_description'] ?? $body['message'] ?? 'Unable to refresh session.'),
        ];
    }

    /**
     * Verify an access token and fetch the current user via GET /auth/v1/user
     *
     * @return array{
     *     success: bool,
     *     status: int,
     *     unreachable?: bool,
     *     user?: array<string, mixed>,
     *     error?: string
     * }
     */
    public function getUser(string $accessToken): array
    {
        if (! $this->isConfigured() || trim($accessToken) === '') {
            return [
                'success'     => false,
                'status'      => 0,
                'unreachable' => true,
                'error'       => 'Missing access token or Supabase configuration.',
            ];
        }

        $response = $this->request(
            'GET',
            '/auth/v1/user',
            null,
            $this->buildClientHeaders($accessToken)
        );

        if ($response['unreachable']) {
            return [
                'success'     => false,
                'status'      => 0,
                'unreachable' => true,
                'error'       => $response['error'] ?? 'Supabase Auth service is unreachable.',
            ];
        }

        $status = $response['status'];
        $body = $response['data'];

        if ($status >= 200 && $status < 300 && is_array($body) && ! empty($body['id'])) {
            return [
                'success' => true,
                'status'  => $status,
                'user'    => $body,
            ];
        }

        return [
            'success' => false,
            'status'  => $status,
            'error'   => (string) ($body['msg'] ?? $body['message'] ?? 'Invalid or expired token.'),
        ];
    }

    /**
     * Revoke the user's Supabase session via POST /auth/v1/logout
     */
    public function signOut(string $accessToken): bool
    {
        if (! $this->isConfigured() || trim($accessToken) === '') {
            return false;
        }

        $response = $this->request(
            'POST',
            '/auth/v1/logout',
            null,
            $this->buildClientHeaders($accessToken)
        );

        return ! $response['unreachable'] && $response['status'] >= 200 && $response['status'] < 300;
    }

    /**
     * Hybrid authentication workflow:
     * 1. Attempts to sign in against Supabase Auth (`/auth/v1/token?grant_type=password`).
     * 2. If the user does not yet exist in Supabase Auth (or password was updated locally)
     *    and `$localPasswordVerified` is true, provisions/syncs the user in Supabase Auth
     *    via the Admin API and signs them in to obtain a real Supabase JWT session.
     * 3. If Supabase Auth is unreachable (e.g., offline dev environment) and fallback is
     *    enabled, allows local authentication while marking the session as `local_fallback`.
     *
     * @param array<string, mixed> $localUserRow Row from `user_accounts`
     */
    public function authenticateHybrid(array $localUserRow, string $plainPassword, bool $localPasswordVerified): array
    {
        $email = strtolower(trim((string) ($localUserRow['Email'] ?? '')));
        if ($email === '') {
            return [
                'success' => false,
                'error'   => 'Account email is missing.',
            ];
        }

        // Step 1: Try signing in directly with Supabase Auth
        $signInResult = $this->signInWithPassword($email, $plainPassword);

        if ($signInResult['success']) {
            $resolvedUser = is_array($signInResult['user'] ?? null) ? $signInResult['user'] : [];
            $resolvedSession = $signInResult['session'];

            // Sync app_metadata if role or account_id changed in local DB, and re-mint token so
            // first login immediately reflects updated app_metadata claims instead of stale ones.
            if ($this->ensureAppMetadataSynced($resolvedUser, $localUserRow)) {
                $expectedAppMeta = $this->buildAppMetadataFromLocalUser($localUserRow);
                $currentAppMeta = is_array($resolvedUser['app_metadata'] ?? null) ? $resolvedUser['app_metadata'] : [];
                $resolvedUser['app_metadata'] = array_merge($currentAppMeta, $expectedAppMeta);

                $freshSignIn = $this->signInWithPassword($email, $plainPassword);
                if ($freshSignIn['success']) {
                    $resolvedSession = $freshSignIn['session'];
                    if (is_array($freshSignIn['user'] ?? null)) {
                        $resolvedUser = $freshSignIn['user'];
                    }
                }
            }

            return [
                'success'  => true,
                'provider' => 'supabase',
                'session'  => $resolvedSession,
                'user'     => $resolvedUser,
            ];
        }

        // Step 2: If Supabase is unreachable, check if local fallback is permitted
        if (! empty($signInResult['unreachable'])) {
            if ($localPasswordVerified && $this->isFallbackAllowed()) {
                return [
                    'success'  => true,
                    'provider' => 'local_fallback',
                    'session'  => null,
                    'user'     => null,
                ];
            }

            return [
                'success' => false,
                'error'   => 'Authentication service is temporarily unavailable.',
            ];
        }

        // Step 3: Supabase is reachable, but signIn failed (e.g., user not yet migrated to Supabase Auth).
        // If local password matched, provision/sync the user in Supabase Auth via Admin API or direct Postgres and sign in again.
        if ($localPasswordVerified) {
            $syncResult = $this->syncLocalUserToSupabase($localUserRow, $plainPassword);
            if ($syncResult['success']) {
                $retrySignIn = $this->signInWithPassword($email, $plainPassword);
                if ($retrySignIn['success']) {
                    return [
                        'success'  => true,
                        'provider' => 'supabase',
                        'session'  => $retrySignIn['session'],
                        'user'     => $retrySignIn['user'] ?? [],
                    ];
                }
            }

            if ($this->isFallbackAllowed()) {
                return [
                    'success'  => true,
                    'provider' => 'local_fallback',
                    'session'  => null,
                    'user'     => null,
                ];
            }
        }

        return [
            'success' => false,
            'error'   => $signInResult['error'] ?? 'Invalid credentials. Please try again.',
        ];
    }

    /**
     * Create or update a local user account in Supabase Auth via Admin API (`/auth/v1/admin/users`).
     *
     * Stores authorization attributes (`role`, `account_id`, `department`, `campus`) in `app_metadata`
     * and display attributes (`first_name`, `last_name`, `college`) in `user_metadata`.
     *
     * @param array<string, mixed> $localUserRow
     * @return array{success: bool, user?: array<string, mixed>, error?: string}
     */
    public function syncLocalUserToSupabase(array $localUserRow, ?string $plainPassword = null): array
    {
        $email = strtolower(trim((string) ($localUserRow['Email'] ?? $localUserRow['email'] ?? '')));
        if ($email === '') {
            return [
                'success' => false,
                'error'   => 'Email is required to sync user to Supabase Auth.',
            ];
        }

        // If an admin key (secretKey or serviceRoleKey) is configured, attempt REST Admin API first
        if ($this->isConfigured() && $this->getAdminApiKey() !== '') {
            $appMetadata = $this->buildAppMetadataFromLocalUser($localUserRow);
            $userMetadata = $this->buildUserMetadataFromLocalUser($localUserRow);

            $createPayload = [
                'email'         => $email,
                'email_confirm' => true,
                'app_metadata'  => $appMetadata,
                'user_metadata' => $userMetadata,
            ];
            if ($plainPassword !== null && $plainPassword !== '') {
                $createPayload['password'] = $plainPassword;
            }

            $createResponse = $this->request(
                'POST',
                '/auth/v1/admin/users',
                $createPayload,
                $this->buildAdminHeaders()
            );

            if ($createResponse['status'] >= 200 && $createResponse['status'] < 300 && is_array($createResponse['data'])) {
                return [
                    'success' => true,
                    'user'    => $createResponse['data'],
                ];
            }

            // Only attempt user lookup/update via Admin API if the key was not rejected with 401 Unauthorized
            if ($createResponse['status'] !== 401) {
                // If user already exists in Supabase Auth, look up by email and update via PUT /auth/v1/admin/users/{id}
                $existingUser = $this->adminFindUserByEmail($email);
                if ($existingUser !== null && ! empty($existingUser['id'])) {
                    $updatePayload = [
                        'email'         => $email,
                        'email_confirm' => true,
                        'app_metadata'  => $appMetadata,
                        'user_metadata' => $userMetadata,
                    ];
                    if ($plainPassword !== null && $plainPassword !== '') {
                        $updatePayload['password'] = $plainPassword;
                    }

                    $updateResponse = $this->request(
                        'PUT',
                        '/auth/v1/admin/users/' . rawurlencode((string) $existingUser['id']),
                        $updatePayload,
                        $this->buildAdminHeaders()
                    );

                    if (! $updateResponse['unreachable'] && $updateResponse['status'] >= 200 && $updateResponse['status'] < 300) {
                        return [
                            'success' => true,
                            'user'    => is_array($updateResponse['data']) ? $updateResponse['data'] : $existingUser,
                        ];
                    }
                }
            }
        }

        return [
            'success' => false,
            'error'   => 'Supabase GoTrue Admin API sync failed. Ensure SUPABASE_SECRET_KEY / supabase.secretKey is configured; direct SQL writes to auth.* are disabled.',
        ];
    }

    /**
     * Direct SQL writes to Supabase internal auth.* tables are intentionally disabled.
     * Always manage Auth users via the official GoTrue Admin REST API (/auth/v1/admin/users).
     *
     * @param array<string, mixed> $localUserRow
     * @return array{success: bool, user?: array<string, mixed>, error?: string}
     */
    public function syncUserDirectlyViaPostgres(array $localUserRow, ?string $plainPassword = null): array
    {
        log_message('warning', 'Blocked deprecated direct SQL write to Supabase auth schema; configure supabase.secretKey for GoTrue Admin API.');

        return [
            'success' => false,
            'error'   => 'Direct SQL writes to auth schema are disabled. Use Supabase GoTrue Admin API.',
        ];
    }

    /**
     * Find a Supabase Auth user by email via paginated GET /auth/v1/admin/users
     * (handles projects with more than 1,000 users).
     *
     * @return array<string, mixed>|null
     */
    public function adminFindUserByEmail(string $email): ?array
    {
        if (! $this->isConfigured() || $this->getAdminApiKey() === '') {
            return null;
        }

        $normalizedEmail = strtolower(trim($email));
        if ($normalizedEmail === '') {
            return null;
        }

        $perPage = 1000;
        $maxPages = 50;

        for ($page = 1; $page <= $maxPages; $page++) {
            $response = $this->request(
                'GET',
                "/auth/v1/admin/users?page={$page}&per_page={$perPage}",
                null,
                $this->buildAdminHeaders()
            );

            if ($response['unreachable'] || $response['status'] < 200 || $response['status'] >= 300 || ! is_array($response['data'])) {
                return null;
            }

            $users = $response['data']['users'] ?? (isset($response['data'][0]) ? $response['data'] : []);
            if (! is_array($users) || $users === []) {
                return null;
            }

            foreach ($users as $user) {
                if (is_array($user) && strtolower(trim((string) ($user['email'] ?? ''))) === $normalizedEmail) {
                    return $user;
                }
            }

            if (count($users) < $perPage) {
                break;
            }
        }

        return null;
    }

    /**
     * Record a server-side session revocation timestamp for an email so active PHP sessions
     * are immediately invalidated on their next request.
     */
    public function revokeLocalSessionsForEmail(string $email): void
    {
        $normalized = strtolower(trim($email));
        if ($normalized === '') {
            return;
        }

        try {
            $key = 'auth_revoked_' . substr(hash('sha256', $normalized), 0, 32);
            cache()->save($key, time(), 86400 * 7);
        } catch (\Throwable) {
            // Non-blocking if cache driver is unavailable
        }
    }

    /**
     * Delete a user from Supabase Auth by email via DELETE /auth/v1/admin/users/{id},
     * revoking active sessions first.
     */
    public function adminDeleteUserByEmail(string $email): bool
    {
        $this->revokeLocalSessionsForEmail($email);

        $user = $this->adminFindUserByEmail($email);
        if ($user === null || empty($user['id'])) {
            return false;
        }

        $encodedId = rawurlencode((string) $user['id']);
        // Best-effort GoTrue session logout before deletion
        $this->request(
            'POST',
            '/auth/v1/admin/users/' . $encodedId . '/logout',
            null,
            $this->buildAdminHeaders()
        );

        $response = $this->request(
            'DELETE',
            '/auth/v1/admin/users/' . $encodedId,
            null,
            $this->buildAdminHeaders()
        );

        return ! $response['unreachable'] && $response['status'] >= 200 && $response['status'] < 300;
    }

    /**
     * Ban (lock) or unban (unlock) a user in Supabase Auth via PUT /auth/v1/admin/users/{id}.
     */
    public function adminSetUserBanStatus(string $email, bool $banned): bool
    {
        $normalizedEmail = strtolower(trim($email));
        if ($normalizedEmail === '') {
            return false;
        }

        if ($this->isConfigured() && $this->getAdminApiKey() !== '') {
            $user = $this->adminFindUserByEmail($normalizedEmail);
            if ($user !== null && ! empty($user['id'])) {
                $response = $this->request(
                    'PUT',
                    '/auth/v1/admin/users/' . rawurlencode((string) $user['id']),
                    [
                        'ban_duration' => $banned ? '876000h' : 'none',
                    ],
                    $this->buildAdminHeaders()
                );

                if (! $response['unreachable'] && $response['status'] >= 200 && $response['status'] < 300) {
                    return true;
                }
            }
        }

        log_message('warning', 'SupabaseAuthService::adminSetUserBanStatus could not sync ban state via Admin API for {email}', [
            'email' => $normalizedEmail,
        ]);

        return false;
    }

    /**
     * Decode the payload of a JWT without external libraries.
     * Note: Cryptographic verification is performed via GET /auth/v1/user or token refresh.
     *
     * @return array<string, mixed>|null
     */
    public function decodeJwtPayload(string $jwt): ?array
    {
        $parts = explode('.', trim($jwt));
        if (count($parts) !== 3) {
            return null;
        }

        $payloadPart = strtr($parts[1], '-_', '+/');
        $padding = strlen($payloadPart) % 4;
        if ($padding > 0) {
            $payloadPart .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($payloadPart, true);
        if ($decoded === false) {
            return null;
        }

        $data = json_decode($decoded, true);

        return is_array($data) ? $data : null;
    }

    /**
     * Check whether a JWT or session expires_at timestamp is expired or within leeway seconds.
     */
    public function isTokenExpired(string $jwt, ?int $expiresAt = null, int $leewaySeconds = 60): bool
    {
        $now = time();

        if ($expiresAt !== null && $expiresAt > 0) {
            return ($now + $leewaySeconds) >= $expiresAt;
        }

        $claims = $this->decodeJwtPayload($jwt);
        if ($claims === null || ! isset($claims['exp'])) {
            return true;
        }

        return ($now + $leewaySeconds) >= (int) $claims['exp'];
    }

    /**
     * Extract authorization role from Supabase user/JWT `app_metadata` ONLY (never `user_metadata`).
     *
     * @param array<string, mixed> $supabaseUserOrClaims
     */
    public function extractAuthorizedRole(array $supabaseUserOrClaims): ?string
    {
        $appMeta = $supabaseUserOrClaims['app_metadata'] ?? null;
        if (is_array($appMeta) && ! empty($appMeta['role']) && is_string($appMeta['role'])) {
            return strtolower(trim($appMeta['role']));
        }

        return null;
    }

    /**
     * @param array<string, mixed> $supabaseUser
     * @param array<string, mixed> $localUserRow
     * @return bool True when metadata was out of sync and updated
     */
    private function ensureAppMetadataSynced(array $supabaseUser, array $localUserRow): bool
    {
        if (empty($supabaseUser['id'])) {
            return false;
        }

        $expectedAppMeta = $this->buildAppMetadataFromLocalUser($localUserRow);
        $currentAppMeta = is_array($supabaseUser['app_metadata'] ?? null) ? $supabaseUser['app_metadata'] : [];

        $needsSync = false;
        foreach ($expectedAppMeta as $key => $value) {
            if (($currentAppMeta[$key] ?? null) !== $value) {
                $needsSync = true;
                break;
            }
        }

        if ($needsSync) {
            $mergedAppMeta = array_merge($currentAppMeta, $expectedAppMeta);
            $userMeta = $this->buildUserMetadataFromLocalUser($localUserRow);

            $putSuccess = false;
            if ($this->getAdminApiKey() !== '') {
                $putResponse = $this->request(
                    'PUT',
                    '/auth/v1/admin/users/' . rawurlencode((string) $supabaseUser['id']),
                    [
                        'app_metadata'  => $mergedAppMeta,
                        'user_metadata' => $userMeta,
                    ],
                    $this->buildAdminHeaders()
                );
                $putSuccess = ($putResponse['status'] >= 200 && $putResponse['status'] < 300);
            }

            if (! $putSuccess) {
                log_message('warning', 'ensureAppMetadataSynced failed via GoTrue Admin API (direct SQL writes to auth schema are disabled).');
            }

            return $putSuccess;
        }

        return false;
    }

    /**
     * Build `app_metadata` containing authorization claims (role, account_id, department, campus).
     *
     * @param array<string, mixed> $localUserRow
     * @return array<string, mixed>
     */
    private function buildAppMetadataFromLocalUser(array $localUserRow): array
    {
        return [
            'role'       => strtolower(trim((string) ($localUserRow['Role'] ?? $localUserRow['role'] ?? 'alumni'))),
            'account_id' => $localUserRow['account_id'] ?? null,
            'department' => (string) ($localUserRow['Department'] ?? $localUserRow['department'] ?? ''),
            'campus'     => (string) ($localUserRow['Campus'] ?? $localUserRow['campus'] ?? ''),
        ];
    }

    /**
     * Build `user_metadata` containing non-sensitive display attributes only.
     *
     * @param array<string, mixed> $localUserRow
     * @return array<string, mixed>
     */
    private function buildUserMetadataFromLocalUser(array $localUserRow): array
    {
        $firstName = trim((string) ($localUserRow['First_Name'] ?? $localUserRow['first_name'] ?? ''));
        $lastName = trim((string) ($localUserRow['Last_Name'] ?? $localUserRow['last_name'] ?? ''));

        return [
            'first_name' => $firstName,
            'last_name'  => $lastName,
            'full_name'  => trim($firstName . ' ' . $lastName),
            'college'    => (string) ($localUserRow['College'] ?? $localUserRow['college'] ?? ''),
        ];
    }

    /**
     * Normalize the session token payload returned by Supabase `/auth/v1/token`.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function normalizeSessionPayload(array $body): array
    {
        $expiresIn = (int) ($body['expires_in'] ?? 3600);
        $expiresAt = isset($body['expires_at'])
            ? (int) $body['expires_at']
            : (time() + $expiresIn);

        return [
            'access_token'     => (string) ($body['access_token'] ?? ''),
            'refresh_token'    => (string) ($body['refresh_token'] ?? ''),
            'token_type'       => (string) ($body['token_type'] ?? 'bearer'),
            'expires_in'       => $expiresIn,
            'expires_at'       => $expiresAt,
            'supabase_user_id' => (string) ($body['user']['id'] ?? ''),
            'last_verified_at' => time(),
        ];
    }

    /**
     * @return list<string>
     */
    private function buildClientHeaders(?string $bearerToken = null): array
    {
        $apiKey = $this->config->getClientApiKey();
        $headers = [
            'apikey: ' . $apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        if ($bearerToken !== null && $bearerToken !== '') {
            $headers[] = 'Authorization: Bearer ' . $bearerToken;
        } else {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }

        return $headers;
    }

    /**
     * Resolve the configured server-side admin key (modern `sb_secret_...` or legacy `service_role` JWT).
     */
    private function getAdminApiKey(): string
    {
        return $this->config->secretKey !== ''
            ? $this->config->secretKey
            : $this->config->serviceRoleKey;
    }

    /**
     * Build headers for Supabase Auth Admin API (`/auth/v1/admin/*`).
     * Modern opaque secret keys (`sb_secret_*`) are not JWTs and must be passed in the `apikey`
     * header without `Authorization: Bearer`; legacy `service_role` JWTs include both headers.
     *
     * @return list<string>
     */
    private function buildAdminHeaders(): array
    {
        $adminKey = $this->getAdminApiKey();
        $headers = [
            'apikey: ' . $adminKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        if ($adminKey !== '' && substr_count($adminKey, '.') === 2) {
            $headers[] = 'Authorization: Bearer ' . $adminKey;
        }

        return $headers;
    }

    /**
     * Request a password recovery email via Supabase Auth (POST /auth/v1/recover).
     *
     * @return array{success: bool, status: int, error?: string}
     */
    public function sendPasswordRecovery(string $email, string $redirectTo): array
    {
        if (! $this->isConfigured()) {
            return ['success' => false, 'status' => 0, 'error' => 'Supabase Auth is not configured.'];
        }

        $cleanEmail = strtolower(trim($email));
        $response = $this->request(
            'POST',
            '/auth/v1/recover?redirect_to=' . rawurlencode($redirectTo),
            ['email' => $cleanEmail],
            $this->buildClientHeaders()
        );

        if ($response['unreachable']) {
            return ['success' => false, 'status' => 0, 'error' => 'Password recovery service is temporarily unavailable.'];
        }

        if ($response['status'] >= 200 && $response['status'] < 300) {
            return ['success' => true, 'status' => $response['status']];
        }

        return [
            'success' => false,
            'status'  => $response['status'],
            'error'   => (string) ($response['data']['msg'] ?? $response['data']['error_description'] ?? 'Unable to send password recovery email.'),
        ];
    }

    /**
     * Generate a Supabase Auth password recovery link via Admin API (POST /auth/v1/admin/generate_link)
     * without triggering Supabase's built-in email delivery, allowing the app to send a customized
     * password reset email through its own configured mail account.
     *
     * @return array{
     *     success: bool,
     *     status: int,
     *     action_link?: string,
     *     email?: string,
     *     user?: array<string, mixed>,
     *     not_found?: bool,
     *     error?: string
     * }
     */
    public function generatePasswordRecoveryLink(string $email, string $redirectTo): array
    {
        if (! $this->isConfigured() || $this->getAdminApiKey() === '') {
            return [
                'success' => false,
                'status'  => 0,
                'error'   => 'Supabase Auth Admin API is not configured.',
            ];
        }

        $cleanEmail = strtolower(trim($email));
        if ($cleanEmail === '' || ! filter_var($cleanEmail, FILTER_VALIDATE_EMAIL)) {
            return [
                'success' => false,
                'status'  => 422,
                'error'   => 'Please provide a valid email address.',
            ];
        }

        $payload = [
            'type'  => 'recovery',
            'email' => $cleanEmail,
        ];
        if (trim($redirectTo) !== '') {
            $payload['redirect_to'] = trim($redirectTo);
        }

        $response = $this->request(
            'POST',
            '/auth/v1/admin/generate_link',
            $payload,
            $this->buildAdminHeaders()
        );

        if ($response['unreachable']) {
            return [
                'success' => false,
                'status'  => 0,
                'error'   => 'Password recovery service is temporarily unavailable.',
            ];
        }

        $body = is_array($response['data'] ?? null) ? $response['data'] : [];
        if ($response['status'] >= 200 && $response['status'] < 300) {
            $actionLink = trim((string) (
                $body['action_link']
                ?? $body['properties']['action_link']
                ?? $body['data']['properties']['action_link']
                ?? ''
            ));

            if ($actionLink !== '' && preg_match('/^https?:\/\//i', $actionLink) === 1) {
                $userPayload = is_array($body['user'] ?? null)
                    ? $body['user']
                    : (is_array($body['data']['user'] ?? null) ? $body['data']['user'] : $body);

                return [
                    'success'     => true,
                    'status'      => $response['status'],
                    'action_link' => $actionLink,
                    'email'       => strtolower(trim((string) ($userPayload['email'] ?? $cleanEmail))),
                    'user'        => $userPayload,
                ];
            }

            return [
                'success' => false,
                'status'  => $response['status'],
                'error'   => 'Supabase Auth did not return a recovery link.',
            ];
        }

        $errorMsg = (string) ($body['msg'] ?? $body['error_description'] ?? $body['message'] ?? 'Unable to generate password recovery link.');
        $errorCode = strtolower(trim((string) ($body['error_code'] ?? $body['code'] ?? '')));
        $isNotFound = $response['status'] === 404
            || $errorCode === 'user_not_found'
            || stripos($errorMsg, 'user not found') !== false
            || stripos($errorMsg, 'user with this email not found') !== false;

        return [
            'success'   => false,
            'status'    => $response['status'],
            'not_found' => $isNotFound,
            'error'     => $errorMsg,
        ];
    }

    /**
     * Update a user's password using a Supabase recovery access token (PUT /auth/v1/user).
     *
     * @return array{success: bool, status: int, email?: string, error?: string}
     */
    public function updatePasswordWithRecoveryToken(string $recoveryAccessToken, string $newPassword): array
    {
        if (! $this->isConfigured() || trim($recoveryAccessToken) === '') {
            return ['success' => false, 'status' => 0, 'error' => 'Invalid or expired password reset link.'];
        }

        $headers = $this->buildClientHeaders(trim($recoveryAccessToken));

        $response = $this->request(
            'PUT',
            '/auth/v1/user',
            ['password' => $newPassword],
            $headers
        );

        if ($response['unreachable']) {
            return ['success' => false, 'status' => 0, 'error' => 'Password reset service is temporarily unavailable.'];
        }

        if ($response['status'] >= 200 && $response['status'] < 300 && is_array($response['data'])) {
            return [
                'success' => true,
                'status'  => $response['status'],
                'email'   => strtolower(trim((string) ($response['data']['email'] ?? ''))),
            ];
        }

        return [
            'success' => false,
            'status'  => $response['status'],
            'error'   => (string) ($response['data']['msg'] ?? $response['data']['error_description'] ?? $response['data']['message'] ?? 'Reset link is invalid or has expired.'),
        ];
    }

    /**
     * Perform an HTTP request against the Supabase project URL.
     *
     * @param array<string, mixed>|null $payload
     * @param list<string> $headers
     * @return array{status: int, data: array<string, mixed>|null, unreachable: bool, error?: string}
     */
    private function request(string $method, string $path, ?array $payload, array $headers): array
    {
        if (! function_exists('curl_init') || $this->config->projectUrl === '') {
            return [
                'status'      => 0,
                'data'        => null,
                'unreachable' => true,
                'error'       => 'cURL extension or Supabase projectUrl is unavailable.',
            ];
        }

        $url = rtrim($this->config->projectUrl, '/') . '/' . ltrim($path, '/');
        $curl = curl_init($url);
        if ($curl === false) {
            return [
                'status'      => 0,
                'data'        => null,
                'unreachable' => true,
                'error'       => 'Failed to initialize cURL request.',
            ];
        }

        $options = [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_TIMEOUT        => $this->config->httpTimeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(5, $this->config->httpTimeoutSeconds),
        ];

        if ($payload !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES);
        }

        curl_setopt_array($curl, $options);
        $rawBody = curl_exec($curl);
        $curlErrno = curl_errno($curl);
        $curlError = curl_error($curl);
        $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if ($rawBody === false || $curlErrno !== 0 || $statusCode === 0) {
            log_message('warning', 'Supabase Auth HTTP request unreachable ({method} {path}): {error}', [
                'method' => $method,
                'path'   => $path,
                'error'  => $curlError ?: 'HTTP status 0',
            ]);

            return [
                'status'      => 0,
                'data'        => null,
                'unreachable' => true,
                'error'       => $curlError ?: 'Unable to connect to Supabase Auth.',
            ];
        }

        $decoded = json_decode((string) $rawBody, true);

        return [
            'status'      => $statusCode,
            'data'        => is_array($decoded) ? $decoded : null,
            'unreachable' => false,
        ];
    }
}

