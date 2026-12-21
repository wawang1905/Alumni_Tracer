<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Exposes the active CSRF token to same-origin frontend scripts safely via:
 *  1. `X-CSRF-TOKEN` response header (works even when `csrf_cookie_name` is HttpOnly)
 *  2. `<meta name="csrf-token" content="...">` injected into HTML responses
 *
 * Keeps session and CSRF cookies `HttpOnly` while ensuring `CsrfFetch.js` always
 * has the exact token required for `POST`/`PUT`/`PATCH`/`DELETE` requests (including logout).
 */
class CsrfTokenResponseFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        return null;
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Calling csrf_hash() ensures Security initializes and attaches the csrf_cookie_name
        // cookie to the response if the browser does not already hold one.
        $token = csrf_hash();
        if (! is_string($token) || $token === '') {
            return $response;
        }

        $response->setHeader('X-CSRF-TOKEN', $token);
        if (ENVIRONMENT === 'production') {
            $response->setHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        $response->removeHeader('X-Powered-By');

        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        if ($contentType !== '' && ! str_contains($contentType, 'text/html')) {
            return $response;
        }

        $body = $response->getBody();
        if (! is_string($body) || $body === '' || stripos($body, '</head>') === false) {
            return $response;
        }

        $metaTag = '<meta name="csrf-token" content="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
        if (preg_match('/<meta\s+name=["\']csrf-token["\'][^>]*>/i', $body) === 1) {
            $updated = preg_replace('/<meta\s+name=["\']csrf-token["\'][^>]*>/i', $metaTag, $body, 1);
        } else {
            $updated = preg_replace('/<\/head>/i', "    {$metaTag}\n</head>", $body, 1);
        }

        if (is_string($updated)) {
            $response->setBody($updated);
        }

        return $response;
    }
}
