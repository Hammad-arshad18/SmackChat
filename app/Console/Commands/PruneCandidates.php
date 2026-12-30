<?php

namespace App\Console\Commands;

use App\Services\Recruitment\Recruitment;
use Illuminate\Console\Command;

class PruneCandidates extends Command
{
    protected $signature = 'smackchat:prune-candidates';

    protected $description = 'Delete candidates who were not hired, as long after the last thing that happened to them as each company chose';

    public function handle(Recruitment $recruitment): int
    {
        $this->info('Deleted '.$recruitment->prune().' candidates.');

        return self::SUCCESS;
    }
}
