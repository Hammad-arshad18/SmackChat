<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\AttachmentUpload;
use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use App\Models\Workspace;
use App\Support\UploadRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Chat files and profile photos. Where they are kept is up to FileStore: the company's own
 * R2 bucket, or this server while it has none.
 *
 * With a bucket an app uploads straight to it with a link from `issue`, then calls `confirm`.
 * Nothing about the file is believed until `confirm` has looked at it.
 */
class ChatFiles
{
    /** A link that ran out may still have an upload in flight. */
    private const GRACE_MINUTES = 60;

    /** A phone can hold a message in its outbox this long before its files count as never sent. */
    private const UNSENT_DAYS = 3;

    public function __construct(private FileStore $store, private DirectUploads $uploads, private Pictures $pictures) {}

    /** Apps upload this company's files to its bucket themselves. */
    public function direct(?Workspace $workspace): bool
    {
        return (bool) $this->store->activeBucket($workspace)?->direct;
    }

    /** @return array{upload: string, method: string, url: string, headers: array<string, string>, expires_at: string} */
    public function issue(Channel $channel, User $user, string $name, int $size): array
    {
        abort_unless($this->direct($channel->workspace), 409, 'Direct uploads are not set up for this workspace.');

        $extension = UploadRules::accept($name, $size);
        $expires = now()->addMinutes((int) config('smackchat.uploads.url_minutes'));
        $disk = $this->store->diskFor($channel->workspace);
        $path = $this->newPath($disk, $channel, $extension);
        $type = UploadRules::mime($extension);
        $link = $this->store->uploadLink($disk, $path, $expires, $type);

        $upload = AttachmentUpload::query()->create([
            'channel_id' => $channel->id,
            'user_id' => $user->id,
            'disk' => $disk,
            'path' => $path,
            'original_name' => UploadRules::cleanName($name),
            'extension' => $extension,
            'size' => $size,
            'expires_at' => $expires,
        ]);

        return [
            'upload' => $upload->ref(),
            'method' => 'PUT',
            'url' => $link,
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

            $this->store->erase($upload->disk, $upload->path);
        });
    }

    /** A file that came through this server, as the mobile app sends it. */
    public function keep(Channel $channel, User $user, UploadedFile $file): Attachment
    {
        [$extension, $head] = UploadRules::acceptFile($file);
        [$size, $head] = $this->pictures->shrinkUpload($file, UploadRules::mime($extension), $head);
        $disk = $this->store->diskFor($channel->workspace);
        $path = $this->newPath($disk, $channel, $extension);

        return $this->store->keep($disk, $path, $file, UploadRules::mime($extension), fn () => $this->record(
            $channel->id, $user->id, $disk, $path, $file->getClientOriginalName(), $extension, $size, $head,
        ));
    }

    /**
     * Copies of a message's files for another conversation. Each is a file of its own, so deleting the
     * original leaves it, and only people of the new conversation open it. All of them or none.
     *
     * @return list<Attachment>
     */
    public function copyFrom(Message $message, Channel $channel, User $user): array
    {
        $copies = [];

        try {
            foreach ($message->attachments()->orderBy('id')->get() as $file) {
                $copies[] = $this->copy($file, $channel, $user);
            }
        } catch (Throwable $exception) {
            // One that storage does not delete now is left to `sweepUnused`.
            array_walk($copies, fn (Attachment $copy) => $this->discard($copy));

            throw $exception;
        }

        return $copies;
    }

    private function copy(Attachment $file, Channel $channel, User $user): Attachment
    {
        abort_unless($this->store->exists($file->disk, $file->path), 422, 'A file of that message is no longer there.');

        $disk = $this->store->diskFor($channel->workspace);
        $path = $this->newPath($disk, $channel, $file->extension);

        try {
            $disk === $file->disk
                ? $this->store->duplicate($disk, $file->path, $path)
                : $this->store->transfer($file->disk, $file->path, $disk, $path, $file->mime_type);

            return Attachment::query()->create([
                ...$file->only(['original_name', 'extension', 'mime_type', 'size', 'width', 'height']),
                'channel_id' => $channel->id,
                'user_id' => $user->id,
                'disk' => $disk,
                'path' => $path,
            ]);
        } catch (Throwable $exception) {
            $this->store->eraseOrRemember($disk, $path);

            throw $exception;
        }
    }

    /** @return array{url: string, expires_at: string|null} */
    public function downloadLink(Attachment $attachment): array
    {
        if (! $this->store->direct($attachment->disk)) {
            return ['url' => $attachment->url(), 'expires_at' => null];
        }

        $expires = now()->addMinutes((int) config('smackchat.uploads.url_minutes'));

        return [
            'url' => $this->store->downloadLink($attachment->disk, $attachment->path, $expires, [
                // From the record, never from what the uploader told R2.
                'ResponseContentType' => $attachment->mime_type,
                'ResponseContentDisposition' => FileStore::disposition(
                    $attachment->opensInBrowser() ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                    $attachment->original_name,
                ),
                'ResponseCacheControl' => 'private, max-age=604800, immutable',
            ]),
            'expires_at' => $expires->toIso8601String(),
        ];
    }

    /** The file, then its row. If the file cannot be deleted the row stays, so it can be tried again. */
    public function delete(Attachment $attachment): void
    {
        abort_unless($this->discard($attachment), 503, 'That file could not be deleted. Try again in a moment.');
    }

    /** The files of a deleted message. One that storage does not delete now is left to `sweep`. */
    public function deleteFrom(Message $message): void
    {
        $message->attachments()->get()->each(fn (Attachment $attachment) => $this->discard($attachment));
    }

    /** Like `delete`, for when nobody is waiting for the answer. */
    public function discard(Attachment $attachment): bool
    {
        if (! $this->store->erase($attachment->disk, $attachment->path)) {
            return false;
        }

        if (Attachment::query()->whereKey($attachment->id)->where('path', $attachment->path)->delete() > 0) {
            return true;
        }

        // It was moved to another bucket at the same moment. What has to go is the copy.
        $moved = $attachment->fresh();

        return $moved === null || $this->discard($moved);
    }

    /** A new profile photo, kept with the company the person has open. The one before goes only once this one is in place. */
    public function keepAvatar(User $user, UploadedFile $file, ?Workspace $workspace): void
    {
        $extension = $this->store->imageExtension($file);
        $disk = $this->store->diskFor($workspace);
        $path = FileStore::newPath('avatars/'.$user->id, $extension);

        // Read again under a lock: of two photos sent at once, the first must not be left behind.
        [$oldDisk, $oldPath] = $this->store->keep($disk, $path, $file, UploadRules::mime($extension), fn () => DB::transaction(function () use ($user, $disk, $path) {
            $current = User::query()->lockForUpdate()->findOrFail($user->id);
            $user->forceFill(['avatar_disk' => $disk, 'avatar_path' => $path])->save();

            return [$current->avatar_disk ?: FileStore::LOCAL, $current->avatar_path];
        }));

        if ($oldPath) {
            $this->store->eraseOrRemember($oldDisk, $oldPath);
        }
    }

    /** The photo, then the account's note of it. If the photo cannot be deleted both stay, so it can be tried again. */
    public function clearAvatar(User $user): void
    {
        if ($user->avatar_path) {
            abort_unless($this->store->erase($user->avatar_disk ?: FileStore::LOCAL, $user->avatar_path), 503, 'That photo could not be deleted. Try again in a moment.');

            $current = User::query()->whereKey($user->id)->first(['id', 'avatar_disk', 'avatar_path']);

            // It was moved to another bucket at the same moment. What has to go is the copy.
            if ($current?->avatar_path && $current->avatar_path !== $user->avatar_path) {
                $this->store->eraseOrRemember($current->avatar_disk, $current->avatar_path);
            }
        }

        $user->forceFill(['avatar_disk' => FileStore::LOCAL, 'avatar_path' => null])->save();
    }

    /** @param  array<string, string>  $headers */
    public function avatar(User $user, array $headers = []): StreamedResponse
    {
        abort_unless(filled($user->avatar_path), 404);

        return $this->store->image($user->avatar_disk ?: FileStore::LOCAL, $user->avatar_path, $headers);
    }

    /** Clears what was put behind links that ran out: abandoned uploads, and anything sent after `confirm`. */
    public function sweep(): int
    {
        $cleared = 0;

        AttachmentUpload::query()
            ->where('expires_at', '<', now()->subMinutes(self::GRACE_MINUTES))
            ->eachById(function (AttachmentUpload $upload) use (&$cleared) {
                if ($this->store->erase($upload->disk, $upload->path)) {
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
        $path = $this->newPath($upload->disk, $upload->channel, $upload->extension);

        return $this->uploads->settle($upload->disk, $upload->path, $path, $upload->size, $upload->extension, UploadRules::CHAT, fn (int $size, string $head) => DB::transaction(function () use ($upload, $path, $size, $head) {
            $attachment = $this->record($upload->channel_id, $upload->user_id, $upload->disk, $path, $upload->original_name, $upload->extension, $size, $head);
            $upload->update(['attachment_id' => $attachment->id]);

            return $attachment;
        }));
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
            'original_name' => UploadRules::cleanName($name),
            'extension' => $extension,
            'mime_type' => $mime,
            'size' => $size,
            'width' => $dimensions[0] ?? null,
            'height' => $dimensions[1] ?? null,
        ]);
    }

    /** Files on this server keep the folders the backup knows. */
    private function newPath(string $disk, Channel $channel, string $extension): string
    {
        return FileStore::newPath($disk === FileStore::LOCAL ? 'attachments/'.$channel->workspace_id.'/'.$channel->id : 'chats/'.$channel->id, $extension);
    }
}
