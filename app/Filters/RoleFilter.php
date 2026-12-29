<?php

namespace App\Filters;

use App\Models\Activity_Model;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * CodeIgniter 4 Route Filter that enforces role-based access control (RBAC)
 * after Supabase Auth verification.
 *
 * Usage in Routes.php:
 *   ['filter' => 'role:staff']
 *   ['filter' => 'role:coordinator']
 *   ['filter' => 'role:developer']
 *   ['filter' => 'role:alumni']
 *   ['filter' => 'role:staff,coordinator']
 */
class RoleFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        helper('role');

        // Ensure the user is authenticated first while keeping the session writable
        // until scope sync or assignment revocation completes.
        $authFilter = new SupabaseAuthFilter();
        $authResponse = $authFilter->authenticate($request, false);
        if ($authResponse instanceof ResponseInterface) {
            return $authResponse;
        }

        $authUser = session('auth_user');
        if (! is_array($authUser)) {
            return $this->forbiddenResponse($request, null, 'Unauthorized. Please log in.');
        }

        $userRole = normalize_role((string) ($authUser['role'] ?? ''));
        $allowedRoles = $this->expandAllowedRoles(is_array($arguments) ? $arguments : []);

        if ($allowedRoles !== [] && ! in_array($userRole, $allowedRoles, true)) {
            Activity_Model::recordSecurity(
                'Unauthorized Role Access Denied',
                'security',
                sprintf('Role "%s" attempted to access restricted route /%s', $userRole ?: 'unknown', trim($request->getUri()->getPath(), '/')),
                [
                    'user'           => $authUser,
                    'status'         => 'blocked',
                    'http_status'    => 403,
                    'required_roles' => $allowedRoles,
                    'route'          => '/' . ltrim($request->getUri()->getPath(), '/'),
                    'http_method'    => strtoupper($request->getMethod()),
                ],
                $request
            );
            return $this->forbiddenResponse($request, $userRole, 'Forbidden. You do not have permission to access this resource.');
        }

        // Enforce mandatory first-login password setup for Head Admins and Coordinators
        if (
            ! is_developer_role($userRole)
            && ($userRole === 'coordinator' || is_staff_role($userRole))
            && ! empty($authUser['must_change_password'])
        ) {
            Activity_Model::recordSecurity(
                'Access Blocked Pending First-Login Password Setup',
                'authentication',
                sprintf('Blocked access to /%s until temporary password is changed', trim($request->getUri()->getPath(), '/')),
                [
                    'user'        => $authUser,
                    'status'      => 'blocked',
                    'http_status' => 403,
                    'route'       => '/' . ltrim($request->getUri()->getPath(), '/'),
                    'http_method' => strtoupper($request->getMethod()),
                ],
                $request
            );
            if ($this->expectsHtmlRedirect($request)) {
                return redirect()->to(base_url('/'));
            }

            return service('response')->setStatusCode(403)->setJSON([
                'success'              => false,
                'must_change_password' => true,
                'message'              => 'You must set a new password before accessing your portal.',
            ]);
        }

        // Revalidate Head Admin and Coordinator assignments on every protected request
        // so assignment revocations or changes take effect immediately.
        if (! is_developer_role($userRole) && ($userRole === 'coordinator' || is_staff_role($userRole))) {
            $scopeService = new \App\Services\AssignmentScopeService();
            $scope = $scopeService->resolveCurrentUserScope();
            if ($scopeService->isDeniedScope($scope)) {
                $message = (string) ($scope['message'] ?? 'Your assignment is no longer valid. Please contact an administrator.');
                Activity_Model::recordSecurity(
                    'Session Terminated (Invalid Scope Assignment)',
                    'security',
                    $message,
                    [
                        'user'        => $authUser,
                        'status'      => 'blocked',
                        'http_status' => 403,
                        'route'       => '/' . ltrim($request->getUri()->getPath(), '/'),
                        'http_method' => strtoupper($request->getMethod()),
                    ],
                    $request
                );
                session()->remove('auth_user');
                session()->remove('supabase_session');

                if ($this->expectsHtmlRedirect($request)) {
                    return redirect()->to(base_url('/'));
                }

                return service('response')->setStatusCode(403)->setJSON([
                    'success' => false,
                    'message' => $message,
                ]);
            }
        }

        if (strtoupper($request->getMethod()) === 'GET' && session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        if ($contentType === '' || str_contains($contentType, 'text/html')) {
            $response->setHeader('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->setHeader('Pragma', 'no-cache');
        }

        return $response;
    }

    /**
     * Expand canonical role aliases ('head_admin'/'staff', 'coordinator', 'developer', 'alumni')
     * into canonical role names.
     *
     * @param list<string> $arguments
     * @return list<string>
     */
    private function expandAllowedRoles(array $arguments): array
    {
        $expanded = [];

        foreach ($arguments as $arg) {
            $group = normalize_role((string) $arg);
            if ($group === '') {
                continue;
            }

            switch ($group) {
                case 'head_admin':
                    $expanded = array_merge($expanded, staff_roles(), ['head_admin']);
                    break;
                case 'coordinator':
                    $expanded[] = 'coordinator';
                    break;
                case 'developer':
                    $expanded = array_merge($expanded, developer_roles(), ['developer']);
                    break;
                case 'alumni':
                    $expanded[] = 'alumni';
                    break;
                default:
                    $expanded[] = $group;
                    break;
            }
        }

        return array_values(array_unique($expanded));
    }

    private function forbiddenResponse(RequestInterface $request, ?string $userRole, string $message): ResponseInterface
    {
        if ($this->expectsHtmlRedirect($request)) {
            if ($userRole === null || $userRole === '') {
                return redirect()->to(base_url('/'));
            }

            return redirect()->to(login_redirect_for_role($userRole));
        }

        $statusCode = ($userRole === null || $userRole === '') ? 401 : 403;

        return service('response')->setStatusCode($statusCode)->setJSON([
            'success' => false,
            'message' => $message,
        ]);
    }

    private function expectsHtmlRedirect(RequestInterface $request): bool
    {
        if ($request instanceof IncomingRequest && $request->isAJAX()) {
            return false;
        }

        if (strtoupper($request->getMethod()) !== 'GET') {
            return false;
        }

        $path = strtolower(trim($request->getUri()->getPath(), '/'));

        return str_ends_with($path, '.html') || str_ends_with($path, 'staff/dashboard');
    }
}

