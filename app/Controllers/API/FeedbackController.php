<?php

namespace App\Controllers\API;

use App\Controllers\BaseController;
use App\Models\TicketFeedbackModel;
use App\Models\TicketModel;
use App\Models\TicketLogModel;
use App\Models\NotificationModel;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Database;

/**
 * FeedbackController
 *
 * Handles post-completion evaluation and rating submission from requestors.
 *
 * Endpoints:
 *  POST /api/v1/feedback          - Submit feedback for a completed ticket
 *  GET  /api/v1/feedback/:ticketId - Get feedback for a specific ticket
 */
class FeedbackController extends BaseController
{
    use Concerns\TicketEnrichmentTrait;

    private TicketFeedbackModel $feedbackModel;
    private TicketModel $ticketModel;
    private TicketLogModel $logModel;
    private NotificationModel $notificationModel;

    public function __construct()
    {
        $this->feedbackModel = new TicketFeedbackModel();
        $this->ticketModel   = new TicketModel();
        $this->logModel      = new TicketLogModel();
        $this->notificationModel = new NotificationModel();
    }

    /**
     * Submit a performance evaluation for a completed ticket.
     *
     * Body: {
     *   ticket_id: string,
     *   completion_status: 'early' | 'on-time' | 'beyond-time' | 'not-completed',
     *   courtesy_rating: 1-5,
     *   quality_rating: 1-5,
     *   efficiency_rating: 1-5,
     *   timeliness_rating: 1-5,
     *   cleanliness_rating: 1-5,
     *   delay_reasons?: [reason_code, ...],
     *   remarks?: string
     * }
     */
    public function submit(): ResponseInterface
    {
        $body   = $this->request->getJSON(true) ?? [];
        $userId = $this->currentUserId();

        // --- Validate ticket_id ---
        $rawTicketId = $body['ticket_id'] ?? null;
        if ($rawTicketId !== null && !is_string($rawTicketId) && !is_numeric($rawTicketId)) {
            return $this->errorResponse('ticket_id must be a valid string.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }
        $ticketId = sanitize_string($rawTicketId !== null ? (string) $rawTicketId : '');
        if (empty($ticketId)) {
            return $this->errorResponse('ticket_id is required.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $ticket = $this->ticketModel->find($ticketId);
        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        // Only requestor who owns the ticket can submit feedback
        if ($ticket['user_id'] !== $userId) {
            return $this->forbiddenResponse('You can only submit feedback for your own tickets.');
        }

        if (!in_array($ticket['status'], ['resolved', 'closed'], true)) {
            return $this->errorResponse('Feedback can only be submitted for completed tickets.');
        }

        // Check for duplicate feedback
        $existing = $this->feedbackModel->getByTicket($ticketId);
        if ($existing) {
            return $this->errorResponse('Feedback has already been submitted for this ticket.');
        }

        // --- Validate Remarks (Mandatory Policy) ---
        $rawRemarks = $body['remarks'] ?? '';
        if (!is_string($rawRemarks) && !is_numeric($rawRemarks)) {
            return $this->errorResponse('remarks must be a valid string.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }
        $remarks = trim(sanitize_string((string) $rawRemarks));
        if ($remarks === '') {
            return $this->errorResponse('Remarks are required for evaluation. Please provide your comments or feedback.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        // --- Validate Ratings ---
        $ratingFields        = ['quality_rating', 'efficiency_rating', 'timeliness_rating'];
        $rawCompletionStatus = $body['completion_status'] ?? 'on-time';
        if (!is_string($rawCompletionStatus)) {
            return $this->errorResponse('Invalid completion_status value.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }
        $completionStatus = sanitize_string($rawCompletionStatus);

        $validCompletionStatuses = ['early', 'on-time', 'beyond-time', 'not-completed'];
        if (!in_array($completionStatus, $validCompletionStatuses, true)) {
            return $this->errorResponse('Invalid completion_status value.');
        }

        $ratings = [
            'courtesy_rating'    => 0,
            'cleanliness_rating' => 0,
        ];
        foreach ($ratingFields as $field) {
            $val = (int) ($body[$field] ?? 0);
            if ($completionStatus !== 'not-completed') {
                if ($val < 1 || $val > 5) {
                    return $this->errorResponse("Rating '{$field}' must be between 1 and 5.");
                }
            } else {
                $val = 0; // Not completed implies no star rating
            }
            $ratings[$field] = $val;
        }
        // Preserve explicitly submitted optional dimensions (clamped 0-5)
        foreach (['courtesy_rating', 'cleanliness_rating'] as $optField) {
            if (isset($body[$optField]) && $completionStatus !== 'not-completed') {
                $optVal = (int) $body[$optField];
                if ($optVal >= 1 && $optVal <= 5) {
                    $ratings[$optField] = $optVal;
                }
            }
        }

        $db = Database::connect();
        try {
            $db->transStart();

            // --- Insert Feedback ---
            $feedbackId = $this->feedbackModel->insert(array_merge([
                'ticket_id'         => $ticketId,
                'user_id'           => $userId,
                'completion_status' => $completionStatus,
                'remarks'           => $remarks,
                'created_at'        => date('Y-m-d H:i:s'),
            ], $ratings), true);

            if (!$feedbackId) {
                $db->transRollback();
                return $this->errorResponse('Failed to save feedback. Please try again.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }

            // --- Insert Delay Reasons (bridge table, 3NF) ---
            $delayReasons = $body['delay_reasons'] ?? [];
            if (!empty($delayReasons) && is_array($delayReasons)) {
                foreach ($delayReasons as $reasonCode) {
                    if (!is_string($reasonCode) && !is_numeric($reasonCode)) {
                        continue;
                    }
                    $code   = sanitize_string((string) $reasonCode);
                    $reason = $db->query("SELECT id FROM feedback_delay_reasons WHERE reason_code = ?", [$code])->getRowArray();

                    if ($reason) {
                        $db->query(
                            "INSERT IGNORE INTO ticket_feedback_delay_items (feedback_id, delay_reason_id) VALUES (?, ?)",
                            [$feedbackId, $reason['id']]
                        );
                    }
                }
            }

            // --- Archival state determination ---
            $unitId = (int) $ticket['unit_id'];
            $materialsCount = $db->query("SELECT COUNT(*) as cnt FROM ticket_materials WHERE ticket_id = ?", [$ticketId])->getRowArray()['cnt'] ?? 0;
            $materialsLogged = !empty($ticket['materials_logged']) || ($materialsCount > 0);
            
            $isArchived  = 0;
            $status      = 'resolved';
            $statusLabel = 'Awaiting User Rating';

            if ($unitId === 3) {
                // SSU does not require material logging
                $isArchived  = 1;
                $status      = 'closed';
                $statusLabel = 'Closed';
            } else {
                // FGMU & LEAU: automatically close after admin marked job done & inputted materials
                if ($materialsLogged || $ticket['status'] === 'resolved' || (int) ($ticket['current_step'] ?? 0) >= 6) {
                    $isArchived  = 1;
                    $status      = 'closed';
                    $statusLabel = 'Closed';
                } else {
                    $isArchived  = 0;
                    $status      = 'resolved';
                    $statusLabel = 'Awaiting User Rating';
                }
            }

            $updateTicket = [
                'is_archived'  => $isArchived,
                'status'       => $status,
                'status_label' => $statusLabel,
                'updated_at'   => date('Y-m-d H:i:s'),
            ];
            if ($status === 'closed') {
                $updateTicket['current_step']        = ($unitId === 3) ? 5 : 7;
                $updateTicket['verification_status'] = 'verified_closed';
                $updateTicket['verified_by_user_id'] = $userId;
                $updateTicket['verified_at']         = date('Y-m-d H:i:s');

                // Complete any active assignments and safely release workers
                $db->table('ticket_assignments')
                   ->where('ticket_id', $ticketId)
                   ->where('completed_at IS NULL')
                   ->update(['completed_at' => date('Y-m-d H:i:s'), 'status' => 'completed']);

                $this->releaseWorkersAfterTicketClosure($ticketId, $userId);
            }

            $this->ticketModel->update($ticketId, $updateTicket);

            $db->transComplete();

            if ($db->transStatus() === false) {
                return $this->errorResponse('Failed to save feedback. Please try again.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
            }
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', '[FeedbackController::submit] Failed for ticket ' . $ticketId . ': ' . $e->getMessage());
            return $this->errorResponse('Failed to save feedback. Please try again.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        $this->logModel->logAction($ticketId, $userId, 'Feedback Submitted', "Rating: {$completionStatus}");

        $admins = $db->query("SELECT id FROM users WHERE role = 'admin' AND unit_id = ?", [$ticket['unit_id']])->getResultArray();
        foreach($admins as $admin) {
            $this->notificationModel->createNotification(
                $admin['id'], 
                'info', 
                "Feedback Received", 
                "User has submitted feedback for Ticket #{$ticketId}."
            );
        }

        return $this->successResponse('Feedback submitted successfully.', [
            'feedback_id' => $feedbackId,
            'ticket_id'   => $ticketId,
        ], ResponseInterface::HTTP_CREATED);
    }

    /**
     * Get feedback for a specific ticket.
     */
    public function show(string $ticketId): ResponseInterface
    {
        $ticket = $this->ticketModel->find($ticketId);
        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        $currentUserId = $this->currentUserId();
        $isOwner       = (string) ($ticket['user_id'] ?? '') === (string) $currentUserId;
        if (!$isOwner && $this->assertTicketAccess($ticket) !== null) {
            return $this->forbiddenResponse('You do not have permission to view feedback for this ticket.');
        }

        $feedback = $this->feedbackModel->getByTicket($ticketId);

        if (!$feedback) {
            return $this->successResponse('No feedback submitted yet.', ['feedback' => null]);
        }

        // Fetch delay reasons
        $db      = Database::connect();
        $reasons = $db->query("
            SELECT fdr.reason_code, fdr.reason_label
            FROM ticket_feedback_delay_items tfdi
            JOIN feedback_delay_reasons fdr ON fdr.id = tfdi.delay_reason_id
            WHERE tfdi.feedback_id = ?
        ", [$feedback['id']])->getResultArray();

        $feedback['delay_reasons'] = $reasons;

        return $this->successResponse('Feedback retrieved.', ['feedback' => $feedback]);
    }
}
