<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Migration 13: Create Notifications Table
 *
 * In-app notifications with foreign key to users and composite
 * indexes for unread counts and paginated feeds.
 *
 * Depends on: users (000002)
 */
class CreateNotificationsTable extends Migration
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
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'user_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => false,
            ],
            'type' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'default'    => 'info',
                'null'       => false,
            ],
            'title' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'message' => [
                'type' => 'TEXT',
                'null' => false,
            ],
            'link' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
            ],
            'is_read' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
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
        $this->forge->addKey('user_id', false, false, 'idx_notifications_user');
        $this->forge->addKey(['user_id', 'is_read', 'id'], false, false, 'idx_notifications_user_read_id');
        $this->forge->addKey(['user_id', 'id'], false, false, 'idx_notifications_user_id_desc');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_notifications_user');

        $this->forge->createTable('notifications', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('notifications', true);
    }
}
