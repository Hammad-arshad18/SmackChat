<?php

namespace App\Http\Controllers\Api;

use App\Models\StorageBucket;
use App\Models\Workspace;
use App\Services\AuditLogger;
use App\Services\BucketCheck;
use App\Services\FileMover;
use App\Services\FileStore;
use App\Support\FileCipher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The company's own R2 bucket. Its keys are secrets: only the owner sets them, they are tried
 * before they are saved, and they never leave the API in readable form.
 */
class StorageSettingsController extends ApiController
{
    /** Not a type the browser may send without asking: the bucket's policy has to allow the header as well. */
    private const CHECK_TYPE = 'application/pdf';

    public function __construct(private FileStore $files, private FileMover $mover) {}

    public function show(Request $request)
    {
        $this->requireOwner($request);

        return $this->payload($this->workspace($request));
    }

    public function update(Request $request, BucketCheck $check, AuditLogger $audit)
    {
        $this->requireOwner($request);
        $data = $request->validate([
            'account' => ['required', 'string', 'max:255'],
            'bucket' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/'],
            'access_key_id' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9]+$/'],
            'secret_access_key' => ['required', 'string', 'max:255', 'regex:#^[A-Za-z0-9+/=_-]+$#'],
        ], [
            'bucket.regex' => 'That is not a bucket name. Use the name as Cloudflare shows it.',
            'access_key_id.regex' => 'That is not an Access Key ID. Copy it from Cloudflare again.',
            'secret_access_key.regex' => 'That is not a Secret Access Key. Copy it from Cloudflare again.',
        ]);
        $account = StorageBucket::parseAccount($data['account'])
            ?? throw ValidationException::withMessages(['account' => 'Use the account ID, 32 letters and digits, or the S3 API address from Cloudflare.']);

        $workspace = $this->workspace($request);
        $place = [...$account, 'bucket' => $data['bucket']];
        $keys = ['access_key_id' => $data['access_key_id'], 'secret_access_key' => $data['secret_access_key']];

        if ($problem = $check->problem(new StorageBucket([...$place, ...$keys]))) {
            throw ValidationException::withMessages(['bucket' => $problem]);
        }

        [$bucket, $sameBucket] = DB::transaction(function () use ($workspace, $place, $keys) {
            Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            // New keys for a bucket that is known already, in use or not: files in it name that row.
            $bucket = StorageBucket::query()->firstOrNew(['workspace_id' => $workspace->id, ...$place]);
            $sameBucket = $bucket->exists && $bucket->active;
            $bucket->fill([...$keys, 'active' => true, 'direct' => $sameBucket && $bucket->direct, 'last_move' => null])->save();
            StorageBucket::query()->where('workspace_id', $workspace->id)->whereKeyNot($bucket->id)->update(['active' => false]);

            return [$bucket, $sameBucket];
        });

        $audit->record($sameBucket ? 'workspace.storage_keys_changed' : 'workspace.storage_connected', $workspace, $request->user(), ['bucket' => $bucket->bucket], $workspace, $request);

        return $this->payload($workspace);
    }

    /** New files go to this server again. Not while files are still in the bucket: they could no longer be opened. */
    public function destroy(Request $request, AuditLogger $audit)
    {
        $this->requireOwner($request);
        $workspace = $this->workspace($request);
        $bucket = $this->connected($workspace);

        DB::transaction(function () use ($workspace) {
            Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            // A former bucket counts as well: with none connected nothing would move its files out.
            $held = $this->mover->heldFor($workspace);
            abort_if($held > 0, 409, $held === 1
                ? 'One file is still in your R2 storage. Connect another bucket instead: the file is moved there.'
                : number_format($held).' files are still in your R2 storage. Connect another bucket instead: the files are moved there.');
            StorageBucket::query()->where('workspace_id', $workspace->id)->update(['active' => false, 'direct' => false]);
            $this->files->forgetBuckets();
        });

        $audit->record('workspace.storage_disconnected', $workspace, $request->user(), ['bucket' => $bucket->bucket], $workspace, $request);

        return $this->payload($workspace);
    }

    /** Links for the owner's browser to try the bucket with. Whether it may is up to the bucket's CORS policy. */
    public function startBrowserCheck(Request $request)
    {
        $this->requireOwner($request);
        $bucket = $this->connected($this->workspace($request));
        $path = FileStore::plainPath(BucketCheck::FOLDER, 'pdf');
        $expires = now()->addMinutes(5);
        Cache::put($this->checkKey($bucket), $path, $expires);

        return response()->json([
            'upload_url' => $this->files->uploadLink($bucket->disk(), $path, $expires, self::CHECK_TYPE),
            'headers' => ['Content-Type' => self::CHECK_TYPE],
            'download_url' => $this->files->downloadLink($bucket->disk(), $path, $expires),
        ]);
    }

    /** With a browser that got through, files go straight to the bucket. Otherwise they go through this server. */
    public function finishBrowserCheck(Request $request)
    {
        $this->requireOwner($request);
        $data = $request->validate(['ok' => ['required', 'boolean']]);
        $workspace = $this->workspace($request);
        $bucket = $this->connected($workspace);
        $path = Cache::pull($this->checkKey($bucket));
        $direct = $data['ok'] && $path && $this->files->exists($bucket->disk(), $path);

        if ($path) {
            $this->files->eraseOrRemember($bucket->disk(), $path, $workspace->id);
        }

        $bucket->update(['direct' => $direct]);

        return $this->payload($workspace);
    }

    private function connected(Workspace $workspace): StorageBucket
    {
        return $this->files->activeBucket($workspace) ?? abort(409, 'No bucket is connected.');
    }

    private function checkKey(StorageBucket $bucket): string
    {
        return 'storage-browser-check:'.$bucket->id;
    }

    private function payload(Workspace $workspace)
    {
        $bucket = $this->files->activeBucket($workspace);
        $waiting = $this->mover->waiting($workspace);

        return response()->json([
            'storage' => [
                'connected' => $bucket !== null,
                'account' => $bucket ? $bucket->account_id.($bucket->jurisdiction ? '.'.$bucket->jurisdiction.'.r2.cloudflarestorage.com' : '') : null,
                'bucket' => $bucket?->bucket,
                'key' => $bucket?->maskedKey(),
                'direct' => (bool) $bucket?->direct,
                // New files are encrypted before they are stored, and older ones as they are gone through.
                'encrypted' => FileCipher::on(),
                // The ones that are as they should be: in the bucket, and encrypted when files are.
                'files' => $bucket ? max(0, $this->mover->held($bucket) - $this->mover->waitingInPlace($workspace)) : 0,
                'waiting' => $waiting,
                'waiting_total' => array_sum($waiting),
                // Of the last round: files that are not where they should be, and ones that did not copy.
                'missing' => (int) ($bucket?->last_move['missing'] ?? 0),
                'failed' => (int) ($bucket?->last_move['failed'] ?? 0),
                'old_copies' => $this->mover->oldCopies($workspace)->count(),
            ],
        ]);
    }
}
