<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Migration 01: Create Units Table
 *
 * Root reference entity for GSO sub-units (FGMU, LEAU, SSU).
 * Must run first so foreign keys in subsequent migrations are valid.
 */
class CreateUnitsTable extends Migration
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
            'code' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'null'       => false,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => false,
            ],
            'description' => [
                'type' => 'TEXT',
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
        $this->forge->addUniqueKey('code', 'uq_units_code');

        $this->forge->createTable('units', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('units', true);
    }
}
