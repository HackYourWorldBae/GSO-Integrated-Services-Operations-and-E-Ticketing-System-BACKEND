<?php

namespace App\Controllers\API\Concerns;

use Config\Database;
use App\Libraries\BorrowingWorkflow;

/**
 * TicketEnrichmentTrait - shared ticket enrichment helpers.
 *
 * Methods moved verbatim from TicketController (bodies untouched):
 *  enrichTickets, buildMaterialsMap, buildDetailMap, buildAttachmentMap,
 *  buildAssignmentMap, formatServicesList.
 * Host controllers must define UNIT_MAP and the model properties copied
 * from the original TicketController header.
 */
trait TicketEnrichmentTrait
{
    // -------------------------------------------------------------------------
    // Private Helpers
    // -------------------------------------------------------------------------

    /**
     * Enrich a list of tickets with their unit-specific details.
     * Uses a single query per detail type to avoid N+1 queries.
     */
    private function enrichTickets(array $tickets): array
    {
        if (empty($tickets)) {
            return $tickets;
        }

        $ticketIds = array_column($tickets, 'id');
        $db        = Database::connect();

        // Load all relevant detail records in bulk
        $fgmuDetails  = $this->buildDetailMap($db, 'fgmu_ticket_details',      'ticket_id', $ticketIds);
        $leauDetails  = $this->buildDetailMap($db, 'leau_ticket_details',      'ticket_id', $ticketIds);
        $ssuIrDetails = $this->buildDetailMap($db, 'ssu_incident_details',     'ticket_id', $ticketIds);
        $assignmentsData = $this->buildAssignmentMap($db, $ticketIds);
        $assignments     = $assignmentsData['single'] ?? [];
        $assignmentsList = $assignmentsData['all'] ?? [];
        $feedbacks             = $this->buildDetailMap($db, 'ticket_feedbacks',         'ticket_id', $ticketIds);
        $materialsMap          = $this->buildMaterialsMap($db, $ticketIds);
        $requiredMaterialsMap  = $this->buildRequiredMaterialsMap($db, $ticketIds);
        // Borrowing requests (one row per ticket via ticket_id UQ) so ticket
        // lists + full-info modals can show item / purpose / schedule.
        $borrowingMap    = $this->buildDetailMap($db, 'borrowing_requests',     'ticket_id', $ticketIds);

        // Map dispatch logs to find which user dispatched/assigned workers
        $dispatchLogsMap = [];
        if (!empty($ticketIds)) {
            $tPlaceholders = implode(',', array_fill(0, count($ticketIds), '?'));
            $dispatchLogRows = $db->query("
                SELECT ticket_id, user_id, created_at 
                FROM ticket_logs 
                WHERE action = 'Worker Assigned' AND ticket_id IN ({$tPlaceholders})
                ORDER BY id DESC
            ", $ticketIds)->getResultArray();
            foreach ($dispatchLogRows as $dLog) {
                if (!isset($dispatchLogsMap[$dLog['ticket_id']])) {
                    $dispatchLogsMap[$dLog['ticket_id']] = $dLog;
                }
            }
        }
        $dispatcherUserIds = array_column($dispatchLogsMap, 'user_id');

        // Load user/requester profiles in bulk for tickets (including staff who escalated, reviewed, or dispatched)
        $userIds = array_filter(array_unique(array_merge(
            array_column($tickets, 'user_id'),
            array_column($tickets, 'escalated_by'),
            array_column($tickets, 'reviewed_by'),
            $dispatcherUserIds
        )));
        $usersMap = [];
        if (!empty($userIds)) {
            $userRows = $db->table('users')
                           ->select('id, first_name, last_name, name_extension, email, role as requester_role, role, unit_id, signature_path, student_id_number, student_type, employee_type, organization_name, college, contact_number as requester_contact')
                           ->whereIn('id', $userIds)
                           ->get()
                           ->getResultArray();
            foreach ($userRows as $u) {
                $usersMap[$u['id']] = $u;
            }
        }

        // Enrich SSU Incident Reports with 3NF bridge table arrays (incidents, information, roles)
        if (!empty($ssuIrDetails)) {
            $irIds = array_keys($ssuIrDetails);
            $placeholders = implode(',', array_fill(0, count($irIds), '?'));

            $typeRows = $db->query("
                SELECT i.ticket_id, t.type_name 
                FROM ssu_incident_type_items i 
                JOIN ssu_incident_types t ON t.id = i.incident_type_id 
                WHERE i.ticket_id IN ({$placeholders})
            ", $irIds)->getResultArray();

            $issueRows = $db->query("
                SELECT i.ticket_id, t.issue_name 
                FROM ssu_incident_issue_items i 
                JOIN ssu_incident_issues t ON t.id = i.issue_id 
                WHERE i.ticket_id IN ({$placeholders})
            ", $irIds)->getResultArray();

            $roleRows = $db->query("
                SELECT i.ticket_id, t.role_name 
                FROM ssu_incident_role_items i 
                JOIN ssu_incident_roles t ON t.id = i.role_id 
                WHERE i.ticket_id IN ({$placeholders})
            ", $irIds)->getResultArray();

            foreach ($ssuIrDetails as $id => &$detail) {
                $detail['incidents']   = array_values(array_column(array_filter($typeRows,  fn($r) => $r['ticket_id'] === $id), 'type_name'));
                $detail['information'] = array_values(array_column(array_filter($issueRows, fn($r) => $r['ticket_id'] === $id), 'issue_name'));
                $detail['roles']       = array_values(array_column(array_filter($roleRows,  fn($r) => $r['ticket_id'] === $id), 'role_name'));
                $detail['reportedBy']  = [
                    'printedName' => $detail['reporter_name'] ?? '',
                    'signature'   => $detail['reporter_signature'] ?? '',
                    'roles'       => $detail['roles'],
                ];
            }
            unset($detail);
        }

        $attachmentsMap = $this->buildAttachmentMap($db, $ticketIds);

        foreach ($tickets as &$ticket) {
            $id = $ticket['id'];
            $ticket['unit_id'] = (int) $ticket['unit_id'];
            
            // Critical for frontend timeline and categorizations
            $ticket['unit_code'] = array_search($ticket['unit_id'], self::UNIT_MAP) ?: null;

            $ticket['details'] = match((int) $ticket['unit_id']) {
                1       => $fgmuDetails[$id]  ?? ($borrowingMap[$id] ?? null),
                2       => $leauDetails[$id]  ?? ($borrowingMap[$id] ?? null),
                3       => $ssuIrDetails[$id] ?? null,
                default => null,
            };

            // Attach user/requester profile
            $u = $usersMap[$ticket['user_id']] ?? null;
            if ($u) {
                if (empty($ticket['first_name']))        $ticket['first_name']        = $u['first_name'];
                if (empty($ticket['last_name']))         $ticket['last_name']         = $u['last_name'];
                if (empty($ticket['email']))             $ticket['email']             = $u['email'];
                if (empty($ticket['requester_role']))    $ticket['requester_role']    = $u['requester_role'];
                if (empty($ticket['student_id_number'])) $ticket['student_id_number'] = $u['student_id_number'];
                if (empty($ticket['requester_contact'])) $ticket['requester_contact'] = $u['requester_contact'];
                if (empty($ticket['contact_number']))    $ticket['contact_number']    = $u['requester_contact'];
                if (empty($ticket['student_type']))      $ticket['student_type']      = $u['student_type'] ?? null;
                if (empty($ticket['organization_name'])) $ticket['organization_name'] = $u['organization_name'] ?? null;
                if (empty($ticket['college']))           $ticket['college']           = $u['college'] ?? null;
                $uExt = !empty($u['name_extension']) ? (' ' . trim($u['name_extension'])) : '';
                $ticket['requester'] = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '') . $uExt);
                $ticket['requestedBy'] = $ticket['requester'];
                $ticket['requested_by'] = $ticket['requester'];
                $ticket['user'] = $u;
            } else if (!empty($ticket['first_name']) || !empty($ticket['last_name'])) {
                $dirExt = !empty($ticket['name_extension']) ? (' ' . trim($ticket['name_extension'])) : '';
                $ticket['requester'] = trim(($ticket['first_name'] ?? '') . ' ' . ($ticket['last_name'] ?? '') . $dirExt);
                $ticket['requestedBy'] = $ticket['requester'];
                $ticket['requested_by'] = $ticket['requester'];
                if (empty($ticket['contact_number']) && !empty($ticket['requester_contact'])) {
                    $ticket['contact_number'] = $ticket['requester_contact'];
                }
            }

            // Normalize nature of work and job particulars
            if (empty($ticket['service']) && !empty($ticket['service_type'])) {
                $ticket['service'] = $ticket['service_type'];
            }
            if (empty($ticket['job_description']) && !empty($ticket['description'])) {
                $ticket['job_description'] = $ticket['description'];
            }

            $ticket['assignment']          = $assignments[$id] ?? null;
            $ticket['assignments']         = $assignmentsList[$id] ?? [];
            $ticket['borrowing']           = $borrowingMap[$id] ?? null;

            // Flatten borrowing request particulars directly onto ticket
            if (!empty($ticket['borrowing'])) {
                $b = $ticket['borrowing'];
                $ticket['item_name_requested']  = $b['item_name_requested'] ?? null;
                $ticket['item_model_requested'] = $b['item_model_requested'] ?? null;
                $ticket['quantity_needed']      = $b['quantity_needed'] ?? null;
                $ticket['assigned_quantity']    = $b['assigned_quantity'] ?? null;
                $ticket['date_needed']          = $b['date_needed'] ?? null;
                $ticket['expected_return_date'] = $b['expected_return_date'] ?? null;
                $ticket['purpose_project']      = $b['purpose_project'] ?? null;
                $ticket['borrowing_status']     = $b['status'] ?? null;
                $ticket['returned_at']          = $b['returned_at'] ?? null;
                $ticket['return_condition']     = $b['return_condition'] ?? null;
                $ticket['return_notes']         = $b['return_notes'] ?? null;
                if (empty($ticket['description']) && !empty($b['purpose_project'])) {
                    $ticket['description'] = $b['purpose_project'];
                }
            }

            $ticket['attachments']         = $attachmentsMap[$id] ?? [];
            $ticket['feedback']            = $feedbacks[$id] ?? null;
            $ticket['materials']           = $materialsMap[$id] ?? [];
            $ticket['total_material_cost'] = array_sum(array_column($ticket['materials'], 'total_price'));
            $ticket['is_labor_only']       = !empty($ticket['is_labor_only']) ? 1 : 0;
            $ticket['materials_stage']     = !empty($ticket['materials_stage']) && $ticket['materials_stage'] !== 'none'
                ? $ticket['materials_stage']
                : ($ticket['is_labor_only'] ? 'assessment' : (!empty($ticket['materials']) ? ($ticket['materials'][0]['stage'] ?? 'assessment') : 'none'));
            $ticket['materials_logged']    = !empty($ticket['materials_logged']) || !empty($ticket['materials']) || $ticket['is_labor_only'];

            // Ocular Required Materials (pre-approval materials needed when GSO stock is short/empty)
            $reqMaterials = $requiredMaterialsMap[$id] ?? [];
            $ticket['required_materials']              = $reqMaterials;
            $rawReqStatus                              = $ticket['required_materials_status'] ?? 'none';
            $ticket['required_materials_status']       = !empty($rawReqStatus) && $rawReqStatus !== 'none'
                ? $rawReqStatus
                : (!empty($reqMaterials) ? 'awaiting_requestor' : 'none');
            $ticket['required_materials_notes']        = $ticket['required_materials_notes'] ?? null;
            $ticket['required_materials_requested_at'] = $ticket['required_materials_requested_at'] ?? null;
            $ticket['required_materials_requested_by'] = $ticket['required_materials_requested_by'] ?? null;
            $ticket['required_materials_confirmed_at'] = $ticket['required_materials_confirmed_at'] ?? null;
            $ticket['required_materials_confirmed_by'] = $ticket['required_materials_confirmed_by'] ?? null;
            $ticket['requestor_materials_note']        = $ticket['requestor_materials_note'] ?? null;

            // Director Escalation tracking
            $ticket['is_escalated_to_director'] = !empty($ticket['is_escalated_to_director']) ? 1 : 0;
            $ticket['escalation_reason']        = $ticket['escalation_reason'] ?? null;
            $ticket['escalated_at']             = $ticket['escalated_at'] ?? null;
            $ticket['escalated_by']             = $ticket['escalated_by'] ?? null;
            $escUser = !empty($ticket['escalated_by']) ? ($usersMap[$ticket['escalated_by']] ?? null) : null;
            $ticket['escalated_by_name']        = $escUser ? trim(($escUser['first_name'] ?? '') . ' ' . ($escUser['last_name'] ?? '')) : null;

            // Ocular Inspection status tracking (FGMU & LEAU Job Requests)
            $hasInspectionNotation = !empty($ticket['staff_notation']) && (
                str_contains(strtolower($ticket['staff_notation']), 'ocular inspection scheduled') ||
                str_contains(strtolower($ticket['staff_notation']), '[set for ocular inspection') ||
                str_contains(strtolower($ticket['staff_notation']), '[ocular inspection scheduled')
            );
            $ticket['is_under_inspection'] = (!empty($ticket['is_under_inspection']) || $hasInspectionNotation) ? 1 : 0;

            // Defensively normalize borrowing ticket status_label so it never shows "Queued for Dispatch"
            $isBorrowingTicket = BorrowingWorkflow::isBorrowingTicket($ticket);

            if ($isBorrowingTicket) {
                $rawLabel = (string) ($ticket['status_label'] ?? '');
                $bStatus  = (string) ($ticket['borrowing']['status'] ?? '');
                $tStatus  = (string) ($ticket['status'] ?? '');

                if ($rawLabel === 'Queued for Dispatch' || empty($rawLabel) || in_array($tStatus, ['approved', 'approved_director'], true)) {
                    if ($bStatus !== '') {
                        $ticket['status_label'] = \App\Libraries\BorrowingWorkflow::getTicketStatusLabel($bStatus, $tStatus);
                    } else {
                        $ticket['status_label'] = in_array($tStatus, ['approved', 'approved_director'], true)
                            ? 'Approved - Awaiting Inventory Assignment'
                            : 'Pending Approval';
                    }
                }
            }

            $isIncidentReport = (($ticket['service_type'] ?? '') === 'Incident Report')
                || (($ticket['title'] ?? '') === 'Incident Report')
                || !empty($ticket['details']['incident_date']);

            $firstAssign = (!empty($ticket['assignments']) && is_array($ticket['assignments']))
                ? ($ticket['assignments'][0] ?? null)
                : null;

            $hasSchedule = !empty($ticket['assignment']['working_days']) 
                || !empty($ticket['project_working_days']) 
                || !empty($firstAssign['working_days'])
                || !empty($ticket['assignment']['implementation_date'])
                || !empty($firstAssign['implementation_date'])
                || !empty($ticket['project_target_date']);

            $isUnscheduled = ($isIncidentReport && !$hasSchedule)
                || in_array($ticket['status'], ['pending', 'declined', 'cancelled'], true)
                || !$hasSchedule;

            $ticket['working_days']        = $isUnscheduled ? null : (!empty($ticket['assignment']['working_days']) 
                ? (int) $ticket['assignment']['working_days'] 
                : (!empty($firstAssign['working_days'])
                    ? (int) $firstAssign['working_days']
                    : (!empty($ticket['project_working_days']) 
                        ? (int) $ticket['project_working_days'] 
                        : null)));
            $ticket['implementation_date'] = $isUnscheduled ? null : ($ticket['assignment']['implementation_date'] 
                ?? ($firstAssign['implementation_date'] ?? null)
                ?? ($ticket['project_target_date'] ?? null)
                ?? ($ticket['target_completion_date'] ?? null));
            $ticket['assigned_worker']     = $isUnscheduled ? null : ($ticket['assignment']['personnel_name'] ?? ($firstAssign['personnel_name'] ?? null));
            $ticket['assigned_profession'] = $isUnscheduled ? null : ($ticket['assignment']['specialty'] ?? ($firstAssign['specialty'] ?? null));

            $ticket['extension_days']           = $isUnscheduled ? 0 : (int) ($ticket['extension_days'] ?? 0);
            $ticket['extended_completion_date'] = $isUnscheduled ? null : ($ticket['extended_completion_date'] ?? null);
            $ticket['extension_reason']         = $isUnscheduled ? null : ($ticket['extension_reason'] ?? null);
            $ticket['overtime_hours']           = $isUnscheduled ? 0.0 : (float) ($ticket['overtime_hours'] ?? 0.0);
            $ticket['is_extended']              = !$isUnscheduled && (($ticket['extension_days'] > 0) || !empty($ticket['extended_completion_date']));
            $ticket['effective_target_date']    = $isUnscheduled ? null : (!empty($ticket['extended_completion_date'])
                ? $ticket['extended_completion_date']
                : (!empty($ticket['assignment']['implementation_date'])
                    ? $ticket['assignment']['implementation_date']
                    : (!empty($ticket['project_target_date']) ? $ticket['project_target_date'] : null)));

            $ticket['accomplishment_report_path'] = $ticket['accomplishment_report_path'] ?? null;
            $ticket['accomplishment_notes']       = $ticket['accomplishment_notes'] ?? null;
            $ticket['verification_status']        = $ticket['verification_status'] ?? 'pending_report';
            $ticket['verified_by_user_id']        = $ticket['verified_by_user_id'] ?? null;
            $ticket['verified_at']                = $ticket['verified_at'] ?? null;
            $ticket['target_completion_date']     = $isUnscheduled ? null : ($ticket['target_completion_date'] ?? null);
            $ticket['is_emergency']               = (int) ($ticket['is_emergency'] ?? 0);
            $ticket['is_vip']                     = (int) ($ticket['is_vip'] ?? 0);

            // Compute business working hours (skipping weekends & holidays)
            $startTimeStr = $ticket['assignment']['dispatched_at'] 
                ?? $ticket['project_actual_start'] 
                ?? $ticket['assignment']['implementation_date'] 
                ?? $ticket['assignment']['assigned_at'] 
                ?? null;

            if ($startTimeStr && in_array($ticket['status'], ['processing', 'resolved', 'closed'], true)) {
                try {
                    // If date-only string (e.g. YYYY-MM-DD), anchor to standard work start hour (8:00 AM)
                    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($startTimeStr))) {
                        $startTimeStr = trim($startTimeStr) . ' 08:00:00';
                    }
                    $startDt = new \DateTime($startTimeStr);
                    $endDt   = !empty($ticket['completed_at']) 
                        ? new \DateTime($ticket['completed_at']) 
                        : new \DateTime();

                    $ticket['computed_working_hours'] = \App\Libraries\WorkCalendar::calculateWorkingHours(
                        $startDt,
                        $endDt,
                        $ticket['overtime_hours']
                    );
                    $ticket['computed_working_duration'] = \App\Libraries\WorkCalendar::formatDuration(
                        $ticket['computed_working_hours'],
                        $ticket['overtime_hours']
                    );
                } catch (\Exception $e) {
                    $ticket['computed_working_hours']    = 0.0;
                    $ticket['computed_working_duration'] = 'N/A';
                }
            } else {
                $ticket['computed_working_hours']    = null;
                $ticket['computed_working_duration'] = null;
            }

            // Expose cancellation_reason for cancelled tickets
            $isCancelled = ($ticket['status'] === 'cancelled') || str_contains(strtolower((string) ($ticket['status_label'] ?? '')), 'cancel');
            $ticket['cancellation_reason'] = $ticket['cancellation_reason'] 
                ?? ($isCancelled ? ($ticket['decline_reason'] ?? null) : null);

            // Reviewer / Approver profile
            $revUser = !empty($ticket['reviewed_by']) ? ($usersMap[$ticket['reviewed_by']] ?? null) : null;
            if ($revUser) {
                $rExt = !empty($revUser['name_extension']) ? (' ' . trim($revUser['name_extension'])) : '';
                $ticket['reviewed_by_user'] = [
                    'id'            => $revUser['id'],
                    'first_name'    => $revUser['first_name'],
                    'last_name'     => $revUser['last_name'],
                    'name_extension'=> $revUser['name_extension'] ?? null,
                    'name'          => trim(($revUser['first_name'] ?? '') . ' ' . ($revUser['last_name'] ?? '') . $rExt),
                    'role'          => $revUser['role'] ?? $revUser['requester_role'],
                    'unit_id'       => $revUser['unit_id'] ?? null,
                    'signature_url' => !empty($revUser['signature_path']) ? base_url('api/v1/auth/signature/' . $revUser['id']) : null,
                ];
                $ticket['reviewer_name'] = $ticket['reviewed_by_user']['name'];
                $ticket['reviewer_role'] = $ticket['reviewed_by_user']['role'];
            } else {
                $ticket['reviewed_by_user'] = null;
                $ticket['reviewer_name']    = null;
                $ticket['reviewer_role']    = null;
            }

            // Dispatcher / Issuer profile
            $dispLog = $dispatchLogsMap[$id] ?? null;
            $dispUser = ($dispLog && !empty($dispLog['user_id'])) ? ($usersMap[$dispLog['user_id']] ?? null) : null;
            if ($dispUser) {
                $dExt = !empty($dispUser['name_extension']) ? (' ' . trim($dispUser['name_extension'])) : '';
                $ticket['dispatched_by_user'] = [
                    'id'            => $dispUser['id'],
                    'first_name'    => $dispUser['first_name'],
                    'last_name'     => $dispUser['last_name'],
                    'name_extension'=> $dispUser['name_extension'] ?? null,
                    'name'          => trim(($dispUser['first_name'] ?? '') . ' ' . ($dispUser['last_name'] ?? '') . $dExt),
                    'role'          => $dispUser['role'] ?? $dispUser['requester_role'],
                    'unit_id'       => $dispUser['unit_id'] ?? null,
                    'signature_url' => !empty($dispUser['signature_path']) ? base_url('api/v1/auth/signature/' . $dispUser['id']) : null,
                    'dispatched_at' => $dispLog['created_at'] ?? null,
                ];
                $ticket['dispatcher_name'] = $ticket['dispatched_by_user']['name'];
                $ticket['dispatcher_role'] = $ticket['dispatched_by_user']['role'];
            } else {
                $ticket['dispatched_by_user'] = null;
                $ticket['dispatcher_name']    = null;
                $ticket['dispatcher_role']    = null;
            }
        }
        unset($ticket);

        return $tickets;
    }

    /**
     * Query ticket_materials and return a map keyed by ticket_id.
     */
    private function buildMaterialsMap(\CodeIgniter\Database\ConnectionInterface $db, array $ticketIds): array
    {
        if (empty($ticketIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ticketIds), '?'));
        $rows = $db->query("
            SELECT tm.*, COALESCE(tm.ticket_id, ta.ticket_id) AS matched_ticket_id
            FROM ticket_materials tm
            LEFT JOIN ticket_assignments ta ON ta.id = tm.assignment_id
            WHERE tm.ticket_id IN ({$placeholders}) OR ta.ticket_id IN ({$placeholders})
            ORDER BY tm.id ASC
        ", array_merge($ticketIds, $ticketIds))->getResultArray();

        $map = [];
        foreach ($rows as $row) {
            $tId = $row['matched_ticket_id'];
            $row['quantity']    = (float) ($row['quantity'] ?? 1);
            $row['unit_price']  = (float) ($row['unit_price'] ?? 0);
            $row['total_price'] = (float) ($row['total_price'] ?? ($row['quantity'] * $row['unit_price']));
            $map[$tId][] = $row;
        }

        return $map;
    }

    /**
     * @var array<string, bool>
     */
    private static array $requiredMaterialsTableCache = [];

    /**
     * Query ticket_required_materials and return a map keyed by ticket_id.
     */
    private function buildRequiredMaterialsMap(\CodeIgniter\Database\ConnectionInterface $db, array $ticketIds): array
    {
        if (empty($ticketIds)) {
            return [];
        }

        $dbKey = (string) ($db->database ?? 'default') . ':ticket_required_materials';
        if (!array_key_exists($dbKey, self::$requiredMaterialsTableCache)) {
            self::$requiredMaterialsTableCache[$dbKey] = $db->tableExists('ticket_required_materials');
        }
        if (!self::$requiredMaterialsTableCache[$dbKey]) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ticketIds), '?'));
        $rows = $db->query("
            SELECT trm.*
            FROM ticket_required_materials trm
            WHERE trm.ticket_id IN ({$placeholders})
            ORDER BY trm.id ASC
        ", $ticketIds)->getResultArray();

        $map = [];
        foreach ($rows as $row) {
            $tId = $row['ticket_id'];
            $row['id']                    = (int) ($row['id'] ?? 0);
            $row['catalog_material_id']   = isset($row['catalog_material_id']) && $row['catalog_material_id'] !== null ? (int) $row['catalog_material_id'] : null;
            $row['quantity']              = (float) ($row['quantity'] ?? 1);
            $row['gso_available_qty']     = isset($row['gso_available_qty']) && $row['gso_available_qty'] !== null ? (int) $row['gso_available_qty'] : null;
            $row['is_requestor_provided'] = !empty($row['is_requestor_provided']) ? 1 : 0;
            $map[$tId][] = $row;
        }

        return $map;
    }

    /**
     * Query a detail table and return a map keyed by ticket_id.
     */
    private function buildDetailMap(\CodeIgniter\Database\ConnectionInterface $db, string $table, string $keyColumn, array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        // Security: table/column identifiers cannot be bound as parameters, so
        // restrict them to the known detail tables (all internal callers pass
        // fixed literals; see enrichTickets above).
        $allowedTables = [
            'fgmu_ticket_details'  => ['ticket_id'],
            'leau_ticket_details'  => ['ticket_id'],
            'ssu_incident_details' => ['ticket_id'],
            'ticket_feedbacks'     => ['ticket_id'],
            'borrowing_requests'   => ['ticket_id'],
        ];
        if (!isset($allowedTables[$table]) || !in_array($keyColumn, $allowedTables[$table], true)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $db->query("SELECT * FROM {$table} WHERE {$keyColumn} IN ({$placeholders})", $ids)->getResultArray();

        $map = [];
        foreach ($rows as $row) {
            $map[$row[$keyColumn]] = $row;
        }

        return $map;
    }

    /**
     * Query attachments and return a grouped map keyed by ticket_id.
     */
    private function buildAttachmentMap(\CodeIgniter\Database\ConnectionInterface $db, array $ticketIds): array
    {
        if (empty($ticketIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ticketIds), '?'));
        $rows = $db->query("SELECT * FROM ticket_attachments WHERE ticket_id IN ({$placeholders})", $ticketIds)->getResultArray();

        $map = [];
        foreach ($rows as $row) {
            $map[$row['ticket_id']][] = $row;
        }

        return $map;
    }

    /**
     * Query ticket_assignments and return a map keyed by ticket_id with single & full list formats.
     */
    private function buildAssignmentMap(\CodeIgniter\Database\ConnectionInterface $db, array $ticketIds): array
    {
        if (empty($ticketIds)) {
            return ['single' => [], 'all' => []];
        }

        $placeholders = implode(',', array_fill(0, count($ticketIds), '?'));

        $rows = $db->query("
            SELECT ta.*, p.name AS personnel_name, p.specialty AS specialty, p.specialty AS profession, NULL AS personnel_contact,
                   p.unit_id AS worker_unit_id, u.code AS worker_unit_code, u.name AS worker_unit_name
            FROM ticket_assignments ta
            LEFT JOIN personnel p ON p.id = ta.personnel_id
            LEFT JOIN units u ON u.id = p.unit_id
            WHERE ta.ticket_id IN ({$placeholders})
            ORDER BY ta.assigned_at ASC
        ", $ticketIds)->getResultArray();

        $map = [];
        $listMap = [];
        foreach ($rows as $row) {
            $tId = $row['ticket_id'];
            $listMap[$tId][] = $row;
            $pName = trim((string)($row['personnel_name'] ?? ''));
            $pSpec = trim((string)($row['specialty'] ?? ''));

            if (isset($map[$tId])) {
                if ($pName !== '') {
                    $existingNames = array_map('trim', explode(',', (string)$map[$tId]['personnel_name']));
                    if (!in_array($pName, $existingNames, true)) {
                        $map[$tId]['personnel_name'] .= ', ' . $pName;
                    }
                }
                if ($pSpec !== '') {
                    $existingSpecs = array_map('trim', explode(',', (string)($map[$tId]['specialty'] ?? '')));
                    if (!in_array($pSpec, $existingSpecs, true)) {
                        $currentSpec = trim((string)($map[$tId]['specialty'] ?? ''));
                        $map[$tId]['specialty'] = $currentSpec !== '' ? $currentSpec . ', ' . $pSpec : $pSpec;
                        $map[$tId]['profession'] = $map[$tId]['specialty'];
                    }
                }
                if (!empty($row['implementation_date'])) {
                    $map[$tId]['implementation_date'] = $row['implementation_date'];
                }
                if (!empty($row['working_days'])) {
                    $map[$tId]['working_days'] = $row['working_days'];
                }
                if (!empty($row['task_notes'])) {
                    $map[$tId]['task_notes'] = $row['task_notes'];
                }
                if (!empty($row['dispatcher_notes'])) {
                    $map[$tId]['dispatcher_notes'] = $row['dispatcher_notes'];
                }
            } else {
                $map[$tId] = $row;
                $map[$tId]['personnel_name'] = $pName;
                $map[$tId]['specialty'] = $pSpec;
                $map[$tId]['profession'] = $pSpec;
            }
        }

        return ['single' => $map, 'all' => $listMap];
    }

    private function formatServicesList(array $services): string
    {
        if (empty($services)) {
            return '';
        }

        $formatted = [];
        $count = count($services);
        
        foreach (array_values($services) as $i => $service) {
            $service = trim($service);
            if ($i < $count - 1) {
                $service = preg_replace('/(?:\s+Works?|\s+works?)$/i', '', $service);
            }
            $formatted[] = $service;
        }
        
        return implode(', ', $formatted);
    }

    /**
     * Strip internal staff documents (Job Order forms, material slips, accomplishment reports)
     * from the requester's ticket attachments view.
     *
     * @param array<int, array<string, mixed>> $tickets
     */
    protected function filterRequesterAttachments(array &$tickets): void
    {
        $restrictedKeywords = [
            'job order', 'job request form', 'joborder', 'work order',
            'receipt slip', 'material slip', 'materials slip', 'accomplishment',
        ];

        foreach ($tickets as &$ticket) {
            if (empty($ticket['attachments'])) {
                continue;
            }

            $ticket['attachments'] = array_values(array_filter($ticket['attachments'], function ($att) use ($restrictedKeywords) {
                $name = strtolower(str_replace(['-', '_'], ' ', (string) ($att['file_name'] ?? '')));
                foreach ($restrictedKeywords as $keyword) {
                    if (strpos($name, $keyword) !== false) {
                        return false;
                    }
                }
                return true;
            }));
        }
        unset($ticket);
    }

    /**
     * Strip strictly internal staff/operational fields before returning tickets to non-staff requesters.
     * Preserves reviewed_by_user and dispatched_by_user (used by FGMU DOCX generation on close),
     * required_materials, staff_notation, borrowing, feedback, and filtered attachments.
     *
     * @param array<int, array<string, mixed>> $tickets
     */
    protected function sanitizeTicketsForRequester(array &$tickets): void
    {
        $internalRootFields = [
            'is_vip',
            'escalation_reason',
            'escalated_by',
            'escalated_by_name',
            'escalated_at',
            'accomplishment_report_path',
            'accomplishment_notes',
            'total_material_cost',
        ];

        $sensitiveUserFields = [
            'signature_path',
            'id_card_image',
            'id_selfie_image',
        ];

        $internalAssignmentFields = [
            'dispatcher_notes',
            'task_notes',
        ];

        foreach ($tickets as &$ticket) {
            foreach ($internalRootFields as $field) {
                unset($ticket[$field]);
            }
            $ticket['materials'] = [];

            if (isset($ticket['assignment']) && is_array($ticket['assignment'])) {
                foreach ($internalAssignmentFields as $field) {
                    unset($ticket['assignment'][$field]);
                }
            }

            if (isset($ticket['assignments']) && is_array($ticket['assignments'])) {
                foreach ($ticket['assignments'] as &$assignment) {
                    if (is_array($assignment)) {
                        foreach ($internalAssignmentFields as $field) {
                            unset($assignment[$field]);
                        }
                    }
                }
                unset($assignment);
            }

            if (isset($ticket['user']) && is_array($ticket['user'])) {
                foreach ($sensitiveUserFields as $field) {
                    unset($ticket['user'][$field]);
                }
            }
        }
        unset($ticket);
    }

    /**
     * Safely release workers assigned to a ticket after completion/closure/feedback.
     * Preserves on_leave/inactive/retired statuses, checks other active assignments,
     * and resumes any emergency-preempted paused assignment.
     */
    protected function releaseWorkersAfterTicketClosure(string $ticketId, ?string $actorUserId = null): void
    {
        $db             = Database::connect();
        $personnelModel = new \App\Models\PersonnelModel();
        $logModel       = new \App\Models\TicketLogModel();

        $assignments = $db->table('ticket_assignments')
            ->where('ticket_id', $ticketId)
            ->get()
            ->getResultArray();

        $personnelIds = array_values(array_unique(array_filter(array_column($assignments, 'personnel_id'))));
        if (empty($personnelIds)) {
            return;
        }

        // Bulk-load personnel records
        $workerRows = $personnelModel->whereIn('id', $personnelIds)->findAll();
        $workersMap = [];
        foreach ($workerRows as $w) {
            $workersMap[(string) $w['id']] = $w;
        }

        // Filter out workers who should keep their administrative status
        $eligibleIds = [];
        foreach ($personnelIds as $pid) {
            $w = $workersMap[(string) $pid] ?? null;
            if ($w && !in_array($w['status'], ['on_leave', 'inactive', 'retired'], true)) {
                $eligibleIds[] = $pid;
            }
        }
        if (empty($eligibleIds)) {
            return;
        }

        // Bulk-load all other open assignments for eligible workers
        $otherOpenRows = $db->table('ticket_assignments')
            ->whereIn('personnel_id', $eligibleIds)
            ->where('ticket_id !=', $ticketId)
            ->where('completed_at IS NULL')
            ->get()
            ->getResultArray();

        $otherByPersonnel = [];
        $pausedIdsToResume = [];
        $pausedTicketIds = [];
        foreach ($otherOpenRows as $other) {
            $otherByPersonnel[(string) $other['personnel_id']][] = $other;
            if (($other['status'] ?? '') === 'paused') {
                $pausedIdsToResume[] = $other['id'];
                $pausedTicketIds[] = $other['ticket_id'];
            }
        }

        $now = date('Y-m-d H:i:s');
        if (!empty($pausedIdsToResume)) {
            $db->table('ticket_assignments')
                ->whereIn('id', array_values(array_unique($pausedIdsToResume)))
                ->update(['status' => 'active']);
        }

        // Resume any tickets that no longer have paused assignments
        if (!empty($pausedTicketIds)) {
            $uniquePausedTickets = array_values(array_unique($pausedTicketIds));
            $stillPausedRows = $db->table('ticket_assignments')
                ->select('ticket_id')
                ->whereIn('ticket_id', $uniquePausedTickets)
                ->where('status', 'paused')
                ->where('completed_at IS NULL')
                ->groupBy('ticket_id')
                ->get()
                ->getResultArray();
            $stillPausedSet = array_flip(array_column($stillPausedRows, 'ticket_id'));

            $ticketsToResume = [];
            foreach ($uniquePausedTickets as $ptId) {
                if (!isset($stillPausedSet[$ptId])) {
                    $ticketsToResume[] = $ptId;
                }
            }

            if (!empty($ticketsToResume)) {
                $preemptedRows = $db->table('tickets')
                    ->select('id')
                    ->whereIn('id', $ticketsToResume)
                    ->where('status_label', 'Paused (Emergency Preempted)')
                    ->get()
                    ->getResultArray();
                $preemptedIds = array_column($preemptedRows, 'id');

                if (!empty($preemptedIds)) {
                    $db->table('tickets')
                        ->whereIn('id', $preemptedIds)
                        ->update([
                            'status_label' => 'Job Started',
                            'updated_at'   => $now,
                        ]);

                    foreach ($preemptedIds as $resumedTid) {
                        $logModel->logAction(
                            $resumedTid,
                            $actorUserId,
                            'Status Changed',
                            "Work resumed from emergency preemption as personnel returned from completed Ticket #{$ticketId}."
                        );
                    }
                }
            }
        }

        // Batch-update personnel statuses (working vs available)
        $workingIds = [];
        $availableIds = [];
        foreach ($eligibleIds as $pid) {
            $hasRunning = false;
            foreach ($otherByPersonnel[(string) $pid] ?? [] as $other) {
                $st = $other['status'] ?? '';
                if ($st === 'paused' || $st === 'active') {
                    $hasRunning = true;
                    break;
                }
            }
            if ($hasRunning) {
                $workingIds[] = $pid;
            } else {
                $availableIds[] = $pid;
            }
        }

        if (!empty($workingIds)) {
            $db->table('personnel')
                ->whereIn('id', $workingIds)
                ->update(['status' => 'working', 'updated_at' => $now]);
        }
        if (!empty($availableIds)) {
            $db->table('personnel')
                ->whereIn('id', $availableIds)
                ->update(['status' => 'available', 'updated_at' => $now]);
        }
    }
}
