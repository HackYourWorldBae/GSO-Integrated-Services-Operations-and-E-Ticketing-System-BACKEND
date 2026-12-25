<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Migration 08: Create Ticket Dispatch & Materials Tables
 *
 * Consolidates:
 *   - ticket_collaborations     (inter-unit collaboration requests)
 *   - ticket_assignments        (dispatcher-to-personnel assignments + composite indexes)
 *   - ticket_materials          (atomic materials consumed per stage)
 *   - ticket_required_materials (ocular-assessment material checklist)
 *
 * Depends on: units (000001), personnel (000003), tickets (000004)
 */
class CreateTicketDispatchAndMaterialsTables extends Migration
{
    public function up(): void
    {
        $isSqlite = strtolower((string) $this->db->DBDriver) === 'sqlite3';
        $updatedAtDefault = $isSqlite
            ? new RawSql('CURRENT_TIMESTAMP')
            : new RawSql('CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');

        $tableOptions = $isSqlite ? [] : [
            'ENGINE'          => 'InnoDB',
            'DEFAULT CHARSET' => 'utf8mb4',
            'COLLATE'         => 'utf8mb4_unicode_ci',
        ];

        // -------------------------------------------------------------------
        // ticket_collaborations
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'ticket_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 60,
                'null'       => false,
            ],
            'requesting_unit_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
            ],
            'collaborating_unit_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
            ],
            'requested_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'reason' => [
                'type' => 'TEXT',
                'null' => false,
            ],
            'scope_of_work' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['pending', 'accepted', 'declined', 'completed', 'cancelled'],
                'default'    => 'pending',
                'null'       => false,
            ],
            'response_notes' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'responded_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'responded_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'completed_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'default' => new RawSql('CURRENT_TIMESTAMP'),
                'null'    => false,
            ],
            'updated_at' => [
                'type'    => 'TIMESTAMP',
                'default' => $updatedAtDefault,
                'null'    => false,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('ticket_id', false, false, 'idx_collab_ticket');
        $this->forge->addKey(['collaborating_unit_id', 'status'], false, false, 'idx_collab_collab_unit');
        $this->forge->addKey(['requesting_unit_id', 'status'], false, false, 'idx_collab_req_unit');
        $this->forge->addForeignKey('ticket_id', 'tickets', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_collab_ticket');
        $this->forge->addForeignKey('requesting_unit_id', 'units', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_collab_req_unit');
        $this->forge->addForeignKey('collaborating_unit_id', 'units', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_collab_collab_unit');
        $this->forge->createTable('ticket_collaborations', true, $tableOptions);

        // -------------------------------------------------------------------
        // ticket_assignments
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'ticket_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 60,
                'null'       => false,
            ],
            'personnel_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => false,
            ],
            'implementation_date' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
                'default'    => null,
            ],
            'working_days' => [
                'type'       => 'INT',
                'constraint' => 11,
                'null'       => true,
                'default'    => null,
            ],
            'overtime_hours' => [
                'type'       => 'DECIMAL',
                'constraint' => '6,2',
                'default'    => 0.00,
                'null'       => false,
            ],
            'is_reassigned' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'reassigned_from_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'reassigned_reason' => [
                'type'    => 'TEXT',
                'null'    => true,
                'default' => null,
            ],
            'dispatcher_notes' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'task_notes' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
            ],
            'is_emergency' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'queue_order' => [
                'type'       => 'INT',
                'constraint' => 11,
                'default'    => 1,
                'null'       => false,
            ],
            'status' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'default'    => 'active',
                'null'       => false,
            ],
            'assigned_at' => [
                'type'    => 'TIMESTAMP',
                'default' => new RawSql('CURRENT_TIMESTAMP'),
                'null'    => false,
            ],
            'dispatched_at' => [
                'type' => 'TIMESTAMP',
                'null' => true,
            ],
            'completed_at' => [
                'type' => 'TIMESTAMP',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('ticket_id', false, false, 'idx_assignments_ticket');
        $this->forge->addKey('personnel_id', false, false, 'idx_assignments_personnel');
        $this->forge->addKey('reassigned_from_id', false, false, 'idx_assignments_reassigned_from');
        $this->forge->addKey(['personnel_id', 'completed_at'], false, false, 'idx_ta_personnel_completed');
        $this->forge->addKey(['ticket_id', 'completed_at'], false, false, 'idx_ta_ticket_completed');
        $this->forge->addForeignKey('ticket_id', 'tickets', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_assignment_ticket');
        $this->forge->addForeignKey('personnel_id', 'personnel', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_assignment_personnel');
        $this->forge->addForeignKey('reassigned_from_id', 'personnel', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_assignment_reassigned_from');
        $this->forge->createTable('ticket_assignments', true, $tableOptions);

        // -------------------------------------------------------------------
        // ticket_materials
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'ticket_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 60,
                'null'       => false,
            ],
            'assignment_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
                'default'    => null,
            ],
            'material_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'quantity' => [
                'type'       => 'DECIMAL',
                'constraint' => '10,2',
                'default'    => '1.00',
                'null'       => false,
            ],
            'unit_measurement' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
                'default'    => null,
            ],
            'unit_price' => [
                'type'       => 'DECIMAL',
                'constraint' => '10,2',
                'default'    => '0.00',
                'null'       => false,
            ],
            'total_price' => [
                'type'       => 'DECIMAL',
                'constraint' => '10,2',
                'default'    => '0.00',
                'null'       => false,
            ],
            'stage' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'default'    => 'assessment',
                'null'       => false,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'default' => new RawSql('CURRENT_TIMESTAMP'),
                'null'    => false,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('ticket_id', false, false, 'idx_materials_ticket');
        $this->forge->addKey('assignment_id', false, false, 'idx_materials_assignment');
        $this->forge->addForeignKey('ticket_id', 'tickets', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_materials_ticket');
        $this->forge->addForeignKey('assignment_id', 'ticket_assignments', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_materials_assignment');
        $this->forge->createTable('ticket_materials', true, $tableOptions);

        // -------------------------------------------------------------------
        // ticket_required_materials
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'ticket_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 60,
                'null'       => false,
            ],
            'catalog_material_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
                'default'    => null,
            ],
            'material_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'quantity' => [
                'type'       => 'DECIMAL',
                'constraint' => '10,2',
                'default'    => '1.00',
                'null'       => false,
            ],
            'unit_measurement' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'default'    => 'pcs',
                'null'       => false,
            ],
            'inventory_status' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'default'    => 'empty',
                'null'       => false,
            ],
            'gso_available_qty' => [
                'type'       => 'INT',
                'constraint' => 11,
                'null'       => true,
                'default'    => null,
            ],
            'remarks' => [
                'type'       => 'VARCHAR',
                'constraint' => 500,
                'null'       => true,
                'default'    => null,
            ],
            'is_requestor_provided' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'provided_confirmed_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'created_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'created_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'updated_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('ticket_id', false, false, 'idx_trm_ticket');
        $this->forge->addKey('catalog_material_id', false, false, 'idx_trm_catalog');
        $this->forge->addForeignKey('ticket_id', 'tickets', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_trm_ticket');
        $this->forge->createTable('ticket_required_materials', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('ticket_required_materials', true);
        $this->forge->dropTable('ticket_materials', true);
        $this->forge->dropTable('ticket_assignments', true);
        $this->forge->dropTable('ticket_collaborations', true);
    }
}
