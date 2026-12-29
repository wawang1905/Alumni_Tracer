<?php

namespace App\Filters;

use App\Models\Activity_Model;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Centralized server-side page/module navigation audit filter.
 *
 * Automatically records visits to authenticated portal HTML pages across all roles
 * (Developer, Head Admin, Coordinator, Alumni) while strictly excluding static assets,
 * background polling APIs, monitoring endpoints (preventing self-logging loops), and
 * redirects/duplicates.
 */
class ActivityNavigationFilter implements FilterInterface
{
    /**
     * Canonical route -> [module, pageTitle] registry.
     * Any future `*.html` page under alumni/, staff/, coordinator/, or developer/
     * is also handled automatically via fallback derivation.
     *
     * @var array<string, array{module: string, page: string}>
     */
    private const PAGE_REGISTRY = [
        // Alumni portal
        'alumni/main.html'          => ['module' => 'dashboard', 'page' => 'Alumni Dashboard'],
        'alumni/events.html'        => ['module' => 'events', 'page' => 'Alumni Events'],
        'alumni/news.html'          => ['module' => 'news', 'page' => 'Alumni News & Announcements'],
        'alumni/surveys.html'       => ['module' => 'surveys', 'page' => 'Alumni Surveys'],
        'alumni/surveyrespond.html' => ['module' => 'surveys', 'page' => 'Survey Response Form'],
        'alumni/profile.html'       => ['module' => 'profile', 'page' => 'Alumni Profile & Digital ID'],

        // Head Admin (Staff) portal
        'staff/dashboard'                    => ['module' => 'dashboard', 'page' => 'Head Admin Dashboard'],
        'staff/dashboard.html'               => ['module' => 'dashboard', 'page' => 'Head Admin Dashboard'],
        'staff/alumnimanagement.html'        => ['module' => 'alumni', 'page' => 'Alumni Management'],
        'staff/alumnibatchdetails.html'      => ['module' => 'batches', 'page' => 'Alumni Batch Details'],
        'staff/alumnicollegedetails.html'    => ['module' => 'colleges', 'page' => 'Alumni College Details'],
        'staff/alumnicoursedetails.html'     => ['module' => 'departments', 'page' => 'Alumni Course Details'],
        'staff/colleges.html'                => ['module' => 'colleges', 'page' => 'College Management'],
        'staff/departments.html'             => ['module' => 'departments', 'page' => 'Department Management'],
        'staff/coordinators.html'            => ['module' => 'coordinators', 'page' => 'Coordinator Management'],
        'staff/survey.html'                  => ['module' => 'surveys', 'page' => 'Survey Management'],
        'staff/surveys.html'                 => ['module' => 'surveys', 'page' => 'Survey Management'],
        'staff/surveycreate.html'            => ['module' => 'surveys', 'page' => 'Survey Builder'],
        'staff/surveyresponses.html'         => ['module' => 'surveys', 'page' => 'Survey Responses'],
        'staff/surveyresponsedetails.html'   => ['module' => 'surveys', 'page' => 'Survey Response Details'],
        'staff/surveyallresponsesdetails.html' => ['module' => 'surveys', 'page' => 'All Survey Responses'],
        'staff/payments.html'                => ['module' => 'payments', 'page' => 'Payment Management'],
        'staff/events.html'                  => ['module' => 'events', 'page' => 'Events Management'],
        'staff/news.html'                    => ['module' => 'news', 'page' => 'News & Announcements'],
        'staff/reports.html'                 => ['module' => 'reports', 'page' => 'Reports & Analytics'],

        // Coordinator portal
        'coordinator/dashboard.html'             => ['module' => 'dashboard', 'page' => 'Coordinator Dashboard'],
        'coordinator/alumni.html'                => ['module' => 'alumni', 'page' => 'Assigned College Alumni'],
        'coordinator/events.html'                => ['module' => 'events', 'page' => 'Coordinator Events'],
        'coordinator/reports.html'               => ['module' => 'reports', 'page' => 'Coordinator Reports'],
        'coordinator/surveyresponses.html'       => ['module' => 'surveys', 'page' => 'Coordinator Survey Responses'],
        'coordinator/surveyresponsedetails.html' => ['module' => 'surveys', 'page' => 'Coordinator Survey Response Details'],

        // Developer portal
        'developer/dashboard.html'        => ['module' => 'dashboard', 'page' => 'Developer Overview'],
        'developer/overview.html'         => ['module' => 'dashboard', 'page' => 'Developer Overview'],
        'developer/usermanagement.html'   => ['module' => 'users', 'page' => 'Head Admin User Management'],
        'developer/schoolinfo.html'       => ['module' => 'campuses', 'page' => 'Campus & School Info'],
        'developer/backuprestore.html'    => ['module' => 'backups', 'page' => 'Backup & Restore'],
        'developer/systemmonitoring.html' => ['module' => 'monitoring', 'page' => 'System Monitoring & Audit Logs'],
    ];

    public function before(RequestInterface $request, $arguments = null)
    {
        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        try {
            if (! ($request instanceof IncomingRequest)) {
                return $response;
            }

            // Only track page navigation GET requests (never background AJAX, assets, or redirects)
            if (strtoupper($request->getMethod()) !== 'GET') {
                return $response;
            }

            if ($request instanceof IncomingRequest && $request->isAJAX()) {
                return $response;
            }

            $statusCode = $response->getStatusCode();
            if ($statusCode >= 300 && $statusCode < 400) {
                return $response;
            }

            $rawPath = trim($request->getUri()->getPath(), '/');
            // Normalize subdirectory deployments (e.g. Alumni_Tracer/public/staff/Dashboard.html -> staff/Dashboard.html)
            $normalizedPath = $this->normalizeRoutePath($rawPath);
            $lowerPath = strtolower($normalizedPath);

            // Strictly skip assets and polling/monitoring endpoints
            if (
                $lowerPath === ''
                || preg_match('/\.(css|js|png|jpg|jpeg|gif|svg|ico|webp|woff2?|ttf|map)$/i', $lowerPath) === 1
                || str_starts_with($lowerPath, 'developer/monitoring/')
                || str_starts_with($lowerPath, 'activity/')
                || str_starts_with($lowerPath, 'auth/')
            ) {
                return $response;
            }

            $pageMeta = $this->resolvePageMeta($lowerPath);
            if ($pageMeta === null) {
                return $response;
            }

            $authUser = session()->has('auth_user') ? session('auth_user') : null;
            if (! is_array($authUser) || empty($authUser['email'])) {
                return $response;
            }

            // Short-window deduplication (2s) per user + route + status to suppress rapid duplicate refreshes
            $userId = (int) ($authUser['id'] ?? $authUser['ID'] ?? 0);
            $dedupeKey = 'nav_audit_' . substr(hash('sha256', $userId . '|' . $lowerPath . '|' . $statusCode), 0, 24);
            try {
                if (cache()->get($dedupeKey) !== null) {
                    return $response;
                }
                cache()->save($dedupeKey, 1, 2);
            } catch (\Throwable) {
                // Non-blocking if cache unavailable
            }

            $outcomeStatus = $statusCode >= 500
                ? 'failed'
                : ($statusCode === 401 || $statusCode === 403 ? 'blocked' : 'success');

            Activity_Model::record(
                'Accessed ' . $pageMeta['page'],
                $pageMeta['module'],
                sprintf('Navigated to %s (/%s)', $pageMeta['page'], $normalizedPath),
                [
                    'user'        => $authUser,
                    'event_type'  => $outcomeStatus === 'blocked' ? 'security' : 'navigation',
                    'page'        => $pageMeta['page'],
                    'route'       => '/' . $normalizedPath,
                    'http_method' => 'GET',
                    'http_status' => $statusCode,
                    'status'      => $outcomeStatus,
                ],
                $request
            );
        } catch (\Throwable $e) {
            log_message('warning', 'ActivityNavigationFilter notice: {msg}', ['msg' => $e->getMessage()]);
        }

        return $response;
    }

    private function normalizeRoutePath(string $rawPath): string
    {
        $path = trim(str_replace('\\', '/', $rawPath), '/');
        if (preg_match('#(?:^|/)((?:alumni|staff|coordinator|developer)/.+)$#i', $path, $matches) === 1) {
            return $matches[1];
        }

        return $path;
    }

    /**
     * @return array{module: string, page: string}|null
     */
    private function resolvePageMeta(string $lowerPath): ?array
    {
        if (isset(self::PAGE_REGISTRY[$lowerPath])) {
            return self::PAGE_REGISTRY[$lowerPath];
        }

        // Automatically cover any future HTML portal module under role prefixes
        if (preg_match('#^(alumni|staff|coordinator|developer)/([a-z0-9_\-]+)\.html$#i', $lowerPath, $m) === 1) {
            $area = strtolower($m[1]);
            $slug = preg_replace('/([a-z])([A-Z])/', '$1 $2', $m[2]) ?? $m[2];
            $title = ucwords(str_replace(['_', '-'], ' ', $slug));
            $module = $area === 'developer' ? 'developer' : $area;

            return [
                'module' => $module,
                'page'   => ucfirst($area) . ' ' . $title,
            ];
        }

        return null;
    }
}
