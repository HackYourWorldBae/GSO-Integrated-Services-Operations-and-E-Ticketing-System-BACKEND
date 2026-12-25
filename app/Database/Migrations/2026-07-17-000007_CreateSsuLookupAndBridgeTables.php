<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Migration 07: Create SSU Lookup & Bridge Tables
 *
 * Normalized lookup and bridge tables for SSU incident multi-value attributes:
 *   - ssu_incident_types  / ssu_incident_type_items
 *   - ssu_incident_issues / ssu_incident_issue_items
 *   - ssu_incident_roles  / ssu_incident_role_items
 *
 * Depends on: ssu_incident_details (000006)
 */
class CreateSsuLookupAndBridgeTables extends Migration
{
    public function up(): void
    {
        $isSqlite = strtolower((string) $this->db->DBDriver) === 'sqlite3';
        $tableOptions = $isSqlite ? [] : [
            'ENGINE'          => 'InnoDB',
            'DEFAULT CHARSET' => 'utf8mb4',
            'COLLATE'         => 'utf8mb4_unicode_ci',
        ];

        // ssu_incident_types
        $this->forge->addField([
            'id'        => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'type_name' => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => false],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('type_name', 'uq_ssu_incident_type_name');
        $this->forge->createTable('ssu_incident_types', true, $tableOptions);

        // ssu_incident_type_items
        $this->forge->addField([
            'ticket_id'        => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => false],
            'incident_type_id' => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => false],
        ]);
        $this->forge->addPrimaryKey(['ticket_id', 'incident_type_id']);
        $this->forge->addKey('incident_type_id', false, false, 'idx_ssu_iti_type');
        $this->forge->addForeignKey('ticket_id', 'ssu_incident_details', 'ticket_id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_ssu_iti_ticket');
        $this->forge->addForeignKey('incident_type_id', 'ssu_incident_types', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_ssu_iti_type');
        $this->forge->createTable('ssu_incident_type_items', true, $tableOptions);

        // ssu_incident_issues
        $this->forge->addField([
            'id'         => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'issue_name' => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => false],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('issue_name', 'uq_ssu_incident_issue_name');
        $this->forge->createTable('ssu_incident_issues', true, $tableOptions);

        // ssu_incident_issue_items
        $this->forge->addField([
            'ticket_id' => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => false],
            'issue_id'  => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => false],
        ]);
        $this->forge->addPrimaryKey(['ticket_id', 'issue_id']);
        $this->forge->addKey('issue_id', false, false, 'idx_ssu_iii_issue');
        $this->forge->addForeignKey('ticket_id', 'ssu_incident_details', 'ticket_id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_ssu_iii_ticket');
        $this->forge->addForeignKey('issue_id', 'ssu_incident_issues', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_ssu_iii_issue');
        $this->forge->createTable('ssu_incident_issue_items', true, $tableOptions);

        // ssu_incident_roles
        $this->forge->addField([
            'id'        => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'role_name' => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => false],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('role_name', 'uq_ssu_incident_role_name');
        $this->forge->createTable('ssu_incident_roles', true, $tableOptions);

        // ssu_incident_role_items
        $this->forge->addField([
            'ticket_id' => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => false],
            'role_id'   => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'null' => false],
        ]);
        $this->forge->addPrimaryKey(['ticket_id', 'role_id']);
        $this->forge->addKey('role_id', false, false, 'idx_ssu_iri_role');
        $this->forge->addForeignKey('ticket_id', 'ssu_incident_details', 'ticket_id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_ssu_iri_ticket');
        $this->forge->addForeignKey('role_id', 'ssu_incident_roles', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_ssu_iri_role');
        $this->forge->createTable('ssu_incident_role_items', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('ssu_incident_role_items', true);
        $this->forge->dropTable('ssu_incident_roles', true);
        $this->forge->dropTable('ssu_incident_issue_items', true);
        $this->forge->dropTable('ssu_incident_issues', true);
        $this->forge->dropTable('ssu_incident_type_items', true);
        $this->forge->dropTable('ssu_incident_types', true);
    }
}
