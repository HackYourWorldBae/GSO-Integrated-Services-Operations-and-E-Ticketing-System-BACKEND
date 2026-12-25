<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * SecurityHeadersFilter
 *
 * Attaches industry-standard HTTP security headers to every response
 * to defend against XSS, clickjacking, MIME-sniffing, and SSL stripping.
 *
 * Implements OWASP REST API Security Best Practices.
 */
class SecurityHeadersFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        // No pre-request action required
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // 1. Prevent MIME-sniffing vulnerabilities
        $response->setHeader('X-Content-Type-Options', 'nosniff');

        // 2. Prevent clickjacking (don't allow framing of API responses)
        $response->setHeader('X-Frame-Options', 'DENY');

        // 3. Default restrictive CSP for API responses (do not overwrite stricter per-endpoint CSP)
        if (!$response->hasHeader('Content-Security-Policy')) {
            $response->setHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
        }

        // 4. Strict Referrer Policy to prevent leaking sensitive query strings across domains
        $response->setHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

        // 5. Restrict permissions (disable camera, mic, geolocation for API endpoints)
        $response->setHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');

        // 6. Enforce HSTS if running over HTTPS or in production environment
        $isProd = defined('ENVIRONMENT') && ENVIRONMENT === 'production';
        if ($request->isSecure() || $isProd) {
            $response->setHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        }

        return $response;
    }
}
