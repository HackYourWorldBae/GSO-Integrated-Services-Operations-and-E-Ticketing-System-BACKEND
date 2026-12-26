<?php

namespace App\Controllers\API;

use App\Controllers\BaseController;
use App\Models\TicketModel;
use App\Models\TicketLogModel;
use App\Models\TicketRequiredMaterialModel;
use App\Models\NotificationModel;
use App\Models\UserModel;
use App\Models\BorrowingRequestModel;
use App\Libraries\ResendEmailService;
use App\Libraries\BorrowingWorkflow;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;

/**
 * TicketActionController - Handles administrative ticket lifecycle actions and state transitions.
 *
 * Scopes:
 * - PATCH /api/v1/tickets/{id}/approve
 * - PATCH /api/v1/tickets/{id}/delay-approval
 * - PATCH /api/v1/tickets/{id}/resume-approval
 * - POST|PUT /api/v1/tickets/{id}/required-materials
 * - PATCH /api/v1/tickets/{id}/confirm-materials
 * - PATCH /api/v1/tickets/{id}/decline
 * - PATCH /api/v1/tickets/{id}/complete
 * - POST  /api/v1/tickets/{id}/materials
 * - PATCH /api/v1/tickets/{id}/extend
 * - PATCH /api/v1/tickets/{id}/investigate
 * - PATCH /api/v1/tickets/{id}/uninvestigate
 * - PATCH /api/v1/tickets/{id}/notation
 * - PATCH /api/v1/tickets/{id}/resolve
 * - POST/PATCH /api/v1/tickets/{id}/verify-close
 */
class TicketActionController extends BaseController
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

    /**
     * Helper to send an email status notification to the ticket requestor.
     */
    private function notifyRequestorByEmail(string $userId, string $ticketId, string $statusLabel, string $message, array $extra = []): void
    {
        try {
            $userModel = new UserModel();
            $user = $userModel->find($userId);
            if ($user && !empty($user['email'])) {
                // Respect per-requestor opt-in (wired to registered/updated email)
                if (array_key_exists('email_notifications_enabled', $user) && (int) $user['email_notifications_enabled'] === 0) {
                    log_message('info', "[TicketActionController::notifyRequestorByEmail] Skipped — requestor opted out ({$userId})");
                    return;
                }
                $reqName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
                if (empty($reqName)) {
                    $reqName = 'Campus Member';
                }
                $emailService = new ResendEmailService();
                $emailService->sendTicketStatusUpdate($user['email'], $reqName, $ticketId, $statusLabel, $message, $extra);
            }
        } catch (\Throwable $e) {
            log_message('error', '[TicketActionController::notifyRequestorByEmail] ' . $e->getMessage());
        }
    }

    /**
     * Helper to send email status notification to all active, opted-in administrators/staff of a unit.
     */
    private function notifyUnitAdminsByEmail(int $unitId, string $ticketId, string $statusLabel, string $message, array $extra = []): void
    {
        try {
            $emailService = new ResendEmailService();
            $unitAdmins   = $emailService->getOptedInUnitAdmins($unitId, ['admin', 'staff']);

            if (empty($unitAdmins)) {
                return;
            }

            foreach ($unitAdmins as $admin) {
                $adminEmail = $admin['email'] ?? '';
                if (!empty($adminEmail)) {
                    $emailService->sendTicketStatusUpdate(
                        $adminEmail,
                        $admin['name'] ?? 'Unit Officer',
                        $ticketId,
                        $statusLabel,
                        $message,
                        $extra
                    );
                }
            }
        } catch (\Throwable $e) {
            log_message('error', '[TicketActionController::notifyUnitAdminsByEmail] ' . $e->getMessage());
        }
    }

    // -------------------------------------------------------------------------
    // Ticket Status Transitions
    // -------------------------------------------------------------------------

    /**
     * Admin or Director approves a ticket (pending -> approved, step 1 -> 2).
     * Unit Heads can approve routine requests directly.
     * Directors can approve escalated or campus-wide requests.
     */
    public function approve(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        if ($ticket['status'] !== 'pending') {
            return $this->errorResponse("Only pending tickets can be approved. Current status: {$ticket['status']}.");
        }

        $unitId = (int) $ticket['unit_id'];
        $currentStep = 3;
        $newStatus   = 'approved';
        $userRole    = $this->currentUserRole();
        $userId      = $this->currentUserId();

        $isExecutive = in_array($userRole, ['director', 'superadmin'], true);
        $wasEscalated = !empty($ticket['is_escalated_to_director']);

        // FGMU requests require Director approval; FGMU Admin reviews and requests Director approval.
        // LEAU Unit Head can still approve routine requests directly.
        if ($unitId === 1 && !$isExecutive) {
            return $this->errorResponse(
                'FGMU requests require Director approval. Please request Director approval.',
                [],
                ResponseInterface::HTTP_FORBIDDEN
            );
        }

        $isBorrowing = BorrowingWorkflow::isBorrowingTicket($ticket);

        // For non-borrowing LEAU job requests, direct approval by Unit Head requires either
        // an ocular inspection result or a materials needed checklist.
        if (!$isBorrowing && !$isExecutive && $unitId === 2) {
            $hasNotation = !empty($ticket['staff_notation']) && (
                str_contains(strtolower($ticket['staff_notation']), 'ocular inspection') ||
                str_contains(strtolower($ticket['staff_notation']), '[ocular inspection') ||
                str_contains(strtolower($ticket['staff_notation']), 'ocular assessment')
            );
            $hasMaterials = (!empty($ticket['required_materials_status']) && $ticket['required_materials_status'] !== 'none');
            if (!$hasMaterials) {
                $dbCheck = Database::connect();
                if ($dbCheck->tableExists('ticket_required_materials')) {
                    $hasMaterials = ($dbCheck->table('ticket_required_materials')->where('ticket_id', $ticketId)->countAllResults() > 0);
                }
            }
            if (!$hasNotation && !$hasMaterials) {
                return $this->errorResponse(
                    'An ocular inspection result or materials needed checklist is required before direct approval.',
                    [],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }
        }

        $destUnitId = (int) $ticket['unit_id'];
        $unitCode = ($destUnitId === 1) ? 'FGMU' : 'LEAU';
        $approverTitle = $isExecutive ? 'Director' : "{$unitCode} Unit Head";

        if ($isBorrowing) {
            $statusLabel = 'Approved - Awaiting Inventory Assignment';
            $logMessage  = "Borrowing request approved by {$approverTitle} — awaiting inventory assignment.";
        } else {
            $statusLabel = 'Queued for Dispatch';
            $logMessage  = $wasEscalated
                ? "Escalated ticket approved by {$approverTitle} — queued for dispatch."
                : "Ticket approved by {$approverTitle} — queued for dispatch.";
        }
        // SSU Incident Reports are handled by /investigate, /notation, and /resolve endpoints.

        $body = $this->request->getJSON(true) ?? [];
        $isEmergency = isset($body['is_emergency']) ? (!empty($body['is_emergency']) ? 1 : 0) : null;

        $updateData = [
            'status'                   => $newStatus,
            'status_label'             => $statusLabel,
            'is_approval_delayed'      => 0,
            'approval_delay_reason'    => null,
            'is_escalated_to_director' => 0,
            'current_step'             => $currentStep,
            'reviewed_at'              => date('Y-m-d H:i:s'),
            'reviewed_by'              => $userId,
            'updated_at'               => date('Y-m-d H:i:s'),
        ];

        // Borrowing requests cannot and should not be marked as emergency
        if ($isBorrowing) {
            $isEmergency = 0;
            $updateData['is_emergency'] = 0;
        } elseif ($isEmergency !== null) {
            $updateData['is_emergency'] = $isEmergency;
            if ($isEmergency === 1) {
                $logMessage = "Ticket approved as EMERGENCY PRIORITY by {$approverTitle} — queued for immediate dispatch.";
            }
        }

        $db = Database::connect();
        $db->transStart();

        $this->ticketModel->update($ticketId, $updateData);

        // Borrowing sync: borrowing tickets move from pending_director -> approved_director
        // so they appear in the unit Admin approved queue ready for inventory assignment.
        if ($isBorrowing) {
            $syncOk = (new BorrowingRequestModel())
                ->where('ticket_id', $ticketId)
                ->where('status', 'pending_director')
                ->set(['status' => 'approved_director', 'updated_at' => date('Y-m-d H:i:s')])
                ->update();
            if ($syncOk === false) {
                $db->transRollback();
                return $this->errorResponse('Failed to sync borrowing approval status.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }
            $logMessage .= " Borrowing {$approverTitle} approval synced.";
        }

        $this->logModel->logAction($ticketId, $userId, 'Status Changed', $logMessage);

        $notifTitle = ($isEmergency === 1) ? "Ticket Approved (Emergency Priority)" : "Ticket Approved";
        $notifBody  = ($isEmergency === 1)
            ? "Your request for {$ticket['service_type']} (#{$ticketId}) has been approved as an EMERGENCY request by the {$approverTitle}."
            : ($isBorrowing
                ? "Your borrowing request for {$ticket['service_type']} (#{$ticketId}) has been approved by the {$approverTitle}. {$unitCode} Admin will assign inventory."
                : "Your request for {$ticket['service_type']} (#{$ticketId}) has been approved by the {$approverTitle}.");

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'success',
            $notifTitle,
            $notifBody
        );

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to approve ticket.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            ($isEmergency === 1 ? 'Approved (Emergency Priority)' : 'Approved'),
            $notifBody
        );

        // If approved by Director, notify destination Unit Admins that the ticket is ready for dispatch
        if ($isExecutive) {
            $dbConn = Database::connect();
            $unitAdmins = $dbConn->query(
                "SELECT id FROM users WHERE role IN ('admin', 'staff') AND unit_id = ? AND status = 'Active'",
                [$unitId]
            )->getResultArray();

            $adminNotifTitle = ($isEmergency === 1)
                ? "New Emergency Ticket Approved"
                : ($wasEscalated ? "Escalated Ticket Approved by Director" : "New Ticket Approved");

            $adminNotifBody = ($isEmergency === 1)
                ? "Ticket #{$ticketId} ({$ticket['service_type']}) has been approved as EMERGENCY PRIORITY by the Director and requires immediate dispatch."
                : ($isBorrowing
                    ? "Borrowing ticket #{$ticketId} ({$ticket['service_type']}) has been approved by the Director and is awaiting inventory assignment."
                    : ($wasEscalated
                        ? "The escalated ticket #{$ticketId} ({$ticket['service_type']}) has been approved by the Director and is now queued for dispatch."
                        : "Ticket #{$ticketId} ({$ticket['service_type']}) has been approved by the Director and is ready for dispatch."));

            foreach ($unitAdmins as $uAdmin) {
                $this->notificationModel->createNotification(
                    $uAdmin['id'],
                    'info',
                    $adminNotifTitle,
                    $adminNotifBody
                );
            }

            // Dispatch email alert to opted-in unit administrators
            $this->notifyUnitAdminsByEmail(
                $unitId,
                $ticketId,
                $adminNotifTitle,
                $adminNotifBody,
                ['Service' => $ticket['service_type'], 'Approved By' => $approverTitle]
            );
        }

        return $this->successResponse('Ticket approved successfully.', [
            'ticket_id'    => $ticketId, 
            'status'       => 'approved',
            'is_emergency' => $isEmergency ?? (int) ($ticket['is_emergency'] ?? 0),
            'approved_by'  => $approverTitle,
        ]);
    }

    /**
     * Unit Head requests Director approval for heavy, high-cost, or important tasks.
     * PATCH /api/v1/tickets/{id}/escalate-to-director
     */
    public function escalateToDirector(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        if ($ticket['status'] !== 'pending') {
            return $this->errorResponse("Only pending tickets can be escalated for Director approval. Current status: {$ticket['status']}.");
        }

        if (!empty($ticket['is_escalated_to_director'])) {
            return $this->errorResponse("Ticket is already escalated to the Director.");
        }

        // For non-borrowing job requests, requesting Director approval requires either
        // an ocular inspection result or a materials needed checklist.
        $isBorrowing = BorrowingWorkflow::isBorrowingTicket($ticket);
        if (!$isBorrowing && ((int) $ticket['unit_id'] === 1 || (int) $ticket['unit_id'] === 2)) {
            $hasNotation = !empty($ticket['staff_notation']) && (
                str_contains(strtolower($ticket['staff_notation']), 'ocular inspection') ||
                str_contains(strtolower($ticket['staff_notation']), '[ocular inspection') ||
                str_contains(strtolower($ticket['staff_notation']), 'ocular assessment')
            );
            $hasMaterials = (!empty($ticket['required_materials_status']) && $ticket['required_materials_status'] !== 'none');
            if (!$hasMaterials) {
                $dbCheck = Database::connect();
                if ($dbCheck->tableExists('ticket_required_materials')) {
                    $hasMaterials = ($dbCheck->table('ticket_required_materials')->where('ticket_id', $ticketId)->countAllResults() > 0);
                }
            }
            if (!$hasNotation && !$hasMaterials) {
                return $this->errorResponse(
                    'An ocular inspection result or materials needed checklist is required before requesting Director approval.',
                    [],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }
        }

        $body = $this->request->getJSON(true) ?? [];
        $reason = sanitize_string($body['reason'] ?? $body['escalation_reason'] ?? '');

        if (empty($reason)) {
            if ((int) $ticket['unit_id'] === 1) {
                $reason = 'Reviewed and recommended for Director approval.';
            } else {
                return $this->errorResponse(
                    'A reason or justification is required for Director approval.',
                    ['reason' => ['Please state why this request requires executive approval (e.g. heavy structural work, budget clearance, major university event).']],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }
        }

        $userId = $this->currentUserId();
        $db = Database::connect();
        $staffRow = $db->query("SELECT first_name, last_name, role FROM users WHERE id = ?", [$userId])->getRowArray();
        $staffName = $staffRow ? trim(($staffRow['first_name'] ?? '') . ' ' . ($staffRow['last_name'] ?? '')) : 'Unit Head';

        $unitRow = $db->query("SELECT name, code FROM units WHERE id = ?", [$ticket['unit_id']])->getRowArray();
        $unitName = $unitRow['name'] ?? ($unitRow['code'] ?? 'GSO Unit');
        $isFgmu = ((int) $ticket['unit_id'] === 1);

        $this->ticketModel->update($ticketId, [
            'is_escalated_to_director' => 1,
            'escalation_reason'        => $reason,
            'escalated_at'             => date('Y-m-d H:i:s'),
            'escalated_by'             => $userId,
            'status_label'             => 'Pending Director Approval',
            'updated_at'               => date('Y-m-d H:i:s'),
        ]);

        $actionTitle = $isFgmu ? 'Requested Director Approval' : 'Escalated to Director';
        $logDesc = $isFgmu
            ? "Reviewed by {$staffName} and submitted for Director approval. Recommendation: {$reason}"
            : "Escalated to Director by {$staffName} for executive approval. Justification: {$reason}";

        $this->logModel->logAction(
            $ticketId,
            $userId,
            $actionTitle,
            $logDesc
        );

        // Notify all active Directors (In-App)
        $directors = $db->query("SELECT id, email, first_name FROM users WHERE role = 'director' AND status = 'Active'")->getResultArray();
        foreach ($directors as $director) {
            $this->notificationModel->createNotification(
                $director['id'],
                'warning',
                "Executive Approval Requested",
                "{$unitName} Head requested your executive approval for Ticket #{$ticketId} ({$ticket['service_type']}). Details: {$reason}"
            );
        }

        // Email alert to opted-in Directors
        try {
            $colExists = $db->fieldExists('email_notifications_enabled', 'users');
            $optInClause = $colExists ? "AND COALESCE(email_notifications_enabled, 1) = 1" : "";
            $optedDirectors = $db->query("SELECT email, first_name FROM users WHERE role = 'director' AND status = 'Active' AND email IS NOT NULL AND email != '' {$optInClause}")->getResultArray();
            $emailService = new ResendEmailService();
            foreach ($optedDirectors as $d) {
                if (!empty($d['email'])) {
                    $emailService->sendTicketStatusUpdate(
                        $d['email'],
                        $d['first_name'] ?? 'Director',
                        $ticketId,
                        'Executive Approval Requested',
                        "Ticket #{$ticketId} ({$ticket['service_type']}) has been submitted by the {$unitName} Head for your review and approval.\n\nDetails: {$reason}",
                        ['Unit' => $unitName, 'Service' => $ticket['service_type'], 'Reason' => $reason]
                    );
                }
            }
        } catch (\Throwable $emErr) {
            log_message('error', '[TicketActionController::escalateToDirector] Director email failed: ' . $emErr->getMessage());
        }

        // Notify Requestor that their request has been endorsed to the Director
        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'info',
            "Ticket Endorsed to Director",
            "Your service request #{$ticketId} ({$ticket['service_type']}) has been reviewed by the {$unitName} Admin and submitted to the Director for executive approval."
        );

        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            'Pending Director Approval',
            "Your service request has been reviewed by the {$unitName} Admin and submitted to the Director for executive approval."
        );

        return $this->successResponse('Ticket successfully submitted to the Director for approval.', [
            'ticket_id'                => $ticketId,
            'is_escalated_to_director' => 1,
            'status_label'             => 'Pending Director Approval',
            'escalation_reason'        => $reason,
        ]);
    }

    /**
     * Recall or return an escalated ticket back to the Unit Head for standard local handling.
     * PATCH /api/v1/tickets/{id}/deescalate
     */
    public function deescalateFromDirector(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        if ($ticket['status'] !== 'pending') {
            return $this->errorResponse("Ticket is not pending. Current status: {$ticket['status']}.");
        }

        if (empty($ticket['is_escalated_to_director'])) {
            return $this->errorResponse("Ticket is not currently escalated to the Director.");
        }

        $userId   = $this->currentUserId();
        $userRole = $this->currentUserRole();
        $body     = $this->request->getJSON(true) ?? [];
        $notes    = sanitize_string($body['notes'] ?? $body['reason'] ?? '');

        $isReturnedByDirector = in_array($userRole, ['director', 'superadmin'], true);

        if ($isReturnedByDirector && (int) $ticket['unit_id'] === (self::UNIT_MAP['FGMU'] ?? 1)) {
            return $this->errorResponse("FGMU tickets require executive Director approval and cannot be returned to unit head.");
        }

        $this->ticketModel->update($ticketId, [
            'is_escalated_to_director' => 0,
            'status_label'             => 'Pending Approval',
            'updated_at'               => date('Y-m-d H:i:s'),
        ]);

        $logMsg = $isReturnedByDirector
            ? "Director returned ticket to Unit Head for local handling. Notes: " . ($notes ?: 'Proceed with standard unit workflow.')
            : "Unit Head recalled ticket escalation. Notes: " . ($notes ?: 'Recalled to unit queue.');

        $this->logModel->logAction($ticketId, $userId, 'Escalation Cancelled', $logMsg);

        if ($isReturnedByDirector) {
            $db = Database::connect();
            $unitAdmins = $db->query(
                "SELECT id FROM users WHERE role IN ('admin', 'staff') AND unit_id = ? AND status = 'Active'",
                [(int) $ticket['unit_id']]
            )->getResultArray();
            $returnDetail = "The Director returned Ticket #{$ticketId} ({$ticket['service_type']}) for Unit Head handling. Notes: " . ($notes ?: 'Proceed with unit discretion.');
            foreach ($unitAdmins as $uAdmin) {
                $this->notificationModel->createNotification(
                    $uAdmin['id'],
                    'info',
                    "Ticket Returned by Director",
                    $returnDetail
                );
            }

            // Dispatch email alert to opted-in unit administrators
            $this->notifyUnitAdminsByEmail(
                (int) $ticket['unit_id'],
                $ticketId,
                'Ticket Returned by Director',
                $returnDetail,
                ['Service' => $ticket['service_type'], 'Notes' => $notes ?: 'Proceed with unit discretion.']
            );
        }

        return $this->successResponse('Escalation cancelled; ticket returned to Unit Head queue.', [
            'ticket_id'                => $ticketId,
            'is_escalated_to_director' => 0,
            'status_label'             => 'Pending Approval',
        ]);
    }

    // -------------------------------------------------------------------------
    // SSU Incident Report — Workflow Endpoints
    // -------------------------------------------------------------------------

    /**
     * Marks an SSU Incident Report as "Under Investigation".
     * Ticket is moved to the investigating queue (status = processing) but NOT archived.
     *
     * PATCH /tickets/:id/investigate
     */
    public function setUnderInvestigation(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess(3)) {
            return $forbidden;
        }

        if ((int) $ticket['unit_id'] !== 3 || $ticket['service_type'] !== 'Incident Report') {
            return $this->errorResponse('This action is only valid for SSU Incident Reports.');
        }

        if ($ticket['is_archived']) {
            return $this->errorResponse('Archived tickets cannot be modified.');
        }

        $this->ticketModel->update($ticketId, [
            'is_under_investigation' => 1,
            'status'                 => 'processing',
            'status_label'           => 'Under Investigation',
            'current_step'           => 3,
            'reviewed_at'            => date('Y-m-d H:i:s'),
            'reviewed_by'            => $this->currentUserId(),
            'updated_at'             => date('Y-m-d H:i:s'),
        ]);

        $this->logModel->logAction(
            $ticketId,
            $this->currentUserId(),
            'Status Changed',
            'Incident report flagged as Under Investigation by SSU staff.'
        );

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'info',
            "Incident Under Investigation",
            "Your incident report (#{$ticketId}) is now being actively investigated by SSU staff."
        );

        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            'Under Investigation',
            'Your incident report is now being actively investigated by SSU staff.'
        );

        return $this->successResponse(
            'Ticket marked as Under Investigation.',
            ['ticket_id' => $ticketId, 'status' => 'processing']
        );
    }

    /**
     * Reverts an SSU Incident Report from "Under Investigation" back to the pending queue.
     * Clears is_under_investigation without archiving.
     *
     * PATCH /tickets/:id/uninvestigate
     */
    public function unsetUnderInvestigation(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess(3)) {
            return $forbidden;
        }

        if ((int) $ticket['unit_id'] !== 3 || $ticket['service_type'] !== 'Incident Report') {
            return $this->errorResponse('This action is only valid for SSU Incident Reports.');
        }

        if ($ticket['is_archived']) {
            return $this->errorResponse('Archived tickets cannot be modified.');
        }

        $hasNotation = !empty($ticket['ssu_notation']);

        $this->ticketModel->update($ticketId, [
            'is_under_investigation' => 0,
            'status'                 => $hasNotation ? 'processing' : 'pending',
            'status_label'           => $hasNotation ? 'Notation Added' : 'Pending Review',
            'current_step'           => $hasNotation ? 3 : 2,
            'updated_at'             => date('Y-m-d H:i:s'),
        ]);

        $this->logModel->logAction(
            $ticketId,
            $this->currentUserId(),
            'Status Changed',
            'Incident removed from active investigation queue by SSU staff.'
        );

        return $this->successResponse(
            'Ticket removed from Under Investigation.',
            ['ticket_id' => $ticketId]
        );
    }

    /**
     * Flags a job request as Under Inspection for FGMU and LEAU.
     * Procedural Step: Transitions ticket from "New Requests" to "Under Inspection" phase.
     *
     * PATCH /tickets/:id/set-inspection
     */
    public function setUnderInspection(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        $unitId = (int) $ticket['unit_id'];
        if ($forbidden = $this->assertUnitAccess($unitId)) {
            return $forbidden;
        }

        if (BorrowingWorkflow::isBorrowingTicket($ticket)) {
            return $this->errorResponse('Borrowing requests do not undergo ocular inspection.');
        }

        if ($ticket['is_archived']) {
            return $this->errorResponse('Archived tickets cannot be modified.');
        }

        $body = $this->request->getJSON(true) ?? [];
        $inspector = trim($body['inspector'] ?? $body['inspector_name'] ?? '');
        $date = trim($body['scheduled_date'] ?? $body['inspection_date'] ?? date('Y-m-d'));
        $notes = trim($body['notes'] ?? $body['instructions'] ?? '');

        $formattedDate = date('M j, Y', strtotime($date ?: date('Y-m-d')));
        $notationHeader = "[OCULAR INSPECTION SCHEDULED - {$formattedDate}]";
        $detailsArr = [];
        if (!empty($date)) {
            $detailsArr[] = "Scheduled Date: {$formattedDate}";
        }
        if (!empty($inspector)) {
            $detailsArr[] = "Assigned Inspector: {$inspector}";
        }
        if (!empty($notes)) {
            $detailsArr[] = "Instructions: {$notes}";
        }
        $fullNotation = $notationHeader . (empty($detailsArr) ? '' : "\n" . implode("\n", $detailsArr));

        $updateData = [
            'status'       => 'pending',
            'status_label' => 'Under Inspection',
            'current_step' => 3,
            'updated_at'   => date('Y-m-d H:i:s'),
        ];

        $db = Database::connect();
        if ($db->fieldExists('is_under_inspection', 'tickets')) {
            $updateData['is_under_inspection'] = 1;
        }
        if ($db->fieldExists('staff_notation', 'tickets')) {
            $existing = trim($ticket['staff_notation'] ?? '');
            $updateData['staff_notation'] = !empty($existing) ? ($fullNotation . "\n\n" . $existing) : $fullNotation;
        }

        $this->ticketModel->update($ticketId, $updateData);

        $logDetail = "Job request set for ocular inspection" . (!empty($date) ? " on {$formattedDate}" : "") . (!empty($inspector) ? " by {$inspector}." : ".");
        $this->logModel->logAction(
            $ticketId,
            $this->currentUserId(),
            'Status Changed',
            $logDetail
        );

        $unitCode = ($unitId === 1) ? 'FGMU' : 'LEAU';
        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'info',
            "Job Request Set for Inspection",
            "Your {$unitCode} job request (#{$ticketId}) has been scheduled for ocular inspection."
        );

        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            'Scheduled for Inspection',
            "Your {$unitCode} job request (#{$ticketId}) has been set for on-site ocular inspection."
        );

        $updatedTicket = $this->ticketModel->find($ticketId);
        $enriched = $this->enrichTickets([$updatedTicket]);

        return $this->successResponse(
            'Ticket set for ocular inspection.',
            ['ticket' => $enriched[0] ?? $updatedTicket, 'ticket_id' => $ticketId]
        );
    }

    /**
     * Reverts a job request from "Under Inspection" back to "New Requests".
     *
     * PATCH /tickets/:id/unset-inspection
     */
    public function unsetUnderInspection(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        $unitId = (int) $ticket['unit_id'];
        if ($forbidden = $this->assertUnitAccess($unitId)) {
            return $forbidden;
        }

        if ($ticket['is_archived']) {
            return $this->errorResponse('Archived tickets cannot be modified.');
        }

        $updateData = [
            'status'       => 'pending',
            'status_label' => 'Pending Approval',
            'current_step' => 2,
            'updated_at'   => date('Y-m-d H:i:s'),
        ];

        $db = Database::connect();
        if ($db->fieldExists('is_under_inspection', 'tickets')) {
            $updateData['is_under_inspection'] = 0;
        }
        if ($db->fieldExists('staff_notation', 'tickets') && !empty($ticket['staff_notation'])) {
            $lines = explode("\n", $ticket['staff_notation']);
            $filteredLines = array_filter($lines, function($line) {
                $l = strtolower($line);
                return !str_contains($l, 'ocular inspection scheduled') &&
                       !str_contains($l, '[set for ocular inspection') &&
                       !str_contains($l, 'assigned inspector:') &&
                       !str_contains($l, 'scheduled date:');
            });
            $updateData['staff_notation'] = trim(implode("\n", $filteredLines)) ?: null;
        }

        $this->ticketModel->update($ticketId, $updateData);

        $this->logModel->logAction(
            $ticketId,
            $this->currentUserId(),
            'Status Changed',
            'Ocular inspection status reverted back to New Requests queue.'
        );

        $updatedTicket = $this->ticketModel->find($ticketId);
        $enriched = $this->enrichTickets([$updatedTicket]);

        return $this->successResponse(
            'Ticket reverted to New Requests.',
            ['ticket' => $enriched[0] ?? $updatedTicket, 'ticket_id' => $ticketId]
        );
    }

    /**
     * Adds a recommendation, news, or notation to a ticket to update the end user.
     * Works for all sub-units (FGMU, LEAU, SSU) including scheduled jobs, active jobs,
     * and SSU incident reports.
     * Ticket remains open — this is communication/news to the reporter, not a resolution.
     * The notation is displayed as an extension card in the requestor dashboard.
     *
     * PATCH /tickets/:id/notation
     */
    public function addNotation(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        $unitId = (int) $ticket['unit_id'];
        if ($forbidden = $this->assertUnitAccess($unitId)) {
            return $forbidden;
        }

        if ($ticket['is_archived']) {
            return $this->errorResponse('Archived tickets cannot receive notations.');
        }

        $body     = $this->request->getJSON(true) ?? [];
        $notation = trim(sanitize_string($body['notation'] ?? $body['staff_notation'] ?? ''));

        if (empty($notation)) {
            return $this->errorResponse(
                'A notation text is required.',
                ['notation' => ['Required.']],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $isSsuIncident = ($unitId === 3 && $ticket['service_type'] === 'Incident Report');

        if ($isSsuIncident) {
            $isUnderInvestigation = (bool) $ticket['is_under_investigation'];

            // If the ticket is not yet under investigation, preserve 'pending' status so it
            // remains visible in the Submitted queue. Only use 'processing' when already flagged.
            $this->ticketModel->update($ticketId, [
                'ssu_notation'   => $notation,
                'staff_notation' => $notation,
                'status'         => $isUnderInvestigation ? 'processing' : 'pending',
                'status_label'   => $isUnderInvestigation ? 'Under Investigation' : 'Pending Review (Notated)',
                'current_step'   => $isUnderInvestigation ? 3 : 2,
                'reviewed_at'    => date('Y-m-d H:i:s'),
                'reviewed_by'    => $this->currentUserId(),
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);

            $this->logModel->logAction(
                $ticketId,
                $this->currentUserId(),
                'Notation Added',
                'SSU staff added a recommendation/notation to the incident report.'
            );

            $this->notificationModel->createNotification(
                $ticket['user_id'],
                'info',
                "SSU Update on Incident",
                "SSU staff has added a recommendation/notation to your incident report (#{$ticketId}). Please check your ticket for details."
            );

            $this->notifyRequestorByEmail(
                $ticket['user_id'],
                $ticketId,
                'SSU Notation Added',
                'SSU staff has added a recommendation/notation to your incident report: "' . $notation . '"'
            );
        } else {
            $unitCode = match ($unitId) {
                1       => 'FGMU',
                2       => 'LEAU',
                3       => 'SSU',
                default => 'GSO',
            };

            $this->ticketModel->update($ticketId, [
                'staff_notation' => $notation,
                'ssu_notation'   => $notation,
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);

            $this->logModel->logAction(
                $ticketId,
                $this->currentUserId(),
                'Notation Added',
                "{$unitCode} staff posted a ticket update/notation: {$notation}"
            );

            $this->notificationModel->createNotification(
                $ticket['user_id'],
                'info',
                "{$unitCode} Update on Ticket",
                "Staff posted an update regarding your request (#{$ticketId}): {$notation}"
            );

            $this->notifyRequestorByEmail(
                $ticket['user_id'],
                $ticketId,
                "{$unitCode} Ticket Update",
                "Staff from {$unitCode} has posted an update regarding your ticket #{$ticketId}: \"{$notation}\""
            );
        }

        return $this->successResponse(
            'Notation added successfully.',
            ['ticket_id' => $ticketId, 'notation' => $notation]
        );
    }

    /**
     * Resolves and archives an SSU Incident Report.
     * A notation MUST have been added first (business rule).
     * Investigation is optional.
     *
     * PATCH /tickets/:id/resolve
     */
    public function resolveIncident(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess(3)) {
            return $forbidden;
        }

        if ((int) $ticket['unit_id'] !== 3 || $ticket['service_type'] !== 'Incident Report') {
            return $this->errorResponse('This action is only valid for SSU Incident Reports.');
        }

        if ($ticket['is_archived']) {
            return $this->errorResponse('Ticket is already archived.');
        }

        if (empty($ticket['ssu_notation'])) {
            return $this->errorResponse(
                'A recommendation/notation must be added before this incident can be resolved.',
                [],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $this->ticketModel->update($ticketId, [
            'status'       => 'resolved',
            'status_label' => 'Resolved',
            'current_step' => 4,
            'is_archived'  => 1,
            'completed_at' => date('Y-m-d H:i:s'),
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        $this->logModel->logAction(
            $ticketId,
            $this->currentUserId(),
            'Status Changed',
            'Incident report resolved and archived by SSU staff.'
        );

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'success',
            "Incident Resolved",
            "Your incident report (#{$ticketId}) has been resolved by SSU staff and has been archived."
        );

        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            'Incident Resolved',
            'Your incident report has been resolved by SSU staff and has been archived.'
        );

        return $this->successResponse(
            'Incident report resolved and archived.',
            ['ticket_id' => $ticketId, 'status' => 'resolved']
        );
    }

    /**
     * Admin declines a ticket (pending -> declined) with a reason.
     */
    public function decline(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        if ($ticket['status'] !== 'pending') {
            return $this->errorResponse("Only pending tickets can be declined. Current status: {$ticket['status']}.");
        }

        $body   = $this->request->getJSON(true) ?? [];
        $reason = sanitize_string($body['decline_reason'] ?? '');

        if (empty($reason)) {
            return $this->errorResponse('A decline reason is required.', ['decline_reason' => ['Required.']], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $db = Database::connect();
        $db->transStart();

        $this->ticketModel->update($ticketId, [
            'status'              => 'declined',
            'status_label'        => 'Declined',
            'is_approval_delayed' => 0,
            'decline_reason'      => $reason,
            'is_archived'         => 1,
            'current_step'        => 2,
            'reviewed_at'         => date('Y-m-d H:i:s'),
            'reviewed_by'         => $this->currentUserId(),
            'updated_at'          => date('Y-m-d H:i:s'),
        ]);

        // Borrowing sync: declined borrowing tickets are cancelled in the borrowing workflow.
        if (BorrowingWorkflow::isBorrowingTicket($ticket)) {
            $syncOk = (new BorrowingRequestModel())
                ->where('ticket_id', $ticketId)
                ->where('status', BorrowingWorkflow::STATUS_PENDING_DIRECTOR)
                ->set(['status' => BorrowingWorkflow::STATUS_CANCELLED, 'updated_at' => date('Y-m-d H:i:s')])
                ->update();
            if ($syncOk === false) {
                $db->transRollback();
                return $this->errorResponse('Failed to sync borrowing cancellation status.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }
        }

        $this->logModel->logAction($ticketId, $this->currentUserId(), 'Declined', "Ticket declined. Reason: {$reason}");

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'warning',
            "Ticket Declined",
            "Your request (#{$ticketId}) was declined. Reason: {$reason}"
        );

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to decline ticket.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            'Declined',
            "Your request was declined. Reason: {$reason}",
            ['Reason for Decline' => $reason]
        );

        return $this->successResponse('Ticket declined.', ['ticket_id' => $ticketId, 'status' => 'declined']);
    }

    /**
     * Move a pending ticket from general approval queue to "Approval Delayed" state.
     * Used when awaiting materials procurement, administrative clearance, or site assessment.
     *
     * PATCH /tickets/:id/delay-approval
     */
    public function delayApproval(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        if ($ticket['status'] !== 'pending') {
            return $this->errorResponse("Only pending tickets can have their approval delayed. Current status: {$ticket['status']}.");
        }

        $body    = $this->request->getJSON(true) ?? [];
        $rawPost = $this->request->getRawInput() ?? [];
        $reason  = sanitize_string(
            $body['reason'] 
            ?? $body['delay_reason'] 
            ?? $rawPost['reason'] 
            ?? $rawPost['delay_reason'] 
            ?? $this->request->getPost('reason') 
            ?? $this->request->getPost('delay_reason') 
            ?? ''
        );

        if (empty($reason)) {
            return $this->errorResponse('A delay reason is required (e.g. Awaiting procurement of materials).', [
                'reason' => ['Required.']
            ], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $now    = date('Y-m-d H:i:s');
        $userId = $this->currentUserId();

        $this->ticketModel->update($ticketId, [
            'is_approval_delayed'   => 1,
            'approval_delay_reason' => $reason,
            'approval_delayed_at'   => $now,
            'approval_delayed_by'   => $userId,
            'status_label'          => 'Approval Delayed',
            'updated_at'            => $now,
        ]);

        $this->logModel->logAction(
            $ticketId,
            $userId,
            'Approval Delayed',
            "Ticket approval delayed. Reason: {$reason}"
        );

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'info',
            "Ticket Approval Delayed",
            "Your ticket (#{$ticketId}) for {$ticket['service_type']} has been delayed for approval: {$reason}"
        );

        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            'Approval Delayed',
            "Your ticket for {$ticket['service_type']} has been held for additional administrative review: {$reason}",
            ['Hold Reason' => $reason]
        );

        return $this->successResponse('Ticket approval delayed successfully.', [
            'ticket_id'             => $ticketId,
            'is_approval_delayed'   => 1,
            'approval_delay_reason' => $reason,
            'status_label'          => 'Approval Delayed'
        ]);
    }

    /**
     * Resume ticket approval workflow, returning the ticket to the general pending approval queue.
     *
     * PATCH /tickets/:id/resume-approval
     */
    public function resumeApproval(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        if (empty($ticket['is_approval_delayed'])) {
            return $this->errorResponse('This ticket is not currently in an approval delayed state.');
        }

        $now         = date('Y-m-d H:i:s');
        $userId      = $this->currentUserId();
        $statusLabel = !empty($ticket['is_escalated_to_director'])
            ? 'Pending Director Approval'
            : 'Pending Approval';

        $this->ticketModel->update($ticketId, [
            'is_approval_delayed'   => 0,
            'status_label'          => $statusLabel,
            'updated_at'            => $now,
        ]);

        $this->logModel->logAction(
            $ticketId,
            $userId,
            'Approval Resumed',
            'Ticket returned to general pending approval queue.'
        );

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'info',
            "Ticket Approval Resumed",
            "Your ticket (#{$ticketId}) for {$ticket['service_type']} has been returned to the active approval queue."
        );

        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            'Approval Resumed',
            "Your ticket for {$ticket['service_type']} has been returned to the active approval queue."
        );

        return $this->successResponse('Ticket returned to general pending approval queue.', [
            'ticket_id'           => $ticketId,
            'is_approval_delayed' => 0,
            'status_label'        => $statusLabel,
        ]);
    }

    /**
     * Save or update required materials needed after an ocular assessment/inspection
     * when GSO consumables inventory is short, empty, or unavailable.
     *
     * POST|PUT /tickets/:id/required-materials
     */
    public function saveRequiredMaterials(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);
        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        if ($ticket['status'] !== 'pending') {
            return $this->errorResponse("Required materials can only be updated while a ticket is pending approval. Current status: {$ticket['status']}.");
        }

        $db = Database::connect();
        if (!$db->tableExists('ticket_required_materials')) {
            return $this->errorResponse(
                'Database schema requires migration (ticket_required_materials table not found).',
                [],
                ResponseInterface::HTTP_SERVICE_UNAVAILABLE
            );
        }

        $body         = $this->request->getJSON(true) ?? [];
        $rawMaterials = $body['materials'] ?? null;
        $notes        = trim(sanitize_string($body['notes'] ?? $body['required_materials_notes'] ?? ''));

        if (!is_array($rawMaterials) || empty($rawMaterials)) {
            return $this->errorResponse(
                'Please add at least one needed material before saving.',
                ['materials' => ['At least one material item is required.']],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $allowedStatuses = ['empty', 'short', 'not_in_catalog', 'unavailable'];
        $catalogLookup   = [];
        $sanitizedRows   = [];

        if ($db->tableExists('catalog_materials')) {
            $catalogIds = array_values(array_filter(array_map(
                static fn($r) => isset($r['catalog_material_id']) && is_numeric($r['catalog_material_id']) && (int) $r['catalog_material_id'] > 0
                    ? (int) $r['catalog_material_id']
                    : null,
                $rawMaterials
            )));
            if (!empty($catalogIds)) {
                $catalogRows = $db->table('catalog_materials')
                    ->whereIn('id', array_unique($catalogIds))
                    ->get()
                    ->getResultArray();
                foreach ($catalogRows as $cRow) {
                    $catalogLookup[(int) $cRow['id']] = $cRow;
                }
            }
        }

        foreach ($rawMaterials as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim(sanitize_string($item['material_name'] ?? $item['name'] ?? ''));
            if ($name === '') {
                return $this->errorResponse(
                    'Each material item must include a material name.',
                    ['materials' => ["Item #" . ($idx + 1) . ' is missing a material name.']],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            $qty = (float) ($item['quantity'] ?? 0);
            if ($qty <= 0) {
                return $this->errorResponse(
                    'Each material item must have a quantity greater than 0.',
                    ['materials' => ["Quantity for '{$name}' must be greater than 0."]],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            $unitMeasurement = trim(sanitize_string($item['unit_measurement'] ?? $item['unit'] ?? 'pcs'));
            if ($unitMeasurement === '') {
                $unitMeasurement = 'pcs';
            }
            $unitMeasurement = mb_substr($unitMeasurement, 0, 50);

            $invStatus = strtolower(trim((string) ($item['inventory_status'] ?? 'empty')));
            if (!in_array($invStatus, $allowedStatuses, true)) {
                $invStatus = 'empty';
            }

            $catalogId = (isset($item['catalog_material_id']) && is_numeric($item['catalog_material_id']) && (int) $item['catalog_material_id'] > 0)
                ? (int) $item['catalog_material_id']
                : null;

            $availableQty = null;
            if ($catalogId !== null && isset($catalogLookup[$catalogId])) {
                $availableQty = (int) ($catalogLookup[$catalogId]['quantity_available'] ?? 0);
                if (!isset($item['inventory_status'])) {
                    $invStatus = $availableQty <= 0 ? 'empty' : 'short';
                }
            } elseif (isset($item['gso_available_qty']) && is_numeric($item['gso_available_qty'])) {
                $availableQty = max(0, (int) $item['gso_available_qty']);
            }

            $remarks = trim(sanitize_string($item['remarks'] ?? ''));
            $remarks = $remarks !== '' ? mb_substr($remarks, 0, 500) : null;

            $sanitizedRows[] = [
                'ticket_id'           => $ticketId,
                'catalog_material_id' => $catalogId,
                'material_name'       => mb_substr($name, 0, 255),
                'quantity'            => round($qty, 2),
                'unit_measurement'    => $unitMeasurement,
                'inventory_status'    => $invStatus,
                'gso_available_qty'   => $availableQty,
                'remarks'             => $remarks,
            ];
        }

        if (empty($sanitizedRows)) {
            return $this->errorResponse(
                'Please add at least one valid material before saving.',
                ['materials' => ['No valid material items provided.']],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $now    = date('Y-m-d H:i:s');
        $userId = $this->currentUserId();

        $db->transStart();

        $db->table('ticket_required_materials')->where('ticket_id', $ticketId)->delete();
        $reqMaterialModel = new TicketRequiredMaterialModel();
        $savedMaterials   = [];

        foreach ($sanitizedRows as $row) {
            $insertPayload = array_merge($row, [
                'is_requestor_provided' => 0,
                'provided_confirmed_at' => null,
                'created_by'            => $userId,
                'created_at'            => $now,
                'updated_at'            => $now,
            ]);
            $insertedId = $reqMaterialModel->insert($insertPayload, true);
            $savedMaterials[] = array_merge(['id' => (int) $insertedId], $insertPayload);
        }

        $ticketUpdate = ['updated_at' => $now];
        if ($db->fieldExists('required_materials_status', 'tickets')) {
            $ticketUpdate['required_materials_status'] = 'awaiting_requestor';
        }
        if ($db->fieldExists('required_materials_notes', 'tickets')) {
            $ticketUpdate['required_materials_notes'] = ($notes !== '' ? $notes : null);
        }
        if ($db->fieldExists('required_materials_requested_at', 'tickets')) {
            $ticketUpdate['required_materials_requested_at'] = $now;
        }
        if ($db->fieldExists('required_materials_requested_by', 'tickets')) {
            $ticketUpdate['required_materials_requested_by'] = $userId;
        }
        if ($db->fieldExists('required_materials_confirmed_at', 'tickets')) {
            $ticketUpdate['required_materials_confirmed_at'] = null;
        }
        if ($db->fieldExists('required_materials_confirmed_by', 'tickets')) {
            $ticketUpdate['required_materials_confirmed_by'] = null;
        }
        if ($db->fieldExists('requestor_materials_note', 'tickets')) {
            $ticketUpdate['requestor_materials_note'] = null;
        }
        $this->ticketModel->update($ticketId, $ticketUpdate);

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to save required materials list. Please try again.');
        }

        $summaryItems = array_map(
            static fn($m) => "{$m['material_name']} (" . rtrim(rtrim(number_format((float) $m['quantity'], 2, '.', ''), '0'), '.') . " {$m['unit_measurement']})",
            $savedMaterials
        );
        $summaryText = implode(', ', $summaryItems);

        $this->logModel->logAction(
            $ticketId,
            $userId,
            'Materials Needed Listed',
            "Ocular assessment materials listed (" . count($savedMaterials) . " item(s)) with short/empty GSO stock: {$summaryText}" . ($notes !== '' ? " | Notes: {$notes}" : '')
        );

        $countLabel = count($savedMaterials);
        $notifBody  = "After ocular inspection on your ticket (#{$ticketId}) for {$ticket['service_type']}, {$countLabel} needed material(s) were flagged as short or unavailable in GSO inventory. Please review the checklist and confirm once you already have them on-hand so processing can continue.";

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'info',
            'Materials Needed After Inspection',
            $notifBody
        );

        $emailExtra = [
            'Service Request'   => $ticket['service_type'],
            'Materials Needed'  => $summaryText,
        ];
        if ($notes !== '') {
            $emailExtra['GSO Inspector Notes'] = $notes;
        }

        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            'Materials Needed',
            "After ocular assessment on your request #{$ticketId} ({$ticket['service_type']}), GSO inventory is short or unavailable for the listed materials. Once you already have these materials on-hand, please mark them ready on your ticket so approval can continue.",
            $emailExtra
        );

        return $this->successResponse('Required materials saved and requestor notified.', [
            'ticket_id'                       => $ticketId,
            'required_materials_status'       => 'awaiting_requestor',
            'required_materials_notes'        => ($notes !== '' ? $notes : null),
            'required_materials_requested_at' => $now,
            'required_materials'              => $savedMaterials,
        ]);
    }

    /**
     * Requestor confirms they already have all required materials on-hand so
     * the ticket can return to the active approval queue.
     *
     * PATCH /tickets/:id/confirm-materials
     */
    public function confirmRequestorMaterials(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);
        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        $userId = $this->currentUserId();
        if ((string) $ticket['user_id'] !== (string) $userId) {
            return $this->forbiddenResponse('Only the ticket requestor can confirm required materials readiness.');
        }

        if ($ticket['status'] !== 'pending') {
            return $this->errorResponse("Materials confirmation is only available while ticket is pending approval. Current status: {$ticket['status']}.");
        }

        $db = Database::connect();
        if (!$db->tableExists('ticket_required_materials')) {
            return $this->errorResponse(
                'Database schema requires migration (ticket_required_materials table not found).',
                [],
                ResponseInterface::HTTP_SERVICE_UNAVAILABLE
            );
        }

        $reqMaterialModel = new TicketRequiredMaterialModel();
        $existingRows     = $reqMaterialModel->getByTicket($ticketId);

        if (empty($existingRows)) {
            return $this->errorResponse(
                'No required materials have been listed for this ticket.',
                [],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        if (($ticket['required_materials_status'] ?? 'none') === 'requestor_ready' && empty($ticket['is_approval_delayed'])) {
            return $this->successResponse('Materials have already been confirmed ready for approval.', [
                'ticket_id'                       => $ticketId,
                'is_approval_delayed'             => 0,
                'status_label'                    => $ticket['status_label'] ?? 'Pending Approval',
                'required_materials_status'       => 'requestor_ready',
                'required_materials_confirmed_at' => $ticket['required_materials_confirmed_at'] ?? null,
                'requestor_materials_note'        => $ticket['requestor_materials_note'] ?? null,
                'required_materials'              => $existingRows,
            ]);
        }

        $body        = $this->request->getJSON(true) ?? [];
        $materialIds = $body['material_ids'] ?? null;
        $note        = trim(sanitize_string($body['note'] ?? $body['requestor_note'] ?? $body['requestor_materials_note'] ?? ''));
        $note        = $note !== '' ? mb_substr($note, 0, 1000) : '';

        $expectedIds = array_map(static fn($r) => (int) $r['id'], $existingRows);
        if (!is_array($materialIds) || empty($materialIds)) {
            return $this->errorResponse(
                'Please check off every listed material before continuing approval.',
                ['material_ids' => ['All listed materials must be confirmed on-hand.']],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }
        $providedIds = array_values(array_unique(array_map('intval', $materialIds)));
        $missingIds  = array_diff($expectedIds, $providedIds);
        if (!empty($missingIds)) {
            return $this->errorResponse(
                'Please check off every listed material before continuing approval.',
                ['material_ids' => ['All listed materials must be confirmed on-hand.']],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $now            = date('Y-m-d H:i:s');
        $isEscalated    = !empty($ticket['is_escalated_to_director']);
        $newStatusLabel = $isEscalated ? 'Pending Director Approval' : 'Pending Approval';

        $db->transStart();

        $db->table('ticket_required_materials')
            ->where('ticket_id', $ticketId)
            ->update([
                'is_requestor_provided' => 1,
                'provided_confirmed_at' => $now,
                'updated_at'            => $now,
            ]);

        $ticketUpdate = [
            'is_approval_delayed' => 0,
            'status_label'        => $newStatusLabel,
            'updated_at'          => $now,
        ];
        if ($db->fieldExists('required_materials_status', 'tickets')) {
            $ticketUpdate['required_materials_status'] = 'requestor_ready';
        }
        if ($db->fieldExists('required_materials_confirmed_at', 'tickets')) {
            $ticketUpdate['required_materials_confirmed_at'] = $now;
        }
        if ($db->fieldExists('required_materials_confirmed_by', 'tickets')) {
            $ticketUpdate['required_materials_confirmed_by'] = $userId;
        }
        if ($db->fieldExists('requestor_materials_note', 'tickets')) {
            $ticketUpdate['requestor_materials_note'] = ($note !== '' ? $note : null);
        }

        $this->ticketModel->update($ticketId, $ticketUpdate);

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to confirm materials readiness. Please try again.');
        }

        $updatedMaterials = $reqMaterialModel->getByTicket($ticketId);
        $countLabel       = count($updatedMaterials);

        $this->logModel->logAction(
            $ticketId,
            $userId,
            'Materials Confirmed by Requestor',
            "Requestor marked all {$countLabel} needed material(s) as already on-hand" . ($note !== '' ? " (Note: {$note})" : '') . '. Returned ticket to approval queue.'
        );

        $unitId     = (int) $ticket['unit_id'];
        $unitCode   = match ($unitId) {
            1       => 'FGMU',
            2       => 'LEAU',
            3       => 'SSU',
            default => 'GSO',
        };

        $staffMessage = "Requestor confirmed all needed materials are ready for #{$ticketId} ({$ticket['service_type']}). Ticket is now ready in your approval queue.";
        $emailExtra   = [
            'Unit'               => $unitCode,
            'Service Request'    => $ticket['service_type'],
            'Materials Checked'  => "{$countLabel} item(s) confirmed ready",
        ];
        if ($note !== '') {
            $emailExtra['Requestor Note'] = $note;
        }

        try {
            $unitAdmins = $db->query(
                "SELECT id FROM users WHERE role IN ('admin', 'staff') AND unit_id = ? AND status = 'Active'",
                [$unitId]
            )->getResultArray();

            foreach ($unitAdmins as $uAdmin) {
                $this->notificationModel->createNotification(
                    $uAdmin['id'],
                    'success',
                    'Requestor Materials Confirmed',
                    $staffMessage
                );
            }

            $this->notifyUnitAdminsByEmail(
                $unitId,
                $ticketId,
                'Materials Confirmed - Ready in Approval Queue',
                $staffMessage,
                $emailExtra
            );

            if ($isEscalated || $unitId === 1) {
                $directors = $db->query(
                    "SELECT id, email, first_name, last_name, COALESCE(email_notifications_enabled, 1) AS email_opt_in FROM users WHERE role = 'director' AND status = 'Active'"
                )->getResultArray();

                $emailService = new ResendEmailService();
                foreach ($directors as $dir) {
                    $this->notificationModel->createNotification(
                        $dir['id'],
                        'success',
                        'Requestor Materials Confirmed',
                        $staffMessage
                    );
                    if (!empty($dir['email']) && (int) ($dir['email_opt_in'] ?? 1) === 1) {
                        $dirName = trim(($dir['first_name'] ?? '') . ' ' . ($dir['last_name'] ?? '')) ?: 'Director';
                        $emailService->sendTicketStatusUpdate(
                            $dir['email'],
                            $dirName,
                            $ticketId,
                            'Materials Confirmed - Ready in Approval Queue',
                            $staffMessage,
                            $emailExtra
                        );
                    }
                }
            }
        } catch (\Throwable $notifyErr) {
            log_message('error', '[TicketActionController::confirmRequestorMaterials] Staff notification failed: ' . $notifyErr->getMessage());
        }

        return $this->successResponse('Materials confirmed ready and ticket returned to the approval queue.', [
            'ticket_id'                       => $ticketId,
            'is_approval_delayed'             => 0,
            'status_label'                    => $newStatusLabel,
            'required_materials_status'       => 'requestor_ready',
            'required_materials_confirmed_at' => $now,
            'requestor_materials_note'        => ($note !== '' ? $note : null),
            'required_materials'              => $updatedMaterials,
        ]);
    }

    /**
     * Change nature of work / recategorize a pending ticket.
     * Allows the Director to correct the service type / nature of work selected by the requester
     * when it does not match the problem description.
     *
     * PATCH /tickets/:id/recategorize
     * PATCH /tickets/:id/change-nature-of-work
     */
    public function recategorize(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        // For director escalated approvals, the change nature of work feature is disabled
        if (!empty($ticket['is_escalated_to_director'])) {
            return $this->errorResponse('Escalated tickets cannot have their nature of work changed during Director executive approval.', [], ResponseInterface::HTTP_FORBIDDEN);
        }

        if ($this->currentUserRole() === 'director') {
            return $this->forbiddenResponse('Change nature of work is not available for Director escalated approvals.');
        }

        // Unit admins can only recategorize tickets within their assigned unit
        $userRole = $this->currentUserRole();
        if (in_array($userRole, ['admin', 'staff'], true)) {
            $userUnitId = $this->currentUserUnitId();
            if ($userUnitId !== null && (int) $ticket['unit_id'] !== (int) $userUnitId) {
                return $this->forbiddenResponse('You can only recategorize tickets within your assigned operating unit.');
            }
        }

        // Only pending tickets can be recategorized (before active dispatch/approval)
        if ($ticket['status'] !== 'pending') {
            return $this->errorResponse("Only pending tickets can be recategorized. Current status: {$ticket['status']}.");
        }

        $body    = $this->request->getJSON(true) ?? [];
        $rawPost = $this->request->getRawInput() ?? [];

        $newService = sanitize_string(
            $body['service_type']
            ?? $body['service']
            ?? $body['nature_of_work']
            ?? $rawPost['service_type']
            ?? $this->request->getPost('service_type')
            ?? ''
        );

        $reason = sanitize_string(
            $body['reason']
            ?? $body['recategorization_reason']
            ?? $body['remarks']
            ?? $rawPost['reason']
            ?? $this->request->getPost('reason')
            ?? ''
        );

        if (empty($newService)) {
            return $this->errorResponse('A valid new nature of work / service type is required.', [
                'service_type' => ['Required.']
            ], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $oldService = trim((string) ($ticket['service_type'] ?? ''));
        if (strcasecmp($oldService, $newService) === 0) {
            return $this->errorResponse('The new service type is identical to the current nature of work.', [
                'service_type' => ['Must differ from current service type.']
            ], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $actorRole = $this->currentUserRole() === 'director' ? 'Director' : 'Unit Administrator';
        if (empty($reason)) {
            $reason = "Recategorized by {$actorRole} to align with the reported issue description.";
        }

        $now    = date('Y-m-d H:i:s');
        $userId = $this->currentUserId();

        $updateData = [
            'service_type' => $newService,
            'updated_at'   => $now,
        ];

        // Safe database column assignment:
        $db = Database::connect();
        if ($db->fieldExists('is_recategorized', 'tickets')) {
            $updateData['is_recategorized'] = 1;
        }
        if ($db->fieldExists('original_service_type', 'tickets')) {
            $updateData['original_service_type'] = !empty($ticket['original_service_type'])
                ? $ticket['original_service_type']
                : $oldService;
        }
        if ($db->fieldExists('recategorized_at', 'tickets')) {
            $updateData['recategorized_at'] = $now;
        }
        if ($db->fieldExists('recategorized_by', 'tickets')) {
            $updateData['recategorized_by'] = $userId;
        }
        if ($db->fieldExists('recategorization_reason', 'tickets')) {
            $updateData['recategorization_reason'] = $reason;
        }

        // If the ticket title was originally matching the old service name, synchronize title as well
        if (empty($ticket['title']) || trim((string) $ticket['title']) === $oldService) {
            $updateData['title'] = $newService;
        }

        // Check if an explicit unit transfer was requested
        $targetUnitId = isset($body['unit_id']) ? (int) $body['unit_id'] : null;
        if ($targetUnitId && in_array($targetUnitId, [1, 2, 3], true) && $targetUnitId !== (int) $ticket['unit_id']) {
            if ($this->currentUserRole() !== 'superadmin') {
                return $this->forbiddenResponse('Only Superadmin may transfer a ticket to a different unit.');
            }
            $hasBorrowing = (new BorrowingRequestModel())->hasBorrowingRequest($ticketId);
            $hasSsuDetail = $db->table('ssu_incident_details')->where('ticket_id', $ticketId)->countAllResults() > 0;
            if ($hasBorrowing || BorrowingWorkflow::isBorrowingTicket($ticket) || $hasSsuDetail || (int) $ticket['unit_id'] === 3 || $targetUnitId === 3) {
                return $this->errorResponse('Borrowing and SSU incident tickets cannot be transferred across units.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
            }
            $updateData['unit_id'] = $targetUnitId;
        }

        $actorLabel = $this->currentUserRole() === 'superadmin' ? 'by Superadmin' : 'by Unit Admin';

        $this->ticketModel->update($ticketId, $updateData);

        // 1. Audit log
        $logMessage = "Nature of work recategorized from '{$oldService}' to '{$newService}' by {$actorRole}.";
        if (!empty($reason)) {
            $logMessage .= " Reason: {$reason}";
        }
        $this->logModel->logAction($ticketId, $userId, 'Nature of Work Changed', $logMessage);

        // 2. In-app notification to requester
        $notifTitle = "Ticket Recategorized";
        $notifBody  = "The {$actorRole} updated the nature of work for your request from \"{$oldService}\" to \"{$newService}\" to properly categorize your ticket according to your description. Note: {$reason}";

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'info',
            $notifTitle,
            $notifBody
        );

        // 3. Email notification to requester
        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            'Nature of Work Updated',
            $notifBody,
            [
                'Previous Nature of Work' => $oldService,
                'Updated Nature of Work'  => $newService,
                'Administration Note'     => $reason
            ]
        );

        // 4. If transferred to another unit, notify destination unit admins
        if (!empty($updateData['unit_id']) && $updateData['unit_id'] !== (int) $ticket['unit_id']) {
            $unitAdmins = $db->query(
                "SELECT id FROM users WHERE role = 'admin' AND unit_id = ? AND status = 'Active'",
                [$updateData['unit_id']]
            )->getResultArray();

            foreach ($unitAdmins as $admin) {
                $this->notificationModel->createNotification(
                    $admin['id'],
                    'info',
                    "Ticket Transferred to Your Unit",
                    "Ticket #{$ticketId} has been recategorized as \"{$newService}\" and transferred to your queue {$actorLabel}."
                );
            }
        }

        return $this->successResponse('Nature of work updated successfully.', [
            'ticket_id'               => $ticketId,
            'service_type'            => $newService,
            'old_service_type'        => $oldService,
            'is_recategorized'        => 1,
            'original_service_type'   => $updateData['original_service_type'] ?? $oldService,
            'recategorization_reason' => $reason,
            'recategorized_at'        => $now,
            'unit_id'                 => $updateData['unit_id'] ?? (int) $ticket['unit_id'],
        ]);
    }

    /**
     * Extend a project or ticket timeline due to unforeseen circumstances (Admins & Dispatchers).
     *
     * Body:
     * {
     *   extension_days?: int,
     *   extension_reason: string,
     *   extended_date?: string (Y-m-d),
     *   overtime_hours?: float
     * }
     */
    public function extendTicket(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);
        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        $body = $this->request->getJSON(true) ?? [];
        $extensionDays = (int) ($body['extension_days'] ?? 0);
        $reason        = sanitize_string($body['extension_reason'] ?? '');
        $overtime      = (float) ($body['overtime_hours'] ?? 0.0);

        if (empty($reason)) {
            return $this->errorResponse('An extension reason is required explaining the unforeseen circumstances.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($extensionDays <= 0 && empty($body['extended_date']) && $overtime <= 0) {
            return $this->errorResponse('Please specify extension working days, a new target date, or overtime hours.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $db = Database::connect();

        // Look up latest active assignment so extension uses real assignment date
        $latestAssignment = $db->table('ticket_assignments')
            ->where('ticket_id', $ticketId)
            ->where('completed_at IS NULL')
            ->orderBy('id', 'DESC')
            ->get(1)
            ->getRowArray();

        $rawBaseDate = !empty($ticket['extended_completion_date'])
            ? $ticket['extended_completion_date']
            : (!empty($latestAssignment['extended_completion_date'])
                ? $latestAssignment['extended_completion_date']
                : (!empty($latestAssignment['implementation_date'])
                    ? $latestAssignment['implementation_date']
                    : (!empty($ticket['target_completion_date'])
                        ? $ticket['target_completion_date']
                        : (!empty($ticket['project_target_date'])
                            ? $ticket['project_target_date']
                            : date('Y-m-d')))));

        try {
            $baseDate = new \DateTime(substr((string) $rawBaseDate, 0, 10));
        } catch (\Throwable $e) {
            $baseDate = new \DateTime();
        }

        if (!empty($body['extended_date'])) {
            $rawExtendedDate = sanitize_string($body['extended_date']);
            $parsedExtended  = \DateTime::createFromFormat('Y-m-d', $rawExtendedDate);
            if ($parsedExtended === false || $parsedExtended->format('Y-m-d') !== $rawExtendedDate) {
                return $this->errorResponse(
                    'Invalid extended_date format. Use YYYY-MM-DD.',
                    ['extended_date' => ['Invalid date format.']],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }
            $extendedDate = $rawExtendedDate;
        } else {
            $extendedDate = \App\Libraries\WorkCalendar::addWorkingDays($baseDate, max(1, $extensionDays))->format('Y-m-d');
        }

        $totalExtensionDays = (int) ($ticket['extension_days'] ?? 0) + max(0, $extensionDays);
        $totalOvertime      = (float) ($ticket['overtime_hours'] ?? 0) + max(0.0, $overtime);

        $updateData = [
            'extension_days'           => $totalExtensionDays,
            'extended_completion_date' => $extendedDate,
            'extension_reason'         => $reason,
            'overtime_hours'           => $totalOvertime,
            'updated_at'               => date('Y-m-d H:i:s'),
        ];

        $db->transStart();

        $this->ticketModel->update($ticketId, $updateData);

        // Update active assignment's implementation date & overtime hours
        $db->table('ticket_assignments')
           ->where('ticket_id', $ticketId)
           ->where('completed_at IS NULL')
           ->update([
               'implementation_date' => $extendedDate,
               'overtime_hours'      => $totalOvertime,
           ]);

        // Audit log
        $logDetails = "Timeline Extended: +{$extensionDays} working day(s) to {$extendedDate}. Reason: {$reason}";
        if ($overtime > 0) {
            $logDetails .= " (Overtime logged: +{$overtime} hrs)";
        }
        $logModel = new \App\Models\TicketLogModel();
        $logModel->logAction($ticketId, $this->currentUserId(), 'Timeline Extended', $logDetails);

        // Notification to requestor
        $notificationModel = new \App\Models\NotificationModel();
        $notificationModel->createNotification(
            $ticket['user_id'],
            'warning',
            "Ticket Timeline Extended",
            "Project schedule for ticket #{$ticketId} adjusted to {$extendedDate} due to unforeseen circumstance: {$reason}"
        );

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to extend ticket timeline.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->successResponse('Ticket timeline extended successfully.', [
            'ticket_id'                => $ticketId,
            'extension_days'           => $totalExtensionDays,
            'extended_completion_date' => $extendedDate,
            'overtime_hours'           => $totalOvertime,
        ]);
    }

    /**
     * Reschedules a scheduled ticket or adjusts implementation date and/or working days.
     * Updates active assignments, recalculates target completion date via institutional WorkCalendar,
     * logs the audit action, and dispatches in-app and email notifications to the requestor.
     *
     * PATCH /tickets/:id/reschedule
     */
    public function rescheduleTicket(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        $unitId = (int) $ticket['unit_id'];
        if ($forbidden = $this->assertUnitAccess($unitId)) {
            return $forbidden;
        }

        if ($ticket['is_archived']) {
            return $this->errorResponse('Archived tickets cannot be rescheduled.');
        }

        $body = $this->request->getJSON(true) ?? [];

        $newImplDate      = !empty($body['implementation_date']) ? sanitize_string($body['implementation_date']) : null;
        $workingDays      = isset($body['working_days']) ? max(1, (int) $body['working_days']) : null;
        $extensionDays    = isset($body['extension_days']) ? max(0, (int) $body['extension_days']) : 0;
        $reason           = trim(sanitize_string($body['reason'] ?? $body['extension_reason'] ?? 'Schedule adjusted by operations'));
        $notation         = trim(sanitize_string($body['notation'] ?? $body['staff_notation'] ?? ''));
        $notifyRequestor  = !isset($body['notify_requestor']) || (bool) $body['notify_requestor'];

        if (empty($newImplDate) && $workingDays === null && $extensionDays === 0) {
            return $this->errorResponse(
                'Please specify a new implementation date, number of working days, or extension days.',
                [],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $db = Database::connect();
        $assignment = $db->table('ticket_assignments')
                         ->where('ticket_id', $ticketId)
                         ->where('completed_at IS NULL')
                         ->orderBy('id', 'DESC')
                         ->get()
                         ->getRowArray();

        $currentImplDate = $newImplDate ?: ($assignment['implementation_date'] ?? $ticket['target_completion_date'] ?? date('Y-m-d'));
        // Strip time if included
        $currentImplDateOnly = substr((string) $currentImplDate, 0, 10);
        $finalWorkingDays    = $workingDays ?: max(1, (int) ($assignment['working_days'] ?? $ticket['project_working_days'] ?? 1) + $extensionDays);

        // Calculate new target completion date using institutional WorkCalendar (excluding weekends and official Philippine non-working holidays)
        try {
            $baseDateObj = \DateTime::createFromFormat('Y-m-d', $currentImplDateOnly);
            if ($baseDateObj === false || $baseDateObj->format('Y-m-d') !== $currentImplDateOnly) {
                throw new \InvalidArgumentException('Invalid date');
            }
        } catch (\Throwable $e) {
            return $this->errorResponse(
                'Invalid implementation_date format. Use YYYY-MM-DD.',
                ['implementation_date' => ['Invalid date format.']],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }
        $calculatedTargetDate = \App\Libraries\WorkCalendar::addWorkingDays($baseDateObj, max(1, $finalWorkingDays))->format('Y-m-d H:i:s');

        $db->transStart();

        // Update active assignment
        if ($assignment) {
            $assignmentUpdate = [
                'implementation_date' => $currentImplDateOnly,
                'working_days'        => $finalWorkingDays,
            ];
            if (!empty($reason)) {
                $assignmentUpdate['dispatcher_notes'] = $reason;
            }
            $db->table('ticket_assignments')
               ->where('id', $assignment['id'])
               ->update($assignmentUpdate);
        }

        // Update ticket record
        $ticketUpdate = [
            'target_completion_date' => $calculatedTargetDate,
            'updated_at'             => date('Y-m-d H:i:s'),
        ];

        if ($extensionDays > 0) {
            $totalExtension = (int) ($ticket['extension_days'] ?? 0) + $extensionDays;
            $ticketUpdate['extension_days']           = $totalExtension;
            $ticketUpdate['extended_completion_date'] = substr($calculatedTargetDate, 0, 10);
            $ticketUpdate['extension_reason']         = $reason;
        }

        if (!empty($notation)) {
            $ticketUpdate['staff_notation'] = $notation;
            $ticketUpdate['ssu_notation']   = $notation;
        }

        $this->ticketModel->update($ticketId, $ticketUpdate);

        $unitCode = match ($unitId) {
            1       => 'FGMU',
            2       => 'LEAU',
            3       => 'SSU',
            default => 'GSO',
        };

        // Audit log
        $logDetails = "Schedule Updated: Implementation Date set to {$currentImplDateOnly}, Working Days: {$finalWorkingDays} (Target: " . substr($calculatedTargetDate, 0, 10) . "). Reason: {$reason}";
        $this->logModel->logAction($ticketId, $this->currentUserId(), 'Schedule Updated', $logDetails);

        // Notify Requestor (in-app inside transaction)
        if ($notifyRequestor) {
            $notifTitle = "Ticket Schedule Updated";
            $notifBody  = "The schedule for your request (#{$ticketId}) has been updated to {$currentImplDateOnly} ({$finalWorkingDays} working day(s))." . ($reason ? " Reason: {$reason}" : "");

            $this->notificationModel->createNotification(
                $ticket['user_id'],
                'info',
                $notifTitle,
                $notifBody
            );
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to reschedule ticket.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Send email strictly post-commit
        if ($notifyRequestor) {
            $this->notifyRequestorByEmail(
                $ticket['user_id'],
                $ticketId,
                "Schedule Updated",
                "Your service schedule for Ticket #{$ticketId} has been updated to {$currentImplDateOnly} ({$finalWorkingDays} working day(s)). Reason: {$reason}"
            );
        }

        return $this->successResponse('Ticket schedule updated successfully.', [
            'ticket_id'              => $ticketId,
            'implementation_date'    => $currentImplDateOnly,
            'working_days'           => $finalWorkingDays,
            'target_completion_date' => $calculatedTargetDate,
            'reason'                 => $reason,
        ]);
    }

    /**
     * Mark a ticket as completed/resolved (processing -> resolved/closed).
     *
     * Body (Optional for FGMU/LEAU):
     * {
     *   materials?: [
     *     { material_name: string, quantity: number, unit_measurement: string, unit_price: number, total_price?: number }
     *   ],
     *   dispatcher_notes?: string
     * }
     */
    public function complete(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($this->currentUserRole() === 'worker') {
            if (!$this->isWorkerAssignedToTicket($ticketId, (string) $this->currentUserId())) {
                return $this->forbiddenResponse('You can only complete tickets assigned to you.');
            }
        } elseif ($forbidden = $this->assertTicketAccess($ticket)) {
            return $forbidden;
        }

        // Only the requesting (primary) unit may complete a collaboration ticket.
        $collabModel = new \App\Models\TicketCollaborationModel();
        if ($collabModel->hasLiveCollaboration($ticketId)) {
            $userUnitId = $this->currentUserUnitId();
            if ($userUnitId && (int)$ticket['unit_id'] !== $userUnitId
                && !in_array($this->currentUserRole(), ['director', 'superadmin'], true)) {
                return $this->forbiddenResponse('Only the requesting unit may complete a collaboration ticket.');
            }
        }

        if (!in_array($ticket['status'], ['processing', 'approved', 'resolved'])) {
            return $this->errorResponse("Only processing or approved tickets can be marked as completed.");
        }

        $body = $this->request->getJSON(true) ?? [];
        $unitId   = (int) $ticket['unit_id'];
        $unitCode = array_search($unitId, self::UNIT_MAP);

        $db = Database::connect();
        $db->transStart();

        // 1. Process Materials if provided (or if empty array sent to explicitly confirm liquidation)
        $isLaborOnly = !empty($body['is_labor_only']) || !empty($ticket['is_labor_only']);
        $materialsLogged = (!empty($ticket['materials_logged']) || $isLaborOnly) ? 1 : 0;
        $activeAssignment = $db->query(
            "SELECT id FROM ticket_assignments WHERE ticket_id = ? ORDER BY assigned_at DESC LIMIT 1",
            [$ticketId]
        )->getRowArray();
        $assignmentId = $activeAssignment['id'] ?? null;

        if ($isLaborOnly) {
            // Labor only service: clean up materials if empty sent
            if (isset($body['materials']) && empty($body['materials'])) {
                $db->query("DELETE FROM ticket_materials WHERE ticket_id = ?", [$ticketId]);
                if ($assignmentId) {
                    $db->query("DELETE FROM ticket_materials WHERE assignment_id = ?", [$assignmentId]);
                }
            }
            $materialsLogged = 1;
        } elseif (isset($body['materials']) && is_array($body['materials'])) {
            $materialModel = new \App\Models\TicketMaterialModel();
            
            // Delete existing materials for this ticket to avoid duplicate submission on update
            $db->query("DELETE FROM ticket_materials WHERE ticket_id = ?", [$ticketId]);
            if ($assignmentId) {
                $db->query("DELETE FROM ticket_materials WHERE assignment_id = ?", [$assignmentId]);
            }

            foreach ($body['materials'] as $mat) {
                $name = sanitize_string($mat['material_name'] ?? $mat['name'] ?? '');
                if (empty($name)) {
                    continue;
                }

                $qty   = max(0.01, (float) ($mat['quantity'] ?? 1));
                $unit  = sanitize_string($mat['unit_measurement'] ?? $mat['unit'] ?? 'pcs');
                $price = max(0.00, (float) ($mat['unit_price'] ?? $mat['price'] ?? 0));
                $total = isset($mat['total_price']) ? (float) $mat['total_price'] : ($qty * $price);

                $materialModel->insert([
                    'ticket_id'        => $ticketId,
                    'assignment_id'    => $assignmentId,
                    'material_name'    => $name,
                    'quantity'         => $qty,
                    'unit_measurement' => $unit,
                    'unit_price'       => $price,
                    'total_price'      => $total,
                    'stage'            => 'finalized',
                    'created_at'       => date('Y-m-d H:i:s'),
                ]);
            }

            $materialsLogged = 1;
        }

        // Check if user feedback already exists
        $feedbackModel = new \App\Models\TicketFeedbackModel();
        $hasFeedback   = !empty($feedbackModel->getByTicket($ticketId));

        // Determine status and archival state
        $isArchived = 0;
        // FGMU / LEAU
        if ($hasFeedback && ($materialsLogged || $isLaborOnly)) {
            $isArchived  = 1;
            $newStatus   = 'closed';
            $statusLabel = 'Closed';
        } elseif ($materialsLogged || $isLaborOnly) {
            $isArchived  = 0;
            $newStatus   = 'resolved';
            $statusLabel = 'Awaiting User Rating';
        } else {
            $isArchived  = 0;
            $newStatus   = 'resolved';
            $statusLabel = 'Awaiting Material Liquidation';
        }

        $updateData = [
            'status'           => $newStatus,
            'status_label'     => $statusLabel,
            'current_step'     => 6,
            'materials_logged' => $materialsLogged,
            'is_labor_only'    => $isLaborOnly ? 1 : 0,
            'materials_stage'  => 'finalized',
            'is_archived'      => $isArchived,
            'completed_at'     => $ticket['completed_at'] ?? date('Y-m-d H:i:s'),
            'updated_at'       => date('Y-m-d H:i:s'),
        ];

        $this->ticketModel->update($ticketId, $updateData);

        // Safely release assigned workers (preserves on_leave/inactive/retired, checks other active assignments, resumes paused)
        $this->releaseWorkersAfterTicketClosure($ticketId, $this->currentUserId());

        $assignmentUpdate = [
            'completed_at' => date('Y-m-d H:i:s'),
            'status'       => 'completed',
        ];
        if (isset($body['dispatcher_notes'])) {
            $assignmentUpdate['dispatcher_notes'] = sanitize_string($body['dispatcher_notes']);
        }
        $db->table('ticket_assignments')
           ->where('ticket_id', $ticketId)
           ->where('completed_at IS NULL')
           ->update($assignmentUpdate);

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to complete ticket.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        if ($isLaborOnly) {
            $logMessage = "Job Completed (Labor Only Service).";
        } elseif ($materialsLogged && !empty($body['materials'])) {
            $logMessage = "Job Completed & Materials Finalized (" . count($body['materials']) . " items listed).";
        } else {
            $logMessage = "Ticket marked as completed.";
        }

        $this->logModel->logAction($ticketId, $this->currentUserId(), 'Status Changed', $logMessage);

        $this->notificationModel->createNotification(
            $ticket['user_id'], 
            'success', 
            "Ticket Completed", 
            "Your request for {$ticket['service_type']} (#{$ticketId}) has been marked as completed."
        );

        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            'Completed',
            "Work on your service request #{$ticketId} ({$ticket['service_type']}) has been marked as completed. Please sign in to review accomplishment details."
        );

        // Notify Unit Admins that work is completed and ready for verification/closure
        $completerRole = $this->currentUserRole();
        if (in_array($completerRole, ['worker', 'personnel', 'staff'], true)) {
            $adminCompleteMsg = "Work on Ticket #{$ticketId} ({$ticket['service_type']}) has been marked as completed by field personnel and is awaiting administrative verification and closure.";
            $dbConn = Database::connect();
            $unitAdmins = $dbConn->query(
                "SELECT id FROM users WHERE role IN ('admin', 'staff') AND unit_id = ? AND status = 'Active'",
                [$unitId]
            )->getResultArray();
            foreach ($unitAdmins as $uAdmin) {
                if ((string)$uAdmin['id'] !== (string)$this->currentUserId()) {
                    $this->notificationModel->createNotification(
                        $uAdmin['id'],
                        'info',
                        "Job Completed by Personnel",
                        $adminCompleteMsg
                    );
                }
            }
            $this->notifyUnitAdminsByEmail(
                $unitId,
                $ticketId,
                'Work Completed — Awaiting Verification',
                $adminCompleteMsg,
                ['Service' => $ticket['service_type'], 'Status' => 'Completed / Pending Verification']
            );
        }

        return $this->successResponse('Ticket completed successfully.', [
            'ticket_id'        => $ticketId, 
            'status'           => $newStatus,
            'status_label'     => $statusLabel,
            'materials_logged' => $materialsLogged,
            'is_labor_only'    => $isLaborOnly ? 1 : 0,
            'materials_stage'  => 'finalized',
            'is_archived'      => $isArchived,
        ]);
    }

    /**
     * Save materials for initial assessment (before job starts) or ongoing adjustments (in progress).
     *
     * POST /tickets/:id/materials
     * Body: {
     *   materials?: [ { material_name, quantity, unit_measurement, unit_price, total_price } ],
     *   is_labor_only?: boolean,
     *   stage?: 'assessment' | 'ongoing',
     *   notes?: string
     * }
     */
    public function saveMaterials(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);
        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($this->currentUserRole() === 'worker') {
            if (!$this->isWorkerAssignedToTicket($ticketId, (string) $this->currentUserId())) {
                return $this->forbiddenResponse('You can only update materials for tickets assigned to you.');
            }
        } elseif ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        if (!empty($ticket['is_archived']) || in_array($ticket['status'] ?? '', ['closed', 'declined', 'cancelled'], true)) {
            return $this->errorResponse(
                "Cannot update materials on a {$ticket['status']} or archived ticket.",
                [],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $body = $this->request->getJSON(true) ?? [];
        $isLaborOnly = !empty($body['is_labor_only']);
        $rawStage = sanitize_string($body['stage'] ?? '');
        $stage = in_array($rawStage, ['assessment', 'ongoing'], true)
            ? $rawStage
            : ($ticket['status'] === 'processing' ? 'ongoing' : 'assessment');
        $notes = sanitize_string($body['notes'] ?? '');

        $db = Database::connect();
        $db->transStart();

        $materialModel = new \App\Models\TicketMaterialModel();

        // Find active assignment if any
        $activeAssignment = $db->query(
            "SELECT id FROM ticket_assignments WHERE ticket_id = ? ORDER BY assigned_at DESC LIMIT 1",
            [$ticketId]
        )->getRowArray();
        $assignmentId = $activeAssignment['id'] ?? null;

        // Delete existing materials for this ticket to maintain current active list
        $db->query("DELETE FROM ticket_materials WHERE ticket_id = ?", [$ticketId]);
        if ($assignmentId) {
            $db->query("DELETE FROM ticket_materials WHERE assignment_id = ?", [$assignmentId]);
        }

        $savedMaterials = [];
        $totalCost = 0.0;

        if ($isLaborOnly) {
            $this->ticketModel->update($ticketId, [
                'is_labor_only'    => 1,
                'materials_stage'  => $stage,
                'materials_logged' => 1,
                'updated_at'       => date('Y-m-d H:i:s'),
            ]);

            $logDetail = ($stage === 'assessment')
                ? "Initial assessment marked as Labor Only service (no materials required)."
                : "Materials adjusted to Labor Only service." . (!empty($notes) ? " (Notes: {$notes})" : "");
            $this->logModel->logAction($ticketId, $this->currentUserId(), 'Materials Updated', $logDetail);
        } else {
            $rawMaterials = $body['materials'] ?? [];
            if (is_array($rawMaterials)) {
                foreach ($rawMaterials as $mat) {
                    $name = sanitize_string($mat['material_name'] ?? $mat['name'] ?? '');
                    if (empty($name)) {
                        continue;
                    }

                    $qty   = max(0.01, (float) ($mat['quantity'] ?? 1));
                    $unit  = sanitize_string($mat['unit_measurement'] ?? $mat['unit'] ?? 'pcs');
                    $price = max(0.00, (float) ($mat['unit_price'] ?? $mat['price'] ?? 0));
                    $lineTotal = isset($mat['total_price']) ? (float) $mat['total_price'] : ($qty * $price);
                    $totalCost += $lineTotal;

                    $insertedId = $materialModel->insert([
                        'ticket_id'        => $ticketId,
                        'assignment_id'    => $assignmentId,
                        'material_name'    => $name,
                        'quantity'         => $qty,
                        'unit_measurement' => $unit,
                        'unit_price'       => $price,
                        'total_price'      => $lineTotal,
                        'stage'            => $stage,
                        'created_at'       => date('Y-m-d H:i:s'),
                    ], true);

                    $savedMaterials[] = [
                        'id'               => $insertedId,
                        'ticket_id'        => $ticketId,
                        'assignment_id'    => $assignmentId,
                        'material_name'    => $name,
                        'quantity'         => $qty,
                        'unit_measurement' => $unit,
                        'unit_price'       => $price,
                        'total_price'      => $lineTotal,
                        'stage'            => $stage,
                    ];
                }
            }

            $this->ticketModel->update($ticketId, [
                'is_labor_only'    => 0,
                'materials_stage'  => $stage,
                'materials_logged' => !empty($savedMaterials) ? 1 : 0,
                'updated_at'       => date('Y-m-d H:i:s'),
            ]);

            $stageLabel = ($stage === 'assessment') ? 'Initial Material Assessment' : 'Materials Adjusted (Ongoing)';
            $logDetail = "{$stageLabel}: " . count($savedMaterials) . " item(s) recorded. Total: ₱" . number_format($totalCost, 2);
            if (!empty($notes)) {
                $logDetail .= " (Notes: {$notes})";
            }
            $this->logModel->logAction($ticketId, $this->currentUserId(), 'Materials Updated', $logDetail);
        }

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to save materials. Please try again.');
        }

        return $this->successResponse('Materials updated successfully.', [
            'ticket_id'        => $ticketId,
            'is_labor_only'    => $isLaborOnly ? 1 : 0,
            'materials_stage'  => $stage,
            'materials_logged' => ($isLaborOnly || !empty($savedMaterials)) ? 1 : 0,
            'total_cost'       => $totalCost,
            'materials'        => $savedMaterials,
        ]);
    }

    /**
     * Officially verify services and close ticket.
     */
    public function verifyAndClose(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);
        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        $userId = $this->currentUserId();
        $role   = $this->currentUserRole();
        if ((string) $ticket['user_id'] !== (string) $userId) {
            if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
                return $forbidden;
            }
        }

        if (!empty($ticket['is_archived']) || ($ticket['status'] ?? '') !== 'resolved') {
            return $this->errorResponse(
                "Only resolved tickets can be verified and closed. Current status: {$ticket['status']}.",
                [],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        if (BorrowingWorkflow::isBorrowingTicket($ticket) || (new BorrowingRequestModel())->hasBorrowingRequest($ticketId)) {
            return $this->errorResponse(
                'Borrowing requests must be completed via the item return workflow.',
                [],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $db = Database::connect();

        // Enforce mandatory post-service rating policy when a non-staff requester closes an FGMU/LEAU ticket
        if (!in_array($role, ['admin', 'director', 'superadmin'], true) && in_array((int) $ticket['unit_id'], [1, 2], true)) {
            $hasFeedback = $db->table('ticket_feedbacks')
                ->where('ticket_id', $ticketId)
                ->countAllResults() > 0;
            if (!$hasFeedback) {
                return $this->errorResponse(
                    'Evaluation required: please submit your service rating and remarks before closing this ticket.',
                    ['requires_rating' => true],
                    ResponseInterface::HTTP_FORBIDDEN
                );
            }
        }

        $db->transStart();

        $this->ticketModel->update($ticketId, [
            'status'              => 'closed',
            'status_label'        => 'Closed / Verified',
            'verification_status' => 'verified_closed',
            'verified_by_user_id' => $userId,
            'verified_at'         => date('Y-m-d H:i:s'),
            'completed_at'        => $ticket['completed_at'] ?? date('Y-m-d H:i:s'),
            'current_step'        => ((int) $ticket['unit_id'] === 3) ? 5 : 7,
            'is_archived'         => 1,
            'updated_at'          => date('Y-m-d H:i:s'),
        ]);

        // Complete any active assignments
        $db->table('ticket_assignments')
           ->where('ticket_id', $ticketId)
           ->where('completed_at IS NULL')
           ->update(['completed_at' => date('Y-m-d H:i:s'), 'status' => 'completed']);

        // Safely release assigned workers
        $this->releaseWorkersAfterTicketClosure($ticketId, $userId);

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to close ticket.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->logModel->logAction(
            $ticketId,
            $userId,
            'Ticket Verified & Closed',
            'Ticket verified and officially marked as Closed.'
        );

        $notificationModel = new \App\Models\NotificationModel();
        $notificationModel->createNotification(
            $ticket['user_id'],
            'success',
            "Ticket Closed",
            "Your service request (#{$ticketId}) has been verified and officially closed. Thank you!"
        );

        $this->notifyRequestorByEmail(
            $ticket['user_id'],
            $ticketId,
            'Verified & Closed',
            "Your service request #{$ticketId} has been officially verified and closed. Thank you for using GSO Integrated Services!"
        );

        return $this->successResponse('Ticket verified and closed successfully.');
    }
}
