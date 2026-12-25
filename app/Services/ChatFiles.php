<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\AttachmentUpload;
use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use App\Support\UploadRules;
use Aws\Exception\AwsException;
use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Where chat files and profile photos are kept: a private Cloudflare R2 bucket, or
 * the local disk while no R2 keys are set. The only place that talks to R2.
 *
 * An app uploads straight to R2 with a link from `issue`, then calls `confirm`.
 * Nothing about the file is believed until `confirm` has looked at it.
 */
class ChatFiles
{
    public const R2 = 'r2';

    /** What a profile photo may be. */
    private const AVATAR_TYPES = ['jpg', 'png', 'webp', 'gif'];

    /** A link that ran out may still have an upload in flight. */
    private const GRACE_MINUTES = 60;

    /** A phone can hold a message in its outbox this long before its files count as never sent. */
    private const UNSENT_DAYS = 3;

    /** Apps upload to and download from R2 themselves. */
    public function direct(): bool
    {
        return collect(['key', 'secret', 'bucket', 'endpoint'])
            ->every(fn (string $name) => filled(config('filesystems.disks.'.self::R2.'.'.$name)));
    }

    /** @return array{upload: string, method: string, url: string, headers: array<string, string>, expires_at: string} */
    public function issue(Channel $channel, User $user, string $name, int $size): array
    {
        abort_unless($this->direct(), 409, 'Direct uploads are not set up on this server.');

        $extension = UploadRules::accept($name, $size);
        $expires = now()->addMinutes((int) config('smackchat.uploads.url_minutes'));
        $path = $this->newPath($channel, $extension);
        $type = UploadRules::mime($extension);
        $link = $this->remote(fn () => $this->disk(self::R2)->temporaryUploadUrl($path, $expires, ['ContentType' => $type]));

        $upload = AttachmentUpload::query()->create([
            'channel_id' => $channel->id,
            'user_id' => $user->id,
            'path' => $path,
            'original_name' => $this->cleanName($name),
            'extension' => $extension,
            'size' => $size,
            'expires_at' => $expires,
        ]);

        return [
            'upload' => $upload->ref(),
            'method' => 'PUT',
            'url' => $link['url'],
            'headers' => ['Content-Type' => $type],
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    /** Checks what was uploaded and makes it an attachment. Asking twice gives the same one. */
    public function confirm(AttachmentUpload $upload): Attachment
    {
        return Cache::lock('attachment-upload:'.$upload->id, 60)->block(15, function () use ($upload) {
            $upload = AttachmentUpload::query()->findOrFail($upload->id);

            return $upload->attachment ?? $this->admit($upload);
        });
    }

    /**
     * The person took the file back before sending it. Its link may still work and an upload may
     * still be on its way, so the row stays for `sweep`.
     */
    public function cancel(AttachmentUpload $upload): void
    {
        // The same lock as `confirm`: a file being checked right now is deleted once that is done.
        Cache::lock('attachment-upload:'.$upload->id, 60)->block(15, function () use ($upload) {
            $upload = AttachmentUpload::query()->findOrFail($upload->id);
            abort_if($upload->attachment?->message_id !== null, 409, 'That file was already sent.');

            if ($upload->attachment) {
                $this->delete($upload->attachment);
            }

            $this->erase(self::R2, $upload->path);
        });
    }

    /** A file that came through this server, as the mobile app sends it. */
    public function keep(Channel $channel, User $user, UploadedFile $file): Attachment
    {
        $extension = UploadRules::accept($file->getClientOriginalName(), (int) $file->getSize());
        $head = (string) file_get_contents($file->getRealPath(), length: UploadRules::HEAD_BYTES);

        if (! UploadRules::matches($extension, $head)) {
            UploadRules::refuse($this->wrongType($extension));
        }

        $disk = $this->direct() ? self::R2 : 'local';
        $path = $disk === self::R2
            ? $this->newPath($channel, $extension)
            : 'attachments/'.$channel->workspace_id.'/'.$channel->id.'/'.Str::uuid()->toString().'.'.$extension;
        $stored = $this->remote(fn () => $this->disk($disk)->putFileAs(dirname($path), $file, basename($path), [
            'ContentType' => UploadRules::mime($extension),
        ]));
        abort_if($stored === false, 503, 'That file could not be stored. Try again in a moment.');

        try {
            return $this->record($channel->id, $user->id, $disk, $path, $file->getClientOriginalName(), $extension, (int) $file->getSize(), $head);
        } catch (Throwable $exception) {
            $this->erase($disk, $path);

            throw $exception;
        }
    }

    /** @return array{url: string, expires_at: string|null} */
    public function downloadLink(Attachment $attachment): array
    {
        if ($attachment->disk !== self::R2) {
            return ['url' => $attachment->url(), 'expires_at' => null];
        }

        $expires = now()->addMinutes((int) config('smackchat.uploads.url_minutes'));
        $name = str_replace(['/', '\\'], '-', $attachment->original_name);

        return [
            'url' => $this->remote(fn () => $this->disk(self::R2)->temporaryUrl($attachment->path, $expires, [
                // From the record, never from what the uploader told R2.
                'ResponseContentType' => $attachment->mime_type,
                'ResponseContentDisposition' => HeaderUtils::makeDisposition(
                    $attachment->opensInBrowser() ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                    $name,
                    str_replace('%', '-', Str::ascii($name)),
                ),
                'ResponseCacheControl' => 'private, max-age=604800, immutable',
            ])),
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    public function exists(Attachment $attachment): bool
    {
        return $this->remote(fn () => $this->disk($attachment->disk)->exists($attachment->path));
    }

    /** The file, then its row. If the file cannot be deleted the row stays, so it can be tried again. */
    public function delete(Attachment $attachment): void
    {
        abort_unless($this->erase($attachment->disk, $attachment->path), 503, 'That file could not be deleted. Try again in a moment.');
        $attachment->delete();
    }

    /** The files of a deleted message. One that storage does not delete now is left to `sweep`. */
    public function deleteFrom(Message $message): void
    {
        $message->attachments()->get()->each(fn (Attachment $attachment) => $this->discard($attachment));
    }

    /** Like `delete`, for when nobody is waiting for the answer. */
    public function discard(Attachment $attachment): bool
    {
        return $this->erase($attachment->disk, $attachment->path) && $attachment->delete();
    }

    /** A file from before R2. The row points at the copy only after the copy was checked. */
    public function moveToR2(Attachment $attachment, bool $deleteLocal): void
    {
        $from = $attachment->path;
        $local = $this->disk($attachment->disk);
        $path = $this->newPath($attachment->channel, $attachment->extension ?: pathinfo($from, PATHINFO_EXTENSION));

        try {
            $this->remote(function () use ($local, $from, $path, $attachment) {
                $stream = $local->readStream($from);
                $this->disk(self::R2)->writeStream($path, $stream, ['ContentType' => $attachment->mime_type]);

                if (is_resource($stream)) {
                    fclose($stream);
                }
            });
            abort_unless($this->remote(fn () => $this->disk(self::R2)->size($path)) === $local->size($from), 503, 'The copy is not complete.');

            // Nothing to update when the file was deleted while it was being copied.
            $updated = Attachment::query()->whereKey($attachment->id)->where('path', $from)->update(['disk' => self::R2, 'path' => $path]);
        } catch (Throwable $exception) {
            $this->erase(self::R2, $path);

            throw $exception;
        }

        if ($updated === 0) {
            $this->erase(self::R2, $path);
        } elseif ($deleteLocal) {
            $local->delete($from);
        }
    }

    /** A new profile photo. The one before goes only once this one is in place. */
    public function keepAvatar(User $user, UploadedFile $file): void
    {
        // From what the file is, never from the name it came with.
        $extension = strtolower((string) $file->guessExtension());
        $extension = in_array($extension, self::AVATAR_TYPES, true) ? $extension : 'jpg';
        $disk = $this->direct() ? self::R2 : 'local';
        $path = $this->avatarPath($user, $extension);
        $stored = $this->remote(fn () => $this->disk($disk)->putFileAs(dirname($path), $file, basename($path), [
            'ContentType' => UploadRules::mime($extension),
        ]));
        abort_if($stored === false, 503, 'That photo could not be stored. Try again in a moment.');

        try {
            // Read again under a lock: of two photos sent at once, the first must not be left behind.
            [$oldDisk, $oldPath] = DB::transaction(function () use ($user, $disk, $path) {
                $current = User::query()->lockForUpdate()->findOrFail($user->id);
                $user->forceFill(['avatar_disk' => $disk, 'avatar_path' => $path])->save();

                return [$current->avatar_disk ?: 'local', $current->avatar_path];
            });
        } catch (Throwable $exception) {
            $this->erase($disk, $path);

            throw $exception;
        }

        if ($oldPath) {
            $this->erase($oldDisk, $oldPath);
        }
    }

    /** The photo, then the account's note of it. If the photo cannot be deleted both stay, so it can be tried again. */
    public function clearAvatar(User $user): void
    {
        if ($user->avatar_path) {
            abort_unless($this->erase($user->avatar_disk ?: 'local', $user->avatar_path), 503, 'That photo could not be deleted. Try again in a moment.');
        }

        $user->forceFill(['avatar_disk' => 'local', 'avatar_path' => null])->save();
    }

    public function hasAvatar(User $user): bool
    {
        return filled($user->avatar_path)
            && $this->remote(fn () => $this->disk($user->avatar_disk ?: 'local')->exists($user->avatar_path));
    }

    /**
     * A profile photo, read through this server: apps keep one address for it, wherever it is kept.
     *
     * @param  array<string, string>  $headers
     */
    public function avatar(User $user, array $headers = []): StreamedResponse
    {
        abort_unless($this->hasAvatar($user), 404);
        $name = $user->avatar_disk ?: 'local';
        $path = $user->avatar_path;
        $disk = $this->disk($name);

        // A key in R2 ends in what the file is. A local name may end in anything, so that disk looks at the file.
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        $type = $name === self::R2 && in_array($extension, self::AVATAR_TYPES, true)
            ? ['Content-Type' => UploadRules::mime($extension)]
            : [];

        return $this->remote(fn () => $disk->response($path, null, [...$type, 'X-Content-Type-Options' => 'nosniff', ...$headers]));
    }

    /**
     * A photo from before R2. Its old name may end in anything, so the copy is named after what
     * the file is. The account points at the copy only after the copy was checked.
     */
    public function moveAvatarToR2(User $user, bool $deleteLocal): void
    {
        $from = $user->avatar_path;
        $local = $this->disk('local');
        $type = $local->mimeType($from) ?: 'application/octet-stream';
        $extension = collect(self::AVATAR_TYPES)->first(fn (string $known) => UploadRules::mime($known) === $type, 'bin');
        $path = $this->avatarPath($user, $extension);

        try {
            $this->remote(function () use ($local, $from, $path, $type) {
                $stream = $local->readStream($from);
                $this->disk(self::R2)->writeStream($path, $stream, ['ContentType' => $type]);

                if (is_resource($stream)) {
                    fclose($stream);
                }
            });
            abort_unless($this->remote(fn () => $this->disk(self::R2)->size($path)) === $local->size($from), 503, 'The copy is not complete.');

            // Nothing to update when the photo was changed while it was being copied.
            $updated = User::query()->whereKey($user->id)->where('avatar_path', $from)->update(['avatar_disk' => self::R2, 'avatar_path' => $path]);
        } catch (Throwable $exception) {
            $this->erase(self::R2, $path);

            throw $exception;
        }

        if ($updated === 0) {
            $this->erase(self::R2, $path);
        } elseif ($deleteLocal) {
            $local->delete($from);
        }
    }

    public function erase(string $disk, string $path): bool
    {
        try {
            return $this->disk($disk)->delete($path);
        } catch (Throwable $exception) {
            $this->note($exception, $path);

            return false;
        }
    }

    /** Clears what was put behind links that ran out: abandoned uploads, and anything sent after `confirm`. */
    public function sweep(): int
    {
        $cleared = 0;

        AttachmentUpload::query()
            ->where('expires_at', '<', now()->subMinutes(self::GRACE_MINUTES))
            ->eachById(function (AttachmentUpload $upload) use (&$cleared) {
                if ($this->erase(self::R2, $upload->path)) {
                    $upload->delete();
                    $cleared++;
                }
            });

        return $cleared;
    }

    /** Files nobody can see any more: uploaded but never sent, or still there after their message was deleted. */
    public function sweepUnused(): int
    {
        $cleared = 0;

        Attachment::query()
            ->where(fn ($query) => $query
                ->where(fn ($unsent) => $unsent->whereNull('message_id')->where('created_at', '<', now()->subDays(self::UNSENT_DAYS)))
                ->orWhereHas('message', fn ($message) => $message->whereNotNull('deleted_at')))
            ->eachById(function (Attachment $attachment) use (&$cleared) {
                if ($this->discard($attachment)) {
                    $cleared++;
                }
            });

        return $cleared;
    }

    private function admit(AttachmentUpload $upload): Attachment
    {
        $disk = $this->disk(self::R2);
        $size = $this->remote(fn () => $disk->exists($upload->path) ? $disk->size($upload->path) : null);

        if ($size === null) {
            UploadRules::refuse('The file did not arrive. Try the upload again.');
        }

        if ($size !== $upload->size) {
            $this->reject($upload, 'The file that arrived is not the size it should be. Try the upload again.');
        }

        // The upload link still works for a few minutes. The file is moved out of
        // its reach first and checked there, so it cannot be swapped afterwards.
        $path = $this->newPath($upload->channel, $upload->extension);

        try {
            [$size, $head] = $this->remote(function () use ($disk, $upload, $path) {
                $disk->copy($upload->path, $path);

                return [$disk->size($path), $this->head($disk, $path)];
            });

            if ($size !== $upload->size || ! UploadRules::matches($upload->extension, $head)) {
                $this->reject($upload, $this->wrongType($upload->extension));
            }

            $attachment = DB::transaction(function () use ($upload, $path, $size, $head) {
                $attachment = $this->record($upload->channel_id, $upload->user_id, self::R2, $path, $upload->original_name, $upload->extension, $size, $head);
                $upload->update(['attachment_id' => $attachment->id]);

                return $attachment;
            });
        } catch (Throwable $exception) {
            $this->erase(self::R2, $path);

            throw $exception;
        }

        // Left to `sweep` when this fails.
        $this->erase(self::R2, $upload->path);

        return $attachment;
    }

    /** The row stays for `sweep`: its link can still put something there. */
    private function reject(AttachmentUpload $upload, string $message): never
    {
        $this->erase(self::R2, $upload->path);
        UploadRules::refuse($message);
    }

    private function record(int $channelId, int $userId, string $disk, string $path, string $name, string $extension, int $size, string $head): Attachment
    {
        $mime = UploadRules::mime($extension);
        $dimensions = str_starts_with($mime, 'image/') ? @getimagesizefromstring($head) : false;

        return Attachment::query()->create([
            'channel_id' => $channelId,
            'user_id' => $userId,
            'disk' => $disk,
            'path' => $path,
            'original_name' => $this->cleanName($name),
            'extension' => $extension,
            'mime_type' => $mime,
            'size' => $size,
            'width' => $dimensions[0] ?? null,
            'height' => $dimensions[1] ?? null,
        ]);
    }

    private function avatarPath(User $user, string $extension): string
    {
        return 'avatars/'.$user->id.'/'.Str::uuid()->toString().'.'.$extension;
    }

    private function newPath(Channel $channel, string $extension): string
    {
        return 'chats/'.$channel->id.'/'.Str::uuid()->toString().'.'.$extension;
    }

    private function head(FilesystemAdapter $disk, string $path): string
    {
        $stream = $disk->readStream($path);

        try {
            return (string) stream_get_contents($stream, UploadRules::HEAD_BYTES);
        } finally {
            fclose($stream);
        }
    }

    private function cleanName(string $name): string
    {
        return mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($name)), -180);
    }

    private function wrongType(string $extension): string
    {
        return 'That file is not a real .'.$extension.' file.';
    }

    private function disk(string $name): FilesystemAdapter
    {
        return Storage::disk($name);
    }

    /** R2 being away is "try again", not a broken page. */
    private function remote(Closure $work): mixed
    {
        try {
            return $work();
        } catch (Throwable $exception) {
            $this->note($exception);
            abort(503, 'File storage is not answering. Try again in a moment.');
        }
    }

    /** Only the kind of failure: an S3 error can quote the request, key id included. */
    private function note(Throwable $exception, ?string $path = null): void
    {
        $aws = $exception;

        while ($aws && ! $aws instanceof AwsException) {
            $aws = $aws->getPrevious();
        }

        Log::warning('Chat file storage failed.', array_filter([
            'error' => class_basename($exception),
            'code' => $aws?->getAwsErrorCode(),
            'status' => $aws?->getStatusCode(),
            'path' => $path,
        ]));
    }
}
