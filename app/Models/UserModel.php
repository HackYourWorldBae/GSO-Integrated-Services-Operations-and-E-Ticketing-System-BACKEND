<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * UserModel
 *
 * Handles all authentication and profile queries for the unified `users` table.
 * Covers students, employees, admins, directors, and superadmins.
 */
class UserModel extends Model
{
    protected $table            = 'users';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = false; // UUID primary key
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $useTimestamps    = true;
    protected $createdField     = 'created_at';
    protected $updatedField     = 'updated_at';
    protected $skipValidation   = true;

    protected $allowedFields = [
        'id',
        'first_name',
        'last_name',
        'name_extension',
        'username',
        'email',
        'password_hash',
        'contact_number',
        'student_id_number',
        'student_type',
        'employee_type',
        'organization_name',
        'college',
        'role',
        'unit_id',
        'id_card_image',
        'id_selfie_image',
        'avatar_path',
        'signature_path',
        'status',
        'is_verified',
        'email_notifications_enabled',
        'is_mfa_enabled',
        'failed_login_attempts',
        'lockout_until',
        'last_login_at',
    ];

    // -------------------------------------------------------------------------
    // Validation rules (explicitly validated in controllers)
    // -------------------------------------------------------------------------
    protected $validationRules = [
        'first_name'        => 'required|max_length[100]',
        'last_name'         => 'required|max_length[100]',
        'email'             => 'required|valid_email|max_length[255]|is_unique[users.email,id,{id}]',
        'password_hash'     => 'required|min_length[8]',
        'role'              => 'required|in_list[student,employee,admin,staff,director,superadmin,worker]',
    ];

    protected $validationMessages = [
        'email' => [
            'is_unique' => 'This email address is already registered.',
        ],
    ];

    // -------------------------------------------------------------------------
    // Query helpers
    // -------------------------------------------------------------------------

    /**
     * Find a user by email, employee/student ID number, or contact number.
     * Supports multi-identifier login for all roles and offline/elderly users.
     */
    public function findUserByIdentifier(string $identifier): ?array
    {
        $clean = trim($identifier);
        $builder = $this->groupStart()
                        ->where('email', $clean)
                        ->orWhere('student_id_number', $clean)
                        ->orWhere('contact_number', $clean);

        $caps = $this->getSchemaCapabilities();
        if (!empty($caps['has_username'])) {
            $builder->orWhere('username', $clean);
        }

        return $builder->groupEnd()->first();
    }

    /**
     * Find a user by student ID number.
     * Used during the login flow when the identifier is 7 digits.
     */
    public function findByStudentId(string $studentId): ?array
    {
        return $this->where('student_id_number', $studentId)
                    ->where('status', 'Active')
                    ->first();
    }

    /**
     * Find a user by email address.
     * Used for employee/admin/staff login.
     */
    public function findByEmail(string $email): ?array
    {
        return $this->where('email', $email)
                    ->where('status', 'Active')
                    ->first();
    }

    /**
     * Return a safe user payload for API responses (no password).
     * Automatically enriches with dynamic RBAC permissions and avatar_url.
     */
    public function getSafeUser(string $userId): ?array
    {
        $user = $this->find($userId);

        if (!$user) {
            return null;
        }

        unset($user['password_hash']);

        // Explicitly cast is_verified to int (0 or 1) so JSON serialization is boolean-friendly
        $user['is_verified'] = (int) ($user['is_verified'] ?? 0);
        $user['email_notifications_enabled'] = isset($user['email_notifications_enabled'])
            ? (int) $user['email_notifications_enabled']
            : 0;
        $user['is_mfa_enabled'] = isset($user['is_mfa_enabled'])
            ? (int) $user['is_mfa_enabled']
            : 0;

        // Ensure name_extension is null-safe for frontend consumers
        $user['name_extension'] = $user['name_extension'] ?? null;

        // If personnel / worker, ensure username is populated (falling back to email if username column was null)
        if (in_array(strtolower($user['role'] ?? ''), ['worker', 'personnel'], true)) {
            if (empty($user['username']) && !empty($user['email'])) {
                $user['username'] = $user['email'];
            }
        }

        // Attach avatar URL
        $user['avatar_url'] = !empty($user['avatar_path'])
            ? base_url('api/v1/auth/avatar/' . $user['id'])
            : null;

        // Attach official signature URL
        $user['signature_url'] = !empty($user['signature_path'])
            ? base_url('api/v1/auth/signature/' . $user['id'])
            : null;

        // Attach dynamic RBAC permissions for the user's role
        $rolePermissionModel = new \App\Models\RolePermissionModel();
        $user['permissions'] = $rolePermissionModel->getPermissionsForRole($user['role']);

        return $user;
    }

    /**
     * Format a user record safely for API responses (wrapper around getSafeUser).
     */
    public function formatUserResponse(?array $user): ?array
    {
        if (!$user || empty($user['id'])) {
            return null;
        }

        return $this->getSafeUser((string) $user['id']) ?? $user;
    }

    /**
     * Cache for dynamic database schema capability checks.
     */
    protected static ?array $schemaCapabilities = null;

    /**
     * Inspect database schema dynamically to avoid fatal errors when tables/columns
     * vary across development, staging, or production hosting environments.
     */
    public function getSchemaCapabilities(): array
    {
        if (self::$schemaCapabilities !== null) {
            return self::$schemaCapabilities;
        }

        $db = \Config\Database::connect();

        try {
            $userFields = $db->getFieldNames('users') ?: [];
        } catch (\Throwable $e) {
            $userFields = [];
        }

        try {
            $hasUserSessions = $db->tableExists('user_sessions');
            $sessionActivityCol = null;
            if ($hasUserSessions) {
                if ($db->fieldExists('last_activity', 'user_sessions')) {
                    $sessionActivityCol = 'last_activity';
                } elseif ($db->fieldExists('last_active', 'user_sessions')) {
                    $sessionActivityCol = 'last_active';
                }
            }
        } catch (\Throwable $e) {
            $hasUserSessions = false;
            $sessionActivityCol = null;
        }

        try {
            $hasUnits = $db->tableExists('units');
        } catch (\Throwable $e) {
            $hasUnits = false;
        }

        try {
            $hasPersonnel = $db->tableExists('personnel');
            $hasPersonnelUserId = $hasPersonnel && $db->fieldExists('user_id', 'personnel');
            $hasPersonnelSpecialty = $hasPersonnel && $db->fieldExists('specialty', 'personnel');
        } catch (\Throwable $e) {
            $hasPersonnel = false;
            $hasPersonnelUserId = false;
            $hasPersonnelSpecialty = false;
        }

        $ticketDateCol = null;
        try {
            $hasTickets = $db->tableExists('tickets');
            if ($hasTickets) {
                if ($db->fieldExists('submitted_at', 'tickets')) {
                    $ticketDateCol = 'submitted_at';
                } elseif ($db->fieldExists('created_at', 'tickets')) {
                    $ticketDateCol = 'created_at';
                } elseif ($db->fieldExists('updated_at', 'tickets')) {
                    $ticketDateCol = 'updated_at';
                }
            }
        } catch (\Throwable $e) {
            $hasTickets = false;
            $ticketDateCol = null;
        }

        try {
            $hasActivityLogs = $db->tableExists('account_activity_logs');
        } catch (\Throwable $e) {
            $hasActivityLogs = false;
        }

        self::$schemaCapabilities = [
            'user_fields'            => $userFields,
            'has_username'           => in_array('username', $userFields, true),
            'has_name_extension'     => in_array('name_extension', $userFields, true),
            'has_last_login_at'      => in_array('last_login_at', $userFields, true),
            'has_employee_type'      => in_array('employee_type', $userFields, true),
            'has_college'            => in_array('college', $userFields, true),
            'has_id_selfie_image'    => in_array('id_selfie_image', $userFields, true),
            'has_user_sessions'      => $hasUserSessions,
            'session_activity_col'   => $sessionActivityCol,
            'has_units'              => $hasUnits,
            'has_personnel'          => $hasPersonnel,
            'has_personnel_user_id'  => $hasPersonnelUserId,
            'has_personnel_specialty'=> $hasPersonnelSpecialty,
            'has_tickets'            => $hasTickets,
            'ticket_date_col'        => $ticketDateCol,
            'has_activity_logs'      => $hasActivityLogs,
        ];

        return self::$schemaCapabilities;
    }

    /**
     * Query users with filters, search, and pagination for Superadmin management.
     * Enriched with real-time session tracking and 6-month inactivity indicators.
     */
    public function getUsersList(?string $search = null, ?string $role = null, ?string $unitId = null, ?string $status = null, int $limit = 20, int $offset = 0, ?string $verification = null, bool $lockedOnly = false, string $sortBy = 'created_at', string $sortDir = 'DESC'): array
    {
        try {
            $caps = $this->getSchemaCapabilities();
            $db = \Config\Database::connect();
            $builder = $db->table('users');

            $builder->select('users.*');

            if (!empty($search)) {
                $personnelUserIds = [];
                if ($caps['has_personnel'] && $caps['has_personnel_specialty'] && $caps['has_personnel_user_id']) {
                    try {
                        $pRows = $db->table('personnel')
                                    ->select('user_id')
                                    ->like('specialty', $search)
                                    ->where('user_id IS NOT NULL', null, false)
                                    ->get()
                                    ->getResultArray();
                        $personnelUserIds = array_filter(array_column($pRows, 'user_id'));
                    } catch (\Throwable $ignored) {}
                }

                $builder->groupStart()
                        ->like('users.first_name', $search)
                        ->orLike('users.last_name', $search)
                        ->orLike('users.email', $search)
                        ->orLike('users.student_id_number', $search);
                if (!empty($caps['has_name_extension'])) {
                    $builder->orLike('users.name_extension', $search);
                }
                if (!empty($personnelUserIds)) {
                    $builder->orWhereIn('users.id', $personnelUserIds);
                }
                $builder->groupEnd();
            }

            if (!empty($role) && $role !== 'all') {
                if ($role === 'personnel' || $role === 'worker') {
                    $builder->whereIn('users.role', ['worker', 'personnel']);
                } elseif ($role === 'internal') {
                    $builder->whereIn('users.role', ['superadmin', 'director', 'admin', 'staff', 'worker', 'personnel']);
                } elseif ($role === 'requestors') {
                    $builder->whereIn('users.role', ['student', 'employee']);
                } else {
                    $builder->where('users.role', $role);
                }
            }

            if (!empty($unitId) && $unitId !== 'all') {
                if ($unitId === 'none') {
                    $builder->where('users.unit_id IS NULL', null, false);
                } else {
                    $builder->where('users.unit_id', (int) $unitId);
                }
            }

            if (!empty($status) && $status !== 'all') {
                $builder->where('users.status', $status);
            }

            if ($verification === 'unverified') {
                $builder->whereIn('users.role', ['student', 'employee'])
                        ->where('users.is_verified', 0);
            } elseif ($verification === 'verified') {
                $builder->where('users.is_verified', 1);
            }

            if ($lockedOnly) {
                $builder->where('users.lockout_until IS NOT NULL', null, false)
                        ->where('users.lockout_until >', date('Y-m-d H:i:s'));
            }

            $allowedSorts = ['created_at', 'first_name', 'last_login_at'];
            $safeSortBy   = in_array($sortBy, $allowedSorts, true) ? $sortBy : 'created_at';
            if ($safeSortBy === 'last_login_at' && empty($caps['has_last_login_at'])) {
                $safeSortBy = 'created_at';
            }
            $safeSortDir = strtoupper($sortDir) === 'ASC' ? 'ASC' : 'DESC';

            $users = $builder->orderBy("users.{$safeSortBy}", $safeSortDir)
                             ->get($limit, $offset)
                             ->getResultArray();

            if (empty($users)) {
                return [];
            }

            $userIds = array_column($users, 'id');
            $unitIds = array_filter(array_unique(array_column($users, 'unit_id')));

            // 1. Units Hydration
            $unitsMap = [];
            if ($caps['has_units'] && !empty($unitIds)) {
                try {
                    $unitRows = $db->table('units')->whereIn('id', $unitIds)->get()->getResultArray();
                    foreach ($unitRows as $ur) {
                        $unitsMap[$ur['id']] = $ur;
                    }
                } catch (\Throwable $ignored) {}
            }

            // 2. Personnel Specialty Hydration
            $specialtyMap = [];
            if ($caps['has_personnel'] && $caps['has_personnel_specialty']) {
                try {
                    $pRows = [];
                    if ($caps['has_personnel_user_id']) {
                        $pRows = $db->table('personnel')
                                    ->select('user_id, specialty')
                                    ->whereIn('user_id', $userIds)
                                    ->get()
                                    ->getResultArray();
                    }
                    foreach ($pRows as $pr) {
                        if (!empty($pr['user_id'])) {
                            $specialtyMap[$pr['user_id']] = $pr['specialty'];
                        }
                    }
                } catch (\Throwable $ignored) {}
            }

            // 3. User Sessions Hydration
            $sessionMap = [];
            if ($caps['has_user_sessions'] && $caps['session_activity_col']) {
                try {
                    $actCol = $caps['session_activity_col'];
                    $sessionRows = $db->table('user_sessions')
                                      ->select("user_id, {$actCol} AS session_last_activity, created_at AS session_created_at, ip_address AS session_ip_address, user_agent AS session_user_agent")
                                      ->whereIn('user_id', $userIds)
                                      ->get()
                                      ->getResultArray();
                    foreach ($sessionRows as $sr) {
                        $sessionMap[$sr['user_id']] = $sr;
                    }
                } catch (\Throwable $ignored) {}
            }

            // 4. Ticket Requests Hydration
            $ticketMap = [];
            if ($caps['has_tickets']) {
                try {
                    $dateCol = $caps['ticket_date_col'] ?? 'submitted_at';
                    $selectExpr = 'user_id, COUNT(*) AS request_count';
                    if (!empty($dateCol)) {
                        $selectExpr .= ", MAX({$dateCol}) AS last_request_at";
                    } else {
                        $selectExpr .= ', NULL AS last_request_at';
                    }

                    $ticketRows = $db->table('tickets')
                                     ->select($selectExpr)
                                     ->whereIn('user_id', $userIds)
                                     ->groupBy('user_id')
                                     ->get()
                                     ->getResultArray();
                    foreach ($ticketRows as $tr) {
                        $ticketMap[$tr['user_id']] = $tr;
                    }
                } catch (\Throwable $ignored) {}
            }

            // 5. Account Activity Logs Hydration
            $logMap = [];
            if ($caps['has_activity_logs']) {
                try {
                    $logRows = $db->table('account_activity_logs')
                                  ->select('actor_id, MAX(created_at) AS log_last_login_at')
                                  ->whereIn('actor_id', $userIds)
                                  ->where('event_type', 'AUTH_LOGIN_SUCCESS')
                                  ->groupBy('actor_id')
                                  ->get()
                                  ->getResultArray();
                    foreach ($logRows as $lr) {
                        $logMap[$lr['actor_id']] = $lr['log_last_login_at'];
                    }
                } catch (\Throwable $ignored) {}
            }

            // Merge hydrated metadata into each user object
            foreach ($users as &$u) {
                $uid = $u['id'];
                $uUnitId = $u['unit_id'] ?? null;

                // Units
                $u['unit_name'] = ($uUnitId && isset($unitsMap[$uUnitId])) ? ($unitsMap[$uUnitId]['name'] ?? null) : null;
                $u['unit_code'] = ($uUnitId && isset($unitsMap[$uUnitId])) ? ($unitsMap[$uUnitId]['code'] ?? null) : null;

                // Personnel Specialty
                $u['specialty'] = $specialtyMap[$uid] ?? null;

                // Sessions
                $sess = $sessionMap[$uid] ?? null;
                $u['session_last_activity'] = $sess['session_last_activity'] ?? null;
                $u['session_created_at']    = $sess['session_created_at'] ?? null;
                $u['session_ip_address']    = $sess['session_ip_address'] ?? null;
                $u['session_user_agent']    = $sess['session_user_agent'] ?? null;

                // Tickets
                $tkt = $ticketMap[$uid] ?? null;
                $u['request_count']   = (int) ($tkt['request_count'] ?? 0);
                $u['last_request_at'] = $tkt['last_request_at'] ?? null;

                // Activity Log Login
                $u['log_last_login_at'] = $logMap[$uid] ?? null;

                // Safe fallbacks for optional fields
                $u['last_login_at']    = $u['last_login_at'] ?? null;
                $u['employee_type']    = $u['employee_type'] ?? null;
                $u['college']          = $u['college'] ?? null;
                $u['id_selfie_image']  = $u['id_selfie_image'] ?? null;
                $u['organization_name']= $u['organization_name'] ?? null;
                $u['id_card_image']    = $u['id_card_image'] ?? null;
                $u['student_type']     = $u['student_type'] ?? null;
                $u['student_id_number']= $u['student_id_number'] ?? null;
            }
            unset($u);

            return $this->enrichUsersWithPresenceAndInactivity($users);
        } catch (\Throwable $e) {
            log_message('critical', '[UserModel::getUsersList] Error: ' . $e->getMessage());
            try {
                $db = \Config\Database::connect();
                $fallbackUsers = $db->table('users')->orderBy('created_at', 'DESC')->get($limit, $offset)->getResultArray();
                return $this->enrichUsersWithPresenceAndInactivity($fallbackUsers);
            } catch (\Throwable $fallbackErr) {
                log_message('critical', '[UserModel::getUsersList] Fallback failed: ' . $fallbackErr->getMessage());
                return [];
            }
        }
    }

    /**
     * Enrich raw user rows with lockout, session presence, and 6-month inactivity indicators.
     */
    protected function enrichUsersWithPresenceAndInactivity(array $users): array
    {
        $now = time();
        $sixMonthsAgoTime = strtotime('-6 months');

        foreach ($users as &$u) {
            unset($u['password_hash']);
            $u['is_verified'] = (int) ($u['is_verified'] ?? 0);
            $u['failed_login_attempts'] = (int) ($u['failed_login_attempts'] ?? 0);
            $u['request_count'] = (int) ($u['request_count'] ?? 0);
            $lockoutTimestamp = !empty($u['lockout_until']) ? strtotime($u['lockout_until']) : 0;
            $u['is_locked'] = ($lockoutTimestamp > $now);
            $u['lockout_remaining_seconds'] = $u['is_locked'] ? max(0, $lockoutTimestamp - $now) : 0;

            // Resolved last login timestamp (from users table, activity logs, or session)
            $lastLoginAt    = $u['last_login_at'] ?? null;
            $logLastLogin   = $u['log_last_login_at'] ?? null;
            $sessionLastAct = $u['session_last_activity'] ?? null;
            $resolvedLogin  = $lastLoginAt ?: ($logLastLogin ?: $sessionLastAct);
            $u['resolved_last_login_at'] = $resolvedLogin;

            // Session tracking: check if user is currently logged in and actively using system
            $hasActiveSession = !empty($sessionLastAct);
            $lastActivityTime = $hasActiveSession ? strtotime($sessionLastAct) : 0;
            $secondsSinceActivity = $hasActiveSession ? ($now - $lastActivityTime) : null;

            if ($hasActiveSession && $secondsSinceActivity !== null && $secondsSinceActivity <= 300) {
                // Active within 5 minutes -> online / using the system
                $u['session_status'] = 'online';
                $u['is_online'] = true;
                $u['session_label'] = 'Active Now';
            } elseif ($hasActiveSession && $secondsSinceActivity !== null && $secondsSinceActivity <= 1800) {
                // Active within 30 minutes -> idle
                $u['session_status'] = 'idle';
                $u['is_online'] = true;
                $u['session_label'] = 'Idle (' . max(1, round($secondsSinceActivity / 60)) . 'm ago)';
            } elseif ($hasActiveSession && $secondsSinceActivity !== null && $secondsSinceActivity <= 7200) {
                // Active session within 2 hours
                $u['session_status'] = 'recent';
                $u['is_online'] = false;
                $u['session_label'] = 'Recent (' . max(1, round($secondsSinceActivity / 3600)) . 'h ago)';
            } else {
                $u['session_status'] = 'offline';
                $u['is_online'] = false;
                $u['session_label'] = 'Offline';
            }
            $u['seconds_since_activity'] = $secondsSinceActivity;

            // Inactive calculation: "those who have not requested or logged in for 6 months"
            $createdTime   = !empty($u['created_at']) ? strtotime($u['created_at']) : $now;
            $loginTime     = !empty($resolvedLogin) ? strtotime($resolvedLogin) : 0;
            $lastRequestAt = $u['last_request_at'] ?? null;
            $requestTime   = !empty($lastRequestAt) ? strtotime($lastRequestAt) : 0;

            $hasRecentLogin   = ($loginTime >= $sixMonthsAgoTime);
            $hasRecentRequest = ($requestTime >= $sixMonthsAgoTime);
            $accountOldEnough = ($createdTime <= $sixMonthsAgoTime);

            $isInactive = (
                ($u['role'] ?? '') !== 'superadmin' &&
                ($u['status'] ?? '') !== 'Archived' &&
                $accountOldEnough &&
                !$hasRecentLogin &&
                !$hasRecentRequest
            );

            $u['is_inactive_candidate'] = $isInactive;
            $latestActivity = max($loginTime, $requestTime, $createdTime);
            $u['latest_activity_at'] = $latestActivity ? date('Y-m-d H:i:s', $latestActivity) : null;
            $u['inactive_months'] = $isInactive ? round(($now - $latestActivity) / (30 * 86400), 1) : 0;
        }
        unset($u);

        return $users;
    }

    /**
     * Check if a user is currently locked out from logging in.
     */
    public function isLockedOut(array $user): bool
    {
        if (empty($user['lockout_until'])) {
            return false;
        }

        $lockoutTime = strtotime($user['lockout_until']);
        return (time() < $lockoutTime);
    }

    /**
     * Get remaining lockout duration in seconds. Returns 0 if not locked out.
     */
    public function getRemainingLockoutSeconds(array $user): int
    {
        if (empty($user['lockout_until'])) {
            return 0;
        }

        $lockoutTime = strtotime($user['lockout_until']);
        $remaining = $lockoutTime - time();
        return max(0, $remaining);
    }

    /**
     * Record a failed login attempt for a user.
     * When attempts reach $maxAttempts (default 5), locks the account for $lockoutMinutes (default 15).
     *
     * @return array{ attempts: int, is_locked: bool, lockout_until: string|null, remaining_seconds: int, remaining_attempts: int }
     */
    public function recordFailedAttempt(string $userId, int $currentAttempts, int $maxAttempts = 5, int $lockoutMinutes = 15): array
    {
        $newAttempts = $currentAttempts + 1;

        if ($newAttempts >= $maxAttempts) {
            $lockoutUntil = date('Y-m-d H:i:s', strtotime("+{$lockoutMinutes} minutes"));
            $this->update($userId, [
                'failed_login_attempts' => $newAttempts,
                'lockout_until'         => $lockoutUntil,
            ]);

            return [
                'attempts'           => $newAttempts,
                'is_locked'          => true,
                'lockout_until'      => $lockoutUntil,
                'remaining_seconds'  => $lockoutMinutes * 60,
                'remaining_attempts' => 0,
            ];
        }

        $this->update($userId, [
            'failed_login_attempts' => $newAttempts,
            'lockout_until'         => null,
        ]);

        return [
            'attempts'           => $newAttempts,
            'is_locked'          => false,
            'lockout_until'      => null,
            'remaining_seconds'  => 0,
            'remaining_attempts' => max(0, $maxAttempts - $newAttempts),
        ];
    }

    /**
     * Reset lockout and failed login attempts for a user.
     */
    public function resetLockout(string $userId): bool
    {
        return $this->update($userId, [
            'failed_login_attempts' => 0,
            'lockout_until'         => null,
        ]);
    }

    /**
     * Superadmin manual unlock for an account.
     */
    public function unlockUser(string $userId): bool
    {
        return $this->resetLockout($userId);
    }

    /**
     * Count total users matching filters.
     */
    public function getUsersCount(?string $search = null, ?string $role = null, ?string $unitId = null, ?string $status = null, ?string $verification = null, bool $lockedOnly = false): int
    {
        try {
            $caps = $this->getSchemaCapabilities();
            $db = \Config\Database::connect();
            $builder = $db->table('users');

            if (!empty($search)) {
                $personnelUserIds = [];
                if ($caps['has_personnel'] && $caps['has_personnel_specialty'] && $caps['has_personnel_user_id']) {
                    try {
                        $pRows = $db->table('personnel')
                                    ->select('user_id')
                                    ->like('specialty', $search)
                                    ->where('user_id IS NOT NULL', null, false)
                                    ->get()
                                    ->getResultArray();
                        $personnelUserIds = array_filter(array_column($pRows, 'user_id'));
                    } catch (\Throwable $ignored) {}
                }

                $builder->groupStart()
                        ->like('users.first_name', $search)
                        ->orLike('users.last_name', $search)
                        ->orLike('users.email', $search)
                        ->orLike('users.student_id_number', $search);
                if (!empty($caps['has_name_extension'])) {
                    $builder->orLike('users.name_extension', $search);
                }
                if (!empty($personnelUserIds)) {
                    $builder->orWhereIn('users.id', $personnelUserIds);
                }
                $builder->groupEnd();
            }

            if (!empty($role) && $role !== 'all') {
                if ($role === 'personnel' || $role === 'worker') {
                    $builder->whereIn('users.role', ['worker', 'personnel']);
                } elseif ($role === 'internal') {
                    $builder->whereIn('users.role', ['superadmin', 'director', 'admin', 'staff', 'worker', 'personnel']);
                } elseif ($role === 'requestors') {
                    $builder->whereIn('users.role', ['student', 'employee']);
                } else {
                    $builder->where('users.role', $role);
                }
            }

            if (!empty($unitId) && $unitId !== 'all') {
                if ($unitId === 'none') {
                    $builder->where('users.unit_id IS NULL', null, false);
                } else {
                    $builder->where('users.unit_id', (int) $unitId);
                }
            }

            if (!empty($status) && $status !== 'all') {
                $builder->where('users.status', $status);
            }

            if ($verification === 'unverified') {
                $builder->whereIn('users.role', ['student', 'employee'])
                        ->where('users.is_verified', 0);
            } elseif ($verification === 'verified') {
                $builder->where('users.is_verified', 1);
            }

            if ($lockedOnly) {
                $builder->where('users.lockout_until IS NOT NULL', null, false)
                        ->where('users.lockout_until >', date('Y-m-d H:i:s'));
            }

            return (int) $builder->countAllResults();
        } catch (\Throwable $e) {
            log_message('error', '[UserModel::getUsersCount] Error counting users: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Aggregate system-wide user counts for Superadmin dashboard in a single GROUP BY query.
     */
    public function getSystemUserStats(): array
    {
        $db = \Config\Database::connect();
        $rows = $db->table('users')
            ->select('status, role, COUNT(*) AS cnt')
            ->groupBy('status, role')
            ->get()
            ->getResultArray();

        $totalUsers     = 0;
        $activeUsers    = 0;
        $pendingUsers   = 0;
        $suspendedUsers = 0;
        $archivedUsers  = 0;
        $rejectedUsers  = 0;

        $roleBreakdown = [
            'superadmin' => 0,
            'admin'      => 0,
            'staff'      => 0,
            'director'   => 0,
            'worker'     => 0,
            'employee'   => 0,
            'student'    => 0,
        ];

        foreach ($rows as $row) {
            $cnt    = (int) ($row['cnt'] ?? 0);
            $status = (string) ($row['status'] ?? '');
            $role   = strtolower((string) ($row['role'] ?? ''));

            $totalUsers += $cnt;
            if ($status === 'Active') {
                $activeUsers += $cnt;
            } elseif ($status === 'Pending') {
                $pendingUsers += $cnt;
            } elseif ($status === 'Suspended') {
                $suspendedUsers += $cnt;
            } elseif ($status === 'Archived') {
                $archivedUsers += $cnt;
            } elseif ($status === 'Rejected') {
                $rejectedUsers += $cnt;
            }

            if ($role === 'worker' || $role === 'personnel') {
                $roleBreakdown['worker'] += $cnt;
            } elseif (array_key_exists($role, $roleBreakdown)) {
                $roleBreakdown[$role] += $cnt;
            }
        }

        $unverifiedUsers = 0;
        $lockedUsers     = 0;
        try {
            $unverifiedUsers = (int) $db->table('users')
                ->whereIn('role', ['student', 'employee'])
                ->where('is_verified', 0)
                ->where('status !=', 'Rejected')
                ->countAllResults();
        } catch (\Throwable $ignored) {}

        try {
            $lockedUsers = (int) $db->table('users')
                ->where('lockout_until IS NOT NULL', null, false)
                ->where('lockout_until >', date('Y-m-d H:i:s'))
                ->countAllResults();
        } catch (\Throwable $ignored) {}

        return [
            'total_users'      => $totalUsers,
            'active_users'     => $activeUsers,
            'pending_users'    => $pendingUsers,
            'suspended_users'  => $suspendedUsers,
            'archived_users'   => $archivedUsers,
            'rejected_users'   => $rejectedUsers,
            'unverified_users' => $unverifiedUsers,
            'locked_users'     => $lockedUsers,
            'by_role'          => $roleBreakdown,
        ];
    }

    /**
     * Find user accounts that are candidates for inactivity archiving.
     * Rule: Non-superadmin accounts created at least 6 months ago,
     * with no recorded login in the last 6 months, and no service ticket request
     * submitted in the last 6 months.
     *
     * @param bool $onlyCount If true, returns integer count of candidates
     * @return array|int
     */
    public function getInactiveCandidateUsers(bool $onlyCount = false): array|int
    {
        try {
            $caps = $this->getSchemaCapabilities();
            $sixMonthsAgo = date('Y-m-d H:i:s', strtotime('-6 months'));
            $db = \Config\Database::connect();
            $builder = $db->table('users');

            if ($onlyCount) {
                $builder->select('COUNT(users.id) as total');
            } else {
                $selects = [
                    'users.id',
                    'users.first_name',
                    'users.last_name',
                    'users.email',
                    'users.role',
                    'users.status',
                    'users.created_at',
                ];

                if (!empty($caps['has_name_extension'])) {
                    $selects[] = 'users.name_extension';
                }

                if ($caps['has_last_login_at']) {
                    $selects[] = 'users.last_login_at';
                } else {
                    $selects[] = 'NULL AS last_login_at';
                }

                if ($caps['has_tickets'] && !empty($caps['ticket_date_col'])) {
                    $tCol = $caps['ticket_date_col'];
                    $selects[] = "(SELECT MAX({$tCol}) FROM tickets WHERE tickets.user_id = users.id) AS last_request_at";
                } else {
                    $selects[] = 'NULL AS last_request_at';
                }

                if ($caps['has_activity_logs']) {
                    $selects[] = "(SELECT MAX(created_at) FROM account_activity_logs WHERE (actor_id = users.id OR target_user_id = users.id) AND event_type = 'AUTH_LOGIN_SUCCESS') AS log_last_login_at";
                } else {
                    $selects[] = 'NULL AS log_last_login_at';
                }

                if ($caps['has_user_sessions'] && $caps['session_activity_col']) {
                    $actCol = $caps['session_activity_col'];
                    $selects[] = "(SELECT MAX({$actCol}) FROM user_sessions WHERE user_sessions.user_id = users.id) AS session_last_activity";
                } else {
                    $selects[] = 'NULL AS session_last_activity';
                }

                $builder->select(implode(', ', $selects));
            }

            $builder->where('users.role !=', 'superadmin')
                    ->where('users.status !=', 'Archived')
                    ->where('users.created_at <=', $sixMonthsAgo);

            if ($caps['has_last_login_at']) {
                $builder->groupStart()
                        ->where('users.last_login_at IS NULL', null, false)
                        ->orWhere('users.last_login_at <', $sixMonthsAgo)
                        ->groupEnd();
            }

            if ($caps['has_activity_logs']) {
                $builder->where("NOT EXISTS (SELECT 1 FROM account_activity_logs WHERE (actor_id = users.id OR target_user_id = users.id) AND event_type = 'AUTH_LOGIN_SUCCESS' AND created_at >= '{$sixMonthsAgo}')", null, false);
            }

            if ($caps['has_user_sessions'] && $caps['session_activity_col']) {
                $actCol = $caps['session_activity_col'];
                $builder->where("NOT EXISTS (SELECT 1 FROM user_sessions WHERE user_sessions.user_id = users.id AND user_sessions.{$actCol} >= '{$sixMonthsAgo}')", null, false);
            }

            if ($caps['has_tickets'] && !empty($caps['ticket_date_col'])) {
                $tCol = $caps['ticket_date_col'];
                $builder->where("NOT EXISTS (SELECT 1 FROM tickets WHERE tickets.user_id = users.id AND tickets.{$tCol} >= '{$sixMonthsAgo}')", null, false);
            }

            if ($onlyCount) {
                $row = $builder->get()->getRowArray();
                return (int) ($row['total'] ?? 0);
            }

            $results = $builder->orderBy('users.created_at', 'ASC')->get()->getResultArray();

            $now = time();
            foreach ($results as &$r) {
                $lastLoginAt    = $r['last_login_at'] ?? null;
                $logLastLogin   = $r['log_last_login_at'] ?? null;
                $sessionLastAct = $r['session_last_activity'] ?? null;
                $r['resolved_last_login_at'] = $lastLoginAt ?: ($logLastLogin ?: $sessionLastAct);
                $latestActivity = max(
                    !empty($r['resolved_last_login_at']) ? strtotime($r['resolved_last_login_at']) : 0,
                    !empty($r['last_request_at']) ? strtotime($r['last_request_at']) : 0,
                    strtotime($r['created_at'])
                );
                $r['latest_activity_at'] = date('Y-m-d H:i:s', $latestActivity);
                $r['inactive_months'] = round(($now - $latestActivity) / (30 * 86400), 1);
            }
            unset($r);

            return $results;
        } catch (\Throwable $e) {
            log_message('error', '[UserModel::getInactiveCandidateUsers] Error: ' . $e->getMessage());
            return $onlyCount ? 0 : [];
        }
    }
}
