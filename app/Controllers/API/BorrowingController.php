<?php

namespace App\Controllers\API;

use App\Controllers\BaseController;
use App\Models\BorrowingRequestModel;
use App\Models\InventoryItemModel;
use App\Models\TicketModel;
use App\Models\TicketLogModel;
use App\Models\NotificationModel;
use App\Models\UserModel;
use App\Libraries\ResendEmailService;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;

/**
 * BorrowingController - Handles LEAU borrowing workflow.
 *
 * Workflow:
 * 1. Requestor submits borrowing request (ticket created via intake)
 * 2. Director reviews and approves/rejects (pending_director -> approved_director)
 * 3. LEAU Admin assigns inventory (approved_director -> inventory_assigned)
 * 4. LEAU Admin marks ready for pickup (inventory_assigned -> ready_for_pickup)
 * 5. Borrower picks up item (ready_for_pickup -> picked_up)
 * 6. System auto-marks overdue if past expected_return_date (picked_up -> overdue)
 * 7. LEAU Admin/Borrower marks returned (picked_up/overdue -> returned)
 * 8. Auto-archive on return (no rating form)
 */
class BorrowingController extends BaseController
{
    private BorrowingRequestModel $borrowingModel;
    private InventoryItemModel $inventoryModel;
    private TicketModel $ticketModel;
    private TicketLogModel $logModel;
    private NotificationModel $notificationModel;

    private const UNIT_MAP = [
        'FGMU' => 1,
        'LEAU' => 2,
        'SSU'  => 3,
    ];

    public function __construct()
    {
        $this->borrowingModel   = new BorrowingRequestModel();
        $this->inventoryModel   = new InventoryItemModel();
        $this->ticketModel      = new TicketModel();
        $this->logModel         = new TicketLogModel();
        $this->notificationModel = new NotificationModel();
    }

    // -------------------------------------------------------------------------
    // Director Actions
    // -------------------------------------------------------------------------

    /**
     * Director approves a borrowing request.
     * PATCH /api/v1/borrowing/{ticketId}/director-approve
     */
    public function directorApprove(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'director', 'superadmin'], true)) {
            return $this->forbiddenResponse('You do not have permission to approve borrowing requests.');
        }

        // FGMU borrowing requests require Director/Superadmin approval; LEAU Unit Head may approve LEAU requests
        if ((int) $ticket['unit_id'] === 1 && !in_array($role, ['director', 'superadmin'], true)) {
            return $this->forbiddenResponse('FGMU borrowing requests require Director approval.');
        }

        $borrowing = $this->borrowingModel->getByTicket($ticketId);
        if (!$borrowing) {
            return $this->notFoundResponse('Borrowing request not found for this ticket.');
        }

        if ($borrowing['status'] !== 'pending_director') {
            return $this->errorResponse("Borrowing request is not pending approval. Current status: {$borrowing['status']}.");
        }

        $body = $this->request->getJSON(true) ?? [];
        $notes = sanitize_string($body['notes'] ?? '');
        $destUnitId = (int) $ticket['unit_id'];
        $unitCode = ($destUnitId === 1) ? 'FGMU' : 'LEAU';
        $approverTitle = in_array($role, ['director', 'superadmin'], true) ? 'Director' : "{$unitCode} Unit Head";

        $db = Database::connect();
        $db->transStart();

        $this->borrowingModel->update($borrowing['id'], [
            'status'     => 'approved_director',
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->ticketModel->update($ticketId, [
            'status'                   => 'approved',
            'status_label'             => 'Approved - Awaiting Inventory Assignment',
            'is_emergency'             => 0,
            'is_approval_delayed'      => 0,
            'approval_delay_reason'    => null,
            'is_escalated_to_director' => 0,
            'escalation_reason'        => null,
            'escalated_at'             => null,
            'escalated_by'             => null,
            'current_step'             => 3,
            'reviewed_at'              => date('Y-m-d H:i:s'),
            'reviewed_by'              => $this->currentUserId(),
            'updated_at'               => date('Y-m-d H:i:s'),
        ]);

        $this->logModel->logAction($ticketId, $this->currentUserId(), 'Borrowing Approved', "Borrowing request approved by {$approverTitle}. Notes: {$notes}");

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'success',
            "Borrowing Request Approved",
            "Your borrowing request #{$ticketId} has been approved by the {$approverTitle}. {$unitCode} Admin will now assign inventory."
        );

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to approve borrowing request.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        // Notify destination Unit Admins (FGMU or LEAU) if approved by Director
        if (in_array($role, ['director', 'superadmin'], true)) {
            try {
                $dbConn = \Config\Database::connect();
                $targetAdmins = $dbConn->query("SELECT id FROM users WHERE role IN ('admin', 'staff') AND unit_id = ? AND status = 'Active'", [$destUnitId])->getResultArray();
                $adminBorrowingMsg = "Borrowing ticket #{$ticketId} ({$ticket['service_type']}) has been approved by the Director and is awaiting inventory assignment.";
                foreach ($targetAdmins as $uAdmin) {
                    $this->notificationModel->createNotification(
                        $uAdmin['id'],
                        'info',
                        "New Borrowing Ticket Approved",
                        $adminBorrowingMsg
                    );
                }
                $this->notifyUnitAdminsByEmail(
                    $destUnitId,
                    $ticketId,
                    'Borrowing Request Approved by Director',
                    $adminBorrowingMsg,
                    ['Service' => $ticket['service_type'], 'Approved By' => $approverTitle]
                );
            } catch (\Throwable $err) {
                log_message('error', '[BorrowingController::directorApprove] Admin notification error: ' . $err->getMessage());
            }
        }

        $this->sendBorrowingEmail($ticket['user_id'], $ticketId, 'approved_director', "Your borrowing request has been approved by the {$approverTitle}.");

        return $this->successResponse("Borrowing request approved by {$approverTitle}.", [
            'borrowing_id' => $borrowing['id'],
            'status'       => 'approved_director',
        ]);
    }

    /**
     * Unit Head or Director rejects a borrowing request.
     * PATCH /api/v1/borrowing/{ticketId}/director-reject
     */
    public function directorReject(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'director', 'superadmin'], true)) {
            return $this->forbiddenResponse('You do not have permission to reject borrowing requests.');
        }

        // FGMU borrowing requests require Director/Superadmin approval/rejection; LEAU Unit Head may reject LEAU requests
        if ((int) $ticket['unit_id'] === 1 && !in_array($role, ['director', 'superadmin'], true)) {
            return $this->forbiddenResponse('FGMU borrowing requests require Director approval.');
        }

        $borrowing = $this->borrowingModel->getByTicket($ticketId);
        if (!$borrowing) {
            return $this->notFoundResponse('Borrowing request not found for this ticket.');
        }

        if ($borrowing['status'] !== 'pending_director') {
            return $this->errorResponse("Borrowing request is not pending approval. Current status: {$borrowing['status']}.");
        }

        $body = $this->request->getJSON(true) ?? [];
        $reason = sanitize_string($body['reason'] ?? 'Request declined');

        $db = Database::connect();
        $db->transStart();

        $this->borrowingModel->update($borrowing['id'], [
            'status'     => 'cancelled',
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->ticketModel->update($ticketId, [
            'status'                   => 'declined',
            'status_label'             => 'Declined',
            'decline_reason'           => $reason,
            'is_archived'              => 1,
            'is_escalated_to_director' => 0,
            'completed_at'             => date('Y-m-d H:i:s'),
            'updated_at'               => date('Y-m-d H:i:s'),
        ]);

        $this->logModel->logAction($ticketId, $this->currentUserId(), 'Borrowing Rejected', "Borrowing request declined. Reason: {$reason}");

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'error',
            "Borrowing Request Declined",
            "Your borrowing request #{$ticketId} has been declined. Reason: {$reason}"
        );

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to decline borrowing request.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->sendBorrowingEmail($ticket['user_id'], $ticketId, 'declined', "Your borrowing request has been declined. Reason: {$reason}");

        return $this->successResponse('Borrowing request declined.', [
            'borrowing_id' => $borrowing['id'],
            'status'       => 'cancelled',
        ]);
    }

    // -------------------------------------------------------------------------
    // LEAU Admin Actions
    // -------------------------------------------------------------------------

    /**
     * LEAU Admin assigns inventory to an approved borrowing request.
     * POST /api/v1/borrowing/{ticketId}/assign-inventory
     */
    public function assignInventory(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        $unitCode = ((int) $ticket['unit_id'] === 1) ? 'FGMU' : 'LEAU';

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            return $this->forbiddenResponse("Only {$unitCode} Admin can assign inventory.");
        }

        if (!in_array((int) $ticket['unit_id'], [1, 2], true)) {
            return $this->errorResponse('Inventory assignment is only available for FGMU and LEAU tickets.');
        }

        $body = $this->request->getJSON(true) ?? [];

        $inventoryId = sanitize_string($body['inventory_id'] ?? '');
        $rawQty      = $body['assigned_quantity'] ?? 1;
        if (!is_numeric($rawQty) || (int) $rawQty < 1 || (float) $rawQty != (int) $rawQty) {
            return $this->errorResponse('assigned_quantity must be a positive integer of at least 1.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }
        $assignedQuantity = (int) $rawQty;

        if (empty($inventoryId)) {
            return $this->errorResponse('inventory_id is required.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $db = Database::connect();
        $db->transStart();

        try {
            $borrowing = $db->query('SELECT * FROM borrowing_requests WHERE ticket_id = ? FOR UPDATE', [$ticketId])->getRowArray();
            if (!$borrowing) {
                $db->transRollback();
                return $this->notFoundResponse('Borrowing request not found for this ticket.');
            }

            if ($borrowing['status'] !== 'approved_director') {
                $db->transRollback();
                return $this->errorResponse("Borrowing request must be approved by Director first. Current status: {$borrowing['status']}.", [], ResponseInterface::HTTP_CONFLICT);
            }

            if (!empty($borrowing['quantity_needed']) && $assignedQuantity > (int) $borrowing['quantity_needed']) {
                $db->transRollback();
                return $this->errorResponse(
                    "assigned_quantity ({$assignedQuantity}) cannot exceed the requested quantity ({$borrowing['quantity_needed']}).",
                    [],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }

            $inventory = $db->query('SELECT * FROM inventory_items WHERE id = ? FOR UPDATE', [$inventoryId])->getRowArray();
            if (!$inventory) {
                $db->transRollback();
                return $this->notFoundResponse('Inventory item');
            }

            if ((int) $inventory['unit_id'] !== (int) $ticket['unit_id']) {
                $db->transRollback();
                return $this->errorResponse("Inventory item does not belong to {$unitCode}.");
            }

            if ((int) $inventory['quantity_available'] < $assignedQuantity) {
                $db->transRollback();
                return $this->errorResponse("Insufficient quantity available. Available: {$inventory['quantity_available']}, Requested: {$assignedQuantity}.", [], ResponseInterface::HTTP_CONFLICT);
            }

            // Atomic guarded deduction prevents negative stock and race conditions
            $db->query(
                'UPDATE inventory_items SET quantity_available = quantity_available - ?, updated_at = ? WHERE id = ? AND quantity_available >= ?',
                [$assignedQuantity, date('Y-m-d H:i:s'), $inventoryId, $assignedQuantity]
            );
            if ($db->affectedRows() !== 1) {
                $db->transRollback();
                return $this->errorResponse(
                    'Insufficient quantity available to fulfill this assignment.',
                    [],
                    ResponseInterface::HTTP_CONFLICT
                );
            }

            // Update borrowing request
            $this->borrowingModel->update($borrowing['id'], [
                'status'                => 'inventory_assigned',
                'assigned_inventory_id' => $inventoryId,
                'assigned_quantity'     => $assignedQuantity,
                'updated_at'            => date('Y-m-d H:i:s'),
            ]);

            // Update ticket
            $this->ticketModel->update($ticketId, [
                'status'       => 'processing',
                'status_label' => 'Inventory Assigned - Awaiting Pickup Prep',
                'current_step' => 4,
                'updated_at'   => date('Y-m-d H:i:s'),
            ]);

            $this->logModel->logAction($ticketId, $this->currentUserId(), 'Inventory Assigned', "Assigned {$assignedQuantity} unit(s) of '{$inventory['name']}' (ID: {$inventoryId}) to borrowing request.");

            $db->transComplete();

            if ($db->transStatus() === false) {
                return $this->errorResponse('Transaction failed.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }

            $this->notificationModel->createNotification(
                $ticket['user_id'],
                'info',
                "Inventory Assigned",
                "Inventory has been assigned to your borrowing request #{$ticketId}. {$unitCode} Admin will prepare it for pickup."
            );

            return $this->successResponse('Inventory assigned successfully.', [
                'borrowing_id'      => $borrowing['id'],
                'inventory_id'      => $inventoryId,
                'assigned_quantity' => $assignedQuantity,
                'status'            => 'inventory_assigned',
            ]);
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', '[BorrowingController::assignInventory] ' . $e->getMessage());
            return $this->errorResponse('Failed to assign inventory.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Unit Admin unassigns inventory from a borrowing request before ready-for-pickup,
     * reverting the ticket back to the approved list.
     * POST /api/v1/borrowing/{ticketId}/unassign-inventory
     */
    public function unassignInventory(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        $unitCode = ((int) $ticket['unit_id'] === 1) ? 'FGMU' : 'LEAU';

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            return $this->forbiddenResponse("Only {$unitCode} Admin can unassign inventory.");
        }

        if (!in_array((int) $ticket['unit_id'], [1, 2], true)) {
            return $this->errorResponse('Inventory unassignment is only available for FGMU and LEAU tickets.');
        }

        $db = Database::connect();
        $db->transStart();

        try {
            $borrowing = $db->query('SELECT * FROM borrowing_requests WHERE ticket_id = ? FOR UPDATE', [$ticketId])->getRowArray();
            if (!$borrowing) {
                $db->transRollback();
                return $this->notFoundResponse('Borrowing request not found for this ticket.');
            }

            if ($borrowing['status'] !== 'inventory_assigned') {
                $db->transRollback();
                // Idempotent: If already approved_director and has no inventory assigned, return success
                if ($borrowing['status'] === 'approved_director' && empty($borrowing['assigned_inventory_id'])) {
                    return $this->successResponse('Inventory is not assigned to this ticket.', [
                        'borrowing_id' => $borrowing['id'],
                        'status'       => 'approved_director',
                    ]);
                }

                return $this->errorResponse("Cannot unassign inventory from borrowing request in status '{$borrowing['status']}'.", [], ResponseInterface::HTTP_CONFLICT);
            }

            $inventoryId      = $borrowing['assigned_inventory_id'] ?? null;
            $assignedQuantity = (int) ($borrowing['assigned_quantity'] ?? 0);

            // Atomic stock restoration clamped to quantity_total
            if (!empty($inventoryId) && $assignedQuantity > 0) {
                $db->query(
                    'UPDATE inventory_items SET quantity_available = LEAST(quantity_total, quantity_available + ?), updated_at = ? WHERE id = ?',
                    [$assignedQuantity, date('Y-m-d H:i:s'), $inventoryId]
                );
            }

            // Revert borrowing request
            $this->borrowingModel->update($borrowing['id'], [
                'status'                => 'approved_director',
                'assigned_inventory_id' => null,
                'assigned_quantity'     => null,
                'updated_at'            => date('Y-m-d H:i:s'),
            ]);

            // Revert ticket to approved list
            $this->ticketModel->update($ticketId, [
                'status'       => 'approved',
                'status_label' => 'Approved - Awaiting Inventory Assignment',
                'current_step' => 3,
                'updated_at'   => date('Y-m-d H:i:s'),
            ]);

            $this->logModel->logAction(
                $ticketId,
                $this->currentUserId(),
                'Inventory Unassigned',
                "Unassigned inventory for borrowing request. Ticket reverted to approved list."
            );

            $db->transComplete();

            if ($db->transStatus() === false) {
                return $this->errorResponse('Transaction failed.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }

            return $this->successResponse('Inventory unassigned successfully. Ticket reverted to approved list.', [
                'borrowing_id' => $borrowing['id'],
                'status'       => 'approved_director',
            ]);
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', '[BorrowingController::unassignInventory] ' . $e->getMessage());
            return $this->errorResponse('Failed to unassign inventory.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Unit Admin marks borrowing as ready for pickup.
     * PATCH /api/v1/borrowing/{ticketId}/ready-for-pickup
     */
    public function readyForPickup(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        $unitCode = ((int) $ticket['unit_id'] === 1) ? 'FGMU' : 'LEAU';

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            return $this->forbiddenResponse("Only {$unitCode} Admin can mark ready for pickup.");
        }

        $borrowing = $this->borrowingModel->getByTicket($ticketId);
        if (!$borrowing) {
            return $this->notFoundResponse('Borrowing request not found for this ticket.');
        }

        if ($borrowing['status'] !== 'inventory_assigned') {
            return $this->errorResponse("Borrowing request must have inventory assigned first. Current status: {$borrowing['status']}.");
        }

        $body = $this->request->getJSON(true) ?? [];
        $notes = sanitize_string($body['notes'] ?? '');

        $db = Database::connect();
        $db->transStart();

        $this->borrowingModel->update($borrowing['id'], [
            'status'     => 'ready_for_pickup',
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $this->ticketModel->update($ticketId, [
            'status'       => 'processing',
            'status_label' => 'Ready for Pickup',
            // Keep scheduled (step 4) until actual pickup: the request must stay
            // in Scheduled > Borrowing Requests and out of Active > In Progress,
            // regardless of the pickup date.
            'current_step' => 4,
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        $this->logModel->logAction($ticketId, $this->currentUserId(), 'Ready for Pickup', "Marked as ready for pickup. Notes: {$notes}");

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'success',
            "Ready for Pickup",
            "Your borrowing request #{$ticketId} is ready for pickup. Please visit {$unitCode} office to collect the item(s)."
        );

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to mark ready for pickup.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->sendBorrowingEmail($ticket['user_id'], $ticketId, 'ready_for_pickup', "Your borrowing request is ready for pickup. Please visit {$unitCode} office to collect the item(s).");

        return $this->successResponse('Marked as ready for pickup.', [
            'borrowing_id' => $borrowing['id'],
            'status'       => 'ready_for_pickup',
        ]);
    }

    /**
     * LEAU Admin marks item as picked up by borrower.
     * PATCH /api/v1/borrowing/{ticketId}/pickup
     */
    public function pickup(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        $unitCode = ((int) $ticket['unit_id'] === 1) ? 'FGMU' : 'LEAU';

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            return $this->forbiddenResponse("Only {$unitCode} Admin can record pickup.");
        }

        $borrowing = $this->borrowingModel->getByTicket($ticketId);
        if (!$borrowing) {
            return $this->notFoundResponse('Borrowing request not found for this ticket.');
        }

        if ($borrowing['status'] !== 'ready_for_pickup') {
            return $this->errorResponse("Borrowing request must be ready for pickup first. Current status: {$borrowing['status']}.");
        }

        $body = $this->request->getJSON(true) ?? [];
        $pickedUpBy = sanitize_string($body['picked_up_by'] ?? $this->currentUserId());
        $notes = sanitize_string($body['notes'] ?? '');

        if (!empty($body['picked_up_by'])) {
            $userModel = new UserModel();
            if (!$userModel->find($pickedUpBy)) {
                return $this->errorResponse('Invalid picked_up_by user ID.', ['picked_up_by' => ['User not found.']], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $db = Database::connect();
        $db->transStart();

        $this->borrowingModel->update($borrowing['id'], [
            'status'       => 'picked_up',
            'picked_up_at' => date('Y-m-d H:i:s'),
            'picked_up_by' => $pickedUpBy,
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        $this->ticketModel->update($ticketId, [
            'status'       => 'processing',
            'status_label' => 'Item Picked Up',
            'current_step' => 6,
            'updated_at'   => date('Y-m-d H:i:s'),
        ]);

        $this->logModel->logAction($ticketId, $this->currentUserId(), 'Item Picked Up', "Item picked up by borrower. Notes: {$notes}");

        $this->notificationModel->createNotification(
            $ticket['user_id'],
            'info',
            "Item Picked Up",
            "You have picked up the item(s) for borrowing request #{$ticketId}. Expected return date: " . date('M d, Y', strtotime($borrowing['expected_return_date'])) . "."
        );

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to record pickup.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->successResponse('Pickup recorded.', [
            'borrowing_id' => $borrowing['id'],
            'status'       => 'picked_up',
        ]);
    }

    /**
     * Unit Admin marks item as returned.
     * PATCH /api/v1/borrowing/{ticketId}/return
     */
    public function returnItem(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        $unitCode = ((int) $ticket['unit_id'] === 1) ? 'FGMU' : 'LEAU';

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            return $this->forbiddenResponse("Only {$unitCode} Admin can record return.");
        }

        $body = $this->request->getJSON(true) ?? [];

        $returnCondition = strtolower(trim(sanitize_string($body['return_condition'] ?? 'good')));
        $returnNotes     = sanitize_string($body['return_notes'] ?? '');
        $returnedBy      = sanitize_string($body['returned_by'] ?? $this->currentUserId());

        // Validate return condition
        $validConditions = ['excellent', 'good', 'fair', 'damaged', 'lost'];
        if (!in_array($returnCondition, $validConditions, true)) {
            return $this->errorResponse('Invalid return_condition. Must be one of: excellent, good, fair, damaged, lost.', ['return_condition' => ['Invalid return condition.']], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!empty($body['returned_by'])) {
            $userModel = new UserModel();
            if (!$userModel->find($returnedBy)) {
                return $this->errorResponse('Invalid returned_by user ID.', ['returned_by' => ['User not found.']], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $restorableConditions = ['excellent', 'good', 'fair'];
        $shouldRestoreStock   = in_array($returnCondition, $restorableConditions, true);

        $db = Database::connect();
        $db->transStart();

        try {
            $borrowing = $db->query('SELECT * FROM borrowing_requests WHERE ticket_id = ? FOR UPDATE', [$ticketId])->getRowArray();
            if (!$borrowing) {
                $db->transRollback();
                return $this->notFoundResponse('Borrowing request not found for this ticket.');
            }

            if (!in_array($borrowing['status'], ['picked_up', 'overdue'], true)) {
                $db->transRollback();
                return $this->errorResponse("Borrowing request must be picked up or overdue to be returned. Current status: {$borrowing['status']}.", [], ResponseInterface::HTTP_CONFLICT);
            }

            // Restore inventory quantity ONLY for good/fair/excellent returns.
            // Lost and damaged returns stay withheld from available stock (quantity_total unchanged).
            $assignedQty = (int) ($borrowing['assigned_quantity'] ?? 0);
            if ($shouldRestoreStock && !empty($borrowing['assigned_inventory_id']) && $assignedQty > 0) {
                $db->query(
                    'UPDATE inventory_items SET quantity_available = LEAST(quantity_total, quantity_available + ?), updated_at = ? WHERE id = ?',
                    [$assignedQty, date('Y-m-d H:i:s'), $borrowing['assigned_inventory_id']]
                );
            }

            // Update borrowing request
            $this->borrowingModel->update($borrowing['id'], [
                'status'           => 'returned',
                'returned_at'      => date('Y-m-d H:i:s'),
                'returned_by'      => $returnedBy,
                'return_condition' => $returnCondition,
                'return_notes'     => $returnNotes,
                'updated_at'       => date('Y-m-d H:i:s'),
            ]);

            // Update ticket - auto archive, no rating form
            $this->ticketModel->update($ticketId, [
                'status'       => 'closed',
                'status_label' => 'Returned & Completed',
                'is_archived'  => 1,
                'completed_at' => date('Y-m-d H:i:s'),
                'current_step' => 7,
                'updated_at'   => date('Y-m-d H:i:s'),
            ]);

            $stockNote = $shouldRestoreStock ? 'Stock restored to available inventory.' : 'Stock withheld from available inventory pending review/replacement.';
            $this->logModel->logAction($ticketId, $this->currentUserId(), 'Item Returned', "Item returned. Condition: {$returnCondition}. {$stockNote} Notes: {$returnNotes}");

            $db->transComplete();

            if ($db->transStatus() === false) {
                return $this->errorResponse('Transaction failed.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }

            $this->notificationModel->createNotification(
                $ticket['user_id'],
                'success',
                "Item Returned",
                "Your borrowed item(s) for request #{$ticketId} have been returned and the request is now complete."
            );

            return $this->successResponse('Item returned and request completed.', [
                'borrowing_id'   => $borrowing['id'],
                'status'         => 'returned',
                'stock_restored' => $shouldRestoreStock,
            ]);
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', '[BorrowingController::returnItem] ' . $e->getMessage());
            return $this->errorResponse('Failed to process return.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Unit Admin cancels a borrowing request.
     * PATCH /api/v1/borrowing/{ticketId}/cancel
     */
    public function cancel(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
            return $forbidden;
        }

        $unitCode = ((int) $ticket['unit_id'] === 1) ? 'FGMU' : 'LEAU';

        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            return $this->forbiddenResponse("Only {$unitCode} Admin can cancel borrowing requests.");
        }

        $body = $this->request->getJSON(true) ?? [];
        $reason = sanitize_string($body['reason'] ?? "Cancelled by {$unitCode} Admin");

        $db = Database::connect();
        $db->transStart();

        try {
            $borrowing = $db->query('SELECT * FROM borrowing_requests WHERE ticket_id = ? FOR UPDATE', [$ticketId])->getRowArray();
            if (!$borrowing) {
                $db->transRollback();
                return $this->notFoundResponse('Borrowing request not found for this ticket.');
            }

            if (in_array($borrowing['status'], ['returned', 'cancelled', 'rejected_director'], true)) {
                $db->transRollback();
                return $this->errorResponse("Cannot cancel a borrowing request that is already {$borrowing['status']}.", [], ResponseInterface::HTTP_CONFLICT);
            }

            // Atomic stock restoration clamped to quantity_total if stock was held
            $assignedQty = (int) ($borrowing['assigned_quantity'] ?? 0);
            if (!empty($borrowing['assigned_inventory_id']) && $assignedQty > 0 && in_array($borrowing['status'], ['inventory_assigned', 'ready_for_pickup', 'picked_up', 'overdue'], true)) {
                $db->query(
                    'UPDATE inventory_items SET quantity_available = LEAST(quantity_total, quantity_available + ?), updated_at = ? WHERE id = ?',
                    [$assignedQty, date('Y-m-d H:i:s'), $borrowing['assigned_inventory_id']]
                );
            }

            $this->borrowingModel->update($borrowing['id'], [
                'status'     => 'cancelled',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);

            $this->ticketModel->update($ticketId, [
                'status'         => 'cancelled',
                'status_label'   => 'Cancelled',
                'decline_reason' => $reason,
                'is_archived'    => 1,
                'completed_at'   => date('Y-m-d H:i:s'),
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);

            $this->logModel->logAction($ticketId, $this->currentUserId(), 'Borrowing Cancelled', "Borrowing request cancelled. Reason: {$reason}");

            $db->transComplete();

            if ($db->transStatus() === false) {
                return $this->errorResponse('Transaction failed.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }

            $this->notificationModel->createNotification(
                $ticket['user_id'],
                'warning',
                "Borrowing Request Cancelled",
                "Your borrowing request #{$ticketId} has been cancelled. Reason: {$reason}"
            );

            $this->sendBorrowingEmail(
                $ticket['user_id'],
                $ticketId,
                'Borrowing Request Cancelled',
                "Your borrowing request #{$ticketId} has been cancelled. Reason: {$reason}"
            );

            // Also notify concerned unit admins if cancelled by someone else
            $unitAdmins = $db->query(
                "SELECT id FROM users WHERE role = 'admin' AND unit_id = ? AND status = 'Active'",
                [(int) $ticket['unit_id']]
            )->getResultArray();
            foreach ($unitAdmins as $uAdmin) {
                if ((string) $uAdmin['id'] !== (string) $this->currentUserId()) {
                    $this->notificationModel->createNotification(
                        $uAdmin['id'],
                        'info',
                        "Borrowing Request Cancelled",
                        "Borrowing request #{$ticketId} was cancelled. Reason: {$reason}"
                    );
                }
            }

            return $this->successResponse('Borrowing request cancelled.', [
                'borrowing_id' => $borrowing['id'],
                'status'       => 'cancelled',
            ]);
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', '[BorrowingController::cancel] ' . $e->getMessage());
            return $this->errorResponse('Failed to cancel borrowing request.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    // -------------------------------------------------------------------------
    // Read Endpoints
    // -------------------------------------------------------------------------

    /**
     * Get borrowing request by ticket ID.
     * GET /api/v1/borrowing/{ticketId}
     */
    public function getByTicket(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);

        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        // Authorization check
        $userId = $this->currentUserId();
        $role   = $this->currentUserRole();
        if ((string) $ticket['user_id'] !== (string) $userId && !$this->isStaffRole()) {
            return $this->forbiddenResponse('You do not have permission to view this borrowing request.');
        }

        if ($this->isStaffRole() && in_array($role, ['admin', 'staff'], true)) {
            if ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id'])) {
                return $forbidden;
            }
        }

        $borrowing = $this->borrowingModel->getByTicket($ticketId);
        if (!$borrowing) {
            return $this->notFoundResponse('Borrowing request not found for this ticket.');
        }

        // Get attachments
        $attachmentModel = new \App\Models\BorrowingAttachmentModel();
        $attachments = $attachmentModel->getByBorrowingRequest($borrowing['id']);

        // Get history
        $historyModel = new \App\Models\BorrowingHistoryModel();
        $history = $historyModel->getByBorrowingRequest($borrowing['id']);

        // Get assigned inventory details
        $inventory = null;
        if ($borrowing['assigned_inventory_id']) {
            $inventory = $this->inventoryModel->find($borrowing['assigned_inventory_id']);
        }

        return $this->successResponse('Borrowing request retrieved.', [
            'borrowing'   => $borrowing,
            'attachments' => $attachments,
            'history'     => $history,
            'inventory'   => $inventory,
        ]);
    }

    /**
     * Get all borrowing requests for unit admin dashboard.
     * GET /api/v1/borrowing/queue/(:segment)?status=...
     */
    public function getQueue(?string $unit = null): ResponseInterface
    {
        $unitParam = $unit ?? $this->request->getGet('unit') ?? $this->request->getGet('unit_id');
        if (empty($unitParam)) {
            $uri = $this->request->getUri();
            $segments = $uri->getSegments();
            $lastSeg = end($segments);
            if (in_array(strtolower((string)$lastSeg), ['fgmu', 'leau', 'ssu', '1', '2', '3'])) {
                $unitParam = $lastSeg;
            }
        }
        $targetUnitId = !empty($unitParam) ? $this->resolveUnitId($unitParam) : ($this->currentUserUnitId() ?? 2);
        if ($targetUnitId === null) {
            $targetUnitId = 2;
        }

        if ($forbidden = $this->assertUnitAccess($targetUnitId)) {
            return $forbidden;
        }

        $status = sanitize_string($this->request->getGet('status') ?? '');
        $page   = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = min(500, max(1, (int) ($this->request->getGet('per_page') ?? 100)));

        // Cache-throttled overdue sync (max once / 5 min) so GET polls stay read-only
        \App\Libraries\ScheduledTicketSyncService::runThrottledOverdueSync();

        $tickets = $this->borrowingModel->getQueue($status, $perPage, ($page - 1) * $perPage, $targetUnitId);

        return $this->successResponse('Borrowing queue retrieved.', [
            'borrowing_requests' => $tickets,
            'count'              => count($tickets),
            'page'               => $page,
            'per_page'           => $perPage,
        ]);
    }

    /**
     * Get overdue borrowing requests.
     * GET /api/v1/borrowing/overdue?unit=
     */
    public function getOverdue(?string $unit = null): ResponseInterface
    {
        $unitParam = $unit ?? $this->request->getGet('unit') ?? $this->request->getGet('unit_id');
        $targetUnitId = !empty($unitParam) ? $this->resolveUnitId($unitParam) : ($this->currentUserUnitId() ?? 0);

        if ($targetUnitId > 0 && ($forbidden = $this->assertUnitAccess($targetUnitId))) {
            return $forbidden;
        }

        // Cache-throttled overdue sync (max once / 5 min)
        \App\Libraries\ScheduledTicketSyncService::runThrottledOverdueSync();

        $page    = max(1, (int) ($this->request->getGet('page') ?? 1));
        $perPage = max(1, min(500, (int) ($this->request->getGet('per_page') ?? 100)));
        $offset  = ($page - 1) * $perPage;

        $overdue = $this->borrowingModel->getOverdue($targetUnitId ?: 0, $perPage, $offset);

        return $this->successResponse('Overdue borrowing requests retrieved.', [
            'overdue_requests' => $overdue,
            'count'            => count($overdue),
            'page'             => $page,
            'per_page'         => $perPage,
        ]);
    }

    /**
     * Mark overdue items (scheduled job or manual trigger).
     * POST /api/v1/borrowing/mark-overdue
     */
    public function markOverdue(): ResponseInterface
    {
        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin', 'director'], true)) {
            return $this->forbiddenResponse('You do not have permission to mark overdue items.');
        }

        $updated = $this->borrowingModel->markOverdue();

        return $this->successResponse('Overdue items marked.', [
            'updated_count' => $updated,
        ]);
    }

    // -------------------------------------------------------------------------
    // Helper Methods
    // -------------------------------------------------------------------------

    private function sendBorrowingEmail(string $userId, string $ticketId, string $statusLabel, string $message): void
    {
        try {
            $userModel = new UserModel();
            $user = $userModel->find($userId);
            if ($user && !empty($user['email'])) {
                if (array_key_exists('email_notifications_enabled', $user) && (int) $user['email_notifications_enabled'] === 0) {
                    log_message('info', "[BorrowingController::sendBorrowingEmail] Skipped — requestor opted out ({$userId})");
                    return;
                }
                $reqName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
                if (empty($reqName)) {
                    $reqName = 'Campus Member';
                }
                $emailService = new ResendEmailService();
                $emailService->sendTicketStatusUpdate($user['email'], $reqName, $ticketId, $statusLabel, $message);
            }
        } catch (\Throwable $e) {
            log_message('error', '[BorrowingController::sendBorrowingEmail] ' . $e->getMessage());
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
            log_message('error', '[BorrowingController::notifyUnitAdminsByEmail] ' . $e->getMessage());
        }
    }
}