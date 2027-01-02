<?php

namespace App\Services;

use App\Models\StaleFile;
use App\Models\StorageBucket;
use App\Models\Workspace;
use App\Support\DamagedFile;
use App\Support\FileCipher;
use App\Support\UploadRules;
use Aws\Exception\AwsException;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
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
 *
 * A file is encrypted before it is stored and opened when it is read (FileCipher). Its name says
 * whether it is, so a file from before is still read as it is. Everything here takes and gives
 * the file as people know it: its size, its first bytes and its contents are those of the opened file.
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

    /** A name of its own for every file. What the person called it is never part of it. It says that the file is encrypted. */
    public static function newPath(string $folder, string $extension): string
    {
        return $folder.'/'.Str::uuid()->toString().'.'.(FileCipher::on() ? FileCipher::newSeal().'.' : '').$extension;
    }

    /** A name for something that is stored as it is: a file that only tries a bucket. */
    public static function plainPath(string $folder, string $extension): string
    {
        return $folder.'/'.Str::uuid()->toString().'.'.$extension;
    }

    /**
     * A name for a copy of a file on the same disk. It has the key of the original, so the bucket
     * can make the copy itself. Of a file from before, which has no key, the copy gets one of its
     * own: `duplicate` then brings it through this server, and the copy is encrypted.
     */
    public static function copyPath(string $folder, string $of, string $extension): string
    {
        $seal = FileCipher::sealOf($of);

        return $seal === null ? self::newPath($folder, $extension) : $folder.'/'.Str::uuid()->toString().'.'.$seal.'.'.$extension;
    }

    public static function sealed(string $path): bool
    {
        return FileCipher::sealOf($path) !== null;
    }

    /**
     * Rows whose file is not encrypted.
     *
     * @param  Builder<Model>  $query
     */
    public static function wherePlain(Builder $query, string $column): Builder
    {
        return $query->where($column, 'not like', FileCipher::NAME_LIKE);
    }

    /**
     * The key of a file, for an app that loads it from the bucket itself and may read it: base64, or
     * null for a file that is stored as it is. Never for anyone who could not open the file here.
     */
    public function keyFor(string $path): ?string
    {
        $key = FileCipher::keyFor($path);

        return $key === null ? null : base64_encode($key);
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
        self::mustBeSealed($path);
        $stored = $this->remote(fn () => ($key = FileCipher::keyFor($path)) === null
            ? $this->disk($disk)->putFileAs(dirname($path), $file, basename($path), ['ContentType' => $type])
            : $this->write($this->disk($disk), $path, $this->encrypted(fopen($file->getRealPath(), 'rb'), $key), FileCipher::STORED_AS));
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
        return $this->remote(function () use ($disk, $path) {
            $stored = $this->disk($disk)->size($path);

            try {
                return self::sealed($path) ? FileCipher::plainSize($stored) : $stored;
            } catch (DamagedFile) {
                // Not a size any file has: whoever compares it finds that it is not the file it should be.
                return -1;
            }
        });
    }

    /** The first bytes: enough to tell what a file is. */
    public function head(string $disk, string $path): string
    {
        return $this->remote(function () use ($disk, $path) {
            $stream = $this->disk($disk)->readStream($path);

            try {
                return ($key = FileCipher::keyFor($path)) === null
                    ? (string) stream_get_contents($stream, UploadRules::HEAD_BYTES)
                    : FileCipher::open($stream, $key, UploadRules::HEAD_BYTES);
            } catch (DamagedFile) {
                // An app put something there that is not the encrypted file: it is no kind of file at all.
                return '';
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
            return ($key = FileCipher::keyFor($path)) === null
                ? (string) stream_get_contents($file[0])
                : $this->remote(fn () => FileCipher::open($file[0], $key));
        } finally {
            fclose($file[0]);
        }
    }

    /** Writes a file that is there again, with other contents: a picture that was made smaller. */
    public function replace(string $disk, string $path, string $contents, string $type): void
    {
        $this->remote(function () use ($disk, $path, $contents, $type) {
            $key = FileCipher::keyFor($path);
            $stored = $key === null
                ? $this->disk($disk)->put($path, $contents, ['ContentType' => $type])
                : $this->disk($disk)->put($path, FileCipher::seal($contents, $key), ['ContentType' => FileCipher::STORED_AS]);

            if ($stored === false) {
                throw new RuntimeException('The file could not be written.');
            }
        });
    }

    /**
     * Within one disk. R2 does this itself, without the file passing through here, when the copy
     * has the key of the original (`copyPath`).
     */
    public function duplicate(string $disk, string $from, string $to): void
    {
        if (FileCipher::sealOf($from) !== FileCipher::sealOf($to)) {
            $this->transfer($disk, $from, $disk, $to, FileCipher::STORED_AS);

            return;
        }

        $this->remote(fn () => $this->disk($disk)->copy($from, $to));
    }

    /**
     * Copies a file to another place and checks the copy. When this returns, the copy is complete.
     * A file that is not encrypted becomes so on the way, when the name of the copy says it is.
     *
     * @param  bool  $compare  also read the copy back and compare all of it: for an original that will be deleted
     */
    public function transfer(string $fromDisk, string $from, string $toDisk, string $to, string $type, bool $compare = false): void
    {
        self::mustBeSealed($to);
        try {
            $complete = $this->remote(function () use ($fromDisk, $from, $toDisk, $to, $type, $compare) {
                $source = $this->disk($fromDisk);
                $target = $this->disk($toDisk);

                if (FileCipher::sealOf($from) === FileCipher::sealOf($to)) {
                    // As it is stored: both have the same key, or neither has one.
                    $this->write($target, $to, $source->readStream($from), self::sealed($to) ? FileCipher::STORED_AS : $type);

                    return $source->size($from) === $target->size($to) && (! $compare || $this->hash($fromDisk, $from) === $this->hash($toDisk, $to));
                }

                $opened = $this->opened($source->readStream($from), FileCipher::keyFor($from));
                $size = fstat($opened)['size'];
                $hash = $compare ? $this->hashOf($opened) : null;
                $key = FileCipher::keyFor($to);
                $this->write($target, $to, $key === null ? $opened : $this->encrypted($opened, $key), $key === null ? $type : FileCipher::STORED_AS);

                return $this->size($toDisk, $to) === $size && (! $compare || $this->hash($toDisk, $to) === $hash);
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
        $key = $this->remote(fn () => FileCipher::keyFor($path));
        $size = $key === null ? $size : $this->remote(fn () => FileCipher::plainSize($size));

        return new StreamedResponse(function () use ($stream, $key, $path) {
            try {
                if ($key === null) {
                    fpassthru($stream);
                } else {
                    FileCipher::decrypt($stream, $key, function (string $piece) {
                        echo $piece;
                        flush();
                    });
                }
            } catch (Throwable $exception) {
                // The answer has begun: it ends short, which the app takes as a failed download.
                $this->note($exception, $path);
            } finally {
                fclose($stream);
            }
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

        return ($disk !== self::LOCAL || self::sealed($path)) && in_array($extension, self::IMAGE_TYPES, true) ? UploadRules::mime($extension) : null;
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

    /**
     * A link an app can upload one file to. To a name that says the file is encrypted, the app
     * encrypts it first, with `keyFor`, and sends it as `FileCipher::STORED_AS`.
     */
    public function uploadLink(string $disk, string $path, DateTimeInterface $expires, string $type): string
    {
        $type = self::sealed($path) ? FileCipher::STORED_AS : $type;

        return $this->remote(fn () => $this->disk($disk)->temporaryUploadUrl($path, $expires, ['ContentType' => $type]))['url'];
    }

    /**
     * What comes from the link of an encrypted file is the file as it is stored: the app opens it with `keyFor`.
     *
     * @param  array<string, string>  $options
     */
    public function downloadLink(string $disk, string $path, DateTimeInterface $expires, array $options = []): string
    {
        if (self::sealed($path)) {
            $options = [...$options, 'ResponseContentType' => FileCipher::STORED_AS, 'ResponseContentDisposition' => 'attachment'];
        }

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

    /**
     * While files are encrypted, no new file is stored as it is: a name that was made by hand, and
     * so has no key, is a mistake in the code and stops here, before anything is written.
     */
    private static function mustBeSealed(string $path): void
    {
        if (FileCipher::on() && ! self::sealed($path)) {
            throw new LogicException('A new file needs a name from FileStore::newPath: this one would be stored without being encrypted.');
        }
    }

    /**
     * What is left of a file, encrypted, to be read from the start.
     *
     * @param  resource|false|null  $plain  closed here
     * @return resource
     */
    private function encrypted($plain, string $key)
    {
        if (! is_resource($plain)) {
            throw new RuntimeException('The file could not be read.');
        }

        $sealed = self::scratch();

        try {
            FileCipher::encrypt($plain, $sealed, $key);
            rewind($sealed);

            return $sealed;
        } catch (Throwable $exception) {
            fclose($sealed);

            throw $exception;
        } finally {
            fclose($plain);
        }
    }

    /**
     * A stored file as people know it, to be read from the start.
     *
     * @param  resource|null  $stored  closed here
     * @return resource
     */
    private function opened($stored, ?string $key)
    {
        if (! is_resource($stored)) {
            throw new RuntimeException('The file could not be read.');
        }

        $plain = self::scratch();

        try {
            $key === null
                ? stream_copy_to_stream($stored, $plain)
                : FileCipher::decrypt($stored, $key, fn (string $piece) => fwrite($plain, $piece) === strlen($piece) ?: throw new RuntimeException('The file could not be written.'));
            rewind($plain);

            return $plain;
        } catch (Throwable $exception) {
            fclose($plain);

            throw $exception;
        } finally {
            fclose($stored);
        }
    }

    /** What the opened file comes to, to compare a copy with its original. */
    private function hash(string $disk, string $path): string
    {
        $opened = $this->opened($this->disk($disk)->readStream($path), FileCipher::keyFor($path));

        try {
            return $this->hashOf($opened);
        } finally {
            fclose($opened);
        }
    }

    /** @param  resource  $stream  left at its start */
    private function hashOf($stream): string
    {
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        rewind($stream);

        return hash_final($hash);
    }

    /**
     * In memory while it is small, in a temporary file beyond that.
     *
     * @return resource
     */
    private static function scratch()
    {
        return fopen('php://temp/maxmemory:'.(4 * 1024 * 1024), 'w+b');
    }

    /** @param  resource|null  $stream */
    private function write(FilesystemAdapter $disk, string $path, $stream, string $type): bool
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

        return true;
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
