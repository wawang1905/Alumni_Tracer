<?php

namespace Config;

use CodeIgniter\Events\Events;
use CodeIgniter\Exceptions\FrameworkException;
use CodeIgniter\HotReloader\HotReloader;

/*
 * --------------------------------------------------------------------
 * Application Events
 * --------------------------------------------------------------------
 * Events allow you to tap into the execution of the program without
 * modifying or extending core files. This file provides a central
 * location to define your events, though they can always be added
 * at run-time, also, if needed.
 *
 * You create code that can execute by subscribing to events with
 * the 'on()' method. This accepts any form of callable, including
 * Closures, that will be executed when the event is triggered.
 *
 * Example:
 *      Events::on('create', [$myInstance, 'myMethod']);
 */

Events::on('pre_system', static function (): void {
    if (ENVIRONMENT !== 'testing') {
        if (ini_get('zlib.output_compression')) {
            throw FrameworkException::forEnabledZlibOutputCompression();
        }

        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        ob_start(static fn ($buffer) => $buffer);
    }

    /*
     * --------------------------------------------------------------------
     * Debug Toolbar Listeners.
     * --------------------------------------------------------------------
     * If you delete, they will no longer be collected.
     */
    if (CI_DEBUG && ! is_cli()) {
        Events::on('DBQuery', 'CodeIgniter\Debug\Toolbar\Collectors\Database::collect');
        service('toolbar')->respond();
        // Hot Reload route - for framework use on the hot reloader.
        if (ENVIRONMENT === 'development') {
            service('routes')->get('__hot-reload', static function (): void {
                (new HotReloader())->run();
            });
        }
    }

    // Capture PHP fatal errors for Developer System Monitoring & Render stderr
    if (! is_cli()) {
        register_shutdown_function(static function (): void {
            $err = error_get_last();
            if ($err === null) {
                return;
            }
            $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
            if (! in_array($err['type'] ?? 0, $fatalTypes, true)) {
                return;
            }
            $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
            if (str_contains($uri, 'developer/monitoring')) {
                return;
            }
            (new \App\Services\SystemMonitoringService())->recordError(
                'php_error',
                'critical',
                (string) ($err['message'] ?? 'Fatal PHP error'),
                'php_runtime',
                [
                    'endpoint'          => $uri,
                    'http_status'       => 500,
                    'technical_details' => [
                        'file' => basename((string) ($err['file'] ?? '')),
                        'line' => (int) ($err['line'] ?? 0),
                    ],
                ]
            );
        });
    }
});

// Capture failed API / HTTP error responses (400, 401, 403, 404 API, 422, 429, 500+) automatically
Events::on('post_system', static function (): void {
    if (is_cli()) {
        return;
    }
    try {
        $response = service('response');
        $status = $response ? (int) $response->getStatusCode() : 200;
        if ($status < 400) {
            return;
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        if (str_contains($uri, 'developer/monitoring')) {
            return;
        }
        // Skip noisy 404s for static assets (favicon, images, css, js, source maps)
        $pathOnly = (string) parse_url($uri, PHP_URL_PATH);
        if ($status === 404 && preg_match('/\.(ico|png|jpe?g|gif|svg|webp|css|js|map|woff2?|ttf)$/i', $pathOnly)) {
            return;
        }

        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);
        $message = is_array($decoded) && ! empty($decoded['message'])
            ? (string) $decoded['message']
            : "HTTP {$status} response on {$pathOnly}";

        $validationErrors = (is_array($decoded) && ! empty($decoded['errors']) && is_array($decoded['errors']))
            ? $decoded['errors']
            : null;
        if ($validationErrors !== null) {
            $flatErrors = implode('; ', array_map('strval', array_values($validationErrors)));
            if ($flatErrors !== '' && ! str_contains($message, $flatErrors)) {
                $message .= ' (' . $flatErrors . ')';
            }
        }

        $errorType = 'api_error';
        $severity = 'medium';
        if ($status >= 500) {
            $severity = 'critical';
            $errorType = str_contains(strtolower($message), 'database') || str_contains(strtolower($message), 'sql')
                ? 'database_error'
                : 'application_error';
        } elseif ($status === 429) {
            $severity = 'high';
            $errorType = 'auth_error';
        } elseif ($status === 401 || $status === 403) {
            $severity = 'medium';
            $errorType = 'auth_error';
        } elseif ($status === 400 || $status === 422 || $status === 404) {
            $severity = 'low';
            $errorType = 'api_error';
        }

        $pathParts = array_values(array_filter(explode('/', trim($pathOnly, '/'))));
        $lowerPath = strtolower($pathOnly);
        $module = 'general';
        foreach (['payments', 'surveys', 'events', 'news', 'coordinators', 'colleges', 'departments', 'batches', 'reports', 'alumni', 'auth', 'developer'] as $knownMod) {
            if (str_contains($lowerPath, $knownMod)) {
                $module = $knownMod;
                break;
            }
        }
        if ($module === 'general') {
            $filteredParts = array_values(array_filter($pathParts, static function (string $part): bool {
                return ! in_array(strtolower($part), ['alumni_tracer', 'public', 'index.php', 'staff', 'coordinator', 'api'], true);
            }));
            $module = strtolower((string) ($filteredParts[0] ?? 'general'));
        }

        $techDetails = [
            'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
        ];
        if ($validationErrors !== null) {
            $techDetails['validation_errors'] = $validationErrors;
        }

        (new \App\Services\SystemMonitoringService())->recordError(
            $errorType,
            $severity,
            $message,
            $module !== '' ? $module : 'general',
            [
                'endpoint'          => $uri,
                'http_status'       => $status,
                'technical_details' => $techDetails,
            ]
        );
    } catch (\Throwable) {
        // Never interfere with response delivery
    }
});
