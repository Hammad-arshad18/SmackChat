<?php

namespace App\Console\Commands;

use App\Services\MachineAttendance;
use Illuminate\Console\Command;

class BuildAttendance extends Command
{
    protected $signature = 'smackchat:build-attendance {--seconds=40 : Stop after this long}';

    protected $description = 'Work out attendance days from imported machine punches, a little at a time';

    public function handle(MachineAttendance $machine): int
    {
        $this->info('Worked out '.$machine->workQueue((float) $this->option('seconds')).' days.');

        return self::SUCCESS;
    }
}
