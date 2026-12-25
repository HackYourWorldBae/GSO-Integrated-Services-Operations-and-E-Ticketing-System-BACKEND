<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Migration 12: Create Auth & Security Tables
 *
 * Consolidates authentication, token, and MFA challenge storage:
 *   - user_sessions       (one active session per user + real-time presence)
 *   - otp_codes           (registration email verification OTPs)
 *   - password_resets     (SHA-256 hashed password reset tokens)
 *   - user_mfa_challenges (hardened: VARCHAR(128) SHA-256 otp_code, purpose, resend_count)
 *
 * Depends on: users (000002)
 */
class CreateAuthAndSecurityTables extends Migration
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
        // user_sessions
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
                'null'       => false,
            ],
            'session_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => false,
            ],
            'ip_address' => [
                'type'       => 'VARCHAR',
                'constraint' => 45,
                'null'       => true,
                'default'    => null,
            ],
            'user_agent' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'default' => new RawSql('CURRENT_TIMESTAMP'),
                'null'    => false,
            ],
            'last_activity' => [
                'type'    => 'TIMESTAMP',
                'default' => $updatedAtDefault,
                'null'    => false,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addUniqueKey('user_id', 'uq_user_sessions_user');
        $this->forge->addKey('session_id', false, false, 'idx_user_sessions_sid');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_user_sessions_user');
        $this->forge->createTable('user_sessions', true, $tableOptions);

        // -------------------------------------------------------------------
        // otp_codes
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'email' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'code' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => false,
            ],
            'expires_at' => [
                'type' => 'DATETIME',
                'null' => false,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'default' => new RawSql('CURRENT_TIMESTAMP'),
                'null'    => false,
            ],
            'user_data' => [
                'type' => 'TEXT',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('email', false, false, 'idx_otp_email');
        $this->forge->createTable('otp_codes', true, $tableOptions);

        // -------------------------------------------------------------------
        // password_resets
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'email' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'token' => [
                'type'       => 'VARCHAR',
                'constraint' => 128,
                'null'       => false,
            ],
            'expires_at' => [
                'type' => 'DATETIME',
                'null' => false,
            ],
            'created_at' => [
                'type'    => 'TIMESTAMP',
                'default' => new RawSql('CURRENT_TIMESTAMP'),
                'null'    => false,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('email', false, false, 'idx_password_resets_email');
        $this->forge->addKey('token', false, false, 'idx_password_resets_token');
        $this->forge->createTable('password_resets', true, $tableOptions);

        // -------------------------------------------------------------------
        // user_mfa_challenges (Security Audit H8 hardened schema)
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
                'null'       => false,
            ],
            'temp_token' => [
                'type'       => 'VARCHAR',
                'constraint' => 64,
                'null'       => false,
            ],
            'otp_code' => [
                'type'       => 'VARCHAR',
                'constraint' => 128,
                'null'       => false,
            ],
            'purpose' => [
                'type'       => 'VARCHAR',
                'constraint' => 32,
                'default'    => 'login',
                'null'       => false,
            ],
            'expires_at' => [
                'type' => 'DATETIME',
                'null' => false,
            ],
            'attempts' => [
                'type'       => 'TINYINT',
                'constraint' => 3,
                'unsigned'   => true,
                'default'    => 0,
                'null'       => false,
            ],
            'resend_count' => [
                'type'       => 'INT',
                'constraint' => 10,
                'unsigned'   => true,
                'default'    => 0,
                'null'       => false,
            ],
            'ip_address' => [
                'type'       => 'VARCHAR',
                'constraint' => 45,
                'null'       => true,
            ],
            'user_agent' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => false,
            ],
            'updated_at' => [
                'type' => 'DATETIME',
                'null' => true,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('temp_token', false, false, 'idx_mfa_temp_token');
        $this->forge->addKey('user_id', false, false, 'idx_mfa_user_id');
        $this->forge->addKey('expires_at', false, false, 'idx_mfa_expires_at');
        $this->forge->addForeignKey('user_id', 'users', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_mfa_user');
        $this->forge->createTable('user_mfa_challenges', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('user_mfa_challenges', true);
        $this->forge->dropTable('password_resets', true);
        $this->forge->dropTable('otp_codes', true);
        $this->forge->dropTable('user_sessions', true);
    }
}
