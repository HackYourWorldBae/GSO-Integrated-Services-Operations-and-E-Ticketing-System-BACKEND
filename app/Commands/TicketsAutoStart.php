<?php

namespace App\Commands;

use App\Libraries\ScheduledTicketSyncService;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class TicketsAutoStart extends BaseCommand
{
    protected $group       = 'Maintenance';
    protected $name        = 'tickets:auto-start';
    protected $description = 'Transitions scheduled (step 4) tickets whose implementation date has arrived to active (step 5)';
    protected $usage       = 'tickets:auto-start [--unit-id=N]';
    protected $options     = [
        '--unit-id' => 'Optional numeric unit ID to scope execution',
    ];

    public function run(array $params)
    {
        $unitOpt = CLI::getOption('unit-id');
        $unitId  = is_numeric($unitOpt) ? (int) $unitOpt : null;

        $count = ScheduledTicketSyncService::autoStartDueTickets($unitId, null);
        CLI::write("Auto-started {$count} scheduled ticket(s).", $count > 0 ? 'green' : 'cyan');
    }
}
