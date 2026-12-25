<?php

namespace App\Console\Commands;

use App\Services\MachineAttendance;
use Illuminate\Console\Command;

class CloseMachineDays extends Command
{
    protected $signature = 'smackchat:close-days';

    protected $description = 'Settle attendance machine days after the cutoff and post them to Timesheets';

    public function handle(MachineAttendance $machine): int
    {
        $this->info('Settled '.$machine->closeDays().' days.');

        return self::SUCCESS;
    }
}
