<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * BorrowingRequestModel - Model for borrowing_requests table
 */
class BorrowingRequestModel extends Model
{
    protected $table            = 'borrowing_requests';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useSoftDeletes   = false;
    protected $protectFields    = true;
    protected $allowedFields    = [
        'ticket_id',
        'borrower_name',
        'borrower_id_number',
        'borrower_type',
        'department_major',
        'borrower_email',
        'borrower_contact',
        'item_name_requested',
        'item_model_requested',
        'quantity_needed',
        'purpose_project',
        'date_needed',
        'expected_return_date',
        'terms_agreed',
        'terms_agreed_at',
        'status',
        'assigned_inventory_id',
        'assigned_quantity',
        'picked_up_at',
        'picked_up_by',
        'returned_at',
        'returned_by',
        'return_condition',
        'return_notes',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    protected $validationRules = [
        'ticket_id'              => 'required|max_length[60]',
        'borrower_name'          => 'required|max_length[255]',
        'borrower_id_number'     => 'required|max_length[50]',
        'borrower_type'          => 'required|in_list[student,faculty,staff]',
        'borrower_email'         => 'required|valid_email|max_length[255]',
        'borrower_contact'       => 'required|max_length[30]',
        'item_name_requested'    => 'required|max_length[255]',
        'quantity_needed'        => 'permit_empty|integer|greater_than_equal_to[1]',
        'purpose_project'        => 'required',
        'date_needed'            => 'required|valid_date',
        'expected_return_date'   => 'required|valid_date',
        'terms_agreed'           => 'required|in_list[0,1]',
    ];

    protected $validationMessages = [
        'terms_agreed' => [
            'in_list' => 'You must agree to the terms and conditions.',
        ],
    ];

    // -------------------------------------------------------------------------
    // Custom Query Methods
    // -------------------------------------------------------------------------

    /**
     * Get borrowing request by ticket ID
     */
    public function getByTicket(string $ticketId): ?array
    {
        return $this->where('ticket_id', $ticketId)->first();
    }

    /**
     * Get borrowing requests queue for unit admin dashboard (FGMU or LEAU)
     */
    public function getQueue(string $status = '', int $limit = 100, int $offset = 0, int $unitId = 2): array
    {
        $builder = $this->builder()
            ->select('borrowing_requests.*, tickets.service_type, tickets.submitted_at, tickets.is_escalated_to_director, tickets.escalation_reason, tickets.escalated_at, tickets.escalated_by, tickets.is_approval_delayed, tickets.approval_delay_reason, tickets.status as ticket_status, users.first_name, users.last_name, users.email, esc_user.first_name as escalated_by_first_name, esc_user.last_name as escalated_by_last_name')
            ->join('tickets', 'tickets.id = borrowing_requests.ticket_id')
            ->join('users', 'users.id = tickets.user_id')
            ->join('users as esc_user', 'esc_user.id = tickets.escalated_by', 'left');

        if ($unitId > 0) {
            $builder->where('tickets.unit_id', $unitId);
        }

        if ($status) {
            $builder->where('borrowing_requests.status', $status);
        }

        $builder->orderBy('borrowing_requests.created_at', 'DESC')
                ->limit($limit, $offset);

        return $builder->get()->getResultArray();
    }

    /**
     * Get overdue borrowing requests.
     * Returns requests already flagged overdue, plus any picked-up requests
     * past their return date (safety net in case the auto-sync has not run yet).
     */
    public function getOverdue(int $unitId = 0, ?int $limit = null, ?int $offset = null): array
    {
        $today = date('Y-m-d');

        $builder = $this->select('borrowing_requests.*')
            ->join('tickets', 'tickets.id = borrowing_requests.ticket_id')
            ->groupStart()
                ->where('borrowing_requests.status', 'overdue')
                ->orGroupStart()
                    ->where('borrowing_requests.status', 'picked_up')
                    ->where('borrowing_requests.expected_return_date <', $today)
                ->groupEnd()
            ->groupEnd();

        if ($unitId > 0) {
            $builder->where('tickets.unit_id', $unitId);
        }

        $builder->orderBy('borrowing_requests.expected_return_date', 'ASC');
        if ($limit !== null) {
            $builder->limit($limit, $offset ?? 0);
        }

        return $builder->findAll();
    }

    /**
     * Mark overdue items atomically in a single batch update.
     */
    public function markOverdue(): int
    {
        $today = date('Y-m-d');
        $now   = date('Y-m-d H:i:s');

        $this->db->transStart();

        $overdueRows = $this->db->table($this->table)
            ->select('ticket_id')
            ->where('status', 'picked_up')
            ->where('expected_return_date <', $today)
            ->get()
            ->getResultArray();

        $ticketIds = array_values(array_filter(array_column($overdueRows, 'ticket_id')));

        if (empty($ticketIds)) {
            $this->db->transComplete();
            return 0;
        }

        $this->builder()
            ->whereIn('ticket_id', $ticketIds)
            ->where('status', 'picked_up')
            ->update([
                'status'     => 'overdue',
                'updated_at' => $now,
            ]);
        $affected = (int) $this->db->affectedRows();

        $this->db->table('tickets')
            ->whereIn('id', $ticketIds)
            ->update([
                'status_label' => 'Overdue for Return',
                'updated_at'   => $now,
            ]);

        $this->db->transComplete();

        return $this->db->transStatus() !== false ? $affected : 0;
    }

    /**
     * Check if a borrowing request exists for a given ticket ID.
     */
    public function hasBorrowingRequest(string $ticketId): bool
    {
        return $this->where('ticket_id', $ticketId)->countAllResults() > 0;
    }
}