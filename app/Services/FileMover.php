<?php

namespace App\Services;

use App\Models\AssetFile;
use App\Models\Attachment;
use App\Models\CandidateFile;
use App\Models\EmployeeDocument;
use App\Models\ExpenseClaim;
use App\Models\FeedFile;
use App\Models\PayslipDesign;
use App\Models\StaleFile;
use App\Models\StorageBucket;
use App\Models\User;
use App\Models\Workspace;
use App\Support\FileCipher;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Brings a company's older files into the bucket it uses now, and encrypts the ones that were
 * stored before files were: those become a new, encrypted file in the place they are in, also for
 * a company without a bucket. A row points at the copy only after the copy was checked, so it can
 * stop at any moment and go on later. Originals are kept (StaleFile) until
 * `smackchat:delete-old-copies`, or until the file itself is deleted.
 */
class FileMover
{
    /** This many failures in a row look like storage that is away, not like single bad files. */
    private const SUSPICIOUS = 3;

    /** Requests that began before a bucket was given up may still write a row that names it. */
    private const FORGET_AFTER_DAYS = 1;

    /** The files of a deleted company whose keys stopped working cannot be deleted by anyone here. */
    private const GIVE_UP_AFTER_DAYS = 30;

    public function __construct(private FileStore $store) {}

    /** @return array{chat: int, documents: int, receipts: int, letterheads: int, assets: int, candidates: int, feed: int, feed_previews: int, photos: int, logo: int} */
    public function waiting(Workspace $workspace): array
    {
        return array_map(fn (array $kind) => $kind['query']->count(), $this->kinds($workspace, $this->store->activeBucket($workspace)));
    }

    /** Of those, the files that are in the bucket already and only have to be encrypted there. */
    public function waitingInPlace(Workspace $workspace): int
    {
        $bucket = $this->store->activeBucket($workspace);

        return $bucket && FileCipher::on()
            ? array_sum(array_map(fn (array $kind) => $kind['query']->where($kind['disk'], $bucket->disk())->count(), $this->kinds($workspace, $bucket)))
            : 0;
    }

    /**
     * Moves files until all are done or `$late` says to stop.
     *
     * @param  Closure(): bool  $late
     * @return array{moved: int, missing: int, failed: int}
     */
    public function run(Workspace $workspace, Closure $late): array
    {
        $done = ['moved' => 0, 'missing' => 0, 'failed' => 0];
        $bucket = $this->store->activeBucket($workspace);

        if (! $bucket && ! FileCipher::on()) {
            return $done;
        }

        // One place that does not answer must not hold up the files that are somewhere else.
        $unreachable = [];
        $failuresInARow = 0;

        foreach ($this->kinds($workspace, $bucket) as $kind) {
            foreach ($kind['query']->lazyById(100) as $row) {
                if ($late() || ! $this->stillSo($workspace, $bucket)) {
                    break 2;
                }

                $from = $row->getAttribute($kind['disk']);

                if (($unreachable[$from] ?? 0) >= self::SUSPICIOUS) {
                    $done['failed']++;

                    continue;
                }

                // Without a bucket a file stays where it is, and is encrypted there.
                $result = $this->move($row, $kind, $bucket?->disk() ?? $from, $workspace->id, $bucket);

                if ($result === 'stopped') {
                    break 2;
                }

                $unreachable[$from] = $result === 'unreachable' ? ($unreachable[$from] ?? 0) + 1 : 0;
                $failuresInARow = $result === 'failed' ? $failuresInARow + 1 : 0;
                $done[$result === 'unreachable' ? 'failed' : $result]++;

                if ($failuresInARow >= self::SUSPICIOUS) {
                    if ($bucket && ! $this->answers($bucket->disk())) {
                        $done['failed'] = array_sum($this->waiting($workspace)) - $done['missing'];

                        break 2;
                    }

                    $failuresInARow = 0;
                }
            }
        }

        $bucket?->forceFill(['last_move' => [...$done, 'at' => now()->toIso8601String()]])->saveQuietly();

        return $done;
    }

    /** A profile photo must not stay in the bucket of a company its owner has left. */
    public function takeOutPhoto(User $user, int $leftWorkspaceId): void
    {
        $user = $user->fresh();
        $bucket = $user?->avatar_path ? $this->store->bucket($user->avatar_disk) : null;

        if ($bucket?->workspace_id !== $leftWorkspaceId || $user->allWorkspaces()->whereKey($leftWorkspaceId)->exists()) {
            return;
        }

        try {
            if (! $this->store->exists($user->avatar_disk, $user->avatar_path)) {
                $user->forceFill(['avatar_disk' => FileStore::LOCAL, 'avatar_path' => null])->save();

                return;
            }

            $next = $user->workspaces()->whereKey($user->current_workspace_id)->first() ?? $user->workspaces()->first();
            $this->move($user, $this->photo(), $this->store->diskFor($next), null);
        } catch (Throwable) {
            // `takeOutPhotos` tries again.
        }
    }

    /** The ones that could not be taken out when their owner left. */
    public function takeOutPhotos(): void
    {
        StorageBucket::query()->whereNotNull('workspace_id')->eachById(function (StorageBucket $bucket) {
            User::query()
                ->where('avatar_disk', $bucket->disk())
                ->whereNotNull('avatar_path')
                ->whereDoesntHave('allWorkspaces', fn ($workspaces) => $workspaces->whereKey($bucket->workspace_id))
                ->eachById(fn (User $user) => $this->takeOutPhoto($user, $bucket->workspace_id));
        });
    }

    /**
     * Photos that no company's round takes and that are not encrypted: of someone who has no
     * company open, or is in none. They are on this server or in its own bucket.
     *
     * @return Builder<User>
     */
    public function strayPhotos(): Builder
    {
        return FileStore::wherePlain(User::query()->whereNotNull('avatar_path')->whereIn('avatar_disk', [FileStore::LOCAL, FileStore::SHARED]), 'avatar_path')
            ->where(fn (Builder $nobodys) => $nobodys
                ->whereNull('current_workspace_id')
                ->orWhereDoesntHave('workspaces', fn ($workspaces) => $workspaces->whereColumn('workspaces.id', 'users.current_workspace_id')));
    }

    /**
     * Encrypts those where they are. The original is kept for a company the person is in. Of
     * someone who is in none it goes once the copy was compared: nobody could be asked about it.
     *
     * @param  Closure(): bool  $late
     * @return array{moved: int, missing: int, failed: int}
     */
    public function encryptStrayPhotos(Closure $late): array
    {
        $done = ['moved' => 0, 'missing' => 0, 'failed' => 0];

        if (! FileCipher::on()) {
            return $done;
        }

        foreach ($this->strayPhotos()->lazyById(100) as $user) {
            if ($late()) {
                break;
            }

            $result = $this->move($user, $this->photo(), $user->avatar_disk, $user->allWorkspaces()->value('workspaces.id'));
            $done[in_array($result, ['moved', 'missing'], true) ? $result : 'failed']++;
        }

        return $done;
    }

    /** @return array{deleted: int, kept: int} */
    public function deleteOldCopies(Workspace $workspace): array
    {
        $done = ['deleted' => 0, 'kept' => 0];

        $this->oldCopies($workspace)->eachById(function (StaleFile $copy) use (&$done) {
            try {
                // Never the last copy.
                $safe = $this->store->exists($copy->now_disk, $copy->now_path);
            } catch (Throwable) {
                $safe = false;
            }

            if ($safe && $this->store->erase($copy->disk, $copy->path)) {
                $copy->delete();
                $done['deleted']++;
            } else {
                $done['kept']++;
            }
        });

        return $done;
    }

    /** @return Builder<StaleFile> */
    public function oldCopies(Workspace $workspace): Builder
    {
        return StaleFile::query()->where('workspace_id', $workspace->id)->whereNotNull('now_path');
    }

    /** How many files are in a bucket. */
    public function held(StorageBucket $bucket): int
    {
        $disk = $bucket->disk();

        return Attachment::query()->where('disk', $disk)->count()
            + EmployeeDocument::query()->where('disk', $disk)->count()
            + ExpenseClaim::query()->where('disk', $disk)->whereNotNull('path')->count()
            + PayslipDesign::query()->where('disk', $disk)->count()
            + AssetFile::query()->where('disk', $disk)->count()
            + CandidateFile::query()->where('disk', $disk)->count()
            + FeedFile::query()->where('disk', $disk)->count()
            + FeedFile::query()->where('thumb_disk', $disk)->whereNotNull('thumb_path')->count()
            + User::query()->where('avatar_disk', $disk)->whereNotNull('avatar_path')->count()
            + Workspace::query()->where('logo_disk', $disk)->whereNotNull('logo_path')->count();
    }

    /** How many files of a company are in any bucket of its own, the former ones included. */
    public function heldFor(Workspace $workspace): int
    {
        return StorageBucket::query()->where('workspace_id', $workspace->id)->get()
            ->sum(fn (StorageBucket $bucket) => $this->held($bucket));
    }

    /** Buckets a company stopped using are forgotten, keys included, once nothing is left in them. */
    public function forgetFormerBuckets(): void
    {
        StorageBucket::query()
            ->where('active', false)
            ->where('updated_at', '<', now()->subDays(self::FORGET_AFTER_DAYS))
            ->eachById(fn (StorageBucket $former) => DB::transaction(function () use ($former) {
                // The same lock as connecting a bucket: this one may be taken back into use right now.
                Workspace::query()->lockForUpdate()->find($former->workspace_id);
                $bucket = StorageBucket::query()->where('active', false)->find($former->id);

                if ($bucket && (! $this->inUse($bucket) || $this->isHopeless($bucket))) {
                    $bucket->delete();
                }
            }));
    }

    private function inUse(StorageBucket $bucket): bool
    {
        $disk = $bucket->disk();

        return $this->held($bucket) > 0
            || DB::table('attachment_uploads')->where('disk', $disk)->exists()
            || DB::table('feed_uploads')->where('disk', $disk)->exists()
            || StaleFile::query()->where('disk', $disk)->orWhere('now_disk', $disk)->exists();
    }

    private function isHopeless(StorageBucket $bucket): bool
    {
        return $bucket->workspace_id === null && $bucket->updated_at->lt(now()->subDays(self::GIVE_UP_AFTER_DAYS));
    }

    /** Asked anew each time: the owner may connect another bucket while files are being moved. */
    private function stillActive(StorageBucket $bucket): bool
    {
        return StorageBucket::query()->whereKey($bucket->id)->where('active', true)->exists();
    }

    /** The same for a company that had no bucket when the round began. */
    private function stillSo(Workspace $workspace, ?StorageBucket $bucket): bool
    {
        return $bucket
            ? $this->stillActive($bucket)
            : ! StorageBucket::query()->where('workspace_id', $workspace->id)->where('active', true)->exists();
    }

    private function answers(string $disk): bool
    {
        try {
            $this->store->exists($disk, BucketCheck::FOLDER.'/none');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The files that are not where they should be, or not encrypted there.
     *
     * @return array<string, array{query: Builder<Model>, disk: string, path: string, to: Closure, type: Closure}>
     */
    private function kinds(Workspace $workspace, ?StorageBucket $bucket): array
    {
        $disk = $bucket?->disk();
        $seals = FileCipher::on();
        // A photo in the bucket of another company its owner is in stays there.
        $photosFrom = StorageBucket::query()->where('workspace_id', $workspace->id)->when($bucket, fn ($former) => $former->whereKeyNot($bucket->id))->get()
            ->map(fn (StorageBucket $former) => $former->disk())
            ->push(FileStore::LOCAL, FileStore::SHARED);
        $waiting = fn (Builder $query, string $diskColumn = 'disk', string $pathColumn = 'path') => $query->where(function (Builder $rows) use ($disk, $seals, $diskColumn, $pathColumn) {
            $disk === null ? $rows->whereRaw('1 = 0') : $rows->where($diskColumn, '!=', $disk);

            if ($seals) {
                $rows->orWhere(fn (Builder $plain) => FileStore::wherePlain($plain, $pathColumn));
            }
        });

        return [
            'chat' => [
                'query' => $waiting(Attachment::query())
                    ->whereHas('channel', fn ($channels) => $channels->where('workspace_id', $workspace->id)),
                'disk' => 'disk',
                'path' => 'path',
                'type' => fn (Attachment $file) => $file->mime_type,
                'to' => fn (Attachment $file) => FileStore::newPath('chats/'.$file->channel_id, $file->extension ?: (pathinfo($file->path, PATHINFO_EXTENSION) ?: 'bin')),
            ],
            'documents' => [
                'query' => $waiting(EmployeeDocument::query())->where('workspace_id', $workspace->id),
                'disk' => 'disk',
                'path' => 'path',
                'type' => fn (EmployeeDocument $file) => $file->mime(),
                'to' => fn (EmployeeDocument $file) => FileStore::newPath($file->folder(), $file->extension),
            ],
            'receipts' => [
                'query' => $waiting(ExpenseClaim::query()->whereNotNull('path'))->where('workspace_id', $workspace->id),
                'disk' => 'disk',
                'path' => 'path',
                'type' => fn (ExpenseClaim $file) => $file->mime(),
                'to' => fn (ExpenseClaim $file) => FileStore::newPath($file->folder(), $file->extension),
            ],
            'letterheads' => [
                'query' => $waiting(PayslipDesign::query())->where('workspace_id', $workspace->id),
                'disk' => 'disk',
                'path' => 'path',
                'type' => fn () => 'image/jpeg',
                'to' => fn (PayslipDesign $file) => FileStore::newPath($file->folder(), 'jpg'),
            ],
            'assets' => [
                'query' => $waiting(AssetFile::query())->where('workspace_id', $workspace->id),
                'disk' => 'disk',
                'path' => 'path',
                'type' => fn (AssetFile $file) => $file->mime(),
                'to' => fn (AssetFile $file) => FileStore::newPath($file->folder(), $file->extension),
            ],
            'candidates' => [
                'query' => $waiting(CandidateFile::query())->where('workspace_id', $workspace->id),
                'disk' => 'disk',
                'path' => 'path',
                'type' => fn (CandidateFile $file) => $file->mime(),
                'to' => fn (CandidateFile $file) => FileStore::newPath($file->folder(), $file->extension),
            ],
            'feed' => [
                'query' => $waiting(FeedFile::query())->where('workspace_id', $workspace->id),
                'disk' => 'disk',
                'path' => 'path',
                'type' => fn (FeedFile $file) => $file->mime(),
                'to' => fn (FeedFile $file) => FileStore::newPath(FeedFile::folder($file->workspace_id), $file->extension),
            ],
            // The small copy of a picture is a file of its own, and is moved by itself.
            'feed_previews' => [
                'query' => $waiting(FeedFile::query()->whereNotNull('thumb_path'), 'thumb_disk', 'thumb_path')->where('workspace_id', $workspace->id),
                'disk' => 'thumb_disk',
                'path' => 'thumb_path',
                'type' => fn (FeedFile $file) => $file->thumbMime(),
                'to' => fn (FeedFile $file) => FileStore::newPath(FeedFile::thumbFolder($file->workspace_id), pathinfo($file->thumb_path, PATHINFO_EXTENSION) ?: 'jpg'),
            ],
            'photos' => [
                ...$this->photo(),
                'query' => User::query()
                    ->whereNotNull('avatar_path')
                    ->where(function (Builder $photos) use ($workspace, $photosFrom, $disk, $seals) {
                        // Those of people who have this company open: into its bucket, or encrypted where they are.
                        $photos->where(fn (Builder $theirs) => $theirs
                            ->whereIn('avatar_disk', $photosFrom)
                            ->where('current_workspace_id', $workspace->id)
                            ->whereHas('workspaces', fn ($workspaces) => $workspaces->whereKey($workspace->id))
                            ->when($disk === null, fn (Builder $plain) => FileStore::wherePlain($plain, 'avatar_path')));

                        // And whatever is in this company's bucket as it came, whoever it is of.
                        if ($disk !== null && $seals) {
                            $photos->orWhere(fn (Builder $here) => FileStore::wherePlain($here->where('avatar_disk', $disk), 'avatar_path'));
                        }
                    }),
            ],
            'logo' => [
                'query' => $waiting(Workspace::query()->whereKey($workspace->id)->whereNotNull('logo_path'), 'logo_disk', 'logo_path'),
                'disk' => 'logo_disk',
                'path' => 'logo_path',
                'type' => fn (Workspace $row) => $this->store->imageType($row->logo_disk, $row->logo_path),
                'to' => fn (Workspace $row, string $type) => FileStore::newPath('logos/'.$row->id, $this->store->extensionForImageType($type)),
            ],
        ];
    }

    /** @return array{disk: string, path: string, to: Closure, type: Closure} */
    private function photo(): array
    {
        return [
            'disk' => 'avatar_disk',
            'path' => 'avatar_path',
            'type' => fn (User $user) => $this->store->imageType($user->avatar_disk, $user->avatar_path),
            'to' => fn (User $user, string $type) => FileStore::newPath('avatars/'.$user->id, $this->store->extensionForImageType($type)),
        ];
    }

    /**
     * @param  array{disk: string, path: string, to: Closure, type: Closure}  $kind
     * @param  int|null  $keepFor  the company the original is kept for; null deletes it
     * @param  StorageBucket|null  $whileActive  move nothing once this is no longer the bucket in use
     * @return 'moved'|'missing'|'failed'|'unreachable'|'stopped'
     */
    private function move(Model $row, array $kind, string $toDisk, ?int $keepFor, ?StorageBucket $whileActive = null): string
    {
        [$fromDisk, $from] = [$row->getAttribute($kind['disk']), $row->getAttribute($kind['path'])];

        try {
            if (! $this->store->exists($fromDisk, $from)) {
                return 'missing';
            }
        } catch (Throwable) {
            return 'unreachable';
        }

        try {
            $type = $kind['type']($row);
            $to = $kind['to']($row, $type);
            // The original may be deleted one day: an encrypted copy is read back and compared, all of it.
            $this->store->transfer($fromDisk, $from, $toDisk, $to, $type, compare: FileStore::sealed($to));
        } catch (Throwable) {
            return 'failed';
        }

        try {
            $result = DB::transaction(function () use ($row, $kind, $fromDisk, $from, $toDisk, $to, $keepFor, $whileActive) {
                if ($whileActive) {
                    // The lock connecting and disconnecting take: either they see this file, or this sees them.
                    Workspace::query()->lockForUpdate()->find($whileActive->workspace_id);

                    if (! $this->stillActive($whileActive)) {
                        return 'stopped';
                    }
                }

                // Nothing to point when the file was deleted or replaced while it was being copied.
                $updated = $row->newQuery()->whereKey($row->getKey())
                    ->where($kind['disk'], $fromDisk)
                    ->where($kind['path'], $from)
                    ->update([$kind['disk'] => $toDisk, $kind['path'] => $to]);

                if ($updated > 0) {
                    StaleFile::query()->where('now_disk', $fromDisk)->where('now_path', $from)->update(['now_disk' => $toDisk, 'now_path' => $to]);

                    if ($keepFor !== null) {
                        StaleFile::query()->create(['workspace_id' => $keepFor, 'disk' => $fromDisk, 'path' => $from, 'now_disk' => $toDisk, 'now_path' => $to]);
                    }
                }

                return $updated > 0 ? 'moved' : 'changed';
            });
        } catch (Throwable $exception) {
            $this->store->eraseOrRemember($toDisk, $to);
            report($exception);

            return 'failed';
        }

        if ($result !== 'moved') {
            $this->store->eraseOrRemember($toDisk, $to);
        } elseif ($keepFor === null) {
            $this->store->eraseOrRemember($fromDisk, $from);
        }

        // Changed or deleted by its owner in the meantime: nothing is left to move.
        return $result === 'stopped' ? 'stopped' : 'moved';
    }
}
