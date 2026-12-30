<?php

namespace App\Services;

use App\Models\StaleFile;
use App\Models\StorageBucket;
use App\Models\Workspace;
use App\Support\UploadRules;
use Aws\Exception\AwsException;
use Closure;
use DateTimeInterface;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The only place that keeps, reads or deletes a stored file. Every file a company adds goes to
 * that company's own R2 bucket (Settings → Storage), or to this server's disk while it has none.
 *
 * Each file's row says where it is:
 *   `bucket:{id}`  a company's own bucket (StorageBucket)
 *   `local`        this server, storage/app/private
 *   `r2`           this server's own bucket: backups, and chat files and photos from before companies had theirs
 */
class FileStore
{
    public const LOCAL = 'local';

    public const SHARED = 'r2';

    /** What a logo or a profile photo may be. */
    private const IMAGE_TYPES = ['jpg', 'png', 'webp', 'gif'];

    /** @var array<int, StorageBucket|null> */
    private array $buckets = [];

    /** @var array<int, StorageBucket|null> */
    private array $active = [];

    /** Where a new file of this company goes. */
    public function diskFor(?Workspace $workspace): string
    {
        return $this->activeBucket($workspace)?->disk() ?? self::LOCAL;
    }

    public function activeBucket(?Workspace $workspace): ?StorageBucket
    {
        if (! $workspace) {
            return null;
        }

        if (! array_key_exists($workspace->id, $this->active)) {
            $this->active[$workspace->id] = StorageBucket::query()
                ->where('workspace_id', $workspace->id)
                ->where('active', true)
                ->latest('id')
                ->first();
        }

        return $this->active[$workspace->id];
    }

    /** Whether apps may load a file from there themselves, with a short-lived link. */
    public function direct(string $disk): bool
    {
        return $disk === self::SHARED || (bool) $this->bucket($disk)?->direct;
    }

    /** The server's own bucket has its keys. */
    public function sharedReady(): bool
    {
        return collect(['key', 'secret', 'bucket', 'endpoint'])
            ->every(fn (string $name) => filled(config('filesystems.disks.'.self::SHARED.'.'.$name)));
    }

    /** A name of its own for every file. What the person called it is never part of it. */
    public static function newPath(string $folder, string $extension): string
    {
        return $folder.'/'.Str::uuid()->toString().'.'.$extension;
    }

    /**
     * Keeps a file and then writes the row that points at it. Without the row there is no file either.
     *
     * @template T
     *
     * @param  Closure(): T  $record
     * @return T
     */
    public function keep(string $disk, string $path, UploadedFile $file, string $type, Closure $record): mixed
    {
        $stored = $this->remote(fn () => $this->disk($disk)->putFileAs(dirname($path), $file, basename($path), ['ContentType' => $type]));
        abort_if($stored === false, 503, 'That file could not be stored. Try again in a moment.');

        try {
            return $record();
        } catch (Throwable $exception) {
            $this->eraseOrRemember($disk, $path);

            throw $exception;
        }
    }

    public function exists(string $disk, string $path): bool
    {
        return ! $this->gone($disk) && $this->remote(fn () => $this->disk($disk)->exists($path));
    }

    public function size(string $disk, string $path): int
    {
        return $this->remote(fn () => $this->disk($disk)->size($path));
    }

    /** The first bytes: enough to tell what a file is. */
    public function head(string $disk, string $path): string
    {
        return $this->remote(function () use ($disk, $path) {
            $stream = $this->disk($disk)->readStream($path);

            try {
                return (string) stream_get_contents($stream, UploadRules::HEAD_BYTES);
            } finally {
                fclose($stream);
            }
        });
    }

    /** A small file as a whole, such as a logo to put in a PDF. Null when it is not there. */
    public function contents(string $disk, string $path): ?string
    {
        $file = $this->gone($disk) ? null : $this->remote(fn () => $this->open($disk, $path));
        if (! $file) {
            return null;
        }

        try {
            return (string) stream_get_contents($file[0]);
        } finally {
            fclose($file[0]);
        }
    }

    /** Writes a file that is there again, with other contents: a picture that was made smaller. */
    public function replace(string $disk, string $path, string $contents, string $type): void
    {
        $this->remote(function () use ($disk, $path, $contents, $type) {
            if ($this->disk($disk)->put($path, $contents, ['ContentType' => $type]) === false) {
                throw new RuntimeException('The file could not be written.');
            }
        });
    }

    /** Within one disk. R2 does this itself, without the file passing through here. */
    public function duplicate(string $disk, string $from, string $to): void
    {
        $this->remote(fn () => $this->disk($disk)->copy($from, $to));
    }

    /** Copies a file to another disk and checks the copy. When this returns, the copy is complete. */
    public function transfer(string $fromDisk, string $from, string $toDisk, string $to, string $type): void
    {
        try {
            $complete = $this->remote(function () use ($fromDisk, $from, $toDisk, $to, $type) {
                $source = $this->disk($fromDisk);
                $target = $this->disk($toDisk);
                $this->write($target, $to, $source->readStream($from), $type);

                return $source->size($from) === $target->size($to);
            });
            abort_unless($complete, 503, 'The copy is not complete.');
        } catch (Throwable $exception) {
            $this->eraseOrRemember($toDisk, $to);

            throw $exception;
        }
    }

    /**
     * The file through this server, or a 404 when it is not there. Do not ask `exists` first: from a bucket
     * the file, its size and whether it is there all come with one request, and each request is a wait.
     *
     * @param  array<string, string>  $headers  with the Content-Type
     */
    public function response(string $disk, string $path, ?string $name, array $headers, string $disposition = HeaderUtils::DISPOSITION_INLINE): StreamedResponse
    {
        // Opened before the answer begins: what goes wrong here can still be a 404 or a 503.
        $file = $this->gone($disk) ? null : $this->remote(fn () => $this->open($disk, $path));
        abort_unless($file, 404);
        [$stream, $size] = $file;

        return new StreamedResponse(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, 200, [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Length' => (string) $size,
            'Content-Disposition' => self::disposition($disposition, $name ?? basename($path)),
            ...$headers,
        ]);
    }

    /** The header that names a file, whatever characters the person used. */
    public static function disposition(string $disposition, string $name): string
    {
        return HeaderUtils::makeDisposition(
            $disposition,
            str_replace(['/', '\\'], '-', $name),
            str_replace(['/', '\\', '%'], '-', Str::ascii($name)),
        );
    }

    /**
     * A logo or a photo, always through this server: apps keep one address for it, wherever it is kept.
     *
     * @param  array<string, string>  $headers
     */
    public function image(string $disk, string $path, array $headers = []): StreamedResponse
    {
        $type = $this->namedImageType($disk, $path);

        if ($type === null) {
            abort_unless($this->exists($disk, $path), 404);
            $type = $this->imageType($disk, $path);
        }

        return $this->response($disk, $path, null, ['Content-Type' => $type, ...$headers]);
    }

    public function imageType(string $disk, string $path): string
    {
        return $this->namedImageType($disk, $path)
            ?? ($this->remote(fn () => $this->disk($disk)->mimeType($path)) ?: 'application/octet-stream');
    }

    /** A name in a bucket ends in what the file is. An old one on this server may end in anything: null, so look. */
    private function namedImageType(string $disk, string $path): ?string
    {
        $extension = pathinfo($path, PATHINFO_EXTENSION);

        return $disk !== self::LOCAL && in_array($extension, self::IMAGE_TYPES, true) ? UploadRules::mime($extension) : null;
    }

    /** From what the picture is, never from the name it came with. */
    public function imageExtension(UploadedFile $file): string
    {
        $extension = strtolower((string) $file->guessExtension());

        return in_array($extension, self::IMAGE_TYPES, true) ? $extension : 'jpg';
    }

    public function extensionForImageType(string $type): string
    {
        return collect(self::IMAGE_TYPES)->first(fn (string $known) => UploadRules::mime($known) === $type, 'bin');
    }

    /** A link an app can upload one file to. */
    public function uploadLink(string $disk, string $path, DateTimeInterface $expires, string $type): string
    {
        return $this->remote(fn () => $this->disk($disk)->temporaryUploadUrl($path, $expires, ['ContentType' => $type]))['url'];
    }

    /** @param  array<string, string>  $options */
    public function downloadLink(string $disk, string $path, DateTimeInterface $expires, array $options = []): string
    {
        return $this->remote(fn () => $this->disk($disk)->temporaryUrl($path, $expires, $options));
    }

    /** Deletes a file, and the original it was moved from. False when storage did not do it: keep the row and try again. */
    public function erase(string $disk, string $path): bool
    {
        if (! $this->remove($disk, $path)) {
            return false;
        }

        StaleFile::query()->where('now_disk', $disk)->where('now_path', $path)->get()->each(function (StaleFile $copy) {
            $this->remove($copy->disk, $copy->path)
                ? $copy->delete()
                : $copy->update(['now_disk' => null, 'now_path' => null]);
        });

        return true;
    }

    /** For a file whose row is gone or already names another one: what cannot be deleted now is deleted at night. */
    public function eraseOrRemember(string $disk, string $path, ?int $workspaceId = null): void
    {
        if (! $this->erase($disk, $path)) {
            StaleFile::query()->create(['workspace_id' => $workspaceId, 'disk' => $disk, 'path' => $path]);
        }
    }

    /**
     * Files whose rows are about to go, in the same transaction: `sweep` deletes them, now or at night.
     *
     * @param  iterable<array{string, string}>  $files  disk and path
     */
    public function rememberToDelete(iterable $files): void
    {
        collect($files)
            ->map(fn (array $file) => ['disk' => $file[0], 'path' => $file[1], 'created_at' => now(), 'updated_at' => now()])
            ->chunk(500)
            ->each(fn ($rows) => StaleFile::query()->insert($rows->values()->all()));
    }

    /** Deletes what has to go: what was remembered, and what could not be deleted before. */
    public function sweep(): int
    {
        $cleared = 0;

        StaleFile::query()->whereNull('now_path')->eachById(function (StaleFile $file) use (&$cleared) {
            if ($this->erase($file->disk, $file->path)) {
                $file->delete();
                $cleared++;
            }
        });

        return $cleared;
    }

    /**
     * Puts a file of the server itself, such as a backup, in the server's own bucket and checks it.
     */
    public function keepShared(string $file, string $path, string $type): void
    {
        $this->remote(function () use ($file, $path, $type) {
            $disk = $this->disk(self::SHARED);
            $this->write($disk, $path, fopen($file, 'rb'), $type);

            if ($disk->size($path) !== filesize($file)) {
                throw new RuntimeException('The copy is not complete.');
            }
        });
    }

    /** @return list<string> */
    public function sharedFiles(string $folder): array
    {
        return $this->remote(fn () => $this->disk(self::SHARED)->files($folder));
    }

    public function forgetBuckets(): void
    {
        $this->buckets = $this->active = [];
    }

    public function bucket(string $disk): ?StorageBucket
    {
        $id = StorageBucket::idFromDisk($disk);

        if ($id === null) {
            return null;
        }

        return $this->buckets[$id] ??= StorageBucket::query()->find($id);
    }

    /** The bucket, and with it the keys, is no longer known here. There is nothing left to do for a file in it. */
    private function gone(string $disk): bool
    {
        return StorageBucket::idFromDisk($disk) !== null && $this->bucket($disk) === null;
    }

    private function remove(string $disk, string $path): bool
    {
        try {
            return $this->gone($disk) || $this->disk($disk)->delete($path);
        } catch (Throwable $exception) {
            $this->note($exception, $path);

            return false;
        }
    }

    /**
     * A file to read and its size, or null when it is not there.
     *
     * @return array{resource, int}|null
     */
    private function open(string $name, string $path): ?array
    {
        $disk = $this->disk($name);

        if (! $disk instanceof AwsS3V3Adapter) {
            return $disk->exists($path) ? [$disk->readStream($path), $disk->size($path)] : null;
        }

        try {
            $file = $disk->getClient()->getObject([
                'Bucket' => $disk->getConfig()['bucket'],
                'Key' => $disk->path($path),
                // Passed on as it arrives, not collected here first.
                '@http' => ['stream' => true],
            ]);
        } catch (AwsException $exception) {
            if ($exception->getAwsErrorCode() === 'NoSuchKey') {
                return null;
            }

            throw $exception;
        }

        return [$file['Body']->detach(), (int) $file['ContentLength']];
    }

    /** @param  resource|null  $stream */
    private function write(FilesystemAdapter $disk, string $path, $stream, string $type): void
    {
        if (! is_resource($stream)) {
            throw new RuntimeException('The file could not be read.');
        }

        try {
            if ($disk->writeStream($path, $stream, ['ContentType' => $type]) === false) {
                throw new RuntimeException('The file could not be written.');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function disk(string $name): FilesystemAdapter
    {
        if ($this->gone($name)) {
            throw new RuntimeException('That bucket is no longer connected.');
        }

        if ($bucket = $this->bucket($name)) {
            $key = 'filesystems.disks.'.$name;
            $config = $bucket->diskConfig();

            if (config($key) !== $config) {
                // New keys: a disk that was already open still has the old ones.
                if (config($key) !== null) {
                    Storage::forgetDisk($name);
                }
                config([$key => $config]);
            }
        }

        return Storage::disk($name);
    }

    /** Storage being away is "try again", not a broken page. */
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
        $aws = self::awsError($exception);

        Log::warning('File storage failed.', array_filter([
            'error' => class_basename($exception),
            'code' => $aws?->getAwsErrorCode(),
            'status' => $aws?->getStatusCode(),
            'path' => $path,
        ]));
    }

    public static function awsError(?Throwable $exception): ?AwsException
    {
        while ($exception && ! $exception instanceof AwsException) {
            $exception = $exception->getPrevious();
        }

        return $exception;
    }
}
