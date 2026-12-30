<?php

namespace App\Console\Commands;

use App\Services\Feed\FeedPosts;
use Illuminate\Console\Command;

class PostScheduled extends Command
{
    protected $signature = 'smackchat:post-scheduled';

    protected $description = 'Put the feed posts on the feed whose scheduled time has come';

    public function handle(FeedPosts $posts): int
    {
        $posted = $posts->publishDue();

        if ($posted > 0) {
            $this->info("Posted {$posted} scheduled post(s).");
        }

        return self::SUCCESS;
    }
}
