<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Migration 14: Create System & Operations Tables
 *
 * Consolidates global configuration, backups, and operations hub entities:
 *   - system_settings   (with default JWT, email, backup, maintenance, and working-hours keys)
 *   - system_backups    (including backup_category)
 *   - catalog_materials (including quantity_available and quantity_total stock tracking)
 *   - special_holidays  (SLA & business-day calendar exclusions)
 *
 * Depends on: users (000002)
 */
class CreateSystemAndOperationsTables extends Migration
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
        // system_settings
        // -------------------------------------------------------------------
        $this->forge->addField([
            'key' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => false,
            ],
            'value' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'description' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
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
        $this->forge->addPrimaryKey('key');
        $this->forge->createTable('system_settings', true, $tableOptions);

        // Idempotent baseline system configuration defaults
        $this->db->table('system_settings')->ignore(true)->insertBatch([
            ['key' => 'jwt_access_ttl',                'value' => '3600',                                                                                                                       'description' => 'Access token lifetime in seconds (default: 1 hour)'],
            ['key' => 'jwt_refresh_ttl',               'value' => '604800',                                                                                                                     'description' => 'Refresh token lifetime in seconds (default: 7 days)'],
            ['key' => 'resend_api_key',                'value' => '',                                                                                                                           'description' => 'API Key for Resend email notification service'],
            ['key' => 'resend_from_email',             'value' => 'GSO E-Ticketing <onboarding@resend.dev>',                                                                                    'description' => 'Sender email address for outgoing system emails'],
            ['key' => 'resend_notifications_enabled',  'value' => '1',                                                                                                                          'description' => 'Global toggle for email notification dispatch (1 = active, 0 = paused)'],
            ['key' => 'google_drive_folder_id',        'value' => null,                                                                                                                         'description' => 'Target Google Drive folder ID for cloud database backups'],
            ['key' => 'google_drive_credentials_json', 'value' => null,                                                                                                                         'description' => 'Google Cloud Service Account JSON credentials'],
            ['key' => 'maintenance_mode',              'value' => '0',                                                                                                                          'description' => 'Emergency or scheduled maintenance mode switch (1 = active, 0 = inactive)'],
            ['key' => 'maintenance_message',           'value' => 'The GSO E-Ticketing System is currently undergoing maintenance and database synchronization. Please check back shortly.', 'description' => 'Announcement message displayed to users during maintenance mode'],
            ['key' => 'maintenance_countdown_seconds', 'value' => '30',                                                                                                                         'description' => 'Countdown in seconds provided to active users before automated session logout'],
            ['key' => 'maintenance_activated_at',      'value' => null,                                                                                                                         'description' => 'Timestamp when maintenance mode was initiated'],
            ['key' => 'work_start_time',               'value' => '08:00',                                                                                                                      'description' => 'Daily operational starting time (HH:mm in 24-hr format)'],
            ['key' => 'work_end_time',                 'value' => '17:00',                                                                                                                      'description' => 'Daily operational ending time (HH:mm in 24-hr format)'],
            ['key' => 'lunch_start_time',              'value' => '12:00',                                                                                                                      'description' => 'Daily lunch break window start time (HH:mm in 24-hr format)'],
            ['key' => 'lunch_end_time',                'value' => '13:00',                                                                                                                      'description' => 'Daily lunch break window end time (HH:mm in 24-hr format)'],
            ['key' => 'standard_daily_hours',          'value' => '8.0',                                                                                                                        'description' => 'Standard net operational working hours per business day'],
        ]);

        // -------------------------------------------------------------------
        // system_backups
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'file_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'file_path' => [
                'type'       => 'VARCHAR',
                'constraint' => 500,
                'null'       => false,
            ],
            'file_size_bytes' => [
                'type'     => 'BIGINT',
                'unsigned' => true,
                'default'  => 0,
                'null'     => false,
            ],
            'backup_type' => [
                'type'       => 'ENUM',
                'constraint' => ['manual', 'scheduled'],
                'default'    => 'manual',
                'null'       => false,
            ],
            'backup_category' => [
                'type'       => 'ENUM',
                'constraint' => ['database', 'media', 'full'],
                'default'    => 'database',
                'null'       => false,
            ],
            'tables_included' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'google_drive_file_id' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'google_drive_link' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'google_drive_status' => [
                'type'       => 'ENUM',
                'constraint' => ['not_configured', 'pending', 'uploaded', 'failed'],
                'default'    => 'not_configured',
                'null'       => false,
            ],
            'google_drive_error' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => ['completed', 'in_progress', 'failed'],
                'default'    => 'completed',
                'null'       => false,
            ],
            'notes' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
            ],
            'created_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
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
        $this->forge->addKey('created_at', false, false, 'idx_backups_created');
        $this->forge->addKey('status', false, false, 'idx_backups_status');
        $this->forge->addKey('created_by', false, false, 'fk_backups_user');
        $this->forge->addForeignKey('created_by', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_backups_user');
        $this->forge->createTable('system_backups', true, $tableOptions);

        // -------------------------------------------------------------------
        // catalog_materials
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'unit_code' => [
                'type'       => 'VARCHAR',
                'constraint' => 10,
                'null'       => false,
                'comment'    => 'Sub-unit identifier: FGMU or LEAU',
            ],
            'category' => [
                'type'       => 'VARCHAR',
                'constraint' => 60,
                'null'       => false,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'unit' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'default'    => 'pcs',
                'null'       => false,
            ],
            'default_price' => [
                'type'       => 'DECIMAL',
                'constraint' => '10,2',
                'default'    => '0.00',
                'null'       => false,
            ],
            'quantity_available' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'default'    => 50,
                'null'       => false,
            ],
            'quantity_total' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'default'    => 50,
                'null'       => false,
            ],
            'is_active' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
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
        $this->forge->addKey(['unit_code', 'is_active'], false, false, 'idx_catalog_unit_active');
        $this->forge->addKey('category', false, false, 'idx_catalog_category');
        $this->forge->addKey('name', false, false, 'idx_catalog_name');
        $this->forge->addKey(['quantity_available', 'quantity_total'], false, false, 'idx_catalog_quantities');
        $this->forge->createTable('catalog_materials', true, $tableOptions);

        // -------------------------------------------------------------------
        // special_holidays
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'holiday_date' => [
                'type' => 'DATE',
                'null' => false,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'type' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'default'    => 'special_non_working',
                'null'       => false,
            ],
            'is_recurring' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'is_active' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
                'null'       => false,
            ],
            'notes' => [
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
        $this->forge->addKey(['holiday_date', 'is_active'], false, false, 'idx_special_holidays_date');
        $this->forge->addKey('is_recurring', false, false, 'idx_special_holidays_recurring');
        $this->forge->createTable('special_holidays', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('special_holidays', true);
        $this->forge->dropTable('catalog_materials', true);
        $this->forge->dropTable('system_backups', true);
        $this->forge->dropTable('system_settings', true);
    }
}
