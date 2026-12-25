<?php

namespace App\Controllers\API;

use App\Controllers\BaseController;
use App\Models\UserModel;
use App\Models\TicketModel;
use App\Models\AccountActivityLogModel;
use App\Models\SystemSettingModel;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;

/**
 * SuperadminController
 *
 * Master administrative control for university user accounts and overall system governance.
 *
 * Endpoints:
 *  GET    /api/v1/superadmin/stats              - Global KPIs, account breakdowns, unit health
 *  GET    /api/v1/superadmin/users              - Filterable, searchable, paginated user directory
 *  POST   /api/v1/superadmin/users              - Provision new user account
 *  GET    /api/v1/superadmin/users/(:segment)   - Single user account details
 *  PUT    /api/v1/superadmin/users/(:segment)   - Update account details/role/status/password
 *  DELETE /api/v1/superadmin/users/(:segment)   - Deactivate or delete user account
 *  GET    /api/v1/superadmin/audit-logs         - System-wide business process and ticket log explorer
 *  GET    /api/v1/superadmin/account-activity-logs - Privacy-compliant user account & authentication activity explorer
 *  GET    /api/v1/superadmin/maintenance        - Maintenance mode status
 *  POST   /api/v1/superadmin/maintenance        - Activate or deactivate maintenance mode
 */
class SuperadminController extends BaseController
{
    private UserModel $userModel;
    private TicketModel $ticketModel;
    private AccountActivityLogModel $activityLogModel;
    private SystemSettingModel $settingModel;

    public function __construct()
    {
        $this->userModel        = new UserModel();
        $this->ticketModel      = new TicketModel();
        $this->activityLogModel = new AccountActivityLogModel();
        $this->settingModel     = new SystemSettingModel();
    }

    /**
     * System-wide statistics for the Superadmin Overview dashboard.
     * Uses single-pass GROUP BY aggregation + short-TTL cache instead of 31 COUNT(*) queries.
     */
    public function stats(): ResponseInterface
    {
        $cacheKey = 'superadmin_dashboard_stats';
        $payload = null;

        try {
            $cached = cache()->get($cacheKey);
            if (is_array($cached) && isset($cached['users'], $cached['tickets'])) {
                $payload = $cached;
            }
        } catch (\Throwable $e) {
            // Fall through to DB
        }

        if ($payload === null) {
            $userStats = $this->userModel->getSystemUserStats();

            // Single-pass ticket aggregation across status & unit_id
            $db = Database::connect();
            $rows = $db->table('tickets')
                ->select('unit_id, status, COUNT(*) AS cnt')
                ->groupBy('unit_id, status')
                ->get()
                ->getResultArray();

            $totalTickets     = 0;
            $pendingTickets   = 0;
            $approvedTickets  = 0;
            $ongoingTickets   = 0;
            $completedTickets = 0;
            $cancelledTickets = 0;
            $declinedTickets  = 0;

            $unitIdToCode = [1 => 'FGMU', 2 => 'LEAU', 3 => 'SSU'];
            $unitBreakdown = [
                'FGMU' => ['total' => 0, 'active' => 0, 'completed' => 0, 'declined' => 0],
                'LEAU' => ['total' => 0, 'active' => 0, 'completed' => 0, 'declined' => 0],
                'SSU'  => ['total' => 0, 'active' => 0, 'completed' => 0, 'declined' => 0],
            ];

            foreach ($rows as $row) {
                $cnt    = (int) ($row['cnt'] ?? 0);
                $status = strtolower((string) ($row['status'] ?? ''));
                $uid    = (int) ($row['unit_id'] ?? 0);
                $code   = $unitIdToCode[$uid] ?? null;

                $totalTickets += $cnt;
                if ($status === 'pending') {
                    $pendingTickets += $cnt;
                } elseif ($status === 'approved') {
                    $approvedTickets += $cnt;
                } elseif ($status === 'ongoing' || $status === 'processing') {
                    $ongoingTickets += $cnt;
                } elseif ($status === 'closed' || $status === 'resolved' || $status === 'completed') {
                    $completedTickets += $cnt;
                } elseif ($status === 'cancelled') {
                    $cancelledTickets += $cnt;
                } elseif ($status === 'declined') {
                    $declinedTickets += $cnt;
                }

                if ($code !== null) {
                    $unitBreakdown[$code]['total'] += $cnt;
                    if (in_array($status, ['pending', 'approved', 'ongoing', 'processing'], true)) {
                        $unitBreakdown[$code]['active'] += $cnt;
                    } elseif (in_array($status, ['closed', 'resolved', 'completed'], true)) {
                        $unitBreakdown[$code]['completed'] += $cnt;
                    } elseif ($status === 'declined') {
                        $unitBreakdown[$code]['declined'] += $cnt;
                    }
                }
            }

            $payload = [
                'users' => $userStats,
                'tickets' => [
                    'total'     => $totalTickets,
                    'pending'   => $pendingTickets,
                    'approved'  => $approvedTickets,
                    'ongoing'   => $ongoingTickets,
                    'completed' => $completedTickets,
                    'cancelled' => $cancelledTickets,
                    'declined'  => $declinedTickets,
                    'by_unit'   => $unitBreakdown,
                ],
            ];

            try {
                cache()->save($cacheKey, $payload, 30);
            } catch (\Throwable $e) {
                // Non-fatal
            }
        }

        return $this->successResponse('System statistics retrieved successfully.', $payload);
    }

    /**
     * Paginated user directory with search and faceted filters.
     */
    public function users(): ResponseInterface
    {
        try {
            $search       = $this->request->getGet('search');
            $role         = $this->request->getGet('role');
            $unitId       = $this->request->getGet('unit_id');
            $status       = $this->request->getGet('status');
            $verification = $this->request->getGet('verification');
            $lockedParam  = $this->request->getGet('locked');
            $lockedOnly   = in_array(strtolower((string) $lockedParam), ['1', 'true', 'yes'], true);
            $sortBy       = (string) ($this->request->getGet('sort_by') ?? 'created_at');
            $sortDir      = (string) ($this->request->getGet('sort_dir') ?? 'DESC');

            $page    = max(1, (int) ($this->request->getGet('page') ?? 1));
            $perPage = min(100, max(5, (int) ($this->request->getGet('per_page') ?? 15)));
            $offset  = ($page - 1) * $perPage;

            $users = [];
            try {
                $users = $this->userModel->getUsersList($search, $role, $unitId, $status, $perPage, $offset, $verification, $lockedOnly, $sortBy, $sortDir);
            } catch (\Throwable $eList) {
                log_message('error', '[SuperadminController::users] getUsersList failed: ' . $eList->getMessage());
            }

            // If empty and without filtering criteria, guarantee fallback retrieval
            if (empty($users) && empty($search) && (empty($role) || $role === 'all') && (empty($unitId) || $unitId === 'all') && (empty($status) || $status === 'all') && empty($verification) && !$lockedOnly) {
                try {
                    $db = \Config\Database::connect();
                    $raw = $db->table('users')->orderBy('created_at', 'DESC')->get($perPage, $offset)->getResultArray();
                    if (!empty($raw)) {
                        foreach ($raw as &$r) {
                            unset($r['password_hash']);
                        }
                        unset($r);
                        $users = $raw;
                    }
                } catch (\Throwable $ignored) {}
            }

            $total = 0;
            try {
                $total = $this->userModel->getUsersCount($search, $role, $unitId, $status, $verification, $lockedOnly);
            } catch (\Throwable $eCount) {
                log_message('error', '[SuperadminController::users] getUsersCount failed: ' . $eCount->getMessage());
                $total = count($users);
            }

            $inactiveCount = 0;
            try {
                $inactiveCount = (int) $this->userModel->getInactiveCandidateUsers(true);
            } catch (\Throwable $eInactive) {
                log_message('warning', '[SuperadminController::users] getInactiveCandidateUsers failed: ' . $eInactive->getMessage());
            }

            return $this->successResponse('Users retrieved successfully.', [
                'users'          => $users,
                'inactive_count' => $inactiveCount,
                'pagination'     => [
                    'total'        => $total,
                    'page'         => $page,
                    'per_page'     => $perPage,
                    'total_pages'  => max(1, (int) ceil($total / $perPage)),
                ]
            ]);
        } catch (\Throwable $e) {
            log_message('error', '[SuperadminController::users] Failed to fetch users: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());

            $fallbackUsers = [];
            $fallbackTotal = 0;
            try {
                $db = \Config\Database::connect();
                $fallbackUsers = $db->table('users')->orderBy('created_at', 'DESC')->get(15, 0)->getResultArray();
                foreach ($fallbackUsers as &$fu) {
                    unset($fu['password_hash']);
                }
                unset($fu);
                $fallbackTotal = (int) $db->table('users')->countAllResults();
            } catch (\Throwable $e2) {
                log_message('critical', '[SuperadminController::users] Emergency fallback failed: ' . $e2->getMessage());
            }

            return $this->successResponse('Users retrieved.', [
                'users'          => $fallbackUsers,
                'inactive_count' => 0,
                'pagination'     => [
                    'total'        => $fallbackTotal ?: count($fallbackUsers),
                    'page'         => 1,
                    'per_page'     => 15,
                    'total_pages'  => max(1, (int) ceil(($fallbackTotal ?: count($fallbackUsers)) / 15)),
                ]
            ]);
        }
    }

    /**
     * Get summary count and list of inactive user account candidates (6+ months no requests or logins).
     * Route: GET /api/v1/superadmin/users/inactive-summary
     */
    public function inactiveSummary(): ResponseInterface
    {
        try {
            $candidates = $this->userModel->getInactiveCandidateUsers(false);

            return $this->successResponse('Inactive accounts summary retrieved successfully.', [
                'count'      => count($candidates),
                'candidates' => $candidates,
            ]);
        } catch (\Throwable $e) {
            log_message('error', '[SuperadminController::inactiveSummary] Error: ' . $e->getMessage());
            return $this->successResponse('Inactive accounts summary retrieved.', [
                'count'      => 0,
                'candidates' => [],
            ]);
        }
    }

    /**
     * Bulk archive inactive user accounts: accounts that have neither submitted
     * a service request nor logged in for at least 6 months (180 days).
     *
     * Route: POST /api/v1/superadmin/users/archive-inactive
     */
    public function archiveInactiveUsers(): ResponseInterface
    {
        try {
            $currentUserId = $this->currentUserId();

            $candidates = $this->userModel->getInactiveCandidateUsers(false);
            $count = count($candidates);

            if ($count === 0) {
                return $this->successResponse('No inactive accounts found meeting the 6-month threshold.', [
                    'archived_count' => 0,
                    'archived_users' => [],
                ]);
            }

            $sessionModel = new \App\Models\UserSessionModel();
            $archivedUsers = [];

            foreach ($candidates as $user) {
                $userId = $user['id'];
                $this->userModel->skipValidation(true)->update($userId, [
                    'status' => 'Archived',
                ]);

                // Terminate any stale active sessions for this user
                try {
                    $sessionModel->where('user_id', $userId)->delete();
                } catch (\Throwable $ignored) {
                }

                // Log account lifecycle event to audit trail
                try {
                    $this->activityLogModel->logEvent([
                        'event_type'     => 'ACCOUNT_STATUS_CHANGED',
                        'severity'       => 'warning',
                        'actor_id'       => $currentUserId,
                        'target_user_id' => $userId,
                        'details'        => "Superadmin archived account for {$user['first_name']} {$user['last_name']} ({$user['email']}) due to 6+ months without requests or logins.",
                        'metadata'       => [
                            'previous_status' => $user['status'],
                            'new_status'      => 'Archived',
                            'reason'          => 'Inactive for 6+ months',
                            'inactive_months' => $user['inactive_months'] ?? 6,
                        ],
                    ]);
                } catch (\Throwable $ignored) {
                }

                $archivedUsers[] = [
                    'id'         => $userId,
                    'name'       => trim($user['first_name'] . ' ' . $user['last_name']),
                    'email'      => $user['email'],
                    'role'       => $user['role'],
                    'created_at' => $user['created_at'],
                ];
            }

            return $this->successResponse("Successfully archived {$count} inactive user accounts.", [
                'archived_count' => $count,
                'archived_users' => $archivedUsers,
            ]);
        } catch (\Throwable $e) {
            log_message('error', '[SuperadminController::archiveInactiveUsers] Error: ' . $e->getMessage());
            return $this->errorResponse('Failed to archive inactive users.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Show single user details.
     */
    public function showUser(string $id): ResponseInterface
    {
        try {
            $user = $this->userModel->find($id);
            if (!$user) {
                return $this->notFoundResponse('User account not found.');
            }
            unset($user['password_hash']);

            // Hydrate unit details if available
            $user['unit_name'] = null;
            $user['unit_code'] = null;
            if (!empty($user['unit_id'])) {
                try {
                    $unit = \Config\Database::connect()->table('units')->where('id', $user['unit_id'])->get()->getRowArray();
                    if ($unit) {
                        $user['unit_name'] = $unit['name'] ?? null;
                        $user['unit_code'] = $unit['code'] ?? null;
                    }
                } catch (\Throwable $ignored) {}
            }

            // Hydrate request count
            $user['request_count'] = 0;
            try {
                $user['request_count'] = (int) \Config\Database::connect()->table('tickets')->where('user_id', $id)->countAllResults();
            } catch (\Throwable $ignored) {}

            $now = time();
            $user['is_verified'] = (int) ($user['is_verified'] ?? 0);
            $user['failed_login_attempts'] = (int) ($user['failed_login_attempts'] ?? 0);
            $lockoutTimestamp = !empty($user['lockout_until']) ? strtotime($user['lockout_until']) : 0;
            $user['is_locked'] = ($lockoutTimestamp > $now);
            $user['lockout_remaining_seconds'] = $user['is_locked'] ? max(0, $lockoutTimestamp - $now) : 0;

            // Safe fallbacks for optional columns
            $user['employee_type']    = $user['employee_type'] ?? null;
            $user['college']          = $user['college'] ?? null;
            $user['id_selfie_image']  = $user['id_selfie_image'] ?? null;
            $user['organization_name']= $user['organization_name'] ?? null;
            $user['id_card_image']    = $user['id_card_image'] ?? null;
            $user['student_type']     = $user['student_type'] ?? null;
            $user['student_id_number']= $user['student_id_number'] ?? null;

            return $this->successResponse('User details retrieved successfully.', $user);
        } catch (\Throwable $e) {
            log_message('error', '[SuperadminController::showUser] Error: ' . $e->getMessage());
            $user = $this->userModel->find($id);
            if (!$user) {
                return $this->notFoundResponse('User account not found.');
            }
            unset($user['password_hash']);
            return $this->successResponse('User details retrieved successfully.', $user);
        }
    }

    /**
     * Provision a new user account.
     */
    public function createUser(): ResponseInterface
    {
        $body = $this->request->getJSON(true) ?? [];
        $isWorkerAccount = (($body['role'] ?? '') === 'worker') || (($body['role'] ?? '') === 'personnel');

        if ($isWorkerAccount && empty($body['email']) && !empty($body['username'])) {
            $body['email'] = $body['username'];
        }

        $emailRule = $isWorkerAccount
            ? 'required|regex_match[/^[a-zA-Z0-9._-]+$/]|min_length[3]|max_length[100]|is_unique[users.email]'
            : 'required|valid_email|is_unique[users.email]';

        $rules = [
            'first_name'        => 'required|max_length[100]',
            'last_name'         => 'required|max_length[100]',
            'email'             => $emailRule,
            'password'          => 'required|min_length[8]|max_length[64]',
            'confirm_password'  => 'permit_empty|matches[password]',
            'role'              => 'required|in_list[student,employee,admin,staff,director,superadmin,worker]',
            'status'            => 'permit_empty|in_list[Active,Pending,Rejected,Suspended,Archived]',
            'unit_id'           => 'permit_empty',
            'contact_number'    => 'permit_empty|max_length[30]',
            'student_id_number' => 'permit_empty|max_length[50]',
            'specialty'         => 'permit_empty|max_length[100]',
        ];

        if (!$this->validateData($body, $rules)) {
            return $this->errorResponse(
                'Validation failed. Please check form fields.',
                $this->validator->getErrors(),
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        if ($pwdError = validate_strong_password((string) ($body['password'] ?? ''))) {
            return $this->errorResponse(
                $pwdError,
                ['password' => [$pwdError]],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $caps = $this->userModel->getSchemaCapabilities();
        if ($isWorkerAccount && !empty($caps['has_username'])) {
            $cleanUsername = strtolower(trim((string) ($body['email'] ?? '')));
            $existingUserWithUsername = $this->userModel->where('username', $cleanUsername)->first();
            if ($existingUserWithUsername) {
                return $this->errorResponse('This username is already taken. Please choose another username.', [
                    'email' => ['This username is already taken. Please choose another username.']
                ], ResponseInterface::HTTP_CONFLICT);
            }
        }

        if (!empty($body['confirm_password']) && $body['password'] !== $body['confirm_password']) {
            return $this->errorResponse('Password and confirmation password do not match.', [
                'confirm_password' => ['Passwords do not match.']
            ], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $firstName = trim((string) ($body['first_name'] ?? ''));
        $lastName  = trim((string) ($body['last_name'] ?? ''));
        if (!preg_match('/^[\p{L}\s\-\'.]{2,50}$/u', $firstName) || !preg_match('/[\p{L}]/u', $firstName)) {
            return $this->errorResponse('First name can only contain letters, spaces, hyphens, and apostrophes (2-50 characters).', [
                'first_name' => ['First name can only contain letters, spaces, hyphens, and apostrophes.']
            ], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!preg_match('/^[\p{L}\s\-\'.]{2,50}$/u', $lastName) || !preg_match('/[\p{L}]/u', $lastName)) {
            return $this->errorResponse('Last name can only contain letters, spaces, hyphens, and apostrophes (2-50 characters).', [
                'last_name' => ['Last name can only contain letters, spaces, hyphens, and apostrophes.']
            ], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Contact numbers are unnecessary for internal accounts (admin, staff, director, superadmin).
        // They are only collected for external requesters (student, employee) via self-registration.
        $contactNumber = null;
        $internalRoles = ['admin', 'staff', 'director', 'superadmin'];
        $provisionRole = $body['role'] ?? '';
        if (!in_array($provisionRole, $internalRoles, true) && !empty($body['contact_number'])) {
            $cleanContact = preg_replace('/[^\d+]/', '', (string) $body['contact_number']);
            if (str_starts_with($cleanContact, '+63')) {
                $cleanContact = '0' . substr($cleanContact, 3);
            } elseif (str_starts_with($cleanContact, '63') && strlen($cleanContact) === 12) {
                $cleanContact = '0' . substr($cleanContact, 2);
            }
            if (!preg_match('/^09\d{9}$/', $cleanContact)) {
                return $this->errorResponse('Contact number must be an 11-digit Philippine mobile number starting with 09 (e.g. 09171234567).', [
                    'contact_number' => ['Contact number must be an 11-digit Philippine mobile number starting with 09 (e.g. 09171234567).']
                ], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
            }
            $contactNumber = $cleanContact;
        }

        // Student / Employee ID validation
        $studentIdNumber = null;
        if (!empty($body['student_id_number'])) {
            $cleanId = trim((string) $body['student_id_number']);
            if ($body['role'] === 'student' && !preg_match('/^\d{7}$/', $cleanId)) {
                return $this->errorResponse('Student ID Number must be exactly 7 numeric digits (e.g. 2301219).', [
                    'student_id_number' => ['Student ID Number must be exactly 7 numeric digits (e.g. 2301219).']
                ], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
            }
            if ($body['role'] === 'employee' && !preg_match('/^[A-Za-z0-9\-]{4,15}$/', $cleanId)) {
                return $this->errorResponse('Employee ID Number must be 4 to 15 alphanumeric characters (typically 6 digits, e.g. 102456).', [
                    'student_id_number' => ['Employee ID Number must be 4 to 15 alphanumeric characters (typically 6 digits, e.g. 102456).']
                ], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
            }
            $studentIdNumber = $cleanId;
        }

        $userId = generate_uuid();

        $unitId = !empty($body['unit_id']) ? (int) $body['unit_id'] : null;

        // Policy: Admin, Staff, and Personnel (Worker) are always scoped to a sub-unit dashboard
        if (in_array($body['role'], ['admin', 'staff', 'worker'], true) && $unitId === null) {
            return $this->errorResponse('Admin, Staff, and Personnel accounts must be assigned to a sub-unit (FGMU, LEAU, or SSU).', [
                'unit_id' => ['A sub-unit assignment is required for Admin, Staff, and Personnel accounts.']
            ], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $insertData = [
            'id'                => $userId,
            'first_name'        => $firstName,
            'last_name'         => $lastName,
            'email'             => strtolower(trim($body['email'])),
            'password_hash'     => password_hash($body['password'], PASSWORD_DEFAULT),
            'role'              => $body['role'],
            'unit_id'           => $unitId,
            'contact_number'    => $contactNumber,
            'student_id_number' => $studentIdNumber,
            'student_type'      => !empty($body['student_type']) ? trim((string) $body['student_type']) : null,
            'organization_name' => !empty($body['organization_name']) ? trim((string) $body['organization_name']) : null,
            'college'           => !empty($body['college']) ? trim((string) $body['college']) : null,
            'status'            => $body['status'] ?? 'Active',
            'is_verified'       => 1,
        ];

        if ($isWorkerAccount && !empty($caps['has_username'])) {
            $insertData['username'] = strtolower(trim((string) $body['email']));
        }

        if ($this->userModel->skipValidation(true)->insert($insertData)) {
            // If creating a Personnel (worker) account, ensure a linked personnel roster record exists
            if ($body['role'] === 'worker' || $body['role'] === 'personnel') {
                $personnelModel = new \App\Models\PersonnelModel();
                $fullName = trim("{$firstName} {$lastName}");
                $specialty = !empty($body['specialty']) ? trim((string) $body['specialty']) : 'General Maintenance';

                // Check if an unlinked personnel record already exists with matching name / unit
                $existingPersonnel = $personnelModel
                    ->where('user_id', $userId)
                    ->orGroupStart()
                        ->where('name', $fullName)
                        ->orWhere("REPLACE(LOWER(name), ' ', '') = REPLACE(LOWER(" . $personnelModel->db->escape($fullName) . "), ' ', '')", null, false)
                    ->groupEnd()
                    ->first();

                if ($existingPersonnel) {
                    $personnelModel->update($existingPersonnel['id'], [
                        'user_id'   => $userId,
                        'name'      => $fullName,
                        'unit_id'   => $unitId ?: (int)($existingPersonnel['unit_id'] ?? 1),
                        'specialty' => $specialty,
                    ]);
                } else {
                    $personnelModel->insert([
                        'id'        => generate_uuid(),
                        'user_id'   => $userId,
                        'unit_id'   => $unitId ?: 1,
                        'name'      => $fullName,
                        'specialty' => $specialty,
                        'status'    => 'available',
                    ]);
                }

                // Direct DB update ensures all matching records have user_id set
                try {
                    $db = \Config\Database::connect();
                    $db->table('personnel')
                        ->groupStart()
                            ->where('name', $fullName)
                            ->orWhere("REPLACE(LOWER(name), ' ', '') = REPLACE(LOWER(" . $db->escape($fullName) . "), ' ', '')", null, false)
                        ->groupEnd()
                        ->update(['user_id' => $userId, 'updated_at' => date('Y-m-d H:i:s')]);
                } catch (\Throwable $ignored) {
                }
            }

            $createdUser = $this->userModel->getSafeUser($userId);
            $logIdentifier = $isWorkerAccount ? ($createdUser['username'] ?? $createdUser['email']) : $createdUser['email'];

            $this->activityLogModel->logEvent([
                'event_type'     => 'ACCOUNT_CREATED',
                'severity'       => 'notice',
                'actor_id'       => $this->currentUserId(),
                'target_user_id' => $userId,
                'details'        => "Superadmin provisioned account for {$firstName} {$lastName} ({$logIdentifier}) with role {$body['role']}.",
                'metadata'       => ['role' => $body['role'], 'status' => $body['status'] ?? 'Active'],
            ]);

            return $this->successResponse('User created successfully.', $createdUser, ResponseInterface::HTTP_CREATED);
        }

        $errors = $this->userModel->errors() ?: [];
        $dbError = $this->userModel->db->error();
        if (!empty($dbError['message'])) {
            log_message('error', '[SuperadminController::createUser] DB error: ' . $dbError['message']);
        }
        $message = !empty($errors) ? implode(' ', $errors) : 'Failed to create user account.';
        return $this->errorResponse($message, $errors, ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
    }

    /**
     * Update an existing user account.
     */
    public function updateUser(string $id): ResponseInterface
    {
        $existing = $this->userModel->find($id);
        if (!$existing) {
            return $this->notFoundResponse('User account not found.');
        }

        $body = $this->request->getJSON(true) ?? [];

        $isWorkerAccount = ($existing['role'] ?? '') === 'worker' || ($body['role'] ?? '') === 'worker' || ($existing['role'] ?? '') === 'personnel';
        $emailRule = $isWorkerAccount
            ? "permit_empty|regex_match[/^[a-zA-Z0-9._-]+$/]|min_length[3]|max_length[100]|is_unique[users.email,id,{$id}]"
            : "permit_empty|valid_email|is_unique[users.email,id,{$id}]";

        $rules = [
            'first_name'     => 'permit_empty|max_length[100]',
            'last_name'      => 'permit_empty|max_length[100]',
            'email'          => $emailRule,
            'role'           => 'permit_empty|in_list[student,employee,admin,staff,director,superadmin,worker]',
            'status'         => 'permit_empty|in_list[Active,Pending,Rejected,Suspended,Archived]',
            'contact_number' => 'permit_empty|max_length[30]',
            'unit_id'        => 'permit_empty',
            'specialty'      => 'permit_empty|max_length[100]',
            'password'       => 'permit_empty|min_length[8]|max_length[64]',
        ];

        if (!$this->validateData($body, $rules)) {
            return $this->errorResponse(
                'Validation failed. Please check form fields.',
                $this->validator->getErrors(),
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        if (!empty($body['password'])) {
            if ($pwdError = validate_strong_password((string) $body['password'])) {
                return $this->errorResponse(
                    $pwdError,
                    ['password' => [$pwdError]],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }
        }

        $caps = $this->userModel->getSchemaCapabilities();
        if ($isWorkerAccount && !empty($caps['has_username']) && !empty($body['email'])) {
            $cleanUsername = strtolower(trim((string) $body['email']));
            $existingUserWithUsername = $this->userModel
                ->where('username', $cleanUsername)
                ->where('id !=', $id)
                ->first();
            if ($existingUserWithUsername) {
                return $this->errorResponse('This username is already taken. Please choose another username.', [
                    'email' => ['This username is already taken. Please choose another username.']
                ], ResponseInterface::HTTP_CONFLICT);
            }
        }

        // Policy: Registered user accounts (student, employee) cannot be edited by the Superadmin (status only)
        if (in_array($existing['role'], ['student', 'employee'], true)) {
            $disallowedKeys = array_diff(array_keys($body), ['status']);
            if (!empty($disallowedKeys)) {
                return $this->errorResponse(
                    'Registered user accounts (Students & Employees) cannot be edited by the Super Administrator. You may only suspend, archive, reject, or delete the account.',
                    [],
                    ResponseInterface::HTTP_FORBIDDEN
                );
            }
        }

        // Prevent self-demotion
        $currentUserId = $this->currentUserId();
        if ((string) $id === (string) $currentUserId && isset($body['role']) && $body['role'] !== 'superadmin') {
            return $this->errorResponse('You cannot demote your own Superadmin account.', [], ResponseInterface::HTTP_FORBIDDEN);
        }

        // Policy: Admin, Staff, and Personnel (Worker) must always resolve to a sub-unit
        $finalRole = $body['role'] ?? $existing['role'];
        $finalUnitId = array_key_exists('unit_id', $body)
            ? (!empty($body['unit_id']) ? (int) $body['unit_id'] : null)
            : (isset($existing['unit_id']) ? (int) $existing['unit_id'] : null);
        if (in_array($finalRole, ['admin', 'staff', 'worker'], true) && $finalUnitId === null) {
            return $this->errorResponse('Admin, Staff, and Personnel accounts must be assigned to a sub-unit (FGMU, LEAU, or SSU).', [
                'unit_id' => ['A sub-unit assignment is required for Admin, Staff, and Personnel accounts.']
            ], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $updateData = [];
        if (isset($body['first_name']))     $updateData['first_name']     = trim($body['first_name']);
        if (isset($body['last_name']))      $updateData['last_name']      = trim($body['last_name']);
        if (isset($body['email'])) {
            $updateData['email'] = strtolower(trim($body['email']));
            $caps = $this->userModel->getSchemaCapabilities();
            if ($isWorkerAccount && !empty($caps['has_username'])) {
                $updateData['username'] = $updateData['email'];
            }
        }
        if (isset($body['role']))           $updateData['role']           = $body['role'];
        if (isset($body['status']))         $updateData['status']         = $body['status'];
        // Contact numbers are unnecessary for internal accounts — ignore input and clear any legacy value.
        // Only null it out when there is already a real update (or a role transition) to avoid
        // turning empty payloads into no-op writes.
        $isInternalFinal = in_array($finalRole, ['admin', 'staff', 'director', 'superadmin'], true);
        if (!$isInternalFinal && isset($body['contact_number'])) {
            $updateData['contact_number'] = $body['contact_number'];
        }
        if ($isInternalFinal && !empty($updateData) && !empty($existing['contact_number'])) {
            $updateData['contact_number'] = null;
        }
        if (isset($body['student_type']))      $updateData['student_type']      = trim((string) $body['student_type']);
        if (isset($body['organization_name'])) $updateData['organization_name'] = trim((string) $body['organization_name']);
        if (isset($body['college']))           $updateData['college']           = trim((string) $body['college']);
        if (array_key_exists('unit_id', $body)) {
            $updateData['unit_id'] = !empty($body['unit_id']) ? (int) $body['unit_id'] : null;
        }

        if (!empty($body['password'])) {
            $updateData['password_hash'] = password_hash($body['password'], PASSWORD_DEFAULT);
        }

        if (empty($updateData)) {
            return $this->errorResponse('No valid fields provided to update.');
        }

        if ($this->userModel->skipValidation(true)->update($id, $updateData)) {
            // If the account is a Personnel (worker), synchronize the linked personnel roster entry
            if ($finalRole === 'worker' || $finalRole === 'personnel') {
                $personnelModel = new \App\Models\PersonnelModel();
                $workerName = trim(($updateData['first_name'] ?? $existing['first_name']) . ' ' . ($updateData['last_name'] ?? $existing['last_name']));
                $workerUnit = $finalUnitId;
                $workerSpecialty = !empty($body['specialty']) ? trim((string) $body['specialty']) : null;

                $linkedPersonnel = $personnelModel
                    ->where('user_id', $id)
                    ->orGroupStart()
                        ->where('name', $workerName)
                        ->orWhere("REPLACE(LOWER(name), ' ', '') = REPLACE(LOWER(" . $personnelModel->db->escape($workerName) . "), ' ', '')", null, false)
                    ->groupEnd()
                    ->first();

                if ($linkedPersonnel) {
                    $pUpdate = [
                        'user_id' => $id,
                        'name'    => $workerName,
                        'unit_id' => $workerUnit ?: (int)($linkedPersonnel['unit_id'] ?? 1),
                    ];
                    if ($workerSpecialty !== null) {
                        $pUpdate['specialty'] = $workerSpecialty;
                    }
                    $personnelModel->update($linkedPersonnel['id'], $pUpdate);
                } else {
                    $personnelModel->insert([
                        'id'        => generate_uuid(),
                        'user_id'   => $id,
                        'unit_id'   => $workerUnit ?: 1,
                        'name'      => $workerName,
                        'specialty' => $workerSpecialty ?? 'General Maintenance',
                        'status'    => 'available',
                    ]);
                }

                // Direct DB update ensures all matching records have user_id set
                try {
                    $db = \Config\Database::connect();
                    $db->table('personnel')
                        ->groupStart()
                            ->where('name', $workerName)
                            ->orWhere("REPLACE(LOWER(name), ' ', '') = REPLACE(LOWER(" . $db->escape($workerName) . "), ' ', '')", null, false)
                        ->groupEnd()
                        ->update(['user_id' => $id, 'updated_at' => date('Y-m-d H:i:s')]);
                } catch (\Throwable $ignored) {
                }
            }

            // Revoke active sessions when password, role, unit, or status (to restricted state) changes
            $passwordChanged = !empty($body['password']);
            $roleChanged     = array_key_exists('role', $updateData) && $updateData['role'] !== ($existing['role'] ?? null);
            $unitChanged     = array_key_exists('unit_id', $updateData) && (int) ($updateData['unit_id'] ?? 0) !== (int) ($existing['unit_id'] ?? 0);
            $statusRevoked   = isset($updateData['status']) && in_array($updateData['status'], ['Suspended', 'Archived', 'Rejected'], true);
            if ($passwordChanged || $roleChanged || $unitChanged || $statusRevoked) {
                try {
                    (new \App\Models\UserSessionModel())->destroyUserSession($id);
                } catch (\Throwable $ignored) {}
            }

            $safeUser = $this->userModel->getSafeUser($id);

            $this->activityLogModel->logEvent([
                'event_type'     => 'ACCOUNT_UPDATED',
                'severity'       => 'notice',
                'actor_id'       => $currentUserId,
                'target_user_id' => $id,
                'details'        => "Superadmin modified account details for {$existing['first_name']} {$existing['last_name']}: " . implode(', ', array_keys($updateData)) . ".",
                'metadata'       => array_keys($updateData),
            ]);

            return $this->successResponse('User account updated successfully.', $safeUser);
        }

        $errors = $this->userModel->errors() ?: [];
        $dbError = $this->userModel->db->error();
        if (!empty($dbError['message'])) {
            log_message('error', '[SuperadminController::updateUser] DB error: ' . $dbError['message']);
        }
        $message = !empty($errors) ? implode(' ', $errors) : 'Failed to update user account.';
        return $this->errorResponse($message, $errors, ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
    }

    /**
     * Change user account status directly (Active, Suspended).
     */
    public function updateStatus(string $id): ResponseInterface
    {
        $existing = $this->userModel->find($id);
        if (!$existing) {
            return $this->notFoundResponse('User account not found.');
        }

        $currentUserId = $this->currentUserId();
        if ((string) $id === (string) $currentUserId) {
            return $this->errorResponse('Cannot alter the status of your own System Admin account.', [], ResponseInterface::HTTP_FORBIDDEN);
        }

        $body = $this->request->getJSON(true) ?? [];
        $newStatus = $body['status'] ?? null;
        if (!in_array($newStatus, ['Active', 'Suspended', 'Rejected', 'Archived'])) {
            return $this->errorResponse('Invalid status. Supported statuses: Active, Suspended, Rejected, Archived.');
        }

        $updateData = ['status' => $newStatus];
        if ($newStatus === 'Active') {
            $updateData['is_verified'] = 1;
        }

        if ($this->userModel->skipValidation(true)->update($id, $updateData)) {
            if (in_array($newStatus, ['Suspended', 'Archived', 'Rejected'], true)) {
                $sessionModel = new \App\Models\UserSessionModel();
                $sessionModel->destroyUserSession($id);
            }

            $safeUser = $this->userModel->getSafeUser($id);

            $this->activityLogModel->logEvent([
                'event_type'     => 'ACCOUNT_STATUS_CHANGED',
                'severity'       => in_array($newStatus, ['Suspended', 'Rejected'], true) ? 'warning' : 'notice',
                'actor_id'       => $currentUserId,
                'target_user_id' => $id,
                'details'        => "System Admin changed account status of {$existing['first_name']} {$existing['last_name']} from {$existing['status']} to {$newStatus}.",
                'metadata'       => ['previous_status' => $existing['status'], 'new_status' => $newStatus],
            ]);

            return $this->successResponse("User account status successfully updated to {$newStatus}.", $safeUser);
        }

        return $this->errorResponse('Failed to update user status.');
    }

    /**
     * Strict deletion endpoint for user accounts.
     */
    public function deleteUser(string $id): ResponseInterface
    {
        $existing = $this->userModel->find($id);
        if (!$existing) {
            return $this->notFoundResponse('User account not found.');
        }

        $currentUserId = $this->currentUserId();
        if ((string) $id === (string) $currentUserId) {
            return $this->errorResponse('Cannot delete your own active System Admin account.', [], ResponseInterface::HTTP_FORBIDDEN);
        }

        // Check if user has active tickets
        $hasActiveTickets = $this->ticketModel->where('user_id', $id)
                                             ->whereIn('status', ['pending', 'approved', 'ongoing', 'processing'])
                                             ->countAllResults();

        if ($hasActiveTickets > 0) {
            return $this->errorResponse(
                'Cannot permanently delete an account with active ongoing service tickets. Please resolve or close their tickets first, or Deactivate/Suspend the account instead.',
                ['has_active_tickets' => true],
                ResponseInterface::HTTP_CONFLICT
            );
        }

        // Clean up sessions before permanent deletion
        $sessionModel = new \App\Models\UserSessionModel();
        $sessionModel->destroyUserSession($id);

        // If user was a worker, decouple from personnel roster to prevent orphan FK
        if ($existing['role'] === 'worker') {
            (new \App\Models\PersonnelModel())->where('user_id', $id)->set(['user_id' => null])->update();
        }

        // RA 10173 data disposal: remove personal media files from disk safely
        $uploadsRoot = realpath(WRITEPATH . 'uploads');
        if ($uploadsRoot !== false) {
            foreach (['id_card_image', 'id_selfie_image', 'avatar_path', 'signature_path'] as $mediaField) {
                $relPath = trim((string) ($existing[$mediaField] ?? ''));
                if ($relPath === '') {
                    continue;
                }
                $relPath = ltrim(str_replace('\\', '/', $relPath), '/');
                if (str_starts_with($relPath, 'uploads/')) {
                    $relPath = substr($relPath, 8);
                }
                $candidate = realpath($uploadsRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath));
                if ($candidate !== false && str_starts_with($candidate, $uploadsRoot . DIRECTORY_SEPARATOR) && is_file($candidate)) {
                    @unlink($candidate);
                }
            }
        }

        $this->activityLogModel->logEvent([
            'event_type'     => 'ACCOUNT_DELETED',
            'severity'       => 'critical',
            'actor_id'       => $currentUserId,
            'target_user_id' => $id,
            'details'        => "System Admin permanently deleted user account {$existing['first_name']} {$existing['last_name']} ({$existing['email']}).",
            'metadata'       => ['role' => $existing['role']],
        ]);

        $this->userModel->delete($id);
        return $this->successResponse('User account permanently deleted successfully.');
    }

    /**
     * Verify a user account after inspecting their uploaded Employee / Student ID.
     * Sets is_verified = 1 and status = 'Active', immediately granting requestor privileges.
     */
    public function verifyUser(string $id): ResponseInterface
    {
        $existing = $this->userModel->find($id);
        if (!$existing) {
            return $this->notFoundResponse('User account not found.');
        }

        $updated = $this->userModel->skipValidation(true)->update($id, [
            'is_verified' => 1,
            'status'      => 'Active',
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        if (!$updated) {
            $dbError = $this->userModel->db->error();
            log_message('error', '[SuperadminController::verifyUser] DB error: ' . ($dbError['message'] ?? 'unknown'));
            return $this->errorResponse('Failed to verify user due to an internal database error.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        $safeUser = $this->userModel->getSafeUser($id);

        $this->activityLogModel->logEvent([
            'event_type'     => 'ACCOUNT_VERIFIED',
            'severity'       => 'info',
            'actor_id'       => $this->currentUserId(),
            'target_user_id' => $id,
            'details'        => "System Admin verified identity and approved request access for {$existing['first_name']} {$existing['last_name']} ({$existing['role']}).",
            'metadata'       => ['role' => $existing['role']],
        ]);

        try {
            $notificationModel = new \App\Models\NotificationModel();
            $notificationModel->createNotification(
                $id,
                'success',
                'Account Identity Verified',
                'Your institutional ID verification has been approved! You now have full requestor privileges to submit service tickets.'
            );
        } catch (\Throwable $notifErr) {
            log_message('error', '[SuperadminController::verifyUser] Notification error: ' . $notifErr->getMessage());
        }

        return $this->successResponse('User account identity successfully verified and request submission unlocked.', $safeUser);
    }

    /**
     * Reject account verification.
     * Sets status = 'Rejected' and is_verified = 0 with an optional rejection reason.
     */
    public function rejectVerification(string $id): ResponseInterface
    {
        $existing = $this->userModel->find($id);
        if (!$existing) {
            return $this->notFoundResponse('User account not found.');
        }

        $body   = $this->request->getJSON(true) ?? [];
        $reason = trim((string) ($body['reason'] ?? 'Identity document could not be verified.'));

        $updated = $this->userModel->skipValidation(true)->update($id, [
            'status'      => 'Rejected',
            'is_verified' => 0,
            'updated_at'  => date('Y-m-d H:i:s'),
        ]);

        if (!$updated) {
            $dbError = $this->userModel->db->error();
            log_message('error', '[SuperadminController::rejectVerification] DB error: ' . ($dbError['message'] ?? 'unknown'));
            return $this->errorResponse('Failed to reject user verification due to an internal database error.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Revoke active sessions on verification rejection
        try {
            (new \App\Models\UserSessionModel())->destroyUserSession($id);
        } catch (\Throwable $ignored) {}

        $safeUser = $this->userModel->getSafeUser($id);

        $this->activityLogModel->logEvent([
            'event_type'     => 'ACCOUNT_VERIFICATION_REJECTED',
            'severity'       => 'warning',
            'actor_id'       => $this->currentUserId(),
            'target_user_id' => $id,
            'details'        => "System Admin rejected identity verification for {$existing['first_name']} {$existing['last_name']}. Reason: {$reason}",
            'metadata'       => ['reason' => $reason],
        ]);

        try {
            $notificationModel = new \App\Models\NotificationModel();
            $notificationModel->createNotification(
                $id,
                'warning',
                'Account Verification Status: Rejected',
                "Your identity document verification was rejected. Reason: {$reason}. Please re-upload clear credentials."
            );
        } catch (\Throwable $notifErr) {
            log_message('error', '[SuperadminController::rejectVerification] Notification error: ' . $notifErr->getMessage());
        }

        return $this->successResponse('User account verification was rejected.', [
            'user'   => $safeUser,
            'reason' => $reason
        ]);
    }

    /**
     * Explore system-wide audit logs.
     */
    public function auditLogs(): ResponseInterface
    {
        $search   = $this->request->getGet('search');
        $dateFrom = $this->request->getGet('date_from');
        $dateTo   = $this->request->getGet('date_to');
        $unitRaw  = trim((string) ($this->request->getGet('unit_id') ?? ''));
        $action   = trim((string) ($this->request->getGet('action') ?? ''));
        $isExport = in_array(strtolower((string) $this->request->getGet('export')), ['1', 'true', 'yes'], true);
        $maxLimit = $isExport ? 5000 : 100;
        $limit    = min($maxLimit, max(5, (int) ($this->request->getGet('limit') ?? 25)));
        $offset   = max(0, (int) ($this->request->getGet('offset') ?? 0));

        $unitId = null;
        if ($unitRaw !== '' && strtolower($unitRaw) !== 'all') {
            $unitCodeMap = ['FGMU' => 1, 'LEAU' => 2, 'SSU' => 3];
            $upperUnit = strtoupper($unitRaw);
            if (isset($unitCodeMap[$upperUnit])) {
                $unitId = $unitCodeMap[$upperUnit];
            } elseif (ctype_digit($unitRaw)) {
                $unitId = (int) $unitRaw;
            }
        }

        $db = Database::connect();

        $applyTicketFilters = function ($b) use ($search, $dateFrom, $dateTo, $unitId, $action) {
            if (!empty($search)) {
                $b->groupStart()
                  ->like('ticket_logs.ticket_id', $search)
                  ->orLike('ticket_logs.action', $search)
                  ->orLike('ticket_logs.details', $search)
                  ->orLike('users.first_name', $search)
                  ->orLike('users.last_name', $search)
                  ->orLike('users.email', $search)
                  ->groupEnd();
            }
            if ($unitId !== null) {
                $b->where('tickets.unit_id', $unitId);
            }
            if ($action !== '' && strtolower($action) !== 'all') {
                $b->like('ticket_logs.action', $action);
            }
            if (!empty($dateFrom)) {
                $b->where('ticket_logs.created_at >=', $dateFrom . ' 00:00:00');
            }
            if (!empty($dateTo)) {
                $b->where('ticket_logs.created_at <=', $dateTo . ' 23:59:59');
            }
        };

        $builder = $db->table('ticket_logs')
                      ->select('ticket_logs.*, users.first_name, users.last_name, users.email, users.role as user_role, tickets.unit_id, units.code as unit_code, tickets.status as ticket_status, tickets.location as college_building, tickets.location, tickets.office_room, tickets.title as ticket_title, tickets.service_type')
                      ->join('users', 'users.id = ticket_logs.user_id', 'left')
                      ->join('tickets', 'tickets.id = ticket_logs.ticket_id', 'left')
                      ->join('units', 'units.id = tickets.unit_id', 'left');

        $applyTicketFilters($builder);

        $logs = $builder->orderBy('ticket_logs.created_at', 'DESC')
                        ->limit($limit, $offset)
                        ->get()
                        ->getResultArray();

        $countBuilder = $db->table('ticket_logs')
                           ->join('users', 'users.id = ticket_logs.user_id', 'left')
                           ->join('tickets', 'tickets.id = ticket_logs.ticket_id', 'left');

        $applyTicketFilters($countBuilder);
        $total = $countBuilder->countAllResults();

        return $this->successResponse('Audit logs retrieved successfully.', [
            'logs'  => $logs,
            'total' => $total,
        ]);
    }

    /**
     * Manually unlock a user account locked out due to failed login attempts.
     */
    public function unlockUser(string $id): ResponseInterface
    {
        $existing = $this->userModel->find($id);
        if (!$existing) {
            return $this->notFoundResponse('User account not found.');
        }

        $this->userModel->unlockUser($id);

        $this->activityLogModel->logEvent([
            'event_type'     => 'AUTH_UNLOCK',
            'severity'       => 'notice',
            'actor_id'       => $this->currentUserId(),
            'target_user_id' => $id,
            'details'        => "System Admin manually unlocked account for {$existing['first_name']} {$existing['last_name']}, clearing failed login lockout.",
        ]);

        $safeUser = $this->userModel->getSafeUser($id);
        return $this->successResponse("User account for {$existing['first_name']} {$existing['last_name']} has been unlocked.", $safeUser);
    }

    /**
     * Explore system-wide account activity & authentication security logs.
     * In strict compliance with the Philippine Data Privacy Act of 2012 (RA 10173).
     */
    public function accountActivityLogs(): ResponseInterface
    {
        $search         = $this->request->getGet('search');
        $severity       = $this->request->getGet('severity');
        $eventType      = $this->request->getGet('event_type');
        $category       = $this->request->getGet('category');
        $dateFrom       = $this->request->getGet('date_from');
        $dateTo         = $this->request->getGet('date_to');
        $targetUserId   = $this->request->getGet('target_user_id');
        $includeSystem  = in_array(strtolower((string) $this->request->getGet('include_system_backup')), ['1', 'true', 'yes'], true);
        $includeSummary = in_array(strtolower((string) $this->request->getGet('include_summary')), ['1', 'true', 'yes'], true);
        $isExport       = in_array(strtolower((string) $this->request->getGet('export')), ['1', 'true', 'yes'], true);
        $maxLimit       = $isExport ? 5000 : 100;
        $limit          = min($maxLimit, max(5, (int) ($this->request->getGet('limit') ?? 25)));
        $offset         = max(0, (int) ($this->request->getGet('offset') ?? 0));

        $filters = array_filter([
            'search'                => $search,
            'severity'              => $severity,
            'event_type'            => $eventType,
            'category'              => $category,
            'date_from'             => $dateFrom,
            'date_to'               => $dateTo,
            'target_user_id'        => $targetUserId,
            'include_system_backup' => $includeSystem ? true : null,
        ]);

        $result = $this->activityLogModel->getFilteredLogs($filters, $limit, $offset);

        $responseData = [
            'logs'  => $result['logs'],
            'total' => $result['total'],
        ];

        if ($includeSummary) {
            $responseData['summary'] = $this->activityLogModel->getSecurityTriageSummary(7);
        }

        return $this->successResponse('Account activity logs retrieved successfully.', $responseData);
    }

    /**
     * Record sensitive audit access events (PII unmasking, CSV exports).
     * POST /api/v1/superadmin/audit-logs/log-access
     */
    public function logAuditAccess(): ResponseInterface
    {
        $body   = $this->request->getJSON(true) ?? [];
        $action = trim((string) ($body['action'] ?? ''));

        if (!in_array($action, ['unmask_pii', 'export_csv'], true)) {
            return $this->errorResponse('Invalid audit access action.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $scope       = trim((string) ($body['scope'] ?? 'security'));
        $reason      = substr(trim((string) ($body['reason'] ?? '')), 0, 250);
        $recordCount = isset($body['record_count']) ? (int) $body['record_count'] : null;
        $masked      = isset($body['masked']) ? (bool) $body['masked'] : null;
        $actorId     = $this->currentUserId();

        if ($action === 'unmask_pii') {
            $details = 'System Admin revealed masked PII in the Audit Center' . ($reason !== '' ? ". Reason: {$reason}" : '.');
            $this->activityLogModel->logEvent([
                'event_type'     => 'AUDIT_PII_UNMASKED',
                'severity'       => 'notice',
                'actor_id'       => $actorId,
                'target_user_id' => $actorId,
                'details'        => $details,
                'metadata'       => array_filter([
                    'scope'  => $scope,
                    'reason' => $reason !== '' ? $reason : null,
                ], fn($v) => $v !== null),
            ]);
        } else {
            $maskLabel = $masked === false ? 'unmasked' : 'masked';
            $countPart = $recordCount !== null ? " ({$recordCount} rows)" : '';
            $details   = "System Admin exported {$scope} audit logs as CSV{$countPart} [{$maskLabel}].";
            $this->activityLogModel->logEvent([
                'event_type'     => 'AUDIT_LOG_EXPORTED',
                'severity'       => 'info',
                'actor_id'       => $actorId,
                'target_user_id' => $actorId,
                'details'        => $details,
                'metadata'       => array_filter([
                    'scope'        => $scope,
                    'record_count' => $recordCount,
                    'masked'       => $masked,
                ], fn($v) => $v !== null),
            ]);
        }

        return $this->successResponse('Audit access event recorded.');
    }

    /**
     * Get system maintenance mode status.
     * GET /api/v1/superadmin/maintenance
     */
    public function getMaintenanceStatus(): ResponseInterface
    {
        $details = $this->settingModel->getMaintenanceDetails();
        return $this->successResponse('Maintenance status retrieved.', array_merge([
            'maintenance' => $details,
        ], $details));
    }

    /**
     * Toggle or update system emergency maintenance mode.
     * POST /api/v1/superadmin/maintenance
     */
    public function updateMaintenanceStatus(): ResponseInterface
    {
        $body      = $this->request->getJSON(true) ?? [];
        $active    = (bool) ($body['active'] ?? false);
        $message   = trim((string) ($body['message'] ?? ''));
        $countdown = (int) ($body['countdown_seconds'] ?? 30);
        $userId    = $this->currentUserId();

        $this->settingModel->setMaintenanceMode($active, $message, $countdown, $userId);

        $eventType = $active ? 'MAINTENANCE_MODE_ACTIVATED' : 'MAINTENANCE_MODE_DEACTIVATED';
        $severity  = $active ? 'warning' : 'notice';
        $details   = $active
            ? "System Admin initiated Emergency Maintenance Mode (grace countdown: {$countdown}s). Active users alerted and new logins blocked."
            : "System Admin deactivated Emergency Maintenance Mode. Normal platform access restored.";

        try {
            $this->activityLogModel->logEvent([
                'actor_id'       => $userId,
                'event_type'     => $eventType,
                'severity'       => $severity,
                'device_summary' => 'System Governance',
                'details'        => $details,
                'metadata'       => [
                    'active'            => $active,
                    'countdown_seconds' => $countdown,
                    'message'           => $message,
                ],
            ]);
        } catch (\Throwable $ignored) {}

        $maintDetails = $this->settingModel->getMaintenanceDetails();

        return $this->successResponse(
            $active ? 'Maintenance mode has been activated.' : 'Maintenance mode has been deactivated.',
            array_merge([
                'maintenance' => $maintDetails,
            ], $maintDetails)
        );
    }
}

