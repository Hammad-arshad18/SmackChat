<?php

namespace App\Console\Commands;

use App\Services\Polls;
use Illuminate\Console\Command;

class ClosePolls extends Command
{
    protected $signature = 'smackchat:close-polls';

    protected $description = 'Close polls that have reached their time and show their result in open chats';

    public function handle(Polls $polls): int
    {
        $closed = $polls->closeDue();

        if ($closed > 0) {
            $this->info("Closed {$closed} poll(s).");
        }

        return self::SUCCESS;
    }
}
