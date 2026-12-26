<?php

use CodeIgniter\Database\ConnectionInterface;
use CodeIgniter\Test\CIUnitTestCase;

/**
 * Level 2 — Integration tests for the ticket enrichment helpers.
 *
 * Verifies the TicketEnrichmentTrait methods shared by TicketController
 * and TicketQueueController behave safely together: the table allowlist
 * in buildDetailMap fails closed without ever touching the database,
 * enrichTickets short-circuits empty input, and formatServicesList
 * normalizes service names for slips and reports.
 *
 * Database-backed happy paths are covered by deployment smoke checks;
 * these tests pin the guard rails with a never-queried connection mock.
 *
 * @internal
 */
final class EnrichmentGuardTest extends CIUnitTestCase
{
    private object $harness;

    protected function setUp(): void
    {
        parent::setUp();

        $this->harness = new class() {
            use \App\Controllers\API\Concerns\TicketEnrichmentTrait;

            public function expose(string $method, array $args): mixed
            {
                $ref = new ReflectionMethod($this, $method);
                $ref->setAccessible(true);

                return $ref->invokeArgs($this, $args);
            }
        };
    }

    private function neverQueriedConnection(): ConnectionInterface
    {
        $db = $this->createMock(ConnectionInterface::class);
        $db->expects($this->never())->method('query');

        return $db;
    }

    public function testBuildDetailMapReturnsEmptyForEmptyIdsWithoutQuery(): void
    {
        $result = $this->harness->expose('buildDetailMap', [
            $this->neverQueriedConnection(),
            'fgmu_ticket_details',
            'ticket_id',
            [],
        ]);

        $this->assertSame([], $result);
    }

    public function testBuildDetailMapRejectsUnknownTableWithoutQuery(): void
    {
        $result = $this->harness->expose('buildDetailMap', [
            $this->neverQueriedConnection(),
            'users',
            'id',
            ['FGMU-TIC-1-2026'],
        ]);

        $this->assertSame([], $result);
    }

    public function testBuildDetailMapRejectsUnknownColumnWithoutQuery(): void
    {
        $result = $this->harness->expose('buildDetailMap', [
            $this->neverQueriedConnection(),
            'ticket_feedbacks',
            'user_id',
            ['FGMU-TIC-1-2026'],
        ]);

        $this->assertSame([], $result);
    }

    public function testBuildDetailMapRejectsSqlInjectionAttemptWithoutQuery(): void
    {
        $result = $this->harness->expose('buildDetailMap', [
            $this->neverQueriedConnection(),
            'tickets WHERE 1=1; --',
            'ticket_id',
            ['FGMU-TIC-1-2026'],
        ]);

        $this->assertSame([], $result);
    }

    public function testEnrichTicketsShortCircuitsEmptyInput(): void
    {
        $this->assertSame([], $this->harness->expose('enrichTickets', [[]]));
    }

    public function testFormatServicesListJoinsAndNormalizesNames(): void
    {
        $this->assertSame(
            'Grass Cutting, Tree Trimming',
            $this->harness->expose('formatServicesList', [['Grass Cutting Works', 'Tree Trimming']])
        );
    }

    public function testFormatServicesListKeepsLastServiceVerbatim(): void
    {
        $this->assertSame(
            'Electrical Works',
            $this->harness->expose('formatServicesList', [['Electrical Works']])
        );
    }

    public function testFormatServicesListReturnsEmptyForEmptyInput(): void
    {
        $this->assertSame('', $this->harness->expose('formatServicesList', [[]]));
    }

    public function testFilterRequesterAttachmentsStripsInternalStaffDocuments(): void
    {
        $tickets = [[
            'id' => 'FGMU-TIC-1-2026',
            'attachments' => [
                ['id' => 1, 'file_name' => 'broken_pipe_photo.jpg'],
                ['id' => 2, 'file_name' => 'Job_Order_#FGMU-TIC-1-2026.pdf'],
                ['id' => 3, 'file_name' => 'FGMU Job Request Form.docx'],
                ['id' => 4, 'file_name' => 'material_slip_01.pdf'],
                ['id' => 5, 'file_name' => 'accomplishment_report.pdf'],
                ['id' => 6, 'file_name' => 'site_sketch.pdf'],
            ],
        ]];

        $ref = new ReflectionMethod($this->harness, 'filterRequesterAttachments');
        $ref->setAccessible(true);
        $ref->invokeArgs($this->harness, [&$tickets]);

        $names = array_column($tickets[0]['attachments'], 'file_name');
        $this->assertSame(['broken_pipe_photo.jpg', 'site_sketch.pdf'], $names);
    }

    public function testSanitizeTicketsForRequesterStripsInternalFieldsAndPreservesPublicData(): void
    {
        $tickets = [[
            'id' => 'FGMU-TIC-1-2026',
            'status' => 'resolved',
            'is_vip' => 1,
            'escalation_reason' => 'VIP urgent',
            'escalated_by' => 'admin-1',
            'escalated_by_name' => 'Unit Head',
            'escalated_at' => '2026-12-01 09:00:00',
            'accomplishment_report_path' => 'accomplishments/2026/FGMU-TIC-1-2026/rep.pdf',
            'accomplishment_notes' => 'Internal staff note',
            'total_material_cost' => 1250.50,
            'materials' => [['name' => 'Pipe', 'unit_price' => 250.10]],
            'assignment' => [
                'personnel_name' => 'Juan Dela Cruz',
                'dispatcher_notes' => 'Internal dispatch note',
                'task_notes' => 'Private crew note',
            ],
            'assignments' => [[
                'personnel_name' => 'Juan Dela Cruz',
                'dispatcher_notes' => 'Internal dispatch note',
                'task_notes' => 'Private crew note',
            ]],
            'user' => [
                'id' => 'u-1',
                'first_name' => 'Ana',
                'signature_path' => 'signatures/sig.png',
                'id_card_image' => 'ids/card.png',
                'id_selfie_image' => 'ids/selfie.png',
            ],
            'reviewed_by_user' => ['id' => 'dir-1', 'name' => 'Director', 'signature_url' => 'http://example/sig/dir-1'],
            'dispatched_by_user' => ['id' => 'adm-1', 'name' => 'Dispatcher', 'signature_url' => 'http://example/sig/adm-1'],
            'required_materials' => [['id' => 1, 'material_name' => 'PVC Elbow']],
            'staff_notation' => 'Ocular inspection complete.',
        ]];

        $ref = new ReflectionMethod($this->harness, 'sanitizeTicketsForRequester');
        $ref->setAccessible(true);
        $ref->invokeArgs($this->harness, [&$tickets]);

        $t = $tickets[0];
        $this->assertArrayNotHasKey('is_vip', $t);
        $this->assertArrayNotHasKey('escalation_reason', $t);
        $this->assertArrayNotHasKey('escalated_by', $t);
        $this->assertArrayNotHasKey('escalated_by_name', $t);
        $this->assertArrayNotHasKey('escalated_at', $t);
        $this->assertArrayNotHasKey('accomplishment_report_path', $t);
        $this->assertArrayNotHasKey('accomplishment_notes', $t);
        $this->assertArrayNotHasKey('total_material_cost', $t);
        $this->assertSame([], $t['materials']);
        $this->assertArrayNotHasKey('dispatcher_notes', $t['assignment']);
        $this->assertArrayNotHasKey('task_notes', $t['assignment']);
        $this->assertSame('Juan Dela Cruz', $t['assignment']['personnel_name']);
        $this->assertArrayNotHasKey('dispatcher_notes', $t['assignments'][0]);
        $this->assertArrayNotHasKey('task_notes', $t['assignments'][0]);
        $this->assertArrayNotHasKey('signature_path', $t['user']);
        $this->assertArrayNotHasKey('id_card_image', $t['user']);
        $this->assertArrayNotHasKey('id_selfie_image', $t['user']);
        $this->assertSame('Ana', $t['user']['first_name']);
        $this->assertNotEmpty($t['reviewed_by_user']);
        $this->assertNotEmpty($t['dispatched_by_user']);
        $this->assertNotEmpty($t['required_materials']);
        $this->assertSame('Ocular inspection complete.', $t['staff_notation']);
    }
}
