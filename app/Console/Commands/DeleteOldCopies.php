<?php

namespace App\Console\Commands;

use App\Models\StaleFile;
use App\Models\Workspace;
use App\Services\FileMover;
use Illuminate\Console\Command;

/** Deletes the originals `smackchat:move-files` kept. Each only while the moved file is really there. */
class DeleteOldCopies extends Command
{
    protected $signature = 'smackchat:delete-old-copies
        {--workspace= : Only the workspace with this slug}
        {--dry-run : Only say how many there are}
        {--force : Do not ask}';

    protected $description = 'Delete the old copies of files that were moved into a company\'s R2 bucket';

    public function handle(FileMover $mover): int
    {
        $workspaces = Workspace::query()
            ->whereIn('id', StaleFile::query()->whereNotNull('now_path')->select('workspace_id'))
            ->when($this->option('workspace'), fn ($query, $slug) => $query->where('slug', $slug))
            ->get();

        foreach ($workspaces as $workspace) {
            $this->line($workspace->slug.': '.$mover->oldCopies($workspace)->count().' old copies');
        }

        if ($workspaces->isEmpty()) {
            $this->info('There are no old copies.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Delete them? This cannot be undone. The files in R2 stay.')) {
            return self::SUCCESS;
        }

        $kept = 0;

        foreach ($workspaces as $workspace) {
            $done = $mover->deleteOldCopies($workspace);
            $kept += $done['kept'];
            $this->info("{$workspace->slug}: deleted {$done['deleted']}, kept {$done['kept']}.");
        }

        if ($kept > 0) {
            $this->warn('Some were kept: the moved file could not be found, or storage did not answer.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
