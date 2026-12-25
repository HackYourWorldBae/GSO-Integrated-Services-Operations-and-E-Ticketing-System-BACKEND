<?php

namespace App\Filters;

use App\Libraries\JwtService;
use App\Libraries\RequestContext;
use App\Models\UserSessionModel;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

/**
 * JwtAuthFilter - Protects routes by validating HttpOnly cookies and Bearer tokens.
 *
 * 1. Checks HttpOnly cookie `gso_jwt_token` first (primary web client security).
 * 2. Falls back to `Authorization: Bearer <token>` header for non-browser API clients.
 * 3. Enforces "One Session Per User" concurrent session validation.
 * 4. Populates RequestContext static registry for downstream controllers.
 */
class JwtAuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null): mixed
    {
        $jwt = new JwtService();

        // 1. Primary for web clients: Extract from HttpOnly cookie `gso_jwt_token`
        // Enforces browser-wide single session identity and prevents stale client Bearer tokens
        $cookieToken    = $request->getCookie('gso_jwt_token');
        $usedCookieAuth = !empty($cookieToken);
        $token          = $cookieToken;

        // 2. Secondary fallback: Extract from Authorization header (API / mobile / non-browser clients)
        $authHeader  = $request->getHeaderLine('Authorization');
        $bearerToken = $jwt->extractBearerToken($authHeader);
        if (empty($token)) {
            $token = $bearerToken;
        }

        if (empty($token)) {
            return Services::response()
                ->setStatusCode(ResponseInterface::HTTP_UNAUTHORIZED)
                ->setJSON([
                    'status'  => false,
                    'message' => 'Authorization token is missing.',
                    'code'    => 'TOKEN_MISSING',
                ]);
        }

        // CSRF defense for cookie-authenticated state-changing requests
        $method = strtoupper($request->getMethod());
        if ($usedCookieAuth && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $xRequestedWith = $request->getHeaderLine('X-Requested-With');
            if ($xRequestedWith !== 'XMLHttpRequest' && empty($bearerToken)) {
                return Services::response()
                    ->setStatusCode(ResponseInterface::HTTP_FORBIDDEN)
                    ->setJSON([
                        'status'  => false,
                        'message' => 'CSRF validation failed: missing required request header.',
                        'code'    => 'CSRF_VALIDATION_FAILED',
                    ]);
            }

            $origin = rtrim(strtolower($request->getHeaderLine('Origin')), '/');
            if ($origin !== '') {
                $corsConfig     = config('Cors');
                $allowedOrigins = array_map(
                    static fn($o) => rtrim(strtolower((string) $o), '/'),
                    $corsConfig->default['allowedOrigins'] ?? []
                );
                if (!in_array($origin, $allowedOrigins, true)) {
                    return Services::response()
                        ->setStatusCode(ResponseInterface::HTTP_FORBIDDEN)
                        ->setJSON([
                            'status'  => false,
                            'message' => 'CSRF validation failed: untrusted request origin.',
                            'code'    => 'CSRF_VALIDATION_FAILED',
                        ]);
                }
            }
        }

        $result = $jwt->validateToken($token, 'access');

        if (!$result['valid']) {
            return Services::response()
                ->setStatusCode(ResponseInterface::HTTP_UNAUTHORIZED)
                ->setJSON([
                    'status'  => false,
                    'message' => $result['error'],
                    'code'    => 'TOKEN_INVALID',
                ]);
        }

        $payload = $result['data']['data'] ?? [];
        $userId  = $payload['id'] ?? null;
        $sid     = $payload['sid'] ?? null;

        // 3. Enforce "One Session Per User" — require both userId and sid
        if (empty($userId) || empty($sid)) {
            return Services::response()
                ->setStatusCode(ResponseInterface::HTTP_UNAUTHORIZED)
                ->setJSON([
                    'status'  => false,
                    'message' => 'Invalid session claims in token.',
                    'code'    => 'TOKEN_INVALID',
                ]);
        }

        $userSessionModel = new UserSessionModel();
        if (!$userSessionModel->validateAndTouchSession((string) $userId, (string) $sid)) {
            $response = Services::response()
                ->setStatusCode(ResponseInterface::HTTP_UNAUTHORIZED)
                ->setJSON([
                    'status'  => false,
                    'message' => 'Your session has ended because this account was logged in from another device or location.',
                    'code'    => 'SESSION_SUPERSEDED',
                ]);

            // Clear the superseded cookie from the browser
            $response->deleteCookie('gso_jwt_token', '', '/', '');
            return $response;
        }

        // 4. Enforce Maintenance Mode Lockout for non-superadmins
        if (($payload['role'] ?? '') !== 'superadmin') {
            $systemSettingModel = new \App\Models\SystemSettingModel();
            if ($systemSettingModel->isMaintenanceActive()) {
                $uriPath = $request->getUri()->getPath();
                // Allow check-session, logout, and me so clients receive maintenance countdown and cleanly evict
                $isAuthExempt = str_contains($uriPath, 'auth/check-session') ||
                               str_contains($uriPath, 'auth/logout') ||
                               str_contains($uriPath, 'auth/me');

                if (!$isAuthExempt) {
                    $maintDetails = $systemSettingModel->getMaintenanceDetails();
                    return Services::response()
                        ->setStatusCode(ResponseInterface::HTTP_SERVICE_UNAVAILABLE)
                        ->setJSON([
                            'status'      => false,
                            'message'     => $maintDetails['message'] ?: 'The website is currently under emergency maintenance.',
                            'code'        => 'MAINTENANCE_MODE_ACTIVE',
                            'maintenance' => $maintDetails,
                        ]);
                }
            }
        }

        // Store the decoded JWT payload in the static RequestContext registry.
        RequestContext::setJwtPayload($payload);

        return null; // Allow the request to continue
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null): mixed
    {
        return null;
    }
}
