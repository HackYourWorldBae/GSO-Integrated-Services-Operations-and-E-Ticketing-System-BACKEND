<?php

namespace App\Commands;

use App\Models\BorrowingRequestModel;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class BorrowingMarkOverdue extends BaseCommand
{
    protected $group       = 'Maintenance';
    protected $name        = 'borrowing:mark-overdue';
    protected $description = 'Marks picked-up borrowing requests past expected_return_date as overdue';
    protected $usage       = 'borrowing:mark-overdue';

    public function run(array $params)
    {
        $model   = new BorrowingRequestModel();
        $updated = $model->markOverdue();

        try {
            cache()->save('borrowing_overdue_sync', time(), 300);
        } catch (\Throwable $e) {
            // Non-fatal
        }

        CLI::write("Marked {$updated} borrowing request(s) as overdue.", $updated > 0 ? 'green' : 'cyan');
    }
}
