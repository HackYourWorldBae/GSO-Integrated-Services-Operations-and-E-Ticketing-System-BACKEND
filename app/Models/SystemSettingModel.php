<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * SystemSettingModel
 *
 * Manages global application and infrastructure settings stored in the database.
 * Supports fallback to environment variables (.env).
 */
class SystemSettingModel extends Model
{
    protected $table            = 'system_settings';
    protected $primaryKey       = 'key';
    protected $useAutoIncrement = false;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = ['key', 'value', 'description'];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    private const SENSITIVE_KEYS = [
        'google_drive_client_secret',
        'google_drive_refresh_token',
        'google_drive_credentials_json',
        'resend_api_key',
    ];

    private const ENC_PREFIX = 'ENC::';
    private const MAINTENANCE_CACHE_KEY = 'system_maintenance_settings';
    private const MAINTENANCE_CACHE_TTL = 15;

    private function invalidateMaintenanceCache(): void
    {
        try {
            cache()->delete(self::MAINTENANCE_CACHE_KEY);
        } catch (\Throwable $e) {
            // Non-fatal
        }
    }

    /**
     * Derive a dedicated 256-bit AES key for system_settings from encryption.key.
     */
    private function getSettingsEncryptionKey(): string
    {
        $rawKey = env('encryption.key') ?: getenv('encryption.key');
        if (empty($rawKey)) {
            throw new \RuntimeException('encryption.key is not configured.');
        }

        return hash_hmac('sha256', 'gso-system-settings-key', (string) $rawKey, true);
    }

    /**
     * Encrypt a sensitive setting value with AES-256-GCM.
     */
    private function encryptValue(string $plaintext): string
    {
        $key = $this->getSettingsEncryptionKey();
        $iv  = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ciphertext === false) {
            throw new \RuntimeException('Failed to encrypt system setting.');
        }

        return self::ENC_PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypt a setting value if it carries the ENC:: prefix.
     */
    private function decryptValue(string $value): string
    {
        if (!str_starts_with($value, self::ENC_PREFIX)) {
            return $value; // Legacy plaintext compatibility until re-saved
        }

        $decoded = base64_decode(substr($value, strlen(self::ENC_PREFIX)), true);
        if ($decoded === false || strlen($decoded) <= 28) {
            throw new \RuntimeException('Encrypted system setting payload is corrupted.');
        }

        $key        = $this->getSettingsEncryptionKey();
        $iv         = substr($decoded, 0, 12);
        $tag        = substr($decoded, 12, 16);
        $ciphertext = substr($decoded, 28);

        $plaintext = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            throw new \RuntimeException('Failed to decrypt system setting.');
        }

        return $plaintext;
    }

    /**
     * Retrieve a setting by key with .env fallback.
     */
    public function getSetting(string $key, $default = null): ?string
    {
        try {
            $record = $this->where('key', $key)->first();
            if ($record && isset($record['value']) && $record['value'] !== '') {
                $val = (string) $record['value'];
                if (in_array($key, self::SENSITIVE_KEYS, true)) {
                    return $this->decryptValue($val);
                }
                return $val;
            }
        } catch (\Throwable $e) {
            // Defensive: if DB connection or decryption fails, log and proceed to .env fallback
            log_message('error', "[SystemSettingModel::getSetting] Error for key '{$key}': " . $e->getMessage());
        }

        // Fallbacks to environment variables
        if ($key === 'resend_api_key') {
            $envVal = env('RESEND_API_KEY', getenv('RESEND_API_KEY') ?: null);
            if (!empty($envVal)) {
                return $envVal;
            }
        } elseif ($key === 'resend_from_email') {
            $envVal = env('RESEND_FROM_EMAIL', getenv('RESEND_FROM_EMAIL') ?: null);
            if (!empty($envVal)) {
                return $envVal;
            }
        } elseif ($key === 'resend_notifications_enabled') {
            $envVal = env('RESEND_NOTIFICATIONS_ENABLED', getenv('RESEND_NOTIFICATIONS_ENABLED') ?: null);
            if ($envVal !== null && $envVal !== '') {
                return (string) $envVal;
            }
        }

        return $default;
    }

    /**
     * Persist or update a system setting (encrypting sensitive keys at rest).
     */
    public function setSetting(string $key, ?string $value, ?string $description = null): bool
    {
        $storedValue = $value;
        if ($storedValue !== null && $storedValue !== '' && in_array($key, self::SENSITIVE_KEYS, true)) {
            $storedValue = $this->encryptValue($storedValue);
        }

        $existing = $this->where('key', $key)->first();
        if ($existing) {
            $data = ['value' => $storedValue];
            if ($description !== null) {
                $data['description'] = $description;
            }
            $result = $this->update($key, $data);
        } else {
            $result = (bool) $this->insert([
                'key'         => $key,
                'value'       => $storedValue,
                'description' => $description ?? "Configuration key: {$key}",
            ]);
        }

        if (str_starts_with($key, 'maintenance_')) {
            $this->invalidateMaintenanceCache();
        } elseif ($key === 'work_start_time' || $key === 'work_end_time' || str_starts_with($key, 'lunch_') || str_starts_with($key, 'morning_break_') || str_starts_with($key, 'afternoon_break_') || str_starts_with($key, 'exclude_') || str_starts_with($key, 'continuation_') || $key === 'daily_continuation_enabled' || $key === 'standard_daily_hours') {
            \App\Libraries\WorkCalendar::clearCache();
        }

        return $result;
    }

    /**
     * Check if Resend API key is configured.
     */
    public function isResendConfigured(): bool
    {
        $key = $this->getSetting('resend_api_key');
        return !empty($key) && str_starts_with($key, 're_');
    }

    /**
     * Get masked API key for safe UI display (e.g., 're_••••••••••••3a4b').
     */
    public function getMaskedResendKey(): string
    {
        $key = $this->getSetting('resend_api_key');
        if (empty($key)) {
            return '';
        }

        $length = strlen($key);
        if ($length <= 8) {
            return str_repeat('•', $length);
        }

        $prefix = substr($key, 0, 3);
        $suffix = substr($key, -4);
        return $prefix . str_repeat('•', max(4, $length - 7)) . $suffix;
    }

    /**
     * Determine if the system is currently under emergency or scheduled maintenance mode.
     */
    public function isMaintenanceActive(): bool
    {
        return (bool) ($this->getMaintenanceDetails()['active'] ?? false);
    }

    /**
     * Retrieve structured maintenance mode metadata (cached briefly to avoid per-request DB hits).
     */
    public function getMaintenanceDetails(): array
    {
        try {
            $cached = cache()->get(self::MAINTENANCE_CACHE_KEY);
            if (is_array($cached) && array_key_exists('active', $cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {
            // Fall through to DB
        }

        $keys = [
            'maintenance_mode',
            'maintenance_message',
            'maintenance_countdown_seconds',
            'maintenance_activated_at',
        ];
        $map = [];
        try {
            $rows = $this->select('key, value')->whereIn('key', $keys)->findAll();
            foreach ($rows as $row) {
                if (isset($row['key']) && isset($row['value']) && $row['value'] !== '') {
                    $map[$row['key']] = (string) $row['value'];
                }
            }
        } catch (\Throwable $e) {
            log_message('error', '[SystemSettingModel::getMaintenanceDetails] Error: ' . $e->getMessage());
        }

        $modeVal   = $map['maintenance_mode'] ?? '0';
        $active    = ($modeVal === '1' || $modeVal === 'true');
        $message   = !empty($map['maintenance_message'])
            ? $map['maintenance_message']
            : 'The system is currently undergoing scheduled maintenance. Please check back shortly.';
        $countdown = (int) ($map['maintenance_countdown_seconds'] ?? 30);
        $timestamp = $map['maintenance_activated_at'] ?? null;

        $details = [
            'active'            => $active,
            'message'           => $message,
            'countdown_seconds' => max(5, min(300, $countdown)),
            'activated_at'      => $timestamp,
        ];

        try {
            cache()->save(self::MAINTENANCE_CACHE_KEY, $details, self::MAINTENANCE_CACHE_TTL);
        } catch (\Throwable $e) {
            // Non-fatal
        }

        return $details;
    }

    /**
     * Set maintenance mode state and parameters.
     */
    public function setMaintenanceMode(bool $active, string $message = '', int $countdown = 30, ?string $actorId = null): bool
    {
        $val = $active ? '1' : '0';
        $this->setSetting('maintenance_mode', $val, 'Emergency or scheduled maintenance mode switch (1=active, 0=inactive)');

        if (!empty($message)) {
            $this->setSetting('maintenance_message', trim($message), 'Announcement message displayed to users during maintenance mode');
        }

        $countdownVal = (string) max(5, min(300, $countdown));
        $this->setSetting('maintenance_countdown_seconds', $countdownVal, 'Countdown in seconds provided to active users before automated session logout');

        $now = $active ? date('Y-m-d H:i:s') : null;
        $this->setSetting('maintenance_activated_at', $now, 'Timestamp when maintenance mode was initiated');

        $this->invalidateMaintenanceCache();

        return true;
    }
}
