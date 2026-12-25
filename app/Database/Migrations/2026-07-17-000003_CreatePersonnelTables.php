<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Migration 03: Create Personnel Tables
 *
 * Consolidates:
 *   - personnel            (field staff roster with optional user_id portal link)
 *   - personnel_categories (admin-managed specialty categories with supported_services)
 *
 * Depends on: units (000001), users (000002)
 */
class CreatePersonnelTables extends Migration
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
        // personnel
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => false,
            ],
            'user_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'unit_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'specialty' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => false,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['available', 'working', 'on_leave'],
                'default'    => 'available',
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
        $this->forge->addKey('user_id', false, false, 'idx_personnel_user');
        $this->forge->addKey(['unit_id', 'status'], false, false, 'idx_personnel_unit_status');

        $this->forge->addForeignKey('unit_id', 'units', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_personnel_unit');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_personnel_user');

        $this->forge->createTable('personnel', true, $tableOptions);

        // -------------------------------------------------------------------
        // personnel_categories
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'unit_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => false,
            ],
            'is_system' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'supported_services' => [
                'type'    => 'TEXT',
                'null'    => true,
                'default' => null,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'default' => new RawSql('CURRENT_TIMESTAMP'),
                'null'    => false,
            ],
        ]);

        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey(['unit_id', 'name'], 'uq_category_unit');
        $this->forge->addKey('unit_id', false, false, 'idx_categories_unit');

        $this->forge->addForeignKey('unit_id', 'units', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_categories_unit');

        $this->forge->createTable('personnel_categories', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('personnel_categories', true);
        $this->forge->dropTable('personnel', true);
    }
}
