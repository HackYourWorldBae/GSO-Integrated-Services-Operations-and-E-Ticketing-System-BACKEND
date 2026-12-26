<?php

namespace App\Controllers\API;

use App\Controllers\BaseController;
use App\Models\TicketModel;
use App\Models\FgmuTicketDetailModel;
use App\Models\LeauTicketDetailModel;
use App\Models\SsuIncidentDetailModel;
use App\Models\TicketLogModel;
use App\Models\NotificationModel;
use App\Libraries\ResendEmailService;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;

/**
 * TicketController - Handles requestor ticket intake and personal request queries.
 *
 * Scopes:
 * - POST /api/v1/tickets/intake
 * - GET  /api/v1/tickets/my-requests
 * - GET  /api/v1/tickets/completed
 * - PATCH /api/v1/tickets/{id}/cancel
 * - GET/POST/PATCH /api/v1/projects*
 */
class TicketController extends BaseController
{
    use Concerns\TicketEnrichmentTrait;

    private TicketModel $ticketModel;
    private TicketLogModel $logModel;
    private NotificationModel $notificationModel;

    // Unit code => Unit ID mapping (mirrors the seeds in the schema)
    private const UNIT_MAP = [
        'FGMU' => 1,
        'LEAU' => 2,
        'SSU'  => 3,
    ];

    public function __construct()
    {
        $this->ticketModel       = new TicketModel();
        $this->logModel          = new TicketLogModel();
        $this->notificationModel = new NotificationModel();
    }

    // -------------------------------------------------------------------------
    // Requestor Dashboard
    // -------------------------------------------------------------------------
    // Requestor Dashboard
    // -------------------------------------------------------------------------

    /**
     * Get active (non-archived) tickets for the currently authenticated user.
     * Supports optional ?page=&per_page= (default 200, max 500) while preserving exact response keys.
     */
    public function myRequests(): ResponseInterface
    {
        $userId  = $this->currentUserId();
        $page    = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = max(1, min(500, (int) ($this->request->getGet('per_page') ?? 200)));
        $offset  = ($page - 1) * $perPage;

        $total      = $this->ticketModel->countActiveByUser($userId);
        $hasUnrated = $this->ticketModel->hasUnratedTicketForUser($userId);
        $tickets    = $this->ticketModel->getActiveByUser($userId, $perPage, $offset);
        $tickets    = $this->enrichTickets($tickets);
        $this->filterRequesterAttachments($tickets);
        $this->sanitizeTicketsForRequester($tickets);

        return $this->successResponse('Active tickets retrieved.', [
            'tickets'     => $tickets,
            'has_unrated' => $hasUnrated,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ]);
    }

    /**
     * Get completed/archived tickets for the currently authenticated user.
     * Supports optional ?page=&per_page=&search=&unit= (default 200, max 500).
     */
    public function completedRequests(): ResponseInterface
    {
        $userId  = $this->currentUserId();
        $page    = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = max(1, min(500, (int) ($this->request->getGet('per_page') ?? 200)));
        $offset  = ($page - 1) * $perPage;
        $search  = trim((string) ($this->request->getGet('search') ?? ''));
        $unitRaw = strtoupper(trim((string) ($this->request->getGet('unit') ?? '')));
        $unitId  = ($unitRaw !== '' && $unitRaw !== 'ALL' && isset(self::UNIT_MAP[$unitRaw]))
            ? self::UNIT_MAP[$unitRaw]
            : (is_numeric($unitRaw) && (int) $unitRaw > 0 ? (int) $unitRaw : null);

        $total   = $this->ticketModel->countArchivedByUser($userId, $search ?: null, $unitId);
        $tickets = $this->ticketModel->getArchivedByUser($userId, $perPage, $offset, $search ?: null, $unitId);
        $tickets = $this->enrichTickets($tickets);
        $this->filterRequesterAttachments($tickets);
        $this->sanitizeTicketsForRequester($tickets);

        return $this->successResponse('Completed tickets retrieved.', [
            'tickets'     => $tickets,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ]);
    }

    /**
     * Requestor self-service cancellation of their own pending ticket.
     * Only tickets in 'pending' status can be cancelled.
     *
     * PATCH /api/v1/tickets/:id/cancel
     */
    public function cancel(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        $userId = $this->currentUserId();
        $role   = $this->currentUserRole();

        // Must be the owner of the ticket or a unit-scoped admin / director / superadmin
        if ((string) $ticket['user_id'] !== (string) $userId) {
            if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
                return $forbidden;
            }
        }

        // Only pending tickets can be cancelled by the requester
        if ($ticket['status'] !== 'pending') {
            return $this->errorResponse(
                "Ticket cannot be cancelled because its current status is '{$ticket['status']}'. Only pending requests can be cancelled.",
                [],
                ResponseInterface::HTTP_BAD_REQUEST
            );
        }

        $body   = $this->request->getJSON(true) ?? [];
        $reason = sanitize_string($body['reason'] ?? $body['cancellation_reason'] ?? 'Cancelled by requestor');

        $db = \Config\Database::connect();
        $db->transStart();

        $this->ticketModel->update($ticketId, [
            'status'         => 'cancelled',
            'status_label'   => 'Cancelled by Requestor',
            'decline_reason' => $reason,
            'is_archived'    => 1,
            'completed_at'   => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        // Sync associated borrowing request (prevent orphaned pending_director rows)
        $borrowingRow = $db->query('SELECT * FROM borrowing_requests WHERE ticket_id = ? FOR UPDATE', [$ticketId])->getRowArray();
        if ($borrowingRow && !in_array($borrowingRow['status'], ['returned', 'cancelled'], true)) {
            $assignedQty = (int) ($borrowingRow['assigned_quantity'] ?? 0);
            if (!empty($borrowingRow['assigned_inventory_id']) && $assignedQty > 0 && in_array($borrowingRow['status'], ['inventory_assigned', 'ready_for_pickup', 'picked_up', 'overdue'], true)) {
                $db->query(
                    'UPDATE inventory_items SET quantity_available = LEAST(quantity_total, quantity_available + ?), updated_at = ? WHERE id = ?',
                    [$assignedQty, date('Y-m-d H:i:s'), $borrowingRow['assigned_inventory_id']]
                );
            }
            $db->table('borrowing_requests')
                ->where('id', $borrowingRow['id'])
                ->update([
                    'status'     => 'cancelled',
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
        }

        $this->logModel->logAction(
            $ticketId,
            $userId,
            'Cancelled',
            "Ticket cancelled by requestor. Reason: {$reason}"
        );

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'info',
            "Ticket Cancelled",
            "Your service request #{$ticketId} has been successfully cancelled."
        );

        // Notify concerned Unit Admins that the ticket has been cancelled
        $unitAdmins = $db->query(
            "SELECT id FROM users WHERE role = 'admin' AND unit_id = ? AND status = 'Active'",
            [(int) $ticket['unit_id']]
        )->getResultArray();
        foreach ($unitAdmins as $uAdmin) {
            if ((string) $uAdmin['id'] !== (string) $userId) {
                $this->notificationModel->createNotification(
                    $uAdmin['id'],
                    'info',
                    "Ticket Cancelled",
                    "Ticket #{$ticketId} ({$ticket['service_type']}) was cancelled. Reason: {$reason}"
                );
            }
        }

        // Notify Executive Director of cancelled requests
        $directors = $db->query(
            "SELECT id FROM users WHERE role = 'director' AND status = 'Active'"
        )->getResultArray();
        foreach ($directors as $dir) {
            if ((string) $dir['id'] !== (string) $userId) {
                $this->notificationModel->createNotification(
                    $dir['id'],
                    'info',
                    "Ticket Cancelled",
                    "Ticket #{$ticketId} ({$ticket['service_type']}) was cancelled. Reason: {$reason}"
                );
            }
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to cancel ticket.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->successResponse('Ticket cancelled successfully.', [
            'ticket_id' => $ticketId,
            'status'    => 'cancelled'
        ]);
    }

    // -------------------------------------------------------------------------
    // Consolidated Multi-Service Intake
    // -------------------------------------------------------------------------

    /**
     * Submit a consolidated service request from the ServicesListView/FormsView flow.
     *
     * Accepts a multi-unit payload:
     * {
     *   fgmu: { services: [...], details: {...} },
     *   leau: { services: [...], details: {...} },
     *   ssu:  { incidentReport: {...} },
     *   others: { description: "..." }
     * }
     *
     * All inserts are wrapped in a single DB transaction.
     */
    public function submitIntake(): ResponseInterface
    {
        $body   = $this->request->getJSON(true) ?? [];
        $userId = $this->currentUserId();

        $userModel = new \App\Models\UserModel();
        $user = $userModel->find($userId);
        if (!$user || empty($user['is_verified']) || (int)$user['is_verified'] !== 1) {
            return $this->errorResponse('Your account is pending verification by the Super Administrator before you can submit service requests.', [], ResponseInterface::HTTP_FORBIDDEN);
        }

        if ($user['status'] === 'Suspended') {
            return $this->errorResponse(
                'Your account has been suspended. Please contact the GSO office.',
                ['is_suspended' => true],
                ResponseInterface::HTTP_FORBIDDEN
            );
        }

        // Policy Guard: Requestors must rate finished jobs before requesting a new service
        $db = \Config\Database::connect();
        $unratedJobs = $db->query(
            "SELECT t.id, t.title, t.unit_id, t.service_type
             FROM tickets t
             WHERE t.user_id = ?
               AND t.unit_id IN (1, 2)
               AND (t.is_archived = 0 OR t.is_archived IS NULL)
               AND t.status = 'resolved'
               AND LOWER(COALESCE(t.service_type, '')) NOT LIKE '%borrowing%'
               AND LOWER(COALESCE(t.title, '')) NOT LIKE '%borrowing%'
               AND t.id NOT IN (SELECT ticket_id FROM ticket_feedbacks WHERE user_id = ?)
             LIMIT 5",
            [$userId, $userId]
        )->getResultArray();

        if (!empty($unratedJobs)) {
            $unratedIds = array_column($unratedJobs, 'id');
            return $this->errorResponse(
                'Policy restriction: You have completed service requests awaiting rating and evaluation (' . implode(', ', $unratedIds) . '). Please submit your rating and remarks for your previous jobs before requesting a new service.',
                [
                    'unrated_tickets' => $unratedIds,
                    'requires_rating' => true,
                ],
                ResponseInterface::HTTP_FORBIDDEN
            );
        }

        if (empty($body)) {
            return $this->errorResponse('Request body is empty.');
        }

        // Student Account Role Authorization Guard (RSO / SSG accounts)
        if ($user['role'] === 'student') {
            // 1. Validate FGMU services: students may only request Hauling under FGMU
            if (!empty($body['fgmu']['services'])) {
                foreach ($body['fgmu']['services'] as $srv) {
                    $rawService = trim((string)($srv['service'] ?? ''));
                    $normalizedService = strtolower(preg_replace('/\s+/', ' ', $rawService));
                    if ($normalizedService !== 'hauling') {
                        return $this->errorResponse(
                            'Student accounts are not authorized to submit Facilities Management (FGMU) service requests. Only Hauling is permitted for authorized student organizations.',
                            ['unauthorized_unit' => 'FGMU', 'unauthorized_service' => $rawService],
                            ResponseInterface::HTTP_FORBIDDEN
                        );
                    }
                }
            }

            // 2. Validate LEAU services: only allowed 4 services
            if (!empty($body['leau']['services'])) {
                $allowedLeauServices = [
                    'borrowing of tools/ equipment',
                    'borrowing of tools/equipment',
                    'borrowing of plants',
                    'hauling',
                    'stage & hall decoration',
                    'stage and hall decoration',
                ];

                foreach ($body['leau']['services'] as $srv) {
                    $rawService = trim((string)($srv['service'] ?? ''));
                    $normalizedService = strtolower(preg_replace('/\s+/', ' ', $rawService));
                    if (!in_array($normalizedService, $allowedLeauServices, true)) {
                        return $this->errorResponse(
                            "Student organization accounts (RSO/SSG) are not authorized to request '{$rawService}'. Authorized services are: Borrowing of Tools/Equipment, Borrowing of Plants, Hauling, and Stage & Hall Decoration.",
                            ['unauthorized_service' => $rawService],
                            ResponseInterface::HTTP_FORBIDDEN
                        );
                    }
                }
            }

            // 3. Validate FGMU Borrowing services (students may only borrow tools/equipment)
            if (!empty($body['fgmuBorrowing']['services'])) {
                $allowedFgmuBorrowingServices = [
                    'borrowing of tools/ equipment',
                    'borrowing of tools/equipment',
                ];

                foreach ($body['fgmuBorrowing']['services'] as $srv) {
                    $rawService = trim((string)($srv['service'] ?? ''));
                    $normalizedService = strtolower(preg_replace('/\s+/', ' ', $rawService));
                    if (!in_array($normalizedService, $allowedFgmuBorrowingServices, true)) {
                        return $this->errorResponse(
                            "Student organization accounts (RSO/SSG) are not authorized to request '{$rawService}' under FGMU borrowing.",
                            ['unauthorized_unit' => 'FGMU', 'unauthorized_service' => $rawService],
                            ResponseInterface::HTTP_FORBIDDEN
                        );
                    }
                }
            }

            // 4. Validate LEAU Borrowing services (should be allowed for students)
            if (!empty($body['leauBorrowing']['services'])) {
                $allowedBorrowingServices = [
                    'borrowing of tools/ equipment',
                    'borrowing of tools/equipment',
                    'borrowing of plants',
                ];

                foreach ($body['leauBorrowing']['services'] as $srv) {
                    $rawService = trim((string)($srv['service'] ?? ''));
                    $normalizedService = strtolower(preg_replace('/\s+/', ' ', $rawService));
                    if (!in_array($normalizedService, $allowedBorrowingServices, true)) {
                        return $this->errorResponse(
                            "Student organization accounts (RSO/SSG) are not authorized to request '{$rawService}'.",
                            ['unauthorized_service' => $rawService],
                            ResponseInterface::HTTP_FORBIDDEN
                        );
                    }
                }
            }
        }

        $db               = Database::connect();
        $createdTickets   = [];
        $pendingAuditLogs = [];
        $ssuTicketId       = null;

        $db->transStart();
        $db->transException(true);

        try {
            // --- 1. FGMU Intake ---
            if (!empty($body['fgmu']['services'])) {
                $fgmuDetails = sanitize_array($body['fgmu']['details'] ?? []);
                $fgmuModel   = new FgmuTicketDetailModel();

                $servicesList = array_map(function($srv) {
                    return sanitize_string($srv['service'] ?? '');
                }, $body['fgmu']['services']);
                $servicesList = array_filter($servicesList);

                if (!empty($servicesList)) {
                    $collegeBuilding = trim((string) sanitize_string($fgmuDetails['college_building'] ?? ''));
                    $officeRoom      = trim((string) sanitize_string($fgmuDetails['office_room'] ?? ''));
                    $jobDescription  = trim((string) sanitize_string($fgmuDetails['job_description'] ?? ''));
                    $fgmuErrors      = [];
                    if ($collegeBuilding === '') {
                        $fgmuErrors['fgmu.college_building'] = ['College / Building is required.'];
                    }
                    if ($officeRoom === '') {
                        $fgmuErrors['fgmu.office_room'] = ['Office / Room is required.'];
                    }
                    if (mb_strlen($jobDescription) < 10) {
                        $fgmuErrors['fgmu.job_description'] = ['Job description must be at least 10 characters.'];
                    } elseif (mb_strlen($jobDescription) > 5000) {
                        $fgmuErrors['fgmu.job_description'] = ['Job description must not exceed 5000 characters.'];
                    }
                    if (!empty($fgmuErrors)) {
                        $db->transRollback();
                        return $this->errorResponse(
                            'FGMU request details are incomplete or invalid.',
                            $fgmuErrors,
                            ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                        );
                    }

                    $serviceString = $this->formatServicesList($servicesList);
                    if (empty($serviceString)) {
                        $serviceString = 'Facilities Maintenance';
                    }

                    $ticketId = $this->ticketModel->generateTicketId('FGMU', self::UNIT_MAP['FGMU'], 0);

                    $this->ticketModel->insert([
                        'id'          => $ticketId,
                        'user_id'     => $userId,
                        'unit_id'     => self::UNIT_MAP['FGMU'],
                        'title'       => sanitize_string($fgmuDetails['ticket_title'] ?? $serviceString),
                        'service_type'=> $serviceString,
                        'description' => $jobDescription,
                        'status'      => 'pending',
                        'status_label'=> 'Pending Approval',
                        'is_emergency'=> 0,
                        'current_step'=> 2,
                        'location'    => $collegeBuilding,
                        'office_room' => $officeRoom,
                        'is_archived' => 0,
                        'submitted_at'=> date('Y-m-d H:i:s'),
                        'updated_at'  => date('Y-m-d H:i:s'),
                    ]);

                    $fgmuModel->insert([
                        'ticket_id'       => $ticketId,
                        'college_building'=> $collegeBuilding,
                        'office_room'     => $officeRoom,
                        'source_of_fund'  => sanitize_string($fgmuDetails['source_of_fund'] ?? ''),
                    ]);

                    $pendingAuditLogs[] = [
                        'ticket_id' => $ticketId,
                        'user_id'   => $userId,
                        'action'    => 'Ticket Submitted',
                        'details'   => "FGMU service request: {$serviceString}",
                    ];
                    $createdTickets[] = $ticketId;
                }
            }

            // --- 2. LEAU Intake (Regular Services) ---
            if (!empty($body['leau']['services'])) {
                $leauDetails = sanitize_array($body['leau']['details'] ?? []);
                $leauModel   = new LeauTicketDetailModel();

                $servicesList = array_map(function($srv) {
                    return sanitize_string($srv['service'] ?? '');
                }, $body['leau']['services']);
                $servicesList = array_filter($servicesList);

                if (!empty($servicesList)) {
                    $collegeBuilding = trim((string) sanitize_string($leauDetails['college_building'] ?? ''));
                    $officeRoom      = trim((string) sanitize_string($leauDetails['office_room'] ?? ''));
                    $jobDescription  = trim((string) sanitize_string($leauDetails['job_description'] ?? ''));
                    $leauErrors      = [];
                    if ($collegeBuilding === '') {
                        $leauErrors['leau.college_building'] = ['College / Building is required.'];
                    }
                    if ($officeRoom === '') {
                        $leauErrors['leau.office_room'] = ['Office / Room is required.'];
                    }
                    if (mb_strlen($jobDescription) < 10) {
                        $leauErrors['leau.job_description'] = ['Job description must be at least 10 characters.'];
                    } elseif (mb_strlen($jobDescription) > 5000) {
                        $leauErrors['leau.job_description'] = ['Job description must not exceed 5000 characters.'];
                    }
                    if (!empty($leauErrors)) {
                        $db->transRollback();
                        return $this->errorResponse(
                            'LEAU request details are incomplete or invalid.',
                            $leauErrors,
                            ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                        );
                    }

                    $serviceString = $this->formatServicesList($servicesList);
                    if (empty($serviceString)) {
                        $serviceString = 'Landscaping';
                    }

                    $ticketId = $this->ticketModel->generateTicketId('LEAU', self::UNIT_MAP['LEAU'], 0);

                    $this->ticketModel->insert([
                        'id'          => $ticketId,
                        'user_id'     => $userId,
                        'unit_id'     => self::UNIT_MAP['LEAU'],
                        'title'       => sanitize_string($leauDetails['ticket_title'] ?? $serviceString),
                        'service_type'=> $serviceString,
                        'description' => $jobDescription,
                        'status'      => 'pending',
                        'status_label'=> 'Pending Approval',
                        'is_emergency'=> 0,
                        'current_step'=> 2,
                        'location'    => $collegeBuilding,
                        'office_room' => $officeRoom,
                        'is_archived' => 0,
                        'submitted_at'=> date('Y-m-d H:i:s'),
                        'updated_at'  => date('Y-m-d H:i:s'),
                    ]);

                    $leauModel->insert([
                        'ticket_id'       => $ticketId,
                        'college_building'=> $collegeBuilding,
                        'office_room'     => $officeRoom,
                        'source_of_fund'  => sanitize_string($leauDetails['source_of_fund'] ?? ''),
                    ]);

                    $pendingAuditLogs[] = [
                        'ticket_id' => $ticketId,
                        'user_id'   => $userId,
                        'action'    => 'Ticket Submitted',
                        'details'   => "LEAU service request: {$serviceString}",
                    ];
                    $createdTickets[] = $ticketId;
                }
            }

            // --- 2b. Borrowing Intake (FGMU: Tools & Equipment / LEAU: Plants) ---
            $borrowingQueues = [];

            if (!empty($body['fgmuBorrowing']['services'])) {
                $borrowingQueues[] = [
                    'unit_key' => 'FGMU',
                    'unit_id'  => self::UNIT_MAP['FGMU'],
                    'details'  => sanitize_array($body['fgmuBorrowing']['details'] ?? []),
                    'services' => $body['fgmuBorrowing']['services'],
                ];
            }

            if (!empty($body['leauBorrowing']['services'])) {
                $leauServicesRaw  = $body['leauBorrowing']['services'];
                $borrowingDetails = sanitize_array($body['leauBorrowing']['details'] ?? []);

                // Categorize services: tools/equipment to FGMU, plants to LEAU
                $fgmuSrvs = [];
                $leauSrvs = [];
                foreach ($leauServicesRaw as $srv) {
                    $sName = sanitize_string(is_array($srv) ? ($srv['service'] ?? '') : (string)$srv);
                    if (stripos($sName, 'tool') !== false || stripos($sName, 'equipment') !== false) {
                        $fgmuSrvs[] = is_array($srv) ? $srv : ['service' => $sName];
                    } else {
                        $leauSrvs[] = is_array($srv) ? $srv : ['service' => $sName];
                    }
                }

                // If fgmu services were passed inside leauBorrowing and not already queued in fgmuBorrowing:
                if (!empty($fgmuSrvs) && empty($body['fgmuBorrowing']['services'])) {
                    $borrowingQueues[] = [
                        'unit_key' => 'FGMU',
                        'unit_id'  => self::UNIT_MAP['FGMU'],
                        'details'  => $borrowingDetails,
                        'services' => $fgmuSrvs,
                    ];
                }

                if (!empty($leauSrvs)) {
                    $borrowingQueues[] = [
                        'unit_key' => 'LEAU',
                        'unit_id'  => self::UNIT_MAP['LEAU'],
                        'details'  => $borrowingDetails,
                        'services' => $leauSrvs,
                    ];
                }
            }

            if (!empty($borrowingQueues)) {
                $borrowingModel = new \App\Models\BorrowingRequestModel();
                $userModel      = new \App\Models\UserModel();
                $user           = $userModel->find($userId);

                foreach ($borrowingQueues as $borrowQueue) {
                    $unitKey          = $borrowQueue['unit_key'];
                    $unitIdVal        = $borrowQueue['unit_id'];
                    $borrowingDetails = $borrowQueue['details'];

                    $servicesList = array_map(function($srv) {
                        return sanitize_string($srv['service'] ?? '');
                    }, $borrowQueue['services']);
                    $servicesList = array_filter($servicesList);

                    if (empty($servicesList)) {
                        continue;
                    }

                    $serviceString = $this->formatServicesList($servicesList);
                    if (empty($serviceString)) {
                        $serviceString = "{$unitKey} Borrowing Request";
                    }

                    $ticketId = $this->ticketModel->generateTicketId($unitKey, $unitIdVal, 0);

                    // Upfront validation: rejecting here (before the ticket
                    // row is created) prevents orphan tickets with no
                    // borrowing record when required details are missing.
                    $userRole = strtolower($user['role'] ?? '');
                    $defaultIdNumber = $user['student_id_number'] ?? $user['employee_id'] ?? null;
                    if (empty($defaultIdNumber)) {
                        $defaultIdNumber = ($userRole === 'admin')
                            ? (($user['unit_code'] ?? 'ADMIN') . '-OFFICER')
                            : ('BSU-' . substr((string)$userId, 0, 8));
                    }
                    $defaultContact = $user['contact_number'] ?? $user['phone'] ?? 'N/A';

                    $borrowerName      = sanitize_string($borrowingDetails['borrower_name'] ?? trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')));
                    if ($borrowerName === '') {
                        $borrowerName = sanitize_string($user['username'] ?? ($user['email'] ?? 'University Personnel'));
                    }
                    $borrowerIdNumber  = sanitize_string($borrowingDetails['borrower_id_number'] ?? $defaultIdNumber);
                    if ($borrowerIdNumber === '') {
                        $borrowerIdNumber = 'BSU-' . substr((string)$userId, 0, 8);
                    }
                    $borrowerEmail     = sanitize_string($borrowingDetails['borrower_email'] ?? ($user['email'] ?? 'requestor@gso.local'));
                    if ($borrowerEmail === '') {
                        $borrowerEmail = 'requestor@gso.local';
                    }
                    $borrowerContact   = sanitize_string($borrowingDetails['borrower_contact'] ?? $defaultContact);
                    if ($borrowerContact === '') {
                        $borrowerContact = 'N/A';
                    }
                    $borrowItemName    = sanitize_string($borrowingDetails['item_name'] ?? '');
                    $borrowPurpose     = sanitize_string($borrowingDetails['purpose_project'] ?? '');
                    $borrowDateNeeded  = sanitize_string($borrowingDetails['date_needed'] ?? '');
                    $borrowReturnDate  = sanitize_string($borrowingDetails['expected_return_date'] ?? '');
                    $borrowTermsAgreed = !empty($borrowingDetails['terms_agreed']);

                    $borrowErrors = [];
                    if ($borrowItemName === '')    { $borrowErrors['item_name'] = ['Item name is required.']; }
                    if ($borrowPurpose === '')    { $borrowErrors['purpose_project'] = ['Purpose / Event or Project Name is required.']; }
                    if ($borrowDateNeeded === '') {
                        $borrowErrors['date_needed'] = ['Pickup date is required.'];
                    } else {
                        $parsedPickup = \DateTime::createFromFormat('Y-m-d', $borrowDateNeeded);
                        if ($parsedPickup === false || $parsedPickup->format('Y-m-d') !== $borrowDateNeeded) {
                            $borrowErrors['date_needed'] = ['Pickup date must be a valid YYYY-MM-DD date.'];
                        }
                    }
                    if ($borrowReturnDate === '') {
                        $borrowErrors['expected_return_date'] = ['Return date is required.'];
                    } else {
                        $parsedReturn = \DateTime::createFromFormat('Y-m-d', $borrowReturnDate);
                        if ($parsedReturn === false || $parsedReturn->format('Y-m-d') !== $borrowReturnDate) {
                            $borrowErrors['expected_return_date'] = ['Return date must be a valid YYYY-MM-DD date.'];
                        } elseif (empty($borrowErrors['date_needed']) && $borrowReturnDate < $borrowDateNeeded) {
                            $borrowErrors['expected_return_date'] = ['Return date must be on or after the pickup date.'];
                        }
                    }
                    if (!$borrowTermsAgreed)      { $borrowErrors['terms_agreed'] = ['You must agree to the terms and conditions.']; }
                    if ($borrowerName === '')     { $borrowErrors['borrower_name'] = ['Borrower name is required.']; }
                    if ($borrowerIdNumber === '') { $borrowErrors['borrower_id_number'] = ['Borrower ID number is required.']; }
                    if ($borrowerEmail === '')    { $borrowErrors['borrower_email'] = ['Borrower email is required.']; }
                    if ($borrowerContact === '')  { $borrowErrors['borrower_contact'] = ['Borrower contact number is required.']; }
                    if (!empty($borrowErrors)) {
                        // Reject the whole intake explicitly (rollback any
                        // tickets already staged by other unit branches) so
                        // no partial/orphan records are ever committed.
                        $db->transRollback();
                        return $this->errorResponse(
                            'Borrowing request details are incomplete.',
                            $borrowErrors,
                            ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                        );
                    }

                    $this->ticketModel->insert([
                        'id'          => $ticketId,
                        'user_id'     => $userId,
                        'unit_id'     => $unitIdVal,
                        'title'       => sanitize_string($serviceString),
                        'service_type'=> $serviceString,
                        'description' => sanitize_string($borrowingDetails['purpose_project'] ?? "{$unitKey} Borrowing request."),
                        'status'      => 'pending',
                        'status_label'=> 'Pending Approval',
                        'is_emergency'=> 0,
                        'current_step'=> 1,
                        'location'    => sanitize_string($borrowingDetails['department_major'] ?? ''),
                        'office_room' => '',
                        'is_archived' => 0,
                        'is_escalated_to_director' => 0,
                        'submitted_at'=> date('Y-m-d H:i:s'),
                        'updated_at'  => date('Y-m-d H:i:s'),
                    ]);

                    // Create borrowing request record
                    $qtyRaw = $borrowingDetails['quantity_needed'] ?? '';
                    $qty = ($qtyRaw === '' || $qtyRaw === null) ? 1 : max(1, (int) $qtyRaw);
                    $borrowingId = $borrowingModel->insert([
                        'ticket_id'              => $ticketId,
                        'borrower_name'          => $borrowerName,
                        'borrower_id_number'     => $borrowerIdNumber,
                        'borrower_type'          => sanitize_string($borrowingDetails['borrower_type'] ?? 'staff'),
                        'department_major'       => sanitize_string($borrowingDetails['department_major'] ?? ($user['college'] ?? '')),
                        'borrower_email'         => $borrowerEmail,
                        'borrower_contact'       => $borrowerContact,
                        'item_name_requested'    => $borrowItemName,
                        'item_model_requested'   => null,
                        'quantity_needed'        => $qty,
                        'purpose_project'        => $borrowPurpose,
                        'date_needed'            => $borrowDateNeeded,
                        'expected_return_date'   => $borrowReturnDate,
                        'terms_agreed'           => $borrowTermsAgreed ? 1 : 0,
                        'terms_agreed_at'        => $borrowTermsAgreed ? date('Y-m-d H:i:s') : null,
                        'status'                 => 'pending_director',
                    ]);
                    if (!$borrowingId) {
                        // Never commit a ticket without its borrowing record.
                        $db->transRollback();
                        $bErrors = $borrowingModel->errors();
                        $bMsg = !empty($bErrors) ? implode('; ', array_map(fn($v) => is_array($v) ? implode(', ', $v) : $v, $bErrors)) : 'Borrowing request could not be saved to database.';
                        return $this->errorResponse(
                            'Borrowing request validation failed: ' . $bMsg,
                            $bErrors ?: ['borrowing' => 'Database insert failed'],
                            ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                        );
                    }

                    $pendingAuditLogs[] = [
                        'ticket_id' => $ticketId,
                        'user_id'   => $userId,
                        'action'    => 'Ticket Submitted',
                        'details'   => "{$unitKey} borrowing request: {$serviceString}",
                    ];
                    $createdTickets[] = $ticketId;
                }
            }

            // --- 3. SSU Incident Report ---
            if (!empty($body['ssu']['incidentReport'])) {
                $inc         = sanitize_array($body['ssu']['incidentReport']);
                $ticketId    = $this->ticketModel->generateTicketId('SSU', self::UNIT_MAP['SSU']);
                $ssuTicketId = $ticketId;
                $typeStr     = is_array($inc['incidents'] ?? null) ? implode(', ', $inc['incidents']) : ($inc['otherIncident'] ?? 'Incident');

                $this->ticketModel->insert([
                    'id'                    => $ticketId,
                    'user_id'               => $userId,
                    'unit_id'               => self::UNIT_MAP['SSU'],
                    'title'                 => 'Incident Report',
                    'service_type'          => 'Incident Report',
                    'description'           => sanitize_string($inc['how'] ?? 'Incident reported to campus security.'),
                    'status'                => 'pending',
                    'status_label'          => 'Pending Review',
                    'is_emergency'          => 0,
                    'current_step'          => 2,
                    'is_under_investigation'=> 0,
                    'location'              => sanitize_string($inc['where'] ?? ''),
                    'is_archived'           => 0,
                    'submitted_at'          => date('Y-m-d H:i:s'),
                    'updated_at'            => date('Y-m-d H:i:s'),
                ]);

                (new SsuIncidentDetailModel())->insert([
                    'ticket_id'        => $ticketId,
                    'other_incident'   => sanitize_string($inc['otherIncident'] ?? ''),
                    'other_information'=> sanitize_string($inc['otherInformation'] ?? ''),
                    'follow_up'        => (bool) ($inc['followUp'] ?? false),
                    'who_involved'     => sanitize_string($inc['who'] ?? ''),
                    'where_occurred'   => sanitize_string($inc['where'] ?? ''),
                    'when_occurred'    => sanitize_string($inc['when'] ?? ''),
                    'how_narrative'    => sanitize_string($inc['how'] ?? ''),
                    'reporter_name'    => sanitize_string($inc['reportedBy']['printedName'] ?? ''),
                    'reporter_signature'=> $inc['reportedBy']['signature'] ?? null,
                ]);

                // Bridge table inserts for incident types, issues, and roles (3NF normalization)
                if (!empty($inc['incidents']) && is_array($inc['incidents'])) {
                    foreach ($inc['incidents'] as $type) {
                        $cleanType = sanitize_string($type);
                        $db->query("INSERT IGNORE INTO ssu_incident_types (type_name) VALUES (?)", [$cleanType]);
                        $row = $db->query("SELECT id FROM ssu_incident_types WHERE type_name = ?", [$cleanType])->getRowArray();
                        if ($row) {
                            $db->query("INSERT IGNORE INTO ssu_incident_type_items (ticket_id, incident_type_id) VALUES (?, ?)", [$ticketId, $row['id']]);
                        }
                    }
                }

                if (!empty($inc['information']) && is_array($inc['information'])) {
                    foreach ($inc['information'] as $info) {
                        $cleanInfo = sanitize_string($info);
                        $db->query("INSERT IGNORE INTO ssu_incident_issues (issue_name) VALUES (?)", [$cleanInfo]);
                        $row = $db->query("SELECT id FROM ssu_incident_issues WHERE issue_name = ?", [$cleanInfo])->getRowArray();
                        if ($row) {
                            $db->query("INSERT IGNORE INTO ssu_incident_issue_items (ticket_id, issue_id) VALUES (?, ?)", [$ticketId, $row['id']]);
                        }
                    }
                }

                $roles = $inc['reportedBy']['roles'] ?? [];
                if (!empty($roles) && is_array($roles)) {
                    foreach ($roles as $role) {
                        $cleanRole = sanitize_string($role);
                        $db->query("INSERT IGNORE INTO ssu_incident_roles (role_name) VALUES (?)", [$cleanRole]);
                        $row = $db->query("SELECT id FROM ssu_incident_roles WHERE role_name = ?", [$cleanRole])->getRowArray();
                        if ($row) {
                            $db->query("INSERT IGNORE INTO ssu_incident_role_items (ticket_id, role_id) VALUES (?, ?)", [$ticketId, $row['id']]);
                        }
                    }
                }

                $pendingAuditLogs[] = [
                    'ticket_id' => $ticketId,
                    'user_id'   => $userId,
                    'action'    => 'Ticket Submitted',
                    'details'   => "SSU Incident Report: {$typeStr}",
                ];
                $createdTickets[] = $ticketId;
            }



        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', '[TicketController::submitIntake] DB Error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());

            return $this->errorResponse(
                'Unable to submit request due to an internal error. Please try again later.',
                [],
                ResponseInterface::HTTP_INTERNAL_SERVER_ERROR
            );
        }

        $dbErr = $db->error();
        $dbLastQuery = (string) $db->getLastQuery();

        $db->transComplete();

        if ($db->transStatus() === false) {
            log_message('error', '[TicketController::submitIntake] Transaction failed. DB Error: ' . json_encode($dbErr) . ' | Last Query: ' . $dbLastQuery);

            return $this->errorResponse(
                'Unable to submit request. Please try again later.',
                [],
                ResponseInterface::HTTP_INTERNAL_SERVER_ERROR
            );
        }

        // --- Post-Commit: Audit Trail Logging (Never rolls back committed tickets) ---
        foreach ($pendingAuditLogs as $logItem) {
            $this->logModel->logAction(
                $logItem['ticket_id'],
                $logItem['user_id'],
                $logItem['action'],
                $logItem['details']
            );
        }

        // --- Notify Admins (In-App) & Gather Ticket Summaries ---
        $ticketSummaryList = [];
        $emailService      = new ResendEmailService();

        try {
            foreach ($createdTickets as $tId) {
                $t = $this->ticketModel->find($tId);
                if ($t) {
                    // Collect for requestor email summary
                    $unitRow = $db->query("SELECT name, code FROM units WHERE id = ?", [$t['unit_id']])->getRowArray();
                    $ticketSummaryList[] = [
                        'id'           => $tId,
                        'service_type' => $t['service_type'],
                        'unit_name'    => $unitRow['name'] ?? ($unitRow['code'] ?? 'GSO Unit'),
                        'title'        => $t['title'],
                    ];

                    // Role-Based Notification Policy (Approval Process Overhaul):
                    // Route newly submitted tickets directly to the concerned Unit Head's dashboard
                    // for their direct review and approval, or escalation to Director if heavy/important.
                    $unitAdmins = $db->query(
                        "SELECT id, email, first_name, last_name FROM users WHERE role IN ('admin', 'staff') AND unit_id = ? AND status = 'Active'",
                        [(int) $t['unit_id']]
                    )->getResultArray();
                    $unitNameStr = $ticketSummaryList[count($ticketSummaryList) - 1]['unit_name'] ?? 'GSO Unit';
                    foreach ($unitAdmins as $uAdmin) {
                        $this->notificationModel->createNotification(
                            $uAdmin['id'],
                            'info',
                            "New Request Awaiting Review",
                            "Ticket #{$tId} for {$t['service_type']} ({$unitNameStr}) has been routed to your unit for review and approval."
                        );
                    }
                }
            }

            // --- 1. Email Notification for Requestor (respects updated email + opt-in) ---
            if (!empty($user['email']) && !empty($ticketSummaryList)) {
                $freshUser = $userModel->find($userId);
                $optedIn = !array_key_exists('email_notifications_enabled', (array) $freshUser) || (int) ($freshUser['email_notifications_enabled'] ?? 1) === 1;
                if ($optedIn) {
                    $reqName = trim(($freshUser['first_name'] ?? $user['first_name'] ?? '') . ' ' . ($freshUser['last_name'] ?? $user['last_name'] ?? ''));
                    if (empty($reqName)) {
                        $reqName = 'Campus Member';
                    }
                    $emailToUse = $freshUser['email'] ?? $user['email'];
                    $emailService->sendTicketIntakeConfirmation($emailToUse, $reqName, $ticketSummaryList);
                }
            }

            // --- 2. High-Priority Email Alerts for SSU Administrators (opt-in only) ---
            if ($ssuTicketId && !empty($body['ssu']['incidentReport'])) {
                $ssuEmails = $emailService->getOptedInUnitEmails(self::UNIT_MAP['SSU'], ['admin', 'staff']);
                if (!empty($ssuEmails)) {
                    $emailService->sendSsuIncidentAlertToAdmins($ssuEmails, $body['ssu']['incidentReport'], $ssuTicketId);
                }
            }

            // --- 3. New Request Email to Opted-In Unit Heads (FGMU, LEAU, & SSU Admins) ---
            if (!empty($createdTickets)) {
                foreach ($createdTickets as $tId) {
                    $ticketRow = $this->ticketModel->find($tId);
                    if ($ticketRow && in_array((int)$ticketRow['unit_id'], [1, 2, 3], true)) {
                        // Skip generic email if SSU incident alert was already dispatched for this ticket
                        if ($ssuTicketId && (string)$tId === (string)$ssuTicketId) {
                            continue;
                        }

                        $unitAdmins = $emailService->getOptedInUnitAdmins((int)$ticketRow['unit_id'], ['admin', 'staff']);
                        foreach ($unitAdmins as $uAdmin) {
                            $adminEmail = $uAdmin['email'] ?? '';
                            if (!empty($adminEmail)) {
                                $adminName = $uAdmin['name'] ?? 'Unit Officer';
                                $emailService->sendTicketStatusUpdate(
                                    $adminEmail,
                                    $adminName,
                                    $tId,
                                    'New Request Awaiting Review',
                                    "Ticket #{$tId} ({$ticketRow['service_type']}) has been submitted and is awaiting your review and approval.",
                                    ['Ticket' => '#' . $tId, 'Service' => $ticketRow['service_type']]
                                );
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $notifEx) {
            log_message('error', '[TicketController::submitIntake] Post-creation notification/email error: ' . $notifEx->getMessage());
        }

        return $this->successResponse(
            count($createdTickets) . ' ticket(s) submitted successfully.',
            ['ticket_ids' => $createdTickets],
            ResponseInterface::HTTP_CREATED
        );
    }

    // -------------------------------------------------------------------------
    // Scheduled Projects (FGMU & LEAU Announcements)
    // -------------------------------------------------------------------------

    public function createProject(): ResponseInterface
    {
        $userId = $this->currentUserId();
        $role   = $this->currentUserRole();
        // Only allow admins or superadmins to create project announcements
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            return $this->errorResponse('Unauthorized to create project announcements. Only Unit Admins may post projects.', [], ResponseInterface::HTTP_FORBIDDEN);
        }

        $body = $this->request->getJSON(true) ?? [];
        $unitCode = strtoupper(sanitize_string($body['unit'] ?? ''));
        $unitId = self::UNIT_MAP[$unitCode] ?? null;

        if (!$unitId || !in_array($unitCode, ['FGMU', 'LEAU'])) {
            return $this->errorResponse('Projects can only be created for FGMU or LEAU.');
        }

        if ($forbidden = $this->assertUnitAccess($unitId)) {
            return $forbidden;
        }

        $title = sanitize_string($body['title'] ?? '');
        $description = sanitize_string($body['description'] ?? '');
        $location = sanitize_string($body['location'] ?? '');
        $duration = sanitize_string($body['duration'] ?? ''); // Duration e.g. "5 Working Days" or "5"
        $targetDate = sanitize_string($body['target_date'] ?? null);
        $targetDate = empty($targetDate) ? null : $targetDate;
        $remarks = sanitize_string($body['remarks'] ?? '');

        if (empty($title)) {
            return $this->errorResponse('Project title is required.');
        }

        $db = Database::connect();
        $db->transStart();

        try {
            // Generate dedicated Project ID with -PRJ- prefix (does not consume ticket -TIC- sequence)
            $projectId = $this->ticketModel->generateProjectId($unitCode, $unitId);

            $this->ticketModel->insert([
                'id'                      => $projectId,
                'user_id'                 => $userId, // The admin who created it
                'unit_id'                 => $unitId,
                'service_type'            => 'Office Project',
                'description'             => !empty($description) ? $description : $title,
                'status'                  => 'approved', // Auto-approve
                'status_label'            => 'Approved',
                'current_step'            => 2,
                'location'                => $location,
                'is_project'              => 1,
                'project_title'           => $title,
                'project_target_duration' => $duration,
                'project_target_date'     => $targetDate,
                'project_manpower'        => null,
                'project_remarks'         => $remarks,
                'submitted_at'            => date('Y-m-d H:i:s'),
                'reviewed_at'             => date('Y-m-d H:i:s'),
                'reviewed_by'             => $userId,
                'updated_at'              => date('Y-m-d H:i:s'),
            ]);

            // Also create the corresponding detail record
            if ($unitCode === 'FGMU') {
                (new FgmuTicketDetailModel())->insert([
                    'ticket_id'        => $projectId,
                    'college_building' => $location,
                    'office_room'      => '',
                ]);
            } else if ($unitCode === 'LEAU') {
                (new LeauTicketDetailModel())->insert([
                    'ticket_id'        => $projectId,
                    'college_building' => $location,
                    'office_room'      => '',
                ]);
            }

            $this->logModel->logAction($projectId, $userId, 'Project Created', "Scheduled project announcement created.");

        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', '[TicketController::createProject] ' . $e->getMessage());
            return $this->errorResponse('Failed to create project.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Transaction failed.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        try {
            cache()->delete('public_projects_active_1_100');
            cache()->delete('public_projects_archived_1_100');
        } catch (\Throwable $e) {
            // non-fatal
        }

        return $this->successResponse('Project announcement created successfully.', ['ticket_id' => $projectId, 'id' => $projectId], ResponseInterface::HTTP_CREATED);
    }

    public function getProjects(): ResponseInterface
    {
        $page    = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = max(1, min(200, (int) ($this->request->getGet('per_page') ?? 100)));
        $offset  = ($page - 1) * $perPage;
        $cacheKey = "public_projects_active_{$page}_{$perPage}";

        try {
            $cached = cache()->get($cacheKey);
            if (is_array($cached) && isset($cached['projects'])) {
                return $this->successResponse('Active projects retrieved.', $cached);
            }
        } catch (\Throwable $e) {
            // fall through
        }

        $total = (int) $this->ticketModel->where('is_project', 1)
            ->whereIn('status', ['pending', 'approved', 'processing'])
            ->countAllResults();

        $tickets = $this->ticketModel->where('is_project', 1)
            ->whereIn('status', ['pending', 'approved', 'processing'])
            ->orderBy('submitted_at', 'DESC')
            ->findAll($perPage, $offset);

        $tickets = $this->enrichTickets($tickets);
        $payload = [
            'projects'    => $tickets,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ];

        try {
            cache()->save($cacheKey, $payload, 60);
        } catch (\Throwable $e) {
            // non-fatal
        }

        return $this->successResponse('Active projects retrieved.', $payload);
    }

    public function getProjectArchives(): ResponseInterface
    {
        $page    = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = max(1, min(200, (int) ($this->request->getGet('per_page') ?? 100)));
        $offset  = ($page - 1) * $perPage;
        $cacheKey = "public_projects_archived_{$page}_{$perPage}";

        try {
            $cached = cache()->get($cacheKey);
            if (is_array($cached) && isset($cached['projects'])) {
                return $this->successResponse('Archived projects retrieved.', $cached);
            }
        } catch (\Throwable $e) {
            // fall through
        }

        $total = (int) $this->ticketModel->where('is_project', 1)
            ->whereIn('status', ['resolved', 'closed', 'completed'])
            ->countAllResults();

        $tickets = $this->ticketModel->where('is_project', 1)
            ->whereIn('status', ['resolved', 'closed', 'completed'])
            ->orderBy('completed_at', 'DESC')
            ->findAll($perPage, $offset);

        $tickets = $this->enrichTickets($tickets);
        $payload = [
            'projects'    => $tickets,
            'total'       => $total,
            'page'        => $page,
            'per_page'    => $perPage,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ];

        try {
            cache()->save($cacheKey, $payload, 60);
        } catch (\Throwable $e) {
            // non-fatal
        }

        return $this->successResponse('Archived projects retrieved.', $payload);
    }

    public function updateProject(string $ticketId): ResponseInterface
    {
        $userId = $this->currentUserId();
        $role   = $this->currentUserRole();
        // Only allow admins or superadmins to update project announcements
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            return $this->errorResponse('Unauthorized to update project announcements. Only Unit Admins may manage projects.', [], ResponseInterface::HTTP_FORBIDDEN);
        }

        $ticket = $this->ticketModel->find($ticketId);
        if (!$ticket || !(bool)$ticket['is_project']) {
            return $this->notFoundResponse('Project');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        $body = $this->request->getJSON(true) ?? [];
        
        $updateData = ['updated_at' => date('Y-m-d H:i:s')];
        if (array_key_exists('actual_start', $body)) {
            $val = sanitize_string($body['actual_start'] ?? null);
            $updateData['project_actual_start'] = empty($val) ? null : $val;
        }
        if (array_key_exists('actual_completion', $body)) {
            $val = sanitize_string($body['actual_completion'] ?? null);
            $updateData['project_actual_completion'] = empty($val) ? null : $val;
        }
        if (array_key_exists('actual_working_days', $body)) {
            $updateData['project_working_days'] = !empty($body['actual_working_days']) ? (int) $body['actual_working_days'] : null;
        }
        if (array_key_exists('remarks', $body)) {
            $updateData['project_remarks'] = sanitize_string($body['remarks'] ?? '');
        }

        $this->ticketModel->update($ticketId, $updateData);
        $this->logModel->logAction($ticketId, $userId, 'Project Updated', "Project details were updated.");

        try {
            cache()->delete('public_projects_active_1_100');
            cache()->delete('public_projects_archived_1_100');
        } catch (\Throwable $e) {
            // non-fatal
        }

        return $this->successResponse('Project updated successfully.', ['ticket_id' => $ticketId]);
    }

}
