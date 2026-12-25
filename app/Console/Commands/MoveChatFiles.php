<?php

namespace App\Console\Commands;

use App\Models\Attachment;
use App\Models\User;
use App\Services\ChatFiles;
use Illuminate\Console\Command;
use Throwable;

/**
 * Moves chat files and profile photos from before R2 into the bucket. Safe to stop and run again:
 * a file counts as moved only after its copy in R2 was checked.
 */
class MoveChatFiles extends Command
{
    protected $signature = 'smackchat:move-files-to-r2 {--dry-run : Only say what would be moved} {--delete-local : Delete each local file once its copy was checked}';

    protected $description = 'Move chat files and profile photos stored on this server to Cloudflare R2';

    public function handle(ChatFiles $files): int
    {
        $old = Attachment::query()->where('disk', 'local');
        $photos = User::query()->whereNotNull('avatar_path')->where('avatar_disk', 'local');
        $this->info($old->count().' chat files are on this server ('.round($old->sum('size') / 1024 / 1024, 1).' MB).');
        $this->info($photos->count().' profile photos are on this server.');

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        if (! $files->direct()) {
            $this->error('R2 is not set up. Set the R2_* variables first.');

            return self::FAILURE;
        }

        $moved = $missing = $failed = 0;

        $old->with('channel')->eachById(function (Attachment $attachment) use ($files, &$moved, &$missing, &$failed) {
            try {
                if (! $files->exists($attachment)) {
                    $missing++;
                    $this->warn('Attachment '.$attachment->id.': its file is not on this server.');

                    return;
                }

                $files->moveToR2($attachment, (bool) $this->option('delete-local'));
                $moved++;
            } catch (Throwable $exception) {
                $failed++;
                $this->warn('Attachment '.$attachment->id.' was not moved: '.$exception->getMessage());
            }
        });

        $photos->eachById(function (User $user) use ($files, &$moved, &$missing, &$failed) {
            try {
                if (! $files->hasAvatar($user)) {
                    $missing++;
                    $this->warn('Profile photo of user '.$user->id.': its file is not on this server.');

                    return;
                }

                $files->moveAvatarToR2($user, (bool) $this->option('delete-local'));
                $moved++;
            } catch (Throwable $exception) {
                $failed++;
                $this->warn('Profile photo of user '.$user->id.' was not moved: '.$exception->getMessage());
            }
        });

        $this->info("Moved {$moved}, missing {$missing}, failed {$failed}.");

        if ($failed > 0) {
            $this->error('Run this again for the ones that failed. They still work from this server.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
