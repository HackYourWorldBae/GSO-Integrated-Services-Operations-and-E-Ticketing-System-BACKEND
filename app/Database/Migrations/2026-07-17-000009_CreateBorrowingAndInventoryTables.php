<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Database\RawSql;

/**
 * Migration 09: Create Borrowing & Inventory Tables
 *
 * Brings all four borrowing/inventory entities into CI4 migrations with full
 * parity with InventoryItemModel, BorrowingRequestModel,
 * BorrowingAttachmentModel, BorrowingHistoryModel, and performance indexes:
 *   - inventory_items
 *   - borrowing_requests
 *   - borrowing_attachments
 *   - borrowing_history
 *
 * Depends on: units (000001), users (000002), tickets (000004)
 */
class CreateBorrowingAndInventoryTables extends Migration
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
        // inventory_items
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
                'default'    => 2,
                'null'       => false,
            ],
            'name' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'model' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
            ],
            'category' => [
                'type'       => 'ENUM',
                'constraint' => ['tools', 'equipment', 'plants', 'materials', 'others'],
                'default'    => 'tools',
                'null'       => false,
            ],
            'serial_number' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => true,
                'default'    => null,
            ],
            'quantity_total' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'default'    => 1,
                'null'       => false,
            ],
            'quantity_available' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'default'    => 1,
                'null'       => false,
            ],
            'condition_status' => [
                'type'       => 'ENUM',
                'constraint' => ['excellent', 'good', 'fair', 'needs_repair', 'retired'],
                'default'    => 'good',
                'null'       => false,
            ],
            'location' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
                'comment'    => 'Storage location within sub-unit',
            ],
            'description' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'is_active' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 1,
                'null'       => false,
            ],
            'created_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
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
        $this->forge->addKey('unit_id', false, false, 'idx_inventory_unit');
        $this->forge->addKey('category', false, false, 'idx_inventory_category');
        $this->forge->addKey('quantity_available', false, false, 'idx_inventory_available');
        $this->forge->addForeignKey('unit_id', 'units', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_inventory_unit');
        $this->forge->addForeignKey('created_by', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_inventory_creator');
        $this->forge->createTable('inventory_items', true, $tableOptions);

        // -------------------------------------------------------------------
        // borrowing_requests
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
            'borrower_name' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'borrower_id_number' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'default'    => '',
                'null'       => false,
            ],
            'borrower_type' => [
                'type'       => 'ENUM',
                'constraint' => ['student', 'faculty', 'staff'],
                'default'    => 'student',
                'null'       => false,
            ],
            'department_major' => [
                'type'       => 'VARCHAR',
                'constraint' => 150,
                'null'       => true,
                'default'    => null,
            ],
            'borrower_email' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'default'    => '',
                'null'       => false,
            ],
            'borrower_contact' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'default'    => '',
                'null'       => false,
            ],
            'item_name_requested' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => false,
            ],
            'item_model_requested' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
                'null'       => true,
                'default'    => null,
            ],
            'quantity_needed' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'default'    => 1,
                'null'       => false,
            ],
            'purpose_project' => [
                'type' => 'TEXT',
                'null' => false,
            ],
            'date_needed' => [
                'type' => 'DATE',
                'null' => false,
            ],
            'expected_return_date' => [
                'type' => 'DATE',
                'null' => false,
            ],
            'terms_agreed' => [
                'type'       => 'TINYINT',
                'constraint' => 1,
                'default'    => 0,
                'null'       => false,
            ],
            'terms_agreed_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'status' => [
                'type'       => 'ENUM',
                'constraint' => [
                    'pending_director',
                    'approved_director',
                    'declined_director',
                    'inventory_assigned',
                    'ready_for_pickup',
                    'picked_up',
                    'returned',
                    'overdue',
                    'cancelled',
                ],
                'default' => 'pending_director',
                'null'    => false,
            ],
            'assigned_inventory_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
                'default'    => null,
            ],
            'assigned_quantity' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
                'default'    => null,
            ],
            'picked_up_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'picked_up_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'returned_at' => [
                'type'    => 'DATETIME',
                'null'    => true,
                'default' => null,
            ],
            'returned_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'return_condition' => [
                'type'       => 'ENUM',
                'constraint' => ['excellent', 'good', 'fair', 'damaged', 'lost'],
                'null'       => true,
                'default'    => null,
            ],
            'return_notes' => [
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
        $this->forge->addUniqueKey('ticket_id', 'uq_borrowing_ticket');
        $this->forge->addKey('assigned_inventory_id', false, false, 'idx_borrowing_inventory');
        $this->forge->addKey('status', false, false, 'idx_borrowing_status');
        $this->forge->addKey(['date_needed', 'expected_return_date'], false, false, 'idx_borrowing_dates');
        $this->forge->addKey(['status', 'expected_return_date'], false, false, 'idx_borrowing_status_return');
        $this->forge->addForeignKey('ticket_id', 'tickets', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_borrowing_ticket');
        $this->forge->addForeignKey('assigned_inventory_id', 'inventory_items', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_borrowing_inventory');
        $this->forge->addForeignKey('picked_up_by', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_borrowing_picked_by');
        $this->forge->addForeignKey('returned_by', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_borrowing_returned_by');
        $this->forge->createTable('borrowing_requests', true, $tableOptions);

        // -------------------------------------------------------------------
        // borrowing_attachments
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'borrowing_request_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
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
            'file_type' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => true,
                'default'    => null,
            ],
            'file_size_bytes' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
                'default'    => null,
            ],
            'attachment_type' => [
                'type'       => 'ENUM',
                'constraint' => ['usage_photos', 'event_documents', 'project_docs', 'others'],
                'default'    => 'others',
                'null'       => false,
            ],
            'uploaded_at' => [
                'type'    => 'TIMESTAMP',
                'default' => new RawSql('CURRENT_TIMESTAMP'),
                'null'    => false,
            ],
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('borrowing_request_id', false, false, 'idx_b_att_request');
        $this->forge->addForeignKey('borrowing_request_id', 'borrowing_requests', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_b_att_request');
        $this->forge->createTable('borrowing_attachments', true, $tableOptions);

        // -------------------------------------------------------------------
        // borrowing_history
        // -------------------------------------------------------------------
        $this->forge->addField([
            'id' => [
                'type'           => 'INT',
                'constraint'     => 11,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'borrowing_request_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
            ],
            'action' => [
                'type'       => 'VARCHAR',
                'constraint' => 100,
                'null'       => false,
            ],
            'performed_by' => [
                'type'       => 'VARCHAR',
                'constraint' => 36,
                'null'       => true,
                'default'    => null,
            ],
            'details' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'previous_status' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
                'default'    => null,
            ],
            'new_status' => [
                'type'       => 'VARCHAR',
                'constraint' => 50,
                'null'       => true,
                'default'    => null,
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
        ]);
        $this->forge->addPrimaryKey('id');
        $this->forge->addKey('borrowing_request_id', false, false, 'idx_b_hist_request');
        $this->forge->addKey('performed_by', false, false, 'idx_b_hist_user');
        $this->forge->addForeignKey('borrowing_request_id', 'borrowing_requests', 'id', 'CASCADE', 'CASCADE', $isSqlite ? '' : 'fk_b_hist_request');
        $this->forge->addForeignKey('performed_by', 'users', 'id', 'CASCADE', 'SET NULL', $isSqlite ? '' : 'fk_b_hist_user');
        $this->forge->createTable('borrowing_history', true, $tableOptions);
    }

    public function down(): void
    {
        $this->forge->dropTable('borrowing_history', true);
        $this->forge->dropTable('borrowing_attachments', true);
        $this->forge->dropTable('borrowing_requests', true);
        $this->forge->dropTable('inventory_items', true);
    }
}
