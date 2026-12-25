<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Migration 02: Create Users Table
 *
 * Unified user accounts covering all roles:
 *   student, employee, admin, staff, director, superadmin, worker
 *
 * Consolidates all user schema additions:
 *   name_extension, username, student_type, employee_type, organization_name,
 *   college, id_selfie_image, signature_path, email_notifications_enabled,
 *   is_mfa_enabled, account lockout fields, last_login_at, and final status/role ENUMs.
 *
 * Depends on: units (000001)
 */
class CreateUsersTable extends Migration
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
                'constraint' => 36,
                'null'       => false,
            ],
            'first_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => false,
            ],
            'last_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => false,
            ],
            'name_extension' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'null'       => true,
                'default'    => null,
            ],
            'username' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
                'default'    => null,
            ],
            'email' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'password_hash' => [
                'type' => 'TEXT',
                'null' => false,
            ],
            'contact_number' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'null'       => true,
                'default'    => null,
            ],
            'role' => [
                'type'       => 'ENUM',
                'constraint' => ['student', 'employee', 'admin', 'staff', 'director', 'superadmin', 'worker'],
                'default'    => 'student',
                'null'       => false,
            ],
            'unit_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
                'default'    => null,
            ],
            'student_id_number' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
                'default'    => null,
            ],
            'student_type' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
                'default'    => null,
            ],
            'employee_type' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
                'default'    => null,
            ],
            'organization_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => true,
                'default'    => null,
            ],
            'college' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => true,
                'default'    => null,
            ],
            'id_card_image' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'id_selfie_image' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'avatar_path' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
            ],
            'signature_path' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['Active', 'Pending', 'Rejected', 'Suspended', 'Archived'],
                'default'    => 'Active',
                'null'       => false,
            ],
            'is_verified' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
                'null'       => false,
            ],
            'email_notifications_enabled' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'unsigned'   => true,
                'default'    => 1,
                'null'       => false,
                'comment'    => 'Per-account opt-in for ticket/request email updates (SSU alerts, dispatch, etc.)',
            ],
            'is_mfa_enabled' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'unsigned'   => true,
                'default'    => 0,
                'null'       => false,
                'comment'    => 'Optional two-factor authentication via email OTP (0: disabled, 1: enabled)',
            ],
            'failed_login_attempts' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 0,
                'null'       => false,
            ],
            'lockout_until' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'last_login_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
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
        $this->forge->addUniqueKey('email', 'uq_users_email');
        $this->forge->addKey('role', false, false, 'idx_users_role');
        $this->forge->addKey('status', false, false, 'idx_users_status');
        $this->forge->addKey('unit_id', false, false, 'idx_users_unit');
        $this->forge->addKey('username', false, false, 'idx_users_username');
        $this->forge->addKey('last_login_at', false, false, 'idx_users_last_login');

        $this->forge->addForeignKey('unit_id', 'units', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_users_unit');

        $this->forge->createTable('users', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('users', true);
    }
}
