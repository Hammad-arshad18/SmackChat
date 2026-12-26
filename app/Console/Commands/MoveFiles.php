<?php

namespace App\Console\Commands;

use App\Models\StorageBucket;
use App\Services\FileMover;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Brings the older files of every company with its own R2 bucket into that bucket. Runs every
 * minute from the scheduler and goes on where it stopped.
 */
class MoveFiles extends Command
{
    protected $signature = 'smackchat:move-files
        {--workspace= : Only the workspace with this slug}
        {--dry-run : Only say what would be moved}
        {--now : Also try again what was missing or failed within the last hour}
        {--seconds=240 : Stop after this long}';

    protected $description = 'Move each company\'s older files into the R2 bucket it uses now';

    public function handle(FileMover $mover): int
    {
        $stop = now()->addSeconds(max(1, (int) $this->option('seconds')));
        $late = fn () => now()->greaterThanOrEqualTo($stop);
        $failed = 0;

        if (! $this->option('dry-run')) {
            $mover->takeOutPhotos();
        }

        $buckets = StorageBucket::query()
            ->with('workspace')
            ->where('active', true)
            ->whereHas('workspace', fn ($workspaces) => $workspaces->when($this->option('workspace'), fn ($query, $slug) => $query->where('slug', $slug)))
            ->get();

        foreach ($buckets as $bucket) {
            $waiting = $mover->waiting($bucket->workspace);

            if (array_sum($waiting) === 0) {
                continue;
            }

            if ($this->option('dry-run')) {
                $this->info($bucket->workspace->slug.': '.collect($waiting)->filter()->map(fn (int $count, string $kind) => $count.' '.$kind)->implode(', '));

                continue;
            }

            if ($late()) {
                break;
            }

            if ($this->resting($bucket)) {
                continue;
            }

            $done = $mover->run($bucket->workspace, $late);
            $failed += $done['failed'];
            $this->info("{$bucket->workspace->slug}: moved {$done['moved']}, missing {$done['missing']}, failed {$done['failed']}.");
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Nothing but trouble the last time: asking again every minute does not help. */
    private function resting(StorageBucket $bucket): bool
    {
        $last = $bucket->last_move;

        return ! $this->option('now')
            && $last
            && $last['moved'] === 0
            && $last['missing'] + $last['failed'] > 0
            && Carbon::parse($last['at'])->gt(now()->subHour());
    }
}
