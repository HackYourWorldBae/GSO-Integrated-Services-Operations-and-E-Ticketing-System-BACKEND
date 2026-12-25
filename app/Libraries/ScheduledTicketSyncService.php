<?php

namespace App\Libraries;

use App\Models\BorrowingRequestModel;
use App\Models\TicketLogModel;
use Config\Database;

/**
 * ScheduledTicketSyncService
 *
 * Centralizes bulk, non-N+1 background synchronization for:
 *  - Auto-starting step-4 scheduled tickets (regular & collaboration) when implementation_date <= today
 *  - Marking picked-up borrowing requests overdue when expected_return_date < today
 *  - Self-healing misdispatched borrowing tickets (throttled)
 *
 * Invoked directly by Spark cron commands (`tickets:auto-start`, `borrowing:mark-overdue`)
 * AND safely cache-throttled from GET endpoints so deployments without cron stay functional
 * without running write mutations on every poll.
 */
class ScheduledTicketSyncService
{
    public const DEFAULT_AUTO_START_TTL = 300; // 5 minutes
    public const DEFAULT_OVERDUE_TTL    = 300; // 5 minutes
    public const DEFAULT_HEAL_TTL       = 1800; // 30 minutes

    /**
     * Run auto-start sync at most once per TTL window per unit.
     */
    public static function runThrottledAutoStart(?int $unitId = null, ?string $actorUserId = null, int $ttlSeconds = self::DEFAULT_AUTO_START_TTL): int
    {
        $cacheKey = 'auto_start_sync_' . ($unitId !== null ? $unitId : 'all');
        try {
            if (cache()->get($cacheKey) !== null) {
                return 0;
            }
            cache()->save($cacheKey, time(), $ttlSeconds);
        } catch (\Throwable $e) {
            // Proceed even if cache adapter is unavailable
        }

        return self::autoStartDueTickets($unitId, $actorUserId);
    }

    /**
     * Run borrowing overdue sync at most once per TTL window.
     */
    public static function runThrottledOverdueSync(int $ttlSeconds = self::DEFAULT_OVERDUE_TTL): int
    {
        $cacheKey = 'borrowing_overdue_sync';
        try {
            if (cache()->get($cacheKey) !== null) {
                return 0;
            }
            cache()->save($cacheKey, time(), $ttlSeconds);
        } catch (\Throwable $e) {
            // Proceed
        }

        try {
            return (new BorrowingRequestModel())->markOverdue();
        } catch (\Throwable $e) {
            log_message('error', '[ScheduledTicketSyncService::runThrottledOverdueSync] ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Run misdispatched-borrowing self-heal at most once per 30 minutes per unit.
     */
    public static function runThrottledHealMisdispatched(?int $unitId = null, int $ttlSeconds = self::DEFAULT_HEAL_TTL): void
    {
        $cacheKey = 'heal_misdispatched_borrowing_' . ($unitId !== null ? $unitId : 'all');
        try {
            if (cache()->get($cacheKey) !== null) {
                return;
            }
            cache()->save($cacheKey, time(), $ttlSeconds);
        } catch (\Throwable $e) {
            // Proceed
        }

        BorrowingWorkflow::healMisdispatchedBorrowingTickets($unitId);
    }

    /**
     * Bulk-start all due step-4 scheduled tickets (excluding borrowing tickets).
     * Returns the number of tickets transitioned to step 5 ('Job Started').
     */
    public static function autoStartDueTickets(?int $unitId = null, ?string $actorUserId = null): int
    {
        try {
            $db    = Database::connect();
            $today = date('Y-m-d');
            $now   = date('Y-m-d H:i:s');

            // 1. Find candidate step-4 processing tickets that have at least one due implementation_date
            $builder = $db->table('tickets t')
                ->select('t.id, t.service_type, MIN(ta.implementation_date) AS earliest_impl_date')
                ->join('ticket_assignments ta', 'ta.ticket_id = t.id', 'inner')
                ->where('t.status', 'processing')
                ->where('t.current_step', 4)
                ->where('ta.completed_at IS NULL')
                ->where('ta.implementation_date IS NOT NULL')
                ->where('ta.implementation_date !=', '')
                ->where('ta.implementation_date <=', $today)
                ->groupBy('t.id, t.service_type');

            if ($unitId !== null) {
                $builder->where('t.unit_id', $unitId);
            }

            $candidates = $builder->get()->getResultArray();
            if (empty($candidates)) {
                return 0;
            }

            // 2. Bulk-check borrowing_requests to exclude borrowing tickets (moved only by pickup)
            $candIds = array_column($candidates, 'id');
            $borrowingSet = [];
            if ($db->tableExists('borrowing_requests')) {
                $bRows = $db->table('borrowing_requests')
                    ->select('ticket_id')
                    ->whereIn('ticket_id', $candIds)
                    ->get()
                    ->getResultArray();
                foreach ($bRows as $br) {
                    $borrowingSet[(string) $br['ticket_id']] = true;
                }
            }

            $dueIds = [];
            $implDateByTicket = [];
            foreach ($candidates as $cand) {
                $tid = (string) $cand['id'];
                if (isset($borrowingSet[$tid]) || BorrowingWorkflow::isBorrowingService($cand['service_type'] ?? null)) {
                    continue;
                }
                $dueIds[] = $tid;
                $implDateByTicket[$tid] = substr((string) ($cand['earliest_impl_date'] ?? ''), 0, 10);
            }

            if (empty($dueIds)) {
                return 0;
            }

            // 3. Bulk-load all open assignments for due tickets
            $assignRows = $db->table('ticket_assignments')
                ->select('id, ticket_id, personnel_id, dispatched_at')
                ->whereIn('ticket_id', $dueIds)
                ->where('completed_at IS NULL')
                ->get()
                ->getResultArray();

            // 4. Bulk-update tickets to step 5 / 'Job Started'
            $db->table('tickets')
                ->whereIn('id', $dueIds)
                ->update([
                    'status_label' => 'Job Started',
                    'current_step' => 5,
                    'updated_at'   => $now,
                ]);

            // 5. Bulk-update personnel status -> 'working' & stamp dispatched_at on assignments
            $personnelIds = [];
            $dispatchUpdates = [];
            foreach ($assignRows as $ar) {
                if (!empty($ar['personnel_id'])) {
                    $personnelIds[] = $ar['personnel_id'];
                }
                if (empty($ar['dispatched_at'])) {
                    $implDate = $implDateByTicket[(string) $ar['ticket_id']] ?? '';
                    $dispatchedTime = ($implDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $implDate))
                        ? $implDate . ' 08:00:00'
                        : $now;
                    $dispatchUpdates[] = [
                        'id'            => $ar['id'],
                        'dispatched_at' => $dispatchedTime,
                    ];
                }
            }

            if (!empty($personnelIds)) {
                $db->table('personnel')
                    ->whereIn('id', array_values(array_unique($personnelIds)))
                    ->update([
                        'status'     => 'working',
                        'updated_at' => $now,
                    ]);
            }

            if (!empty($dispatchUpdates)) {
                $db->table('ticket_assignments')->updateBatch($dispatchUpdates, 'id');
            }

            // 6. Log transitions (via TicketLogModel to respect details/notes column)
            $logModel = new TicketLogModel();
            foreach ($dueIds as $tid) {
                $logModel->logAction(
                    $tid,
                    $actorUserId,
                    'Job Started',
                    'System automatically started the job based on implementation date.'
                );
            }

            return count($dueIds);
        } catch (\Throwable $e) {
            log_message('error', '[ScheduledTicketSyncService::autoStartDueTickets] ' . $e->getMessage());
            return 0;
        }
    }
}
