<?php

namespace App\Console\Commands;

use App\Services\BiotimeCommands;
use Illuminate\Console\Command;

class CheckConnectors extends Command
{
    protected $signature = 'smackchat:check-connectors';

    protected $description = 'Email the owner once when a leaver is not blocked on the machine';

    /** A quiet connector is not mailed: Settings → Attendance shows it, and it can drop out many times a day. */
    public function handle(BiotimeCommands $commands): int
    {
        $this->info('Warned about '.$commands->warnAboutBlocks().' blocks.');

        return self::SUCCESS;
    }
}
