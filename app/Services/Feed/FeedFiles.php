<?php

namespace App\Services\Feed;

use App\Models\FeedFile;
use App\Models\FeedPost;
use App\Models\FeedUpload;
use App\Models\User;
use App\Models\Workspace;
use App\Services\DirectUploads;
use App\Services\FileStore;
use App\Services\Pictures;
use App\Support\FileCipher;
use App\Support\UploadRules;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The pictures and documents of the feed. Where they are kept is up to FileStore: the company's own
 * bucket, or this server while it has none.
 *
 * A file is uploaded first and posted afterwards. With a bucket that browsers can reach, the app
 * uploads straight to it with a link from `issue` and then calls `confirm`; otherwise the file comes
 * through this server (`keep`). A picture can get a small copy that the app made (`thumb`).
 */
class FeedFiles
{
    /** A link that ran out may still have an upload in flight. */
    private const GRACE_MINUTES = 60;

    private const CACHED = 'private, max-age=604800, immutable';

    public function __construct(private FileStore $store, private DirectUploads $uploads, private Pictures $pictures) {}

    /** Apps upload this company's files to its bucket themselves. */
    public function direct(Workspace $workspace): bool
    {
        return (bool) $this->store->activeBucket($workspace)?->direct;
    }

    /**
     * What `uploads` of the feed says of it. `direct`: as they are. `sealed`: only by an app that
     * encrypts them first.
     *
     * @return array{direct: bool, sealed: bool}
     */
    public function uploads(Workspace $workspace): array
    {
        $direct = $this->direct($workspace);

        return ['direct' => $direct && ! FileCipher::on(), 'sealed' => $direct && FileCipher::on()];
    }

    /**
     * @param  bool  $seals  the app encrypts the file itself, with the `key` in the answer
     * @return array{upload: string, method: string, url: string, headers: array<string, string>, expires_at: string, key?: string}
     */
    public function issue(Workspace $workspace, User $user, string $name, int $size, bool $seals = false): array
    {
        abort_unless($this->direct($workspace) && ($seals || ! FileCipher::on()), 409, 'Direct uploads are not set up for this workspace.');

        $extension = UploadRules::accept($name, $size, UploadRules::FEED);
        $this->roomFor($workspace, $user);
        $expires = now()->addMinutes((int) config('smackchat.uploads.url_minutes'));
        $disk = $this->store->diskFor($workspace);
        $path = FileStore::newPath(FeedFile::folder($workspace->id), $extension);
        $type = UploadRules::mime($extension, UploadRules::FEED);
        $link = $this->store->uploadLink($disk, $path, $expires, $type);

        $upload = FeedUpload::query()->create([
            'workspace_id' => $workspace->id,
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
            'headers' => ['Content-Type' => FileStore::sealed($path) ? FileCipher::STORED_AS : $type],
            'expires_at' => $expires->toIso8601String(),
            // What the app encrypts the file with before it sends it. Whoever has the file has this anyway.
            ...(FileStore::sealed($path) ? ['key' => $this->store->keyFor($path)] : []),
        ];
    }

    /** Checks what was uploaded and makes it a file of the feed. Asking twice gives the same one. */
    public function confirm(FeedUpload $upload): FeedFile
    {
        return Cache::lock('feed-upload:'.$upload->id, 60)->block(15, function () use ($upload) {
            $upload = FeedUpload::query()->findOrFail($upload->id);

            return $upload->file ?? $this->admit($upload);
        });
    }

    /**
     * The person took the file back before posting it. Its link may still work and an upload may
     * still be on its way, so the row stays for `sweep`.
     */
    public function cancel(FeedUpload $upload): void
    {
        // The same lock as `confirm`: a file being checked right now is deleted once that is done.
        Cache::lock('feed-upload:'.$upload->id, 60)->block(15, function () use ($upload) {
            $upload = FeedUpload::query()->findOrFail($upload->id);

            if ($upload->file) {
                $this->takeBack($upload->file);
            }

            $this->store->erase($upload->disk, $upload->path);
        });
    }

    /** A file that came through this server. */
    public function keep(Workspace $workspace, User $user, UploadedFile $file): FeedFile
    {
        [$extension, $head] = UploadRules::acceptFile($file, UploadRules::FEED);
        $this->roomFor($workspace, $user);
        [$size, $head] = $this->pictures->shrinkUpload($file, UploadRules::mime($extension, UploadRules::FEED), $head);
        $disk = $this->store->diskFor($workspace);
        $path = FileStore::newPath(FeedFile::folder($workspace->id), $extension);

        return $this->store->keep($disk, $path, $file, UploadRules::mime($extension, UploadRules::FEED), fn () => $this->record(
            $workspace->id, $user->id, $disk, $path, $file->getClientOriginalName(), $extension, $size, $head,
        ));
    }

    /**
     * The small copy of a picture, made by the app that uploaded it. This server has no part in what is
     * on it, so it only makes sure that it is a small picture of the same shape. Without one the
     * picture itself is shown.
     */
    public function thumb(Workspace $workspace, FeedFile $file, UploadedFile $thumb): FeedFile
    {
        abort_unless($file->isImage(), 422, 'Only a picture has a small copy.');

        if ($file->thumb_path) {
            return $file;
        }

        if ($thumb->getSize() > (int) config('smackchat.feed.thumb_bytes')) {
            UploadRules::refuse('That small copy is too large.');
        }

        $size = @getimagesizefromstring((string) file_get_contents($thumb->getRealPath()));
        $extension = match ($size[2] ?? null) {
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_WEBP => 'webp',
            default => UploadRules::refuse('That small copy is not a picture this server takes.'),
        };

        if (max($size[0], $size[1]) > (int) config('smackchat.feed.thumb_side') || ! $this->sameShape($file, $size[0], $size[1])) {
            UploadRules::refuse('That small copy does not fit its picture.');
        }

        $disk = $this->store->diskFor($workspace);
        $path = FileStore::newPath(FeedFile::thumbFolder($workspace->id), $extension);

        $taken = $this->store->keep($disk, $path, $thumb, UploadRules::mime($extension, UploadRules::FEED), fn () => FeedFile::query()
            ->whereKey($file->id)
            ->whereNull('thumb_path')
            ->update(['thumb_disk' => $disk, 'thumb_path' => $path]));

        // Sent twice at the same moment: the first one stays.
        if ($taken === 0) {
            $this->store->eraseOrRemember($disk, $path, $workspace->id);
        }

        return $file->fresh() ?? abort(404);
    }

    /**
     * A link to load a file straight from the company's bucket, or nulls when it has to come through
     * this server. Making one asks nobody: a page of pictures is one request here.
     *
     * @param  bool  $opens  the app can open an encrypted file itself, with the `key` in the answer
     * @return array{url: string|null, expires_at: string|null, key?: string, type?: string}
     */
    public function link(FeedFile $file, bool $small, bool $opens = false): array
    {
        [$disk, $path, $type] = $this->place($file, $small);
        $sealed = FileStore::sealed($path);

        if (! $this->store->direct($disk) || ($sealed && ! $opens)) {
            return ['url' => null, 'expires_at' => null];
        }

        $expires = now()->addMinutes((int) config('smackchat.uploads.url_minutes'));

        return [
            'url' => $this->store->downloadLink($disk, $path, $expires, [
                // From the record, never from what the uploader told the bucket.
                'ResponseContentType' => $type,
                'ResponseContentDisposition' => FileStore::disposition($this->disposition($file), $file->original_name),
                'ResponseCacheControl' => self::CACHED,
            ]),
            'expires_at' => $expires->toIso8601String(),
            // The link gives the file as it is stored. Only someone who may read it gets here.
            ...($sealed ? ['key' => $this->store->keyFor($path), 'type' => $type] : []),
        ];
    }

    /** The file through this server. */
    public function response(Request $request, FeedFile $file, bool $small): Response
    {
        [$disk, $path, $type] = $this->place($file, $small);
        $etag = '"'.sha1($file->id.'|'.$path).'"';

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, ['ETag' => $etag, 'Cache-Control' => self::CACHED]);
        }

        return $this->store->response($disk, $path, $file->original_name, [
            'Content-Type' => $type,
            'Cache-Control' => self::CACHED,
            'ETag' => $etag,
        ], $this->disposition($file));
    }

    /**
     * Whether the app can load the file itself. `direct`: with a link alone, the file and its small
     * copy both. `sealed`: with links, of which at least one gives an encrypted file and its key.
     *
     * @return array{direct: bool, sealed: bool}
     */
    public function reachable(FeedFile $file): array
    {
        $direct = $this->store->direct($file->disk) && (! $file->thumb_path || $this->store->direct($file->thumb_disk));
        $sealed = FileStore::sealed($file->path) || ($file->thumb_path && FileStore::sealed($file->thumb_path));

        return ['direct' => $direct && ! $sealed, 'sealed' => $direct && $sealed];
    }

    /**
     * The person takes back a file they did not post. Its row is locked while it goes: a post that is
     * being made with it at the same moment either has it already, and this is refused, or finds it gone.
     */
    public function takeBack(FeedFile $file): void
    {
        abort_unless($this->discardUnposted($file), 503, 'That file could not be deleted. Try again in a moment.');
    }

    /** False when storage did not delete it: the row stays, and the sweep tries again. */
    private function discardUnposted(FeedFile $file): bool
    {
        return DB::transaction(function () use ($file) {
            $now = FeedFile::query()->whereKey($file->id)->lockForUpdate()->first();
            abort_if($now?->feed_post_id !== null, 409, 'That file was already posted.');

            return $now === null || $this->discard($now);
        });
    }

    /** The files of a deleted post. One that storage does not delete now is left to `sweep`. */
    public function discardOf(FeedPost $post): void
    {
        FeedFile::query()->where('feed_post_id', $post->id)->get()->each(fn (FeedFile $file) => $this->discard($file));
    }

    /** Like `delete`, for when nobody is waiting for the answer. */
    public function discard(FeedFile $file): bool
    {
        if (! $this->store->erase($file->disk, $file->path) || ($file->thumb_path && ! $this->store->erase($file->thumb_disk, $file->thumb_path))) {
            return false;
        }

        $deleted = FeedFile::query()
            ->whereKey($file->id)
            ->where('path', $file->path)
            ->where(fn ($row) => $file->thumb_path ? $row->where('thumb_path', $file->thumb_path) : $row->whereNull('thumb_path'))
            ->delete();

        if ($deleted > 0) {
            return true;
        }

        // It was moved to another bucket, or got its small copy, at the same moment. What has to go is that.
        $now = $file->fresh();

        return $now === null || $this->discard($now);
    }

    /**
     * Every stored object of these files, for rows that are about to go with an account or a company.
     *
     * @param  iterable<FeedFile>  $files
     * @return list<array{string, string}> disk and path
     */
    public static function objects(iterable $files): array
    {
        $objects = [];

        foreach ($files as $file) {
            $objects[] = [$file->disk, $file->path];

            if ($file->thumb_path) {
                $objects[] = [$file->thumb_disk, $file->thumb_path];
            }
        }

        return $objects;
    }

    /**
     * What nobody can see any more: links that ran out, files uploaded and never posted, the files
     * of deleted posts, and the marks of posts that were deleted long ago.
     */
    public function sweep(): int
    {
        $cleared = 0;

        FeedUpload::query()
            ->where('expires_at', '<', now()->subMinutes(self::GRACE_MINUTES))
            ->eachById(function (FeedUpload $upload) use (&$cleared) {
                if ($this->store->erase($upload->disk, $upload->path)) {
                    $upload->delete();
                    $cleared++;
                }
            });

        FeedFile::query()
            ->where(fn ($files) => $files
                ->where(fn ($unsent) => $unsent->whereNull('feed_post_id')->where('created_at', '<', now()->subHours((int) config('smackchat.feed.unsent_hours'))))
                ->orWhereHas('post', fn ($post) => $post->whereNotNull('deleted_at')))
            ->eachById(function (FeedFile $file) use (&$cleared) {
                try {
                    // One that is being posted right now is not unposted any more: it stays.
                    $gone = $file->feed_post_id === null ? $this->discardUnposted($file) : $this->discard($file);
                } catch (HttpException) {
                    $gone = false;
                }

                $cleared += (int) $gone;
            });

        FeedPost::query()
            ->where('deleted_at', '<', now()->subDays((int) config('smackchat.feed.tombstone_days')))
            ->whereDoesntHave('files')
            ->delete();

        return $cleared;
    }

    private function admit(FeedUpload $upload): FeedFile
    {
        // With the key of what was uploaded: the bucket makes the copy itself.
        $path = FileStore::copyPath(FeedFile::folder($upload->workspace_id), $upload->path, $upload->extension);

        return $this->uploads->settle($upload->disk, $upload->path, $path, $upload->size, $upload->extension, UploadRules::FEED, fn (int $size, string $head) => DB::transaction(function () use ($upload, $path, $size, $head) {
            $file = $this->record($upload->workspace_id, $upload->user_id, $upload->disk, $path, $upload->original_name, $upload->extension, $size, $head);
            $upload->update(['feed_file_id' => $file->id]);

            return $file;
        }));
    }

    private function record(int $workspaceId, int $userId, string $disk, string $path, string $name, string $extension, int $size, string $head): FeedFile
    {
        $image = UploadRules::kind($extension, UploadRules::FEED) === 'image';
        $dimensions = $image ? @getimagesizefromstring($head) : false;

        if ($dimensions && (int) config('smackchat.feed.max_pixels') < $dimensions[0] * $dimensions[1]) {
            UploadRules::refuse('That picture is too large to show. Make it smaller and try again.');
        }

        return FeedFile::query()->create([
            'workspace_id' => $workspaceId,
            'user_id' => $userId,
            'disk' => $disk,
            'path' => $path,
            'original_name' => UploadRules::cleanName($name),
            'extension' => $extension,
            'size' => $size,
            'width' => $dimensions[0] ?? null,
            'height' => $dimensions[1] ?? null,
        ]);
    }

    /** Nobody collects files here without posting them. */
    private function roomFor(Workspace $workspace, User $user): void
    {
        // Links that were handed out count too, or asking for many before using one would get past this.
        $unsent = FeedFile::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->whereNull('feed_post_id')->count()
            + FeedUpload::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->whereNull('feed_file_id')->where('expires_at', '>', now())->count();

        if ($unsent >= (int) config('smackchat.feed.unsent_most')) {
            UploadRules::refuse('You have many files that were not posted yet. Post or remove them first, or try again tomorrow.');
        }
    }

    /**
     * A phone turns a picture by a note in the file, and the app that made the small copy has turned
     * it for real. So the two may have their sides the other way around.
     */
    private function sameShape(FeedFile $file, int $width, int $height): bool
    {
        if (! $file->width || ! $file->height || $width < 1 || $height < 1) {
            return $width > 0 && $height > 0;
        }

        $close = fn (float $a, float $b) => abs($a - $b) <= 0.03 * max($a, $b);
        $shape = $width / $height;

        return $close($shape, $file->width / $file->height) || $close($shape, $file->height / $file->width);
    }

    /** @return array{string, string, string} disk, path and type of the file or of its small copy */
    private function place(FeedFile $file, bool $small): array
    {
        return $small && $file->thumb_path
            ? [$file->thumb_disk, $file->thumb_path, $file->thumbMime()]
            : [$file->disk, $file->path, $file->mime()];
    }

    /** Pictures and PDFs open in the browser. The rest is downloaded. */
    private function disposition(FeedFile $file): string
    {
        return $file->isImage() || $file->extension === 'pdf' ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT;
    }
}
