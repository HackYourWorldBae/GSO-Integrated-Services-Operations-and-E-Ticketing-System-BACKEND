<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Migration 10: Create Feedback & Delay Reason Tables
 *
 * Consolidates ticket_feedbacks (with 'early' completion_status included),
 * feedback_delay_reasons lookup, and ticket_feedback_delay_items bridge table.
 *
 * Depends on: users (000002), tickets (000004)
 */
class CreateFeedbackAndDelayReasonTables extends Migration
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
        // ticket_feedbacks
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
            'user_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => false,
            ],
            'completion_status' => [
                'type'       => 'ENUM',
                'constraint' => ['early', 'on-time', 'beyond-time', 'not-completed'],
                'default'    => 'on-time',
                'null'       => false,
            ],
            'courtesy_rating' => [
                'type'     => 'TINYINT',
                'unsigned' => true,
                'default'  => 5,
                'null'     => false,
            ],
            'quality_rating' => [
                'type'     => 'TINYINT',
                'unsigned' => true,
                'default'  => 5,
                'null'     => false,
            ],
            'efficiency_rating' => [
                'type'     => 'TINYINT',
                'unsigned' => true,
                'default'  => 5,
                'null'     => false,
            ],
            'timeliness_rating' => [
                'type'     => 'TINYINT',
                'unsigned' => true,
                'default'  => 5,
                'null'     => false,
            ],
            'cleanliness_rating' => [
                'type'     => 'TINYINT',
                'unsigned' => true,
                'default'  => 5,
                'null'     => false,
            ],
            'remarks' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'default' => new RawSql('CURRENT_TIMESTAMP'),
                'null'    => false,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('ticket_id', 'uq_feedback_ticket');
        $this->forge->addKey('user_id', false, false, 'idx_feedbacks_user');
        $this->forge->addForeignKey('ticket_id', 'tickets', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_feedback_ticket');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_feedback_user');
        $this->forge->createTable('ticket_feedbacks', true, $tableOptions);

        // -------------------------------------------------------------------
        // feedback_delay_reasons
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'reason_code' => [
                'type'       => 'VARCHAR',
                'constraint' => 60,
                'null'       => false,
            ],
            'reason_label' => [
                'type'       => 'VARCHAR',
                'constraint' => 200,
                'null'       => false,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('reason_code', 'uq_delay_reason_code');
        $this->forge->createTable('feedback_delay_reasons', true, $tableOptions);

        // -------------------------------------------------------------------
        // ticket_feedback_delay_items
        // -------------------------------------------------------------------
        $this->forge->addField([
            'feedback_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
            ],
            'delay_reason_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
            ],
        ]);
        $this->forge->addPrimaryKey(['feedback_id', 'delay_reason_id']);
        $this->forge->addKey('delay_reason_id', false, false, 'idx_tfdi_reason');
        $this->forge->addForeignKey('feedback_id', 'ticket_feedbacks', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_tfdi_feedback');
        $this->forge->addForeignKey('delay_reason_id', 'feedback_delay_reasons', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_tfdi_reason');
        $this->forge->createTable('ticket_feedback_delay_items', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('ticket_feedback_delay_items', true);
        $this->forge->dropTable('feedback_delay_reasons', true);
        $this->forge->dropTable('ticket_feedbacks', true);
    }
}
