<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Migration 04: Create Tickets Table
 *
 * Central ticket entity covering FGMU, LEAU, SSU, and Borrowing requests.
 * Consolidates all ticket schema additions:
 *   recategorization, emergency flag, ocular inspection flag, approval delay,
 *   required materials tracking, director escalation, verification & accomplishment,
 *   labor-only & materials stage, SSU investigation/notation, staff notation,
 *   project tracking, and all composite performance indexes.
 *
 * Depends on: units (000001), users (000002)
 */
class CreateTicketsTable extends Migration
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

        $this->forge->addField([
            'id' => [
                'type'       => 'VARCHAR',
                'constraint' => 60,
                'null'       => false,
            ],
            'user_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => false,
            ],
            'unit_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
            ],
            'title' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'default'    => 'Untitled Ticket',
                'null'       => false,
            ],
            'service_type' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => false,
            ],
            'is_recategorized' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'original_service_type' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => true,
                'default'    => null,
            ],
            'recategorized_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'recategorized_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'recategorization_reason' => [
                'type'    => 'TEXT',
                'null'    => true,
                'default' => null,
            ],
            'description' => [
                'type' => 'TEXT',
                'null' => false,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['pending', 'approved', 'processing', 'resolved', 'closed', 'declined', 'cancelled'],
                'default'    => 'pending',
                'null'       => false,
            ],
            'status_label' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'default'    => 'Pending Approval',
                'null'       => false,
            ],
            'is_emergency' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'is_under_inspection' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'is_approval_delayed' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'approval_delay_reason' => [
                'type'    => 'TEXT',
                'null'    => true,
                'default' => null,
            ],
            'approval_delayed_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'approval_delayed_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'required_materials_status' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'default'    => 'none',
                'null'       => false,
            ],
            'required_materials_notes' => [
                'type'    => 'TEXT',
                'null'    => true,
                'default' => null,
            ],
            'required_materials_requested_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'required_materials_requested_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'required_materials_confirmed_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'required_materials_confirmed_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'requestor_materials_note' => [
                'type'    => 'TEXT',
                'null'    => true,
                'default' => null,
            ],
            'is_escalated_to_director' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'escalation_reason' => [
                'type'    => 'TEXT',
                'null'    => true,
                'default' => null,
            ],
            'escalated_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'escalated_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'verification_status' => [
                'type'       => 'ENUM',
                'constraint' => ['pending_report', 'pending_verification', 'verified_closed'],
                'default'    => 'pending_report',
                'null'       => false,
            ],
            'accomplishment_report_path' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
            ],
            'accomplishment_notes' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'verified_by_user_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'verified_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'decline_reason' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'current_step' => [
                'type'       => 'INT',
                'constraint' => 1,
                'default'    => 1,
                'null'       => false,
            ],
            'eodb_tier' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
                'default'    => null,
            ],
            'eodb_days' => [
                'type'       => 'INT',
                'constraint' => 11,
                'null'       => true,
                'default'    => 3,
            ],
            'target_completion_date' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'location' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
            ],
            'office_room' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
                'default'    => null,
            ],
            'is_archived' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'materials_logged' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'is_labor_only' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'materials_stage' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'default'    => 'none',
                'null'       => false,
            ],
            'is_under_investigation' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
                'comment'    => 'SSU only: 1 when flagged for active investigation',
            ],
            'ssu_notation' => [
                'type'    => 'TEXT',
                'null'    => true,
                'default' => null,
                'comment' => 'SSU only: staff recommendation/notation communicated to reporter',
            ],
            'staff_notation' => [
                'type'    => 'TEXT',
                'null'    => true,
                'default' => null,
                'comment' => 'Staff notation/update communicated to requester',
            ],
            'submitted_at' => [
                'type'    => 'TIMESTAMP',
                'default' => new RawSql('CURRENT_TIMESTAMP'),
                'null'    => false,
            ],
            'reviewed_at' => [
                'type' => 'TIMESTAMP',
                'null' => true,
            ],
            'reviewed_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'completed_at' => [
                'type' => 'TIMESTAMP',
                'null' => true,
            ],
            'updated_at' => [
                'type'    => 'TIMESTAMP',
                'default' => $updatedAtDefault,
                'null'    => false,
            ],
            'is_project' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'project_title' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
            ],
            'project_target_duration' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
                'default'    => null,
            ],
            'project_target_date' => [
                'type' => 'DATE',
                'null' => true,
            ],
            'project_manpower' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
            ],
            'project_remarks' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'project_actual_start' => [
                'type' => 'DATE',
                'null' => true,
            ],
            'project_actual_completion' => [
                'type' => 'DATE',
                'null' => true,
            ],
            'project_working_days' => [
                'type'       => 'INT',
                'constraint' => 11,
                'null'       => true,
                'default'    => null,
            ],
            'extension_days' => [
                'type'       => 'INT',
                'constraint' => 11,
                'default'    => 0,
                'null'       => false,
            ],
            'extended_completion_date' => [
                'type' => 'DATE',
                'null' => true,
            ],
            'extension_reason' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'overtime_hours' => [
                'type'       => 'DECIMAL',
                'constraint' => '6,2',
                'default'    => 0.00,
                'null'       => false,
            ],
        ]);

        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('user_id', false, false, 'idx_tickets_user');
        $this->forge->addKey(['unit_id', 'status'], false, false, 'idx_tickets_unit_status');
        $this->forge->addKey('is_archived', false, false, 'idx_tickets_archived');
        $this->forge->addKey(['unit_id', 'is_under_investigation', 'is_archived'], false, false, 'idx_tickets_investigating');
        $this->forge->addKey('is_under_inspection', false, false, 'idx_tickets_is_under_inspection');
        $this->forge->addKey(['unit_id', 'is_under_inspection', 'is_archived'], false, false, 'idx_tickets_inspection');
        $this->forge->addKey('is_approval_delayed', false, false, 'idx_tickets_approval_delayed');
        $this->forge->addKey('is_escalated_to_director', false, false, 'idx_tickets_escalated');
        $this->forge->addKey('verified_by_user_id', false, false, 'idx_tickets_verified_by');
        $this->forge->addKey('submitted_at', false, false, 'idx_tickets_submitted');
        $this->forge->addKey(['is_project', 'status', 'submitted_at'], false, false, 'idx_tickets_project_status_sub');
        $this->forge->addKey(['unit_id', 'is_archived', 'status'], false, false, 'idx_tickets_unit_arch_status');
        $this->forge->addKey(['user_id', 'is_archived', 'submitted_at'], false, false, 'idx_tickets_user_arch_sub');

        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_tickets_user');
        $this->forge->addForeignKey('unit_id', 'units', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_tickets_unit');
        $this->forge->addForeignKey('reviewed_by', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_tickets_reviewer');
        $this->forge->addForeignKey('verified_by_user_id', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_tickets_verified_by');
        $this->forge->addForeignKey('approval_delayed_by', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_tickets_delayed_by');
        $this->forge->addForeignKey('escalated_by', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_tickets_escalated_by');

        $this->forge->createTable('tickets', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('tickets', true);
    }
}
