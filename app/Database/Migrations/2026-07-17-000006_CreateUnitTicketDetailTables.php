<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Migration 06: Create Unit-Specific Ticket Detail Tables
 *
 * 1-to-1 subtype tables extending `tickets` via ticket_id PK/FK:
 *   - fgmu_ticket_details
 *   - leau_ticket_details
 *   - ssu_incident_details
 *
 * Depends on: tickets (000004)
 */
class CreateUnitTicketDetailTables extends Migration
{
    public function up(): void
    {
        $isSqlite = strtolower((string) $this->db->DBDriver) === 'sqlite3';
        $tableOptions = $isSqlite ? [] : [
            'ENGINE'          => 'InnoDB',
            'DEFAULT CHARSET' => 'utf8mb4',
            'COLLATE'         => 'utf8mb4_unicode_ci',
        ];

        // -------------------------------------------------------------------
        // fgmu_ticket_details
        // -------------------------------------------------------------------
        $this->forge->addField([
            'ticket_id'        => ['type' => 'VARCHAR', 'constraint' => 60],
            'college_building' => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => ''],
            'office_room'      => ['type' => 'VARCHAR', 'constraint' => 100, 'default' => ''],
            'source_of_fund'   => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true, 'default' => null],
            'jr_no'            => ['type' => 'VARCHAR', 'constraint' => 60, 'null' => true, 'default' => null],
        ]);
        $this->forge->addPrimaryKey('ticket_id');
        $this->forge->addForeignKey('ticket_id', 'tickets', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_fgmu_ticket');
        $this->forge->createTable('fgmu_ticket_details', true, $tableOptions);

        // -------------------------------------------------------------------
        // leau_ticket_details
        // -------------------------------------------------------------------
        $this->forge->addField([
            'ticket_id'        => ['type' => 'VARCHAR', 'constraint' => 60],
            'college_building' => ['type' => 'VARCHAR', 'constraint' => 255, 'default' => ''],
            'office_room'      => ['type' => 'VARCHAR', 'constraint' => 100, 'default' => ''],
            'source_of_fund'   => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true, 'default' => null],
        ]);
        $this->forge->addPrimaryKey('ticket_id');
        $this->forge->addForeignKey('ticket_id', 'tickets', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_leau_ticket');
        $this->forge->createTable('leau_ticket_details', true, $tableOptions);

        // -------------------------------------------------------------------
        // ssu_incident_details
        // -------------------------------------------------------------------
        $this->forge->addField([
            'ticket_id'          => ['type' => 'VARCHAR', 'constraint' => 60],
            'other_incident'     => ['type' => 'TEXT', 'null' => true],
            'other_information'  => ['type' => 'TEXT', 'null' => true],
            'follow_up'          => ['type' => 'TINYINT', 'constraint' => 1, 'default' => 0],
            'who_involved'       => ['type' => 'TEXT', 'null' => true],
            'where_occurred'     => ['type' => 'TEXT'],
            'when_occurred'      => ['type' => 'VARCHAR', 'constraint' => 150],
            'how_narrative'      => ['type' => 'TEXT'],
            'reporter_name'      => ['type' => 'VARCHAR', 'constraint' => 255],
            'reporter_signature' => ['type' => 'LONGTEXT', 'null' => true],
        ]);
        $this->forge->addPrimaryKey('ticket_id');
        $this->forge->addForeignKey('ticket_id', 'tickets', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_ssu_incident_ticket');
        $this->forge->createTable('ssu_incident_details', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('ssu_incident_details', true);
        $this->forge->dropTable('leau_ticket_details', true);
        $this->forge->dropTable('fgmu_ticket_details', true);
    }
}
