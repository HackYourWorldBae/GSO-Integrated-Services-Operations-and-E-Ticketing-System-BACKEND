<?php


/**
 * Sanitization & Validation Helpers
 *
 * Provides unified, reusable helpers for input sanitization,
 * UUID generation, and ticket ID formatting.
 *
 * Usage: helper('sanitize') OR load via App\Controllers\BaseApiController.
 */

if (!function_exists('sanitize_string')) {
    /**
     * Strip HTML tags and trim whitespace from a string.
     * Handles null values gracefully.
     */
    function sanitize_string(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        return trim(strip_tags($value));
    }
}

if (!function_exists('sanitize_array')) {
    /**
     * Recursively sanitize all string values in an array.
     * Non-string scalars (int, bool, float) are passed through unchanged.
     *
     * @param array $data
     * @return array
     */
    function sanitize_array(array $data): array
    {
        array_walk_recursive($data, static function (&$value) {
            if (is_string($value)) {
                $value = trim(strip_tags($value));
            }
        });

        return $data;
    }
}

if (!function_exists('generate_uuid')) {
    /**
     * Generate a version-4 UUID string.
     * Used as primary keys for users and personnel records.
     */
    function generate_uuid(): string
    {
        $data    = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}

if (!function_exists('generate_ticket_id')) {
    /**
     * Generate a human-readable ticket ID with a sequence counter.
     *
     * Format: {UNIT}-TIC-{sequence}-{year}
     * Example: FGMU-TIC-42-2026
     *
     * @param string $unitCode e.g., 'FGMU', 'LEAU', 'SSU'
     * @param int    $sequence The next sequential number for this unit+year.
     */
    function generate_ticket_id(string $unitCode, int $sequence): string
    {
        $year = date('Y');
        return strtoupper($unitCode) . '-TIC-' . $sequence . '-' . $year;
    }
}

if (!function_exists('api_response')) {
    /**
     * Build a standardised API response array.
     *
     * @param bool   $status  Whether the operation succeeded.
     * @param string $message Human-readable description.
     * @param array  $data    Payload to return.
     * @param int    $code    HTTP status code.
     */
    function api_response(bool $status, string $message, array $data = [], int $code = 200): array
    {
        return [
            'status'  => $status,
            'code'    => $code,
            'message' => $message,
            'data'    => $data,
        ];
    }
}

if (!function_exists('validate_strong_password')) {
    /**
     * Unified strong password policy:
     * 8-64 characters, at least one uppercase letter, one lowercase letter, and one digit.
     *
     * @return string|null Error message when invalid, or null when valid.
     */
    function validate_strong_password(string $password): ?string
    {
        if ($password === '') {
            return 'Password is required.';
        }
        if (strlen($password) < 8) {
            return 'Password must be at least 8 characters long.';
        }
        if (strlen($password) > 64) {
            return 'Password must not exceed 64 characters.';
        }
        if (!preg_match('/[A-Z]/', $password)) {
            return 'Password must contain at least one capital letter (A-Z).';
        }
        if (!preg_match('/[a-z]/', $password)) {
            return 'Password must contain at least one small letter (a-z).';
        }
        if (!preg_match('/[0-9]/', $password)) {
            return 'Password must contain at least one number.';
        }

        return null;
    }
}
