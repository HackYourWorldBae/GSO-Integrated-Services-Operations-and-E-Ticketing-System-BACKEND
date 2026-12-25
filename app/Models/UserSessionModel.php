<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * UserSessionModel
 *
 * Enforces "One Active Session Per User".
 * Manages session tokens (sid) embedded in JWT claims.
 */
class UserSessionModel extends Model
{
    protected $table            = 'user_sessions';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = false;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = false;

    protected $allowedFields = [
        'id',
        'user_id',
        'session_id',
        'ip_address',
        'user_agent',
        'created_at',
        'last_activity',
    ];

    /**
     * Register a new active session for a user.
     * Invalidates any prior active session for this user (Single Session Enforcement).
     */
    public function registerSession(string $userId, string $sessionId, ?string $ipAddress = null, ?string $userAgent = null): void
    {
        try {
            helper('sanitize');
            $id = function_exists('generate_uuid') ? generate_uuid() : bin2hex(random_bytes(16));
            $now = date('Y-m-d H:i:s');

            // Strictly enforce 1 session per user: delete any prior session for this user
            $this->where('user_id', $userId)->delete();

            $record = [
                'id'         => $id,
                'user_id'    => $userId,
                'session_id' => $sessionId,
                'ip_address' => $ipAddress,
                'user_agent' => $userAgent,
                'created_at' => $now,
            ];

            // Dynamically support last_activity or last_active
            if ($this->db->fieldExists('last_activity', $this->table)) {
                $record['last_activity'] = $now;
            } elseif ($this->db->fieldExists('last_active', $this->table)) {
                $record['last_active'] = $now;
            }

            // Insert the single active session record
            $this->insert($record);
        } catch (\Throwable $e) {
            log_message('error', '[UserSessionModel] registerSession error: ' . $e->getMessage());
        }
    }

    /**
     * Per-database memoization of the activity column name to avoid SHOW COLUMNS on every request.
     *
     * @var array<string, string|false>
     */
    private static array $activityColumnCache = [];

    private function resolveActivityColumn(): ?string
    {
        $dbKey = (string) ($this->db->database ?? 'default') . ':' . $this->table;
        if (!array_key_exists($dbKey, self::$activityColumnCache)) {
            if ($this->db->fieldExists('last_activity', $this->table)) {
                self::$activityColumnCache[$dbKey] = 'last_activity';
            } elseif ($this->db->fieldExists('last_active', $this->table)) {
                self::$activityColumnCache[$dbKey] = 'last_active';
            } else {
                self::$activityColumnCache[$dbKey] = false;
            }
        }

        return self::$activityColumnCache[$dbKey] === false ? null : self::$activityColumnCache[$dbKey];
    }

    /**
     * Validate session ownership and touch last activity in a single SELECT (throttled UPDATE >60s).
     */
    public function validateAndTouchSession(string $userId, string $sessionId): bool
    {
        try {
            $actCol = $this->resolveActivityColumn();
            $select = $actCol ? "id, {$actCol}" : 'id';

            $session = $this->select($select)
                            ->where('user_id', $userId)
                            ->where('session_id', $sessionId)
                            ->first();

            if (empty($session)) {
                return false;
            }

            if ($actCol && !empty($session[$actCol])) {
                $lastTime = strtotime((string) $session[$actCol]);
                if ($lastTime && (time() - $lastTime > 60)) {
                    try {
                        $this->update($session['id'], [
                            $actCol => date('Y-m-d H:i:s'),
                        ]);
                    } catch (\Throwable $e) {
                        log_message('error', '[UserSessionModel] validateAndTouchSession update error: ' . $e->getMessage());
                    }
                }
            }

            return true;
        } catch (\Throwable $e) {
            log_message('error', '[UserSessionModel] validateAndTouchSession error: ' . $e->getMessage());
            return false; // Fail closed
        }
    }

    /**
     * Check whether a given session ID is currently the single active session for the user.
     */
    public function isValidSession(string $userId, string $sessionId): bool
    {
        try {
            $session = $this->select('id')
                            ->where('user_id', $userId)
                            ->where('session_id', $sessionId)
                            ->first();

            return !empty($session);
        } catch (\Throwable $e) {
            log_message('error', '[UserSessionModel] isValidSession error: ' . $e->getMessage());
            return false; // Fail closed: never allow access when session validity cannot be verified
        }
    }

    /**
     * Update the last activity timestamp periodically.
     * Throttled to only update if last activity is older than 60 seconds.
     */
    public function touchSession(string $userId, string $sessionId): void
    {
        $this->validateAndTouchSession($userId, $sessionId);
    }

    /**
     * Destroy the active session for a user on explicit logout.
     */
    public function destroyUserSession(string $userId): void
    {
        $this->where('user_id', $userId)->delete();
    }

    /**
     * Destroy an active session by session ID.
     */
    public function destroySessionById(string $sessionId): void
    {
        $this->where('session_id', $sessionId)->delete();
    }

    /**
     * Check if a user currently has an active registered session.
     */
    public function hasActiveSession(string $userId): bool
    {
        try {
            return $this->where('user_id', $userId)->countAllResults() > 0;
        } catch (\Throwable $e) {
            log_message('error', '[UserSessionModel::hasActiveSession] ' . $e->getMessage());
            return false;
        }
    }
}
