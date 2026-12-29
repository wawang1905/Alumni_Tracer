<?php

namespace App\Filters;

use App\Models\Activity_Model;
use App\Models\UserAccountModel;
use App\Services\SupabaseAuthService;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * CodeIgniter 4 Route Filter that enforces Supabase Auth + Session verification
 * on protected page and API routes.
 */
class SupabaseAuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        return $this->authenticate($request, true);
    }

    /**
     * Authenticate the incoming request. Callers that need to mutate session state
     * afterwards (e.g. RoleFilter scope sync / revocation) pass `$releaseSessionLock = false`
     * and release the lock themselves once finished.
     */
    public function authenticate(RequestInterface $request, bool $releaseSessionLock = true): ?ResponseInterface
    {
        helper('role');

        $supabaseAuth = new SupabaseAuthService();
        $session = session();

        // 1. Check if a Bearer token was supplied in the Authorization header (stateless API support)
        $bearerToken = $this->extractBearerToken($request);
        if (! $session->has('auth_user') && $bearerToken !== null) {
            if (! $this->authenticateFromBearerToken($bearerToken, $supabaseAuth)) {
                $this->recordAuthSecurityEvent(
                    $request,
                    null,
                    'Invalid Bearer Token Access Attempt',
                    'Rejected protected request with invalid or expired Bearer token.'
                );
                return $this->unauthorizedResponse($request, 'Invalid or expired Supabase access token.');
            }
        }

        // 2. Require an authenticated session user
        $authUser = $session->get('auth_user');
        if (! is_array($authUser) || empty($authUser['email'])) {
            $this->recordAuthSecurityEvent(
                $request,
                null,
                'Unauthorized Access Attempt',
                'Unauthenticated request to protected route was denied.'
            );
            return $this->unauthorizedResponse($request, 'Unauthorized. Please log in.');
        }

        // 2b. Immediately terminate sessions revoked by account deletion or lock/deactivation
        $authEmailNorm = strtolower(trim((string) $authUser['email']));
        $authenticatedAt = (int) ($authUser['authenticated_at'] ?? 0);
        try {
            $revokedAt = cache()->get('auth_revoked_' . substr(hash('sha256', $authEmailNorm), 0, 32));
            if (is_numeric($revokedAt) && (int) $revokedAt >= $authenticatedAt) {
                $this->recordAuthSecurityEvent(
                    $request,
                    $authUser,
                    'Session Revoked',
                    'Active session terminated because the account was locked, deactivated, deleted, or had its password reset.',
                    'auth'
                );
                $this->clearAuthSession();
                return $this->unauthorizedResponse($request, 'Your session has been revoked. Please log in again.');
            }
        } catch (\Throwable) {
            // Non-blocking if cache unavailable
        }

        // 3. Validate and refresh the Supabase JWT session if present
        $supabaseSession = $session->get('supabase_session');
        if (is_array($supabaseSession) && ! empty($supabaseSession['access_token'])) {
            $accessToken = (string) $supabaseSession['access_token'];
            $refreshToken = (string) ($supabaseSession['refresh_token'] ?? '');
            $expiresAt = isset($supabaseSession['expires_at']) ? (int) $supabaseSession['expires_at'] : null;

            // Refresh token automatically when expired or within 60s of expiry
            if ($supabaseAuth->isTokenExpired($accessToken, $expiresAt, 60)) {
                if ($refreshToken === '') {
                    $this->recordAuthSecurityEvent(
                        $request,
                        $authUser,
                        'Session Expired',
                        'User session expired without a valid refresh token.',
                        'auth'
                    );
                    $this->clearAuthSession();
                    return $this->unauthorizedResponse($request, 'Session expired. Please log in again.');
                }

                $refreshResult = $supabaseAuth->refreshSession($refreshToken);
                if ($refreshResult['success'] && ! empty($refreshResult['session'])) {
                    $supabaseSession = $refreshResult['session'];
                    $session->set('supabase_session', $supabaseSession);
                    $accessToken = (string) $supabaseSession['access_token'];
                    $this->syncRoleFromSupabaseUser($refreshResult['user'] ?? [], $authUser, $supabaseAuth);
                } elseif (empty($refreshResult['unreachable']) || ! $supabaseAuth->isFallbackAllowed()) {
                    $this->recordAuthSecurityEvent(
                        $request,
                        $authUser,
                        'Session Expired',
                        'User session expired and automatic token refresh failed.',
                        'auth'
                    );
                    $this->clearAuthSession();
                    return $this->unauthorizedResponse($request, 'Session expired. Please log in again.');
                }
            } else {
                // Periodically verify with GET /auth/v1/user that the session has not been revoked
                $lastVerifiedAt = (int) ($supabaseSession['last_verified_at'] ?? 0);
                if ((time() - $lastVerifiedAt) >= $supabaseAuth->getVerifyIntervalSeconds()) {
                    $userCheck = $supabaseAuth->getUser($accessToken);
                    if ($userCheck['success'] && ! empty($userCheck['user'])) {
                        $supabaseSession['last_verified_at'] = time();
                        $session->set('supabase_session', $supabaseSession);
                        $this->syncRoleFromSupabaseUser($userCheck['user'], $authUser, $supabaseAuth);
                    } elseif (empty($userCheck['unreachable']) && in_array($userCheck['status'], [401, 403], true)) {
                        $this->recordAuthSecurityEvent(
                            $request,
                            $authUser,
                            'Session Invalidated',
                            'Supabase Auth rejected the active session token as no longer valid.',
                            'auth'
                        );
                        $this->clearAuthSession();
                        return $this->unauthorizedResponse($request, 'Session is no longer valid. Please log in again.');
                    }
                }
            }
        }

        // Release the PHP session file lock on read-only GET requests so parallel
        // frontend fetches (Promise.all) and page navigations are not serialized.
        if ($releaseSessionLock && strtoupper($request->getMethod()) === 'GET' && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Prevent browsers from caching protected HTML pages after logout
        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        if ($contentType === '' || str_contains($contentType, 'text/html')) {
            $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->setHeader('Pragma', 'no-cache');
        }

        return $response;
    }

    private function extractBearerToken(RequestInterface $request): ?string
    {
        $authHeader = $request->getHeaderLine('Authorization');
        if ($authHeader !== '' && preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $matches)) {
            $token = trim($matches[1]);
            return $token !== '' ? $token : null;
        }

        return null;
    }

    private function authenticateFromBearerToken(string $accessToken, SupabaseAuthService $supabaseAuth): bool
    {
        $userResult = $supabaseAuth->getUser($accessToken);
        if (! $userResult['success'] || empty($userResult['user']['email'])) {
            return false;
        }

        helper('role');

        $supabaseUser = $userResult['user'];
        $email = strtolower(trim((string) $supabaseUser['email']));

        $userAccountModel = new UserAccountModel();
        $localUser = $userAccountModel->findByEmail($email);

        if (is_array($localUser)) {
            $localStatus = strtolower(trim((string) ($localUser['status'] ?? 'active')));
            if (in_array($localStatus, ['locked', 'inactive', 'suspended', 'disabled'], true)) {
                return false;
            }
        }

        // Determine role strictly from app_metadata or local database (never user_metadata)
        $authorizedRole = normalize_role(
            (string) ($supabaseAuth->extractAuthorizedRole($supabaseUser) ?? ($localUser['Role'] ?? 'alumni'))
        );

        $firstName = (string) ($localUser['First_Name'] ?? $supabaseUser['user_metadata']['first_name'] ?? '');
        $lastName = (string) ($localUser['Last_Name'] ?? $supabaseUser['user_metadata']['last_name'] ?? '');

        session()->regenerate(true);
        session()->set('auth_user', [
            'id'               => $localUser['id'] ?? $supabaseUser['id'] ?? null,
            'supabase_user_id' => $supabaseUser['id'] ?? null,
            'first_name'       => $firstName,
            'last_name'        => $lastName,
            'email'            => $email,
            'role'             => $authorizedRole,
            'department'       => (string) ($localUser['Department'] ?? $supabaseUser['app_metadata']['department'] ?? ''),
            'campus'           => (string) ($localUser['Campus'] ?? $supabaseUser['app_metadata']['campus'] ?? ''),
            'account_id'       => $localUser['account_id'] ?? $supabaseUser['app_metadata']['account_id'] ?? null,
            'name'             => trim($firstName . ' ' . $lastName),
            'auth_provider'    => 'supabase',
            'authenticated_at' => time(),
        ]);

        $claims = $supabaseAuth->decodeJwtPayload($accessToken);
        session()->set('supabase_session', [
            'access_token'     => $accessToken,
            'refresh_token'    => '',
            'token_type'       => 'bearer',
            'expires_at'       => (int) ($claims['exp'] ?? (time() + 3600)),
            'supabase_user_id' => (string) ($supabaseUser['id'] ?? ''),
            'last_verified_at' => time(),
        ]);

        return true;
    }

    /**
     * Keep session role synchronized with `app_metadata` (never `user_metadata`).
     *
     * @param array<string, mixed> $supabaseUser
     * @param array<string, mixed> $authUser
     */
    private function syncRoleFromSupabaseUser(array $supabaseUser, array $authUser, SupabaseAuthService $supabaseAuth): void
    {
        helper('role');
        $appMetaRole = $supabaseAuth->extractAuthorizedRole($supabaseUser);
        if ($appMetaRole !== null) {
            $normalizedMeta = normalize_role($appMetaRole);
            $currentRole = normalize_role((string) ($authUser['role'] ?? ''));
            if ($normalizedMeta !== $currentRole) {
                $authUser['role'] = $normalizedMeta;
                session()->regenerate(true);
                session()->set('auth_user', $authUser);
            }
        }
    }

    private function clearAuthSession(): void
    {
        session()->remove(['auth_user', 'supabase_session']);
    }

    /**
     * Record authentication/session rejection events while skipping static CSS/JS assets.
     *
     * @param array<string, mixed>|null $authUser
     */
    private function recordAuthSecurityEvent(
        RequestInterface $request,
        ?array $authUser,
        string $action,
        string $description,
        string $eventType = 'security'
    ): void {
        $path = strtolower(trim($request->getUri()->getPath(), '/'));
        if (preg_match('/\.(css|js|png|jpg|jpeg|gif|svg|ico|webp|woff2?|ttf)$/i', $path) === 1) {
            return;
        }

        Activity_Model::recordSecurity(
            $action,
            $eventType === 'auth' ? 'authentication' : 'security',
            $description,
            [
                'user'        => is_array($authUser) ? $authUser : ['id' => 0, 'name' => 'Guest', 'role' => 'guest'],
                'event_type'  => $eventType,
                'status'      => 'blocked',
                'http_status' => 401,
                'route'       => '/' . ltrim($request->getUri()->getPath(), '/'),
                'http_method' => strtoupper($request->getMethod()),
            ],
            $request
        );
    }

    private function unauthorizedResponse(RequestInterface $request, string $message): ResponseInterface
    {
        if ($this->expectsHtmlRedirect($request)) {
            return redirect()->to(base_url('/'));
        }

        return service('response')->setStatusCode(401)->setJSON([
            'success' => false,
            'message' => $message,
        ]);
    }

    private function expectsHtmlRedirect(RequestInterface $request): bool
    {
        if ($request instanceof IncomingRequest && $request->isAJAX()) {
            return false;
        }

        $method = strtoupper($request->getMethod());
        if ($method !== 'GET') {
            return false;
        }

        $path = strtolower(trim($request->getUri()->getPath(), '/'));
        if (str_ends_with($path, '.html') || str_ends_with($path, 'staff/dashboard')) {
            return true;
        }

        return false;
    }
}

