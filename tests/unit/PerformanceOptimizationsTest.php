<?php

declare(strict_types=1);

use App\Libraries\BorrowingWorkflow;
use App\Libraries\DateRangeHelper;
use App\Libraries\ScheduledTicketSyncService;
use CodeIgniter\Test\CIUnitTestCase;

final class PerformanceOptimizationsTest extends CIUnitTestCase
{
    public function testDateRangeHelperBuildsHalfOpenPeriodBounds(): void
    {
        $yearBounds = DateRangeHelper::buildPeriodBounds('year', 2026);
        $this->assertSame(['start' => '2026-01-01 00:00:00', 'end' => '2027-01-01 00:00:00'], $yearBounds);

        $q4Bounds = DateRangeHelper::buildPeriodBounds('quarter', 2026, 4);
        $this->assertSame(['start' => '2026-10-01 00:00:00', 'end' => '2027-01-01 00:00:00'], $q4Bounds);

        $decBounds = DateRangeHelper::buildPeriodBounds('month', 2026, null, 12);
        $this->assertSame(['start' => '2026-12-01 00:00:00', 'end' => '2027-01-01 00:00:00'], $decBounds);

        $dayBounds = DateRangeHelper::buildPeriodBounds('day', null, null, null, '2026-12-24');
        $this->assertSame(['start' => '2026-12-24 00:00:00', 'end' => '2026-12-25 00:00:00'], $dayBounds);

        $this->assertNull(DateRangeHelper::buildPeriodBounds('all'));
    }

    public function testDateRangeHelperCoalesceRangePreservesFallbackSemantics(): void
    {
        $bounds = ['start' => '2026-05-01 00:00:00', 'end' => '2026-06-01 00:00:00'];
        $binds  = [];
        $sql    = DateRangeHelper::coalesceRange(['tm.created_at', 't.completed_at', 't.submitted_at'], $bounds, $binds);

        $this->assertStringContainsString('tm.created_at >= ? AND tm.created_at < ?', $sql);
        $this->assertStringContainsString('tm.created_at IS NULL AND t.completed_at >= ? AND t.completed_at < ?', $sql);
        $this->assertStringContainsString('tm.created_at IS NULL AND t.completed_at IS NULL AND t.submitted_at >= ? AND t.submitted_at < ?', $sql);
        $this->assertCount(6, $binds);
    }

    public function testBorrowingWorkflowSkipsDbFallbackWhenPreloadedNull(): void
    {
        // Even with a bogus ticket ID that would normally trigger a DB query,
        // preloading 'borrowing' => null MUST short-circuit cleanly to false.
        $ticket = [
            'id'           => 'FGMU-TIC-999999-2026',
            'service_type' => 'Electrical Repair',
            'borrowing'    => null,
        ];
        $this->assertFalse(BorrowingWorkflow::isBorrowingTicket($ticket));

        // Explicit $allowDbFallback = false also short-circuits even without the key.
        $ticketNoKey = [
            'id'           => 'FGMU-TIC-999998-2026',
            'service_type' => 'Plumbing',
        ];
        $this->assertFalse(BorrowingWorkflow::isBorrowingTicket($ticketNoKey, false));

        // Still returns true when borrowing relation is present.
        $ticketBorrow = [
            'id'           => 'LEAU-TIC-1-2026',
            'service_type' => 'General',
            'borrowing'    => ['status' => 'pending'],
        ];
        $this->assertTrue(BorrowingWorkflow::isBorrowingTicket($ticketBorrow));
    }

    public function testAppConfigParsesProxyIpsFromEnvironment(): void
    {
        $prevIps    = getenv('APP_PROXY_IPS');
        $prevHeader = getenv('APP_PROXY_HEADER');

        putenv('APP_PROXY_IPS=10.0.0.1, 172.16.0.0/12');
        putenv('APP_PROXY_HEADER=CF-Connecting-IP');

        try {
            $app = new \Config\App();
            $this->assertSame([
                '10.0.0.1'      => 'CF-Connecting-IP',
                '172.16.0.0/12' => 'CF-Connecting-IP',
            ], $app->proxyIPs);
        } finally {
            putenv($prevIps === false ? 'APP_PROXY_IPS' : "APP_PROXY_IPS={$prevIps}");
            putenv($prevHeader === false ? 'APP_PROXY_HEADER' : "APP_PROXY_HEADER={$prevHeader}");
        }
    }

    public function testScheduledTicketSyncServiceHonorsThrottleCache(): void
    {
        $cache = \Config\Services::cache();
        $cache->save('auto_start_sync_99', time(), 300);
        $cache->save('borrowing_overdue_sync', time(), 300);

        try {
            // Must return 0 immediately from cache without querying/mutating DB.
            $this->assertSame(0, ScheduledTicketSyncService::runThrottledAutoStart(99, null, 300));
            $this->assertSame(0, ScheduledTicketSyncService::runThrottledOverdueSync(300));
        } finally {
            $cache->delete('auto_start_sync_99');
            $cache->delete('borrowing_overdue_sync');
        }
    }
}
