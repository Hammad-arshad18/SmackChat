<?php

namespace App\Console\Commands;

use App\Models\StorageBucket;
use App\Models\Workspace;
use App\Services\FileMover;
use App\Support\FileCipher;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Brings the older files of every company with its own R2 bucket into that bucket, and encrypts
 * the files of every company that were stored before files were encrypted. Runs every minute from
 * the scheduler and goes on where it stopped.
 */
class MoveFiles extends Command
{
    protected $signature = 'smackchat:move-files
        {--workspace= : Only the workspace with this slug}
        {--dry-run : Only say what would be moved}
        {--now : Also try again what was missing or failed within the last hour}
        {--seconds=240 : Stop after this long}';

    protected $description = 'Move each company\'s older files into the R2 bucket it uses now, and encrypt the ones that are not';

    public function handle(FileMover $mover): int
    {
        $stop = now()->addSeconds(max(1, (int) $this->option('seconds')));
        $late = fn () => now()->greaterThanOrEqualTo($stop);
        $failed = 0;

        if (! $this->option('dry-run')) {
            $mover->takeOutPhotos();
        }

        $buckets = StorageBucket::query()->where('active', true)->get()->keyBy('workspace_id');

        $workspaces = Workspace::query()
            ->when($this->option('workspace'), fn ($query, $slug) => $query->where('slug', $slug))
            // A company without a bucket has something to do only while files are encrypted.
            ->when(! FileCipher::on(), fn ($query) => $query->whereKey($buckets->keys()))
            ->get();

        foreach ($workspaces as $workspace) {
            $waiting = $mover->waiting($workspace);

            if (array_sum($waiting) === 0) {
                continue;
            }

            if ($this->option('dry-run')) {
                $this->info($workspace->slug.': '.collect($waiting)->filter()->map(fn (int $count, string $kind) => $count.' '.$kind)->implode(', '));

                continue;
            }

            if ($late()) {
                break;
            }

            if ($this->resting($workspace, $buckets->get($workspace->id))) {
                continue;
            }

            $done = $mover->run($workspace, $late);
            $failed += $done['failed'];
            $this->info("{$workspace->slug}: moved {$done['moved']}, missing {$done['missing']}, failed {$done['failed']}.");

            if (! $buckets->has($workspace->id) && $done['moved'] === 0 && $done['missing'] + $done['failed'] > 0) {
                Cache::put($this->restKey($workspace), true, now()->addHour());
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Nothing but trouble the last time: asking again every minute does not help. */
    private function resting(Workspace $workspace, ?StorageBucket $bucket): bool
    {
        if ($this->option('now')) {
            return false;
        }

        $last = $bucket?->last_move;

        return $bucket
            ? $last && $last['moved'] === 0 && $last['missing'] + $last['failed'] > 0 && Carbon::parse($last['at'])->gt(now()->subHour())
            : Cache::has($this->restKey($workspace));
    }

    /** A company without a bucket has no row to note its last round on. */
    private function restKey(Workspace $workspace): string
    {
        return 'files-rest:'.$workspace->id;
    }
}
