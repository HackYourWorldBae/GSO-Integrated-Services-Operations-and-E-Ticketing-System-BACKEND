<?php

namespace App\Controllers\API;

use App\Controllers\BaseController;
use App\Models\PersonnelModel;
use App\Models\TicketModel;
use App\Models\TicketAssignmentModel;
use App\Models\TicketMaterialModel;
use App\Models\TicketLogModel;
use App\Models\NotificationModel;
use App\Models\UserModel;
use App\Libraries\ResendEmailService;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * DispatchController
 *
 * Handles admin dispatch operations: assigning personnel to approved tickets,
 * updating assignment schedules and notes, logging materials, and tracking workers.
 *
 * Endpoints:
 *  POST  /api/v1/dispatch/assign             - Assign worker to a ticket
 *  PATCH /api/v1/dispatch/assignments/:id    - Update assignment notes / schedule date
 *  POST  /api/v1/dispatch/assignments/:id/materials - Add materials to an assignment
 */
class DispatchController extends BaseController
{
    private PersonnelModel $personnelModel;
    private TicketModel $ticketModel;
    private TicketAssignmentModel $assignmentModel;
    private TicketMaterialModel $materialModel;
    private TicketLogModel $logModel;
    private NotificationModel $notificationModel;

    public function __construct()
    {
        $this->personnelModel  = new PersonnelModel();
        $this->ticketModel     = new TicketModel();
        $this->assignmentModel = new TicketAssignmentModel();
        $this->materialModel   = new TicketMaterialModel();
        $this->logModel        = new TicketLogModel();
        $this->notificationModel = new NotificationModel();
    }

    /**
     * Assign a personnel member to an approved ticket.
     *
     * Request body:
     * {
     *   ticket_id: string,
     *   personnel_id: int,
     *   implementation_date?: string,
     *   task_notes?: string,
     *   dispatcher_notes?: string
     * }
     */
    public function assign(): ResponseInterface
    {
        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'superadmin'], true)) {
            return $this->errorResponse('Unauthorized. Only Unit Heads may assign personnel.', [], ResponseInterface::HTTP_FORBIDDEN);
        }

        $body = $this->request->getJSON(true) ?? [];

        // --- Validation ---
        $ticketId    = sanitize_string($body['ticket_id'] ?? '');
        $personnelId = sanitize_string($body['personnel_id'] ?? '');

        if (empty($ticketId) || empty($personnelId)) {
            return $this->errorResponse(
                'ticket_id and personnel_id are required.',
                [],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }

        $ticket = $this->ticketModel->find($ticketId);
        if (!$ticket) {
            return $this->notFoundResponse('Ticket');
        }

        if ($forbidden = $this->assertTicketAccess($ticket)) {
            return $forbidden;
        }

        // Borrowing requests use inventory dispatch, not worker assignments
        if (\App\Libraries\BorrowingWorkflow::isBorrowingTicket($ticket)) {
            return $this->errorResponse(
                'Borrowing requests must be dispatched by allocating inventory, not assigning personnel.',
                [],
                ResponseInterface::HTTP_BAD_REQUEST
            );
        }

        if (!in_array($ticket['status'], ['approved', 'pending', 'processing'], true)) {
            return $this->errorResponse("Ticket must be approved, pending, or processing before assigning. Current status: {$ticket['status']}.");
        }

        // Enforce required scheduling for project announcements
        if (!empty($ticket['is_project'])) {
            if (empty($body['implementation_date'])) {
                return $this->errorResponse(
                    'An implementation date must be specified when dispatching workers to a scheduled project.',
                    ['implementation_date' => ['Required for project dispatches.']],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }
            if (empty($body['working_days']) || (int) $body['working_days'] < 1 || (int) $body['working_days'] > 31) {
                return $this->errorResponse(
                    'Target working days must be between 1 and 31 days when dispatching workers to a scheduled project.',
                    ['working_days' => ['Must be between 1 and 31 days.']],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }
        }

        $worker = $this->personnelModel->find($personnelId);
        if (!$worker) {
            // Check if personnelId is actually a user_id of a worker account
            $worker = $this->personnelModel->where('user_id', $personnelId)->first();
            if ($worker) {
                $personnelId = $worker['id'];
            } else {
                // Check if personnelId is an ID from users table with role worker/personnel
                $userModel = new \App\Models\UserModel();
                $matchedUser = $userModel->find($personnelId);
                if ($matchedUser && in_array($matchedUser['role'], ['worker', 'personnel'], true)) {
                    $fullName = trim("{$matchedUser['first_name']} {$matchedUser['last_name']}");
                    $workerUnitId = (int) ($matchedUser['unit_id'] ?: $ticket['unit_id']);
                    $existingPersonnel = $this->personnelModel
                        ->where('unit_id', $workerUnitId)
                        ->where('name', $fullName)
                        ->first();

                    if ($existingPersonnel) {
                        $this->personnelModel->update($existingPersonnel['id'], [
                            'user_id'    => $matchedUser['id'],
                            'updated_at' => date('Y-m-d H:i:s'),
                        ]);
                        $worker = $existingPersonnel;
                        $personnelId = $existingPersonnel['id'];
                    } else {
                        $newPid = generate_uuid();
                        $this->personnelModel->insert([
                            'id'        => $newPid,
                            'user_id'   => $matchedUser['id'],
                            'unit_id'   => $workerUnitId,
                            'name'      => $fullName,
                            'specialty' => 'General Maintenance',
                            'status'    => 'available',
                        ]);
                        $worker = $this->personnelModel->find($newPid);
                        $personnelId = $newPid;
                    }
                }
            }
        }

        if (!$worker) {
            return $this->notFoundResponse('Personnel');
        }

        // Auto-heal unlinked personnel record if a matching worker user exists
        if (empty($worker['user_id'])) {
            $workerName     = trim((string) $worker['name']);
            $normalizedName = strtolower(str_replace(' ', '', $workerName));
            $db             = \Config\Database::connect();
            $matchedUser    = $db->query(
                "SELECT * FROM users
                 WHERE role IN ('worker', 'personnel', 'staff')
                   AND (
                       CONCAT(TRIM(first_name), ' ', TRIM(last_name)) = ?
                       OR REPLACE(LOWER(CONCAT(first_name, last_name)), ' ', '') = ?
                   )
                 LIMIT 1",
                [$workerName, $normalizedName]
            )->getRowArray();

            if ($matchedUser) {
                try {
                    $this->personnelModel->update($worker['id'], [
                        'user_id'    => $matchedUser['id'],
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                    $worker['user_id'] = $matchedUser['id'];

                    // Also bind any duplicate personnel records for this worker
                    $db->query(
                        "UPDATE personnel SET user_id = ?, updated_at = ?
                         WHERE unit_id = ?
                           AND (name = ? OR REPLACE(LOWER(name), ' ', '') = ?)
                           AND (user_id IS NULL OR user_id = '')",
                        [$matchedUser['id'], date('Y-m-d H:i:s'), (int) $worker['unit_id'], $workerName, $normalizedName]
                    );
                } catch (\Throwable $ignored) {
                }
            }
        }

        if ((int) $worker['unit_id'] !== (int) $ticket['unit_id']) {
            // Cross-unit dispatch is allowed only when a live collaboration links
            // the ticket's primary unit and the worker's home unit (either side
            // may dispatch their own personnel to the joint ticket).
            $collabModel = new \App\Models\TicketCollaborationModel();
            $isCollabDispatch = $collabModel->where('ticket_id', $ticketId)
                ->whereIn('status', ['pending', 'accepted'])
                ->groupStart()
                    ->groupStart()
                        ->where('requesting_unit_id', (int) $ticket['unit_id'])
                        ->where('collaborating_unit_id', (int) $worker['unit_id'])
                    ->groupEnd()
                    ->orGroupStart()
                        ->where('requesting_unit_id', (int) $worker['unit_id'])
                        ->where('collaborating_unit_id', (int) $ticket['unit_id'])
                    ->groupEnd()
                ->groupEnd()
                ->first();
            if (!$isCollabDispatch) {
                return $this->errorResponse("Assigned worker does not belong to the ticket's unit.");
            }
            // Auto-accept a pending collaboration when the invited unit dispatches —
            // dispatching personnel is an implicit acceptance of the request.
            if (($isCollabDispatch['status'] ?? '') === 'pending'
                && (int)($isCollabDispatch['collaborating_unit_id'] ?? 0) === (int)$worker['unit_id']) {
                $collabModel->update($isCollabDispatch['id'], [
                    'status'       => 'accepted',
                    'responded_by' => $this->currentUserId(),
                    'responded_at' => date('Y-m-d H:i:s'),
                ]);
            }
        }

        $implementationDate = sanitize_string($body['implementation_date'] ?? date('Y-m-d'));
        $taskNotes          = sanitize_string($body['task_notes'] ?? '');
        $dispatcherNotes    = sanitize_string($body['dispatcher_notes'] ?? '');

        // Working days validation: strictly between 1 and 31 days (defaults to 3 working days)
        if (isset($body['working_days'])) {
            $parsedDays = (int) $body['working_days'];
            if ($parsedDays < 1 || $parsedDays > 31) {
                return $this->errorResponse(
                    'Working days must be strictly between 1 and 31 days.',
                    ['working_days' => ['Working days must be strictly between 1 and 31 days.']],
                    ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
                );
            }
        }
        $workingDays = !empty($body['working_days']) ? min(31, max(1, (int) $body['working_days'])) : 3;

        try {
            $parsedImpl = \DateTime::createFromFormat('Y-m-d', $implementationDate);
            if ($parsedImpl === false || $parsedImpl->format('Y-m-d') !== $implementationDate) {
                $parsedImpl = new \DateTime($implementationDate);
            }
            $baseDate = $parsedImpl;
        } catch (\Throwable $e) {
            return $this->errorResponse(
                'Invalid implementation_date format. Use YYYY-MM-DD.',
                ['implementation_date' => ['Invalid date format.']],
                ResponseInterface::HTTP_UNPROCESSABLE_ENTITY
            );
        }
        $targetCompletionDate = \App\Libraries\WorkCalendar::addWorkingDays($baseDate, $workingDays)->format('Y-m-d H:i:s');

        // Emergency & Priority Preemption
        $isEmergency  = (!empty($body['is_emergency']) || !empty($ticket['is_emergency'])) ? 1 : 0;
        $pauseCurrent = !empty($body['pause_current']) ? 1 : 0;
        $queueOrder   = $isEmergency ? 0 : 1;
        $assignmentStatus = $isEmergency ? 'active' : 'queued';

        $db = \Config\Database::connect();
        $db->transStart();
        $db->transException(true);

        try {
            if ($isEmergency || $pauseCurrent) {
                // Find active running assignment for this worker on OTHER tickets
                $activeAss = $db->table('ticket_assignments')
                    ->where('personnel_id', $personnelId)
                    ->where('ticket_id !=', $ticketId)
                    ->where('completed_at IS NULL')
                    ->get()->getResultArray();

                $processedPreemptedTickets = [];

                foreach ($activeAss as $ass) {
                    $preemptedTicketId = $ass['ticket_id'];

                    // Pause this worker's individual assignment
                    $db->table('ticket_assignments')
                        ->where('id', $ass['id'])
                        ->update(['status' => 'paused']);

                    if (in_array($preemptedTicketId, $processedPreemptedTickets, true)) {
                        continue;
                    }
                    $processedPreemptedTickets[] = $preemptedTicketId;

                    $preemptedTicket = $this->ticketModel->find($preemptedTicketId);
                    if (!$preemptedTicket) {
                        continue;
                    }

                    // Find ALL active assignments for this preempted ticket
                    $allTicketAssignments = $db->table('ticket_assignments')
                        ->where('ticket_id', $preemptedTicketId)
                        ->where('completed_at IS NULL')
                        ->get()->getResultArray();

                    $totalWorkersOnTicket = count($allTicketAssignments);

                    $shouldExtendTicket = false;
                    $extendReasonType   = 'solo';
                    $activeTeamWorkers  = [];
                    $dispatchedWorkers  = [];

                    if ($totalWorkersOnTicket <= 1) {
                        // Solo job ticket: sole worker is preempted to emergency, so extend timeline!
                        $shouldExtendTicket = true;
                        $extendReasonType   = 'solo';
                        $dispatchedWorkers[] = $worker['name'];
                    } else {
                        // Team job ticket: Multiple workers assigned.
                        // Rule: Only extend if ALL personnel assigned to this ticket are dispatched to emergency (or unavailable).
                        $activeRemainingCount = 0;

                        // Bulk-load co-workers and their open emergency/this-ticket assignments to avoid N+1 queries
                        $coWorkerIds = [];
                        foreach ($allTicketAssignments as $tAss) {
                            $cwId = $tAss['personnel_id'];
                            if ((string) $cwId !== (string) $personnelId && !empty($cwId)) {
                                $coWorkerIds[] = $cwId;
                            }
                        }
                        $coWorkerIds = array_values(array_unique($coWorkerIds));

                        $coWorkerMap = [];
                        $onThisEmergencySet = [];
                        $hasOtherEmergencySet = [];

                        if (!empty($coWorkerIds)) {
                            $coWorkerRows = $this->personnelModel->whereIn('id', $coWorkerIds)->findAll();
                            foreach ($coWorkerRows as $cwr) {
                                $coWorkerMap[(string) $cwr['id']] = $cwr;
                            }

                            $cwAssignments = $db->table('ticket_assignments')
                                ->select('personnel_id, ticket_id, is_emergency')
                                ->whereIn('personnel_id', $coWorkerIds)
                                ->where('completed_at IS NULL')
                                ->get()->getResultArray();
                            foreach ($cwAssignments as $cwa) {
                                $cwaPid = (string) $cwa['personnel_id'];
                                if ((string) $cwa['ticket_id'] === (string) $ticketId) {
                                    $onThisEmergencySet[$cwaPid] = true;
                                }
                                if (!empty($cwa['is_emergency'])) {
                                    $hasOtherEmergencySet[$cwaPid] = true;
                                }
                            }
                        }

                        foreach ($allTicketAssignments as $tAss) {
                            $assignedWorkerId = $tAss['personnel_id'];

                            if ((string) $assignedWorkerId === (string) $personnelId) {
                                $dispatchedWorkers[] = $worker['name'];
                                continue;
                            }

                            $cwKey = (string) $assignedWorkerId;
                            $isAlsoOnThisEmergency = !empty($onThisEmergencySet[$cwKey]);
                            $hasOtherEmergency     = !empty($hasOtherEmergencySet[$cwKey]);

                            $otherWorkerObj = $coWorkerMap[$cwKey] ?? null;
                            $otherWorkerStatus = $otherWorkerObj['status'] ?? 'available';
                            $isOnLeave = in_array($otherWorkerStatus, ['on_leave', 'On Leave'], true);
                            $isAlreadyPaused = ($tAss['status'] === 'paused');

                            if ($isAlsoOnThisEmergency || $hasOtherEmergency || $isAlreadyPaused || $isOnLeave) {
                                $dispatchedWorkers[] = $otherWorkerObj['name'] ?? 'Staff member';
                            } else {
                                $activeRemainingCount++;
                                $activeTeamWorkers[] = $otherWorkerObj['name'] ?? 'Staff member';
                            }
                        }

                        // Unless all personnels are dispatched to emergency/important ticket
                        if ($activeRemainingCount === 0) {
                            $shouldExtendTicket = true;
                            $extendReasonType   = 'all_dispatched';
                        } else {
                            $shouldExtendTicket = false;
                            $extendReasonType   = 'team_maintained';
                        }
                    }

                    if ($shouldExtendTicket) {
                        $emergencyExtensionDays = max(1, (int) ($body['extension_days'] ?? $workingDays ?? 1));

                        // Avoid duplicate extensions for the same emergency dispatch
                        $alreadyExtendedForThis = !empty($preemptedTicket['extension_reason']) &&
                            str_contains($preemptedTicket['extension_reason'], "Emergency Ticket #{$ticketId}");

                        if (!$alreadyExtendedForThis) {
                            $baseDate = !empty($preemptedTicket['extended_completion_date'])
                                ? new \DateTime($preemptedTicket['extended_completion_date'])
                                : (!empty($preemptedTicket['target_completion_date'])
                                    ? new \DateTime($preemptedTicket['target_completion_date'])
                                    : (!empty($ass['implementation_date'])
                                        ? new \DateTime($ass['implementation_date'])
                                        : new \DateTime()));

                            $newTargetDate = \App\Libraries\WorkCalendar::addWorkingDays($baseDate, $emergencyExtensionDays)->format('Y-m-d');
                            $totalDays     = (int) ($preemptedTicket['extension_days'] ?? 0) + $emergencyExtensionDays;

                            $reasonText = ($extendReasonType === 'solo')
                                ? "Solo worker {$worker['name']} preempted for Emergency Ticket #{$ticketId}"
                                : "All assigned team personnel dispatched to emergency (Emergency Ticket #{$ticketId})";

                            $this->ticketModel->update($preemptedTicketId, [
                                'status_label'             => 'Paused (Emergency Preempted)',
                                'extension_days'           => $totalDays,
                                'extended_completion_date' => $newTargetDate,
                                'extension_reason'         => $reasonText,
                                'updated_at'               => date('Y-m-d H:i:s'),
                            ]);

                            $db->table('ticket_assignments')
                                ->where('ticket_id', $preemptedTicketId)
                                ->where('completed_at IS NULL')
                                ->update(['implementation_date' => $newTargetDate]);

                            $logDetail = ($extendReasonType === 'solo')
                                ? "Timeline Extended: Target completion adjusted to {$newTargetDate} (+{$emergencyExtensionDays} working day(s)) because solo worker {$worker['name']} was dispatched to Emergency Ticket #{$ticketId}."
                                : "Timeline Extended: Target completion adjusted to {$newTargetDate} (+{$emergencyExtensionDays} working day(s)) because all assigned team personnel were dispatched to emergency response.";

                            $this->logModel->logAction(
                                $preemptedTicketId,
                                $this->currentUserId(),
                                'Timeline Extended (Emergency Preemption)',
                                $logDetail
                            );

                            $this->notificationModel->createNotification(
                                $preemptedTicket['user_id'],
                                'warning',
                                "Ticket Schedule Extended",
                                "Work is temporarily paused on ticket #{$preemptedTicketId} and target completion adjusted to {$newTargetDate} as assigned personnel is responding to an urgent emergency."
                            );
                        } else {
                            // Already extended, ensure status_label reflects paused
                            $this->ticketModel->update($preemptedTicketId, [
                                'status_label' => 'Paused (Emergency Preempted)',
                                'updated_at'   => date('Y-m-d H:i:s'),
                            ]);
                        }
                    } else {
                        // Team job with other active workers: do not extend timeline, do not pause ticket label
                        $activeNames = !empty($activeTeamWorkers) ? implode(', ', $activeTeamWorkers) : 'other personnel';
                        $logDetail = "Staff member {$worker['name']} was dispatched to Emergency Ticket #{$ticketId}. Ticket schedule remains unchanged as other assigned team personnel ({$activeNames}) continue handling the job.";

                        $this->logModel->logAction(
                            $preemptedTicketId,
                            $this->currentUserId(),
                            'Emergency Preemption (Team Maintained)',
                            $logDetail
                        );
                    }
                } // end foreach ($activeAss as $ass)
            } // end if ($isEmergency || $pauseCurrent)

            $now = date('Y-m-d H:i:s');
            $implYmd = !empty($implementationDate) ? date('Y-m-d', strtotime($implementationDate)) : date('Y-m-d');
            $todayYmd = date('Y-m-d');

            // If scheduled for today or an emergency or past, work starts immediately
            $isImmediate  = ($implYmd <= $todayYmd || $isEmergency);
            $dispatchedAt = $isImmediate ? $now : null;
            $workerStatus = $isImmediate ? 'working' : 'available';
            $statusLabel  = $isEmergency ? '🚨 Emergency / In Progress' : ($isImmediate ? 'Job Started' : 'Dispatched / Scheduled');

            // --- Insert assignment record ---
            $assignmentId = $this->assignmentModel->insert([
                'ticket_id'          => $ticketId,
                'personnel_id'       => $personnelId,
                'implementation_date'=> $implementationDate,
                'working_days'       => $workingDays,
                'task_notes'         => $taskNotes,
                'dispatcher_notes'   => $dispatcherNotes,
                'is_emergency'       => $isEmergency,
                'queue_order'        => $queueOrder,
                'status'             => $assignmentStatus,
                'assigned_at'        => $now,
                'dispatched_at'      => $dispatchedAt,
            ], true);

            // --- Update ticket status to processing & record initial material assessment ---
            $ticketUpdateData = [
                'status'                 => 'processing',
                'status_label'           => $statusLabel,
                'current_step'           => $isImmediate ? 5 : 4,
                'target_completion_date' => $targetCompletionDate,
                'project_working_days'   => $workingDays,
                'updated_at'             => $now,
            ];

            // Process Initial Material Assessment or Labor-Only designation if submitted with dispatch
            $isLaborOnly = !empty($body['is_labor_only']);
            if ($isLaborOnly) {
                $ticketUpdateData['is_labor_only']    = 1;
                $ticketUpdateData['materials_stage']  = 'assessment';
                $ticketUpdateData['materials_logged'] = 1;
                $db->query("DELETE FROM ticket_materials WHERE ticket_id = ?", [$ticketId]);
            } elseif (isset($body['materials']) && is_array($body['materials']) && !empty($body['materials'])) {
                $ticketUpdateData['is_labor_only']    = 0;
                $ticketUpdateData['materials_stage']  = 'assessment';
                $ticketUpdateData['materials_logged'] = 1;

                $db->query("DELETE FROM ticket_materials WHERE ticket_id = ?", [$ticketId]);
                $assessmentTotal = 0.0;
                foreach ($body['materials'] as $mat) {
                    $mName = sanitize_string($mat['material_name'] ?? $mat['name'] ?? '');
                    if (empty($mName)) {
                        continue;
                    }
                    $mQty       = max(0.01, (float) ($mat['quantity'] ?? 1));
                    $mUnit      = sanitize_string($mat['unit_measurement'] ?? $mat['unit'] ?? 'pcs');
                    $mPrice     = max(0.00, (float) ($mat['unit_price'] ?? $mat['price'] ?? 0));
                    $mLineTotal = isset($mat['total_price']) ? (float) $mat['total_price'] : ($mQty * $mPrice);
                    $assessmentTotal += $mLineTotal;

                    $this->materialModel->insert([
                        'ticket_id'        => $ticketId,
                        'assignment_id'    => $assignmentId,
                        'material_name'    => $mName,
                        'quantity'         => $mQty,
                        'unit_measurement' => $mUnit,
                        'unit_price'       => $mPrice,
                        'total_price'      => $mLineTotal,
                        'stage'            => 'assessment',
                        'created_at'       => $now,
                    ]);
                }
            }

            $this->ticketModel->update($ticketId, $ticketUpdateData);

            // --- Update worker status ---
            $this->personnelModel->update($personnelId, [
                'status'     => $workerStatus,
                'updated_at' => $now,
            ]);

            // --- If the ticket is a project, persist the admin-set scheduling fields ---
            if (!empty($ticket['is_project'])) {
                $projectUpdate = [
                    'updated_at'              => date('Y-m-d H:i:s'),
                    'project_target_date'     => $implementationDate,
                    'project_target_duration' => $workingDays . ' Working Days',
                ];
                $this->ticketModel->update($ticketId, $projectUpdate);
            }

            $detail = ($isEmergency ? "EMERGENCY: " : "") . "Assigned to {$worker['name']}";
            if ($implementationDate) {
                $detail .= " — scheduled for {$implementationDate} ({$workingDays} working days)";
            }
            $this->logModel->logAction($ticketId, $this->currentUserId(), 'Worker Assigned', $detail);

            $this->notificationModel->createNotification(
                $ticket['user_id'], 
                'info', 
                "Ticket Dispatched", 
                $implementationDate ? "Your ticket (#{$ticketId}) has been scheduled for {$implementationDate}." : "A worker has been assigned to your ticket (#{$ticketId})."
            );

            $db->transComplete();

            if ($db->transStatus() === false) {
                throw new \RuntimeException('Database transaction could not be completed.');
            }
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', '[DispatchController::assign] Transaction rolled back due to error: ' . $e->getMessage() . "\n" . $e->getTraceAsString());

            return $this->errorResponse(
                'Dispatch operation failed and all changes were rolled back.',
                [],
                ResponseInterface::HTTP_INTERNAL_SERVER_ERROR
            );
        }

        // --- Post-Commit: Dispatch Email Notification to Requestor ---
        try {
            $userModel = new UserModel();
            $requestor = $userModel->find($ticket['user_id']);
            if ($requestor && !empty($requestor['email'])) {
                $optedIn = !array_key_exists('email_notifications_enabled', $requestor) || (int)($requestor['email_notifications_enabled'] ?? 1) === 1;
                if ($optedIn) {
                    $reqName = trim(($requestor['first_name'] ?? '') . ' ' . ($requestor['last_name'] ?? ''));
                    if (empty($reqName)) {
                        $reqName = 'Campus Member';
                    }
                    $emailService = new ResendEmailService();
                    $dispatchMsg = $implementationDate
                        ? "Your service request #{$ticketId} ({$ticket['service_type']}) has been dispatched and scheduled for implementation on {$implementationDate}."
                        : "A service worker ({$worker['name']}) has been assigned to your request #{$ticketId} ({$ticket['service_type']}) and work is commencing.";
                    $extraInfo = [
                        'Service'         => $ticket['service_type'],
                        'Assigned Worker' => $worker['name'],
                    ];
                    if ($implementationDate) {
                        $extraInfo['Scheduled Date'] = $implementationDate;
                    }
                    $emailService->sendTicketStatusUpdate(
                        $requestor['email'],
                        $reqName,
                        $ticketId,
                        'Dispatched / Work In Progress',
                        $dispatchMsg,
                        $extraInfo
                    );
                }
            }
        } catch (\Throwable $emEx) {
            log_message('error', '[DispatchController::assign] Dispatch email failed: ' . $emEx->getMessage());
        }

        return $this->successResponse('Worker assigned successfully.', [
            'assignment_id' => $assignmentId,
            'ticket_id'     => $ticketId,
            'personnel_id'  => $personnelId,
            'status'        => 'processing',
        ], ResponseInterface::HTTP_CREATED);
    }

    /**
     * Update an assignment's schedule date or notes.
     */
    public function updateAssignment(int $assignmentId): ResponseInterface
    {
        $assignment = $this->assignmentModel->find($assignmentId);
        if (!$assignment) {
            return $this->notFoundResponse('Assignment');
        }

        $ticket = $this->ticketModel->find($assignment['ticket_id']);
        if ($ticket && ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id']))) {
            return $forbidden;
        }

        $body = $this->request->getJSON(true) ?? [];

        $updateData = [];
        if (isset($body['implementation_date'])) {
            $updateData['implementation_date'] = sanitize_string($body['implementation_date']);
        }
        if (isset($body['task_notes'])) {
            $updateData['task_notes'] = sanitize_string($body['task_notes']);
        }
        if (isset($body['dispatcher_notes'])) {
            $updateData['dispatcher_notes'] = sanitize_string($body['dispatcher_notes']);
        }

        if (!empty($updateData)) {
            $this->assignmentModel->update($assignmentId, $updateData);
            $this->logModel->logAction($assignment['ticket_id'], $this->currentUserId(), 'Assignment Updated', json_encode($updateData));
        }

        return $this->successResponse('Assignment updated.', ['assignment_id' => $assignmentId]);
    }

    /**
     * Add materials list to an assignment.
     *
     * Body: { materials: [{ name: string, quantity: number, unit: string, unit_price?: number, total_price?: number }] }
     */
    public function addMaterials(int $assignmentId): ResponseInterface
    {
        $assignment = $this->assignmentModel->find($assignmentId);
        if (!$assignment) {
            return $this->notFoundResponse('Assignment');
        }

        $ticket = $this->ticketModel->find($assignment['ticket_id']);
        if ($ticket && ($forbidden = $this->assertUnitAccess((int) $ticket['unit_id']))) {
            return $forbidden;
        }

        $body      = $this->request->getJSON(true) ?? [];
        $materials = $body['materials'] ?? [];

        if (empty($materials) || !is_array($materials)) {
            return $this->errorResponse('materials array is required.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $db = \Config\Database::connect();
        $db->transStart();

        $totalCost = 0.0;
        foreach ($materials as $mat) {
            $name = sanitize_string($mat['name'] ?? $mat['material_name'] ?? '');
            if (empty($name)) {
                continue;
            }

            $qty   = max(0.01, (float) ($mat['quantity'] ?? 1));
            $unit  = sanitize_string($mat['unit'] ?? $mat['unit_measurement'] ?? 'pcs');
            $price = max(0.00, (float) ($mat['unit_price'] ?? $mat['price'] ?? 0));
            $lineTotal = isset($mat['total_price']) ? (float) $mat['total_price'] : ($qty * $price);
            $totalCost += $lineTotal;

            $this->materialModel->insert([
                'ticket_id'        => $assignment['ticket_id'],
                'assignment_id'    => $assignmentId,
                'material_name'    => $name,
                'quantity'         => $qty,
                'unit_measurement' => $unit,
                'unit_price'       => $price,
                'total_price'      => $lineTotal,
                'created_at'       => date('Y-m-d H:i:s'),
            ]);
        }

        $this->ticketModel->update($assignment['ticket_id'], [
            'materials_logged' => 1,
            'updated_at'       => date('Y-m-d H:i:s'),
        ]);

        $this->logModel->logAction($assignment['ticket_id'], $this->currentUserId(), 'Materials Added', count($materials) . ' material(s) listed. Total: ₱' . number_format($totalCost, 2));

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to save materials.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->successResponse('Materials added.', [
            'assignment_id' => $assignmentId,
            'ticket_id'     => $assignment['ticket_id'],
            'total_cost'    => $totalCost
        ], ResponseInterface::HTTP_CREATED);
    }

    /**
     * Start a job (Admin).
     * Updates the assignment to working, sets ticket step to 4 or 5, and changes personnel statuses.
     *
     * Body: { ticket_id }
     */
    public function startJob(): ResponseInterface
    {
        $role = $this->currentUserRole();
        if (!in_array($role, ['admin', 'worker', 'superadmin'], true)) {
            return $this->errorResponse('Unauthorized. Only Unit Heads or field workers may start a job.', [], ResponseInterface::HTTP_FORBIDDEN);
        }

        $body = $this->request->getJSON(true) ?? [];
        $ticketId = sanitize_string($body['ticket_id'] ?? '');

        if (!$ticketId) {
            return $this->errorResponse('ticket_id is required.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $ticket = $this->ticketModel->find($ticketId);
        if (!$ticket) return $this->notFoundResponse('Ticket');

        if ($role === 'worker') {
            if (!$this->isWorkerAssignedToTicket($ticketId, (string) $this->currentUserId())) {
                return $this->forbiddenResponse('You can only start jobs assigned to you.');
            }
        } elseif ($forbidden = $this->assertTicketAccess($ticket)) {
            return $forbidden;
        }

        if (!empty($ticket['is_archived'])) {
            return $this->errorResponse('Cannot start an archived ticket.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!in_array($ticket['status'] ?? '', ['approved', 'processing'], true)) {
            return $this->errorResponse("Cannot start job for ticket in status '{$ticket['status']}'.", [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $borrowingModel = new \App\Models\BorrowingRequestModel();
        if ($borrowingModel->hasBorrowingRequest($ticketId)) {
            return $this->errorResponse('Borrowing requests cannot be started as field jobs.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Only the requesting (primary) unit may start a collab ticket early.
        // Collaborating units dispatch + auto-start via schedule, but cannot
        // force-start the joint ticket.
        $collabModel = new \App\Models\TicketCollaborationModel();
        if ($collabModel->hasLiveCollaboration($ticketId)) {
            $userUnitId = $this->currentUserUnitId();
            if ($userUnitId && (int)$ticket['unit_id'] !== $userUnitId
                && !in_array($this->currentUserRole(), ['director', 'superadmin'], true)) {
                return $this->forbiddenResponse('Only the requesting unit may start a collaboration ticket early. Your dispatched personnel will auto-start on the implementation date.');
            }
        }

        $assignments = $this->assignmentModel->getByTicket($ticketId);
        if (empty($assignments)) {
            return $this->errorResponse('Cannot start a job without assigned personnel.', [], ResponseInterface::HTTP_UNPROCESSABLE_ENTITY);
        }

        $now          = date('Y-m-d H:i:s');
        $today        = date('Y-m-d');
        $workerStatus = 'working';
        $statusLabel  = 'Job Started';

        $db = \Config\Database::connect();
        $db->transStart();

        // Set ticket status to processing and step to 5 (Job Started)
        $this->ticketModel->update($ticketId, [
            'status'               => 'processing',
            'status_label'         => $statusLabel,
            'current_step'         => 5,
            'project_actual_start' => $today,
            'updated_at'           => $now,
        ]);

        // Update personnel status and stamp dispatched_at (full datetime) & implementation_date (Y-m-d)
        foreach ($assignments as $assignment) {
            if (!empty($assignment['personnel_id'])) {
                $this->personnelModel->update($assignment['personnel_id'], [
                    'status'     => $workerStatus,
                    'updated_at' => $now,
                ]);
            }

            $this->assignmentModel->update($assignment['id'], [
                'dispatched_at'       => $now,
                'implementation_date' => $today,
            ]);
        }

        $this->logModel->logAction($ticketId, $this->currentUserId(), 'Job Started', "Job actively started.");

        $db->transComplete();

        if ($db->transStatus() === false) {
            return $this->errorResponse('Failed to start job.', [], ResponseInterface::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->successResponse('Job started successfully.');
    }
}
