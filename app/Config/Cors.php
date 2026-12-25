<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Cross-Origin Resource Sharing (CORS) Configuration
 *
 * Configured for the GSO Vue.js frontend.
 * Dynamically allows local dev ports (`http://localhost:5173`, `http://localhost:4173`)
 * and production origins (`FRONTEND_URL` from `.env`).
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/CORS
 */
class Cors extends BaseConfig
{
    public array $default = [
        'allowedOrigins' => [],

        'allowedOriginsPatterns' => [],

        // Must be true when the frontend sends Authorization headers / credentials.
        'supportsCredentials' => true,

        // Allow the Authorization header so Bearer JWT tokens can be sent.
        'allowedHeaders' => ['Content-Type', 'Authorization', 'Accept', 'X-Requested-With', 'X-CSRF-TOKEN', 'X-Content-Type-Options'],

        'exposedHeaders' => [],

        'allowedMethods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],

        'maxAge' => 7200,
    ];

    public function __construct()
    {
        parent::__construct();

        // Allow local dev origins ONLY outside production
        if (!defined('ENVIRONMENT') || ENVIRONMENT !== 'production') {
            $this->default['allowedOrigins'] = [
                'http://localhost:5173',
                'http://localhost:4173',
            ];
        }

        // Dynamically add production APP_FRONTEND_URL if set in .env
        $productionUrl = env('APP_FRONTEND_URL');
        if (!empty($productionUrl)) {
            $normalized = rtrim((string) $productionUrl, '/');
            if (!in_array($normalized, $this->default['allowedOrigins'], true)) {
                $this->default['allowedOrigins'][] = $normalized;
            }
        }

        // Optional comma-separated additional allowed origins
        $extraOrigins = (string) env('CORS_ALLOWED_ORIGINS', '');
        if ($extraOrigins !== '') {
            foreach (explode(',', $extraOrigins) as $origin) {
                $normalized = rtrim(trim($origin), '/');
                if ($normalized !== '' && !in_array($normalized, $this->default['allowedOrigins'], true)) {
                    $this->default['allowedOrigins'][] = $normalized;
                }
            }
        }
    }
}
