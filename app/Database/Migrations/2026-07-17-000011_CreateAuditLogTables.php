<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Migration 11: Create Audit Log Tables
 *
 * Consolidates append-only audit trails with performance indexes:
 *   - ticket_logs
 *   - account_activity_logs (RA 10173 security & account lifecycle trail)
 *
 * Depends on: users (000002), tickets (000004)
 */
class CreateAuditLogTables extends Migration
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
        // ticket_logs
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
                'null'       => true,
                'default'    => null,
            ],
            'action' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => false,
            ],
            'details' => [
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
        $this->forge->addKey('ticket_id', false, false, 'idx_logs_ticket');
        $this->forge->addKey('user_id', false, false, 'idx_logs_user');
        $this->forge->addKey(['action', 'ticket_id', 'id'], false, false, 'idx_tlogs_action_ticket_id');
        $this->forge->addKey('created_at', false, false, 'idx_tlogs_created_at');
        $this->forge->addForeignKey('ticket_id', 'tickets', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_logs_ticket');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_logs_user');
        $this->forge->createTable('ticket_logs', true, $tableOptions);

        // -------------------------------------------------------------------
        // account_activity_logs
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'actor_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'target_user_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'event_type' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => false,
            ],
            'severity' => [
                'type'       => 'ENUM',
                'constraint' => ['info', 'notice', 'warning', 'critical'],
                'default'    => 'info',
                'null'       => false,
            ],
            'ip_address' => [
                'type'       => 'VARCHAR',
                'constraint' => 45,
                'null'       => true,
                'default'    => null,
            ],
            'user_agent' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'device_summary' => [
                'type'       => 'VARCHAR',
                'constraint' => 128,
                'null'       => true,
                'default'    => null,
            ],
            'details' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'metadata' => [
                'type' => 'LONGTEXT',
                'null' => true,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'default' => new RawSql('CURRENT_TIMESTAMP'),
                'null'    => false,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('actor_id', false, false, 'idx_aal_actor');
        $this->forge->addKey('target_user_id', false, false, 'idx_aal_target');
        $this->forge->addKey('event_type', false, false, 'idx_aal_event');
        $this->forge->addKey('severity', false, false, 'idx_aal_severity');
        $this->forge->addKey('created_at', false, false, 'idx_aal_created');
        $this->forge->addForeignKey('actor_id', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_aal_actor');
        $this->forge->addForeignKey('target_user_id', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_aal_target');
        $this->forge->createTable('account_activity_logs', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('account_activity_logs', true);
        $this->forge->dropTable('ticket_logs', true);
    }
}
