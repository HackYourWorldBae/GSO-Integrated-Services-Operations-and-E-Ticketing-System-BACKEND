<?php

namespace App\Commands;

use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use Config\Database;

class BackfillAuditLogs extends BaseCommand
{
    protected $group       = 'Maintenance';
    protected $name        = 'audit:backfill-logs';
    protected $description = 'One-time idempotent backfill of ticket_logs for legacy databases where ticket_logs is empty';
    protected $usage       = 'audit:backfill-logs';

    public function run(array $params)
    {
        $db = Database::connect();
        $existingLogs = (int) $db->table('ticket_logs')->countAllResults();
        if ($existingLogs > 0) {
            CLI::write("ticket_logs already contains {$existingLogs} row(s). Skipping backfill.", 'cyan');
            return;
        }

        $tickets = $db->table('tickets')
            ->select('id, user_id, status, title, service_type, decline_reason, submitted_at, reviewed_at, reviewed_by, completed_at, updated_at')
            ->orderBy('submitted_at', 'ASC')
            ->get()
            ->getResultArray();

        if (empty($tickets)) {
            CLI::write('No tickets found to backfill.', 'cyan');
            return;
        }

        $batch = [];
        foreach ($tickets as $t) {
            $subTime     = !empty($t['submitted_at']) ? $t['submitted_at'] : (!empty($t['updated_at']) ? $t['updated_at'] : date('Y-m-d H:i:s'));
            $serviceName = !empty($t['service_type']) ? $t['service_type'] : (!empty($t['title']) ? $t['title'] : 'Service Request');

            $batch[] = [
                'ticket_id'  => $t['id'],
                'user_id'    => !empty($t['user_id']) ? $t['user_id'] : null,
                'action'     => 'Ticket Submitted',
                'details'    => 'Initial service ticket submission: ' . $serviceName,
                'created_at' => $subTime,
            ];

            $status = strtolower((string) ($t['status'] ?? ''));
            if ($status !== '' && $status !== 'pending') {
                $actionName = 'Status Updated';
                $details    = 'Ticket status progressed to: ' . ucfirst(str_replace('_', ' ', $status));
                $actor      = !empty($t['reviewed_by']) ? $t['reviewed_by'] : null;
                $actionTime = !empty($t['reviewed_at']) ? $t['reviewed_at'] : date('Y-m-d H:i:s', strtotime($subTime) + 1800);

                if ($status === 'declined') {
                    $actionName = 'Ticket Declined';
                    $details    = 'Ticket declined. Reason: ' . (!empty($t['decline_reason']) ? $t['decline_reason'] : 'Requirements incomplete or out of operational scope.');
                } elseif (in_array($status, ['approved', 'in_progress', 'ongoing', 'active', 'processing'], true)) {
                    $actionName = 'Ticket Approved';
                    $details    = 'Ticket approved for operations and scheduling';
                } elseif (in_array($status, ['completed', 'closed', 'resolved'], true)) {
                    $actionName = 'Ticket Completed';
                    $details    = 'Work order successfully completed, inspected, and signed off.';
                    $actionTime = !empty($t['completed_at']) ? $t['completed_at'] : date('Y-m-d H:i:s', strtotime($subTime) + 7200);
                }

                $batch[] = [
                    'ticket_id'  => $t['id'],
                    'user_id'    => $actor,
                    'action'     => $actionName,
                    'details'    => $details,
                    'created_at' => $actionTime,
                ];
            }
        }

        $db->transStart();
        foreach (array_chunk($batch, 250) as $chunk) {
            $db->table('ticket_logs')->insertBatch($chunk);
        }
        $db->transComplete();

        if ($db->transStatus() === false) {
            CLI::error('Audit log backfill transaction failed.');
            return;
        }

        CLI::write('Backfilled ' . count($batch) . ' audit log row(s).', 'green');
    }
}
