<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * UserMfaChallengeModel
 *
 * Manages hardened two-factor authentication (MFA) challenges and 6-digit OTP codes.
 * - OTP codes are stored strictly as SHA-256 hashes bound to the temp_token.
 * - Purpose column separates 'login' and '2fa_setup' flows.
 * - Atomic attempt increments and single-use consumption prevent race conditions.
 * - Resends enforce expiry, cooldown, max cap, and do not reset attempts.
 */
class UserMfaChallengeModel extends Model
{
    private const MAX_ATTEMPTS      = 5;
    private const MAX_RESENDS       = 3;
    private const RESEND_COOLDOWN   = 45;
    private const MAX_LIFETIME_SECS = 900;

    protected $table            = 'user_mfa_challenges';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = false;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = true;
    protected $createdField     = 'created_at';
    protected $updatedField     = 'updated_at';

    protected $allowedFields = [
        'id',
        'user_id',
        'temp_token',
        'otp_code',
        'purpose',
        'expires_at',
        'attempts',
        'resend_count',
        'ip_address',
        'user_agent',
        'created_at',
        'updated_at',
    ];

    /**
     * Compute a salted SHA-256 digest of the OTP code bound to its challenge token.
     */
    private function hashOtp(string $otpCode, string $tempToken): string
    {
        return hash('sha256', trim($otpCode) . '|' . trim($tempToken));
    }

    /**
     * Create a new MFA challenge for a user, invalidating previous challenges for the same purpose.
     */
    public function createChallenge(
        string $userId,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        int $ttlSeconds = 600,
        string $purpose = 'login'
    ): array {
        try {
            if (!$this->db->tableExists($this->table)) {
                return [
                    'success' => false,
                    'message' => 'MFA challenge store is unavailable.',
                ];
            }

            helper('sanitize');
            $id         = function_exists('generate_uuid') ? generate_uuid() : bin2hex(random_bytes(16));
            $tempToken  = bin2hex(random_bytes(32));
            $otpCode    = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $hashedOtp  = $this->hashOtp($otpCode, $tempToken);
            $now        = date('Y-m-d H:i:s');
            $expiresAt  = date('Y-m-d H:i:s', time() + $ttlSeconds);
            $hasPurpose = $this->db->fieldExists('purpose', $this->table);
            $hasResend  = $this->db->fieldExists('resend_count', $this->table);

            $deleteBuilder = $this->where('user_id', $userId);
            if ($hasPurpose) {
                $deleteBuilder->where('purpose', $purpose);
            }
            $deleteBuilder->delete();

            $record = [
                'id'         => $id,
                'user_id'    => $userId,
                'temp_token' => $tempToken,
                'otp_code'   => $hashedOtp,
                'expires_at' => $expiresAt,
                'attempts'   => 0,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent ? substr($userAgent, 0, 255) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($hasPurpose) {
                $record['purpose'] = $purpose;
            }
            if ($hasResend) {
                $record['resend_count'] = 0;
            }

            if (!$this->insert($record)) {
                return [
                    'success' => false,
                    'message' => 'Failed to persist MFA challenge.',
                ];
            }

            return [
                'success'    => true,
                'temp_token' => $tempToken,
                'otp_code'   => $otpCode,
                'expires_in' => $ttlSeconds,
                'expires_at' => $expiresAt,
                'purpose'    => $purpose,
            ];
        } catch (\Throwable $e) {
            log_message('error', '[UserMfaChallengeModel::createChallenge] ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Unable to create MFA challenge. Please try again.',
            ];
        }
    }

    /**
     * Verify an OTP challenge code with constant-time hash comparison and atomic updates.
     */
    public function verifyChallenge(string $tempToken, string $otpCode, string $expectedPurpose = 'login'): array
    {
        try {
            $cleanToken = trim($tempToken);
            $cleanOtp   = trim($otpCode);

            if ($cleanToken === '' || $cleanOtp === '') {
                return [
                    'valid'   => false,
                    'message' => 'Verification token and code are required.',
                ];
            }

            if (!$this->db->tableExists($this->table)) {
                return [
                    'valid'   => false,
                    'message' => 'MFA challenge system is unavailable. Please try again.',
                ];
            }

            $challenge = $this->where('temp_token', $cleanToken)->first();
            if (!$challenge) {
                return [
                    'valid'   => false,
                    'message' => 'Verification session has expired or is invalid. Please sign in again.',
                ];
            }

            // Enforce purpose separation when column exists
            if ($this->db->fieldExists('purpose', $this->table)) {
                if (($challenge['purpose'] ?? '') !== $expectedPurpose) {
                    return [
                        'valid'   => false,
                        'message' => 'Invalid verification session type.',
                    ];
                }
            }

            // Check expiration
            if (strtotime((string) $challenge['expires_at']) < time()) {
                $this->where('id', $challenge['id'])->delete();
                return [
                    'valid'   => false,
                    'message' => 'Verification code has expired. Please request a new code.',
                ];
            }

            // Check attempts lockout
            $attempts = (int) ($challenge['attempts'] ?? 0);
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->where('id', $challenge['id'])->delete();
                return [
                    'valid'   => false,
                    'message' => 'Too many failed verification attempts. Please sign in again.',
                ];
            }

            // Constant-time comparison against SHA-256 hash
            $expectedHash = $this->hashOtp($cleanOtp, $cleanToken);
            $storedHash   = (string) ($challenge['otp_code'] ?? '');
            if (!hash_equals($storedHash, $expectedHash)) {
                // Atomic increment prevents parallel brute-force race conditions
                $this->db->query(
                    "UPDATE {$this->table} SET attempts = attempts + 1, updated_at = ? WHERE id = ? AND attempts < ?",
                    [date('Y-m-d H:i:s'), $challenge['id'], self::MAX_ATTEMPTS]
                );

                $updated     = $this->select('attempts')->where('id', $challenge['id'])->first();
                $newAttempts = (int) ($updated['attempts'] ?? self::MAX_ATTEMPTS);

                if ($newAttempts >= self::MAX_ATTEMPTS) {
                    $this->where('id', $challenge['id'])->delete();
                    return [
                        'valid'              => false,
                        'message'            => 'Too many failed verification attempts. Please sign in again.',
                        'remaining_attempts' => 0,
                    ];
                }

                $remaining = max(0, self::MAX_ATTEMPTS - $newAttempts);
                return [
                    'valid'              => false,
                    'message'            => "Incorrect verification code. {$remaining} attempt(s) remaining.",
                    'remaining_attempts' => $remaining,
                ];
            }

            // Atomic single-use consumption prevents double-spend replays
            $this->db->query("DELETE FROM {$this->table} WHERE id = ?", [$challenge['id']]);
            if ($this->db->affectedRows() !== 1) {
                return [
                    'valid'   => false,
                    'message' => 'Verification session has already been used.',
                ];
            }

            return [
                'valid'   => true,
                'user_id' => $challenge['user_id'],
                'message' => 'MFA verification successful.',
            ];
        } catch (\Throwable $e) {
            log_message('error', '[UserMfaChallengeModel::verifyChallenge] ' . $e->getMessage());
            return [
                'valid'   => false,
                'message' => 'Verification failed. Please try again.',
            ];
        }
    }

    /**
     * Resend/refresh OTP for an existing valid, non-expired challenge token.
     * Enforces expiry, cooldown, max resend count, keeps attempts, and bounds total lifetime.
     */
    public function resendChallenge(
        string $tempToken,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        string $expectedPurpose = 'login'
    ): array {
        try {
            $cleanToken = trim($tempToken);
            if ($cleanToken === '' || !$this->db->tableExists($this->table)) {
                return [
                    'success' => false,
                    'message' => 'Invalid or expired session. Please log in again.',
                ];
            }

            $challenge = $this->where('temp_token', $cleanToken)->first();
            if (!$challenge) {
                return [
                    'success' => false,
                    'message' => 'Invalid or expired session. Please log in again.',
                ];
            }

            if ($this->db->fieldExists('purpose', $this->table)) {
                if (($challenge['purpose'] ?? '') !== $expectedPurpose) {
                    return [
                        'success' => false,
                        'message' => 'Invalid verification session type.',
                    ];
                }
            }

            // Reject and remove expired challenges
            $now = time();
            if (strtotime((string) $challenge['expires_at']) < $now) {
                $this->where('id', $challenge['id'])->delete();
                return [
                    'success' => false,
                    'message' => 'Verification session has expired. Please log in again.',
                ];
            }

            // Enforce resend cap
            $hasResend   = $this->db->fieldExists('resend_count', $this->table);
            $resendCount = $hasResend ? (int) ($challenge['resend_count'] ?? 0) : 0;
            if ($resendCount >= self::MAX_RESENDS) {
                return [
                    'success' => false,
                    'message' => 'Maximum number of resend requests reached. Please sign in again.',
                ];
            }

            // Enforce cooldown
            $lastSent = strtotime((string) ($challenge['updated_at'] ?: $challenge['created_at']));
            if ($now - $lastSent < self::RESEND_COOLDOWN) {
                $wait = self::RESEND_COOLDOWN - ($now - $lastSent);
                return [
                    'success' => false,
                    'message' => "Please wait {$wait} second(s) before requesting another verification code.",
                ];
            }

            // Bound expiry to MAX_LIFETIME_SECS from original created_at (never extend indefinitely)
            $createdAtTs   = strtotime((string) $challenge['created_at']) ?: $now;
            $maxExpiresTs  = $createdAtTs + self::MAX_LIFETIME_SECS;
            $newExpiresTs  = min($now + 600, $maxExpiresTs);
            $remainingSecs = max(0, $newExpiresTs - $now);
            if ($remainingSecs < 30) {
                $this->where('id', $challenge['id'])->delete();
                return [
                    'success' => false,
                    'message' => 'Verification session has expired. Please log in again.',
                ];
            }

            $newOtp    = str_pad((string) random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
            $hashedOtp = $this->hashOtp($newOtp, $cleanToken);

            $updateData = [
                'otp_code'   => $hashedOtp,
                'expires_at' => date('Y-m-d H:i:s', $newExpiresTs),
                'updated_at' => date('Y-m-d H:i:s', $now),
            ];
            if ($hasResend) {
                $updateData['resend_count'] = $resendCount + 1;
            }

            // Do NOT reset attempts
            $this->update($challenge['id'], $updateData);

            return [
                'success'    => true,
                'user_id'    => $challenge['user_id'],
                'otp_code'   => $newOtp,
                'temp_token' => $challenge['temp_token'],
                'expires_in' => $remainingSecs,
            ];
        } catch (\Throwable $e) {
            log_message('error', '[UserMfaChallengeModel::resendChallenge] ' . $e->getMessage());
            return [
                'success' => false,
                'message' => 'Could not resend verification code. Please log in again.',
            ];
        }
    }
}
