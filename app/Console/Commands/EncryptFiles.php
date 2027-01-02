<?php

namespace App\Console\Commands;

use App\Models\Workspace;
use App\Services\FileMover;
use App\Support\FileCipher;
use Illuminate\Console\Command;

/**
 * Encrypts every file that was stored before files were encrypted, in a bucket and on this
 * server, and says what is left. It is what `smackchat:move-files` does each minute, all at once
 * and until it is done: each file becomes a new, encrypted one in its place, which is read back
 * and compared before anything points at it. Files keep opening meanwhile, and it can be stopped
 * and run again at any time.
 *
 *   php artisan smackchat:encrypt-files --dry-run     what there is to do
 *   php artisan smackchat:encrypt-files               do it
 *   php artisan smackchat:encrypt-files --delete-originals   and delete what was not encrypted
 */
class EncryptFiles extends Command
{
    protected $signature = 'smackchat:encrypt-files
        {--workspace= : Only the workspace with this slug}
        {--dry-run : Only say what is not encrypted}
        {--delete-originals : Afterwards, delete the originals that are not encrypted}
        {--force : Do not ask before deleting them}
        {--seconds=0 : Stop after this long. 0 goes on until it is done}';

    protected $description = 'Encrypt the files that were stored before files were encrypted';

    public function handle(FileMover $mover): int
    {
        if (! FileCipher::on()) {
            $this->error('Files are not encrypted on this server: SMACKCHAT_ENCRYPT_FILES is off.');

            return self::FAILURE;
        }

        $seconds = max(0, (int) $this->option('seconds'));
        $stop = now()->addSeconds($seconds);
        $late = fn () => $seconds > 0 && now()->greaterThanOrEqualTo($stop);
        $workspaces = Workspace::query()->when($this->option('workspace'), fn ($query, $slug) => $query->where('slug', $slug))->orderBy('id')->get();
        // Photos of people who have no company open belong to no round of a company.
        $everyone = ! $this->option('workspace');

        if ($this->option('dry-run')) {
            $this->report($mover, $workspaces, $everyone);

            return self::SUCCESS;
        }

        foreach ($workspaces as $workspace) {
            if ($late()) {
                break;
            }

            if (array_sum($mover->waiting($workspace)) === 0) {
                continue;
            }

            $done = $mover->run($workspace, $late);
            $this->line("{$workspace->slug}: encrypted {$done['moved']}, missing {$done['missing']}, failed {$done['failed']}.");
        }

        if ($everyone && ! $late()) {
            $done = $mover->encryptStrayPhotos($late);

            if (array_sum($done) > 0) {
                $this->line("Photos of people without a company: encrypted {$done['moved']}, missing {$done['missing']}, failed {$done['failed']}.");
            }
        }

        $left = $this->report($mover, $workspaces, $everyone, $late());

        if ($this->option('delete-originals')) {
            $left += $this->deleteOriginals($mover, $workspaces);
        }

        return $left > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Says what is not encrypted yet, and the originals that are kept.
     *
     * @param  iterable<Workspace>  $workspaces
     * @param  bool  $stopped  the time that was given ran out
     * @return int how many files are not encrypted
     */
    private function report(FileMover $mover, iterable $workspaces, bool $everyone, bool $stopped = false): int
    {
        $left = 0;
        $originals = 0;

        foreach ($workspaces as $workspace) {
            $waiting = array_filter($mover->waiting($workspace));
            $left += array_sum($waiting);
            $originals += $mover->oldCopies($workspace)->count();

            if ($waiting) {
                $this->line($workspace->slug.': '.collect($waiting)->map(fn (int $count, string $kind) => $count.' '.str_replace('_', ' ', $kind))->implode(', '));
            }
        }

        if ($everyone && ($photos = $mover->strayPhotos()->count()) > 0) {
            $left += $photos;
            $this->line("Photos of people without a company: {$photos}");
        }

        if ($left === 0) {
            $this->info('Every file is encrypted.');
        } elseif ($this->option('dry-run')) {
            $this->warn(number_format($left).' '.($left === 1 ? 'file is' : 'files are').' not encrypted yet. Run this without --dry-run.');
        } elseif ($stopped) {
            $this->warn(number_format($left).' '.($left === 1 ? 'file is' : 'files are').' not encrypted yet: the time ran out. Run this again.');
        } else {
            $this->warn(number_format($left).' '.($left === 1 ? 'file' : 'files').' could not be encrypted: not found where it should be, or storage did not answer. Run this again.');
        }

        if ($originals > 0 && ! $this->option('delete-originals')) {
            $this->line(number_format($originals).' '.($originals === 1 ? 'original is' : 'originals are').' still kept as '.($originals === 1 ? 'it was' : 'they were').' stored, not encrypted. Open a few files, then run this with --delete-originals.');
        }

        return $left;
    }

    /**
     * @param  iterable<Workspace>  $workspaces
     * @return int how many could not be deleted
     */
    private function deleteOriginals(FileMover $mover, iterable $workspaces): int
    {
        $originals = collect($workspaces)->sum(fn (Workspace $workspace) => $mover->oldCopies($workspace)->count());

        if ($originals === 0) {
            return 0;
        }

        if (! $this->option('force') && ! $this->confirm("Delete {$originals} originals that are not encrypted? This cannot be undone. The encrypted files stay.")) {
            return 0;
        }

        $kept = 0;

        foreach ($workspaces as $workspace) {
            $done = $mover->deleteOldCopies($workspace);
            $kept += $done['kept'];

            if ($done['deleted'] + $done['kept'] > 0) {
                $this->line("{$workspace->slug}: deleted {$done['deleted']} originals, kept {$done['kept']}.");
            }
        }

        if ($kept > 0) {
            $this->warn('Some were kept: the encrypted file could not be found, or storage did not answer.');
        }

        return $kept;
    }
}
