<?php

namespace App\Http\Controllers\Api;

use App\Models\Channel;
use App\Models\ChannelKeyWrap;
use App\Models\E2eChannelBackup;
use App\Models\E2eDevice;
use App\Models\E2eVault;
use App\Models\WorkspaceMember;
use App\Services\AblyPublisher;
use App\Services\ChannelAccess;
use App\Support\E2eSealer;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class E2eController extends ApiController
{
    public function device(Request $request, AblyPublisher $ably)
    {
        $data = $request->validate([
            'public_key' => ['required', 'string', 'max:200'],
        ]);

        $raw = base64_decode($data['public_key'], true);
        if (! is_string($raw) || strlen($raw) !== 65 || $raw[0] !== "\x04") {
            throw ValidationException::withMessages([
                'public_key' => 'The encryption key is not valid.',
            ]);
        }

        $publicKey = base64_encode($raw);
        $existing = E2eDevice::query()->where('public_key', $publicKey)->first();

        if ($existing && $existing->user_id !== $request->user()->id) {
            throw ValidationException::withMessages([
                'public_key' => 'That encryption key is already registered.',
            ]);
        }

        $device = $existing ?: new E2eDevice([
            'user_id' => $request->user()->id,
            'public_key' => $publicKey,
        ]);
        $device->last_seen_at = now();
        $device->save();

        if (! $existing) {
            // It cannot read anything until a teammate's device shares the keys.
            $ably->announce($request->user()->workspaces()->pluck('workspaces.id'), 'keys.needed');
        }

        return response()->json([
            'device' => [
                'id' => $device->id,
                'public_key' => $device->public_key,
            ],
        ]);
    }

    public function showVault(Request $request)
    {
        $vault = E2eVault::query()->where('user_id', $request->user()->id)->first();

        return response()->json([
            'vault' => $vault ? [
                'salt' => $vault->salt,
                'wrapped_master' => $vault->wrapped_master,
            ] : null,
        ]);
    }

    public function updateVault(Request $request)
    {
        $data = $request->validate([
            'salt' => ['required', 'string', 'max:64'],
            'wrapped_master' => ['required', 'string', 'max:400'],
        ]);

        $salt = base64_decode($data['salt'], true);
        if (! is_string($salt) || strlen($salt) !== 16) {
            throw ValidationException::withMessages([
                'salt' => 'The encryption vault salt is not valid.',
            ]);
        }

        E2eSealer::assertVaultBlob($data['wrapped_master']);

        // Never replace an existing vault — a second browser must unlock the same master.
        $vault = E2eVault::query()->firstOrCreate(
            ['user_id' => $request->user()->id],
            [
                'salt' => base64_encode($salt),
                'wrapped_master' => $data['wrapped_master'],
            ]
        );

        return response()->json([
            'vault' => [
                'salt' => $vault->salt,
                'wrapped_master' => $vault->wrapped_master,
            ],
        ]);
    }

    public function showBackup(Request $request, int $channel, ChannelAccess $access)
    {
        $model = Channel::query()->findOrFail($channel);
        $this->assertChannelMember($request, $model, $access);

        $backup = E2eChannelBackup::query()
            ->where('user_id', $request->user()->id)
            ->where('channel_id', $model->id)
            ->first();

        return response()->json([
            'backup' => $backup ? [
                'channel_id' => $backup->channel_id,
                'wrapped' => $backup->wrapped,
            ] : null,
        ]);
    }

    public function updateBackups(Request $request, ChannelAccess $access)
    {
        $data = $request->validate([
            'channels' => ['required', 'array', 'min:1', 'max:200'],
            'channels.*.channel_id' => ['required', 'integer'],
            'channels.*.wrapped' => ['required', 'string', 'max:400'],
        ]);

        foreach ($data['channels'] as $row) {
            E2eSealer::assertBackupBlob($row['wrapped']);
        }

        $saved = [];

        foreach ($data['channels'] as $row) {
            $model = Channel::query()->findOrFail((int) $row['channel_id']);
            $this->assertChannelMember($request, $model, $access);

            $backup = E2eChannelBackup::query()->updateOrCreate(
                [
                    'user_id' => $request->user()->id,
                    'channel_id' => $model->id,
                ],
                ['wrapped' => $row['wrapped']]
            );

            $saved[] = [
                'channel_id' => $backup->channel_id,
                'wrapped' => $backup->wrapped,
            ];
        }

        return response()->json(['channels' => $saved]);
    }

    /**
     * Every conversation the person can read, with what this device needs of each key: its own
     * copy, whether there is a key yet, and the devices still without one. A page load asks this
     * once instead of once for each conversation. Nobody else's copy of a key is in the answer.
     */
    public function index(Request $request)
    {
        $workspace = $this->workspace($request);
        $user = $request->user();
        $deviceId = (int) $request->validate(['device' => ['required', 'integer']])['device'];

        if (! E2eDevice::query()->whereKey($deviceId)->where('user_id', $user->id)->exists()) {
            throw ValidationException::withMessages(['device' => 'This device is not registered.']);
        }

        // The same conversations the channel list shows.
        $channels = Channel::query()
            ->where('workspace_id', $workspace->id)
            ->where(fn ($query) => $query
                ->where('type', Channel::PUBLIC)
                ->orWhereHas('members', fn ($members) => $members->where('user_id', $user->id)))
            ->orderBy('id')
            ->get(['id', 'type']);
        $ids = $channels->pluck('id');

        $everyone = DB::table('workspace_members')->where('workspace_id', $workspace->id)->pluck('user_id');
        $inChannel = DB::table('channel_user')
            ->whereIn('channel_id', $channels->reject->isOpen()->pluck('id'))
            ->get(['channel_id', 'user_id'])
            ->groupBy('channel_id');
        $devices = E2eDevice::query()
            ->whereIn('user_id', $everyone->merge($inChannel->flatten(1)->pluck('user_id'))->unique())
            ->orderBy('id')
            ->get(['id', 'user_id', 'public_key']);
        $devicesOf = $devices->groupBy('user_id')->map->pluck('id');
        $devicesOfAll = fn ($userIds) => collect($userIds)->flatMap(fn ($userId) => $devicesOf->get($userId, []))->sort()->values();
        $forEveryone = $devicesOfAll($everyone);
        // They keep the keys they have and get no new ones.
        $shutOut = $devicesOfAll($this->shutOut($workspace->id))->flip();

        // Which devices hold a key, without the keys themselves.
        $holders = [];
        foreach (ChannelKeyWrap::query()->whereIn('channel_id', $ids)->toBase()->get(['channel_id', 'device_id']) as $wrap) {
            $holders[$wrap->channel_id][$wrap->device_id] = true;
        }
        $own = ChannelKeyWrap::query()->whereIn('channel_id', $ids)->where('device_id', $deviceId)->pluck('wrapped', 'channel_id');
        $backedUp = E2eChannelBackup::query()->where('user_id', $user->id)->whereIn('channel_id', $ids)->pluck('channel_id')->flip();

        $wanted = [];
        $answer = $channels->map(function (Channel $channel) use ($forEveryone, $devicesOfAll, $inChannel, $holders, $own, $backedUp, $shutOut, &$wanted) {
            $in = $channel->isOpen() ? $forEveryone : $devicesOfAll($inChannel->get($channel->id, collect())->pluck('user_id'));
            $without = $in->reject(fn (int $id) => isset($holders[$channel->id][$id]))->values();
            $missing = $without->reject(fn (int $id) => $shutOut->has($id))->values();
            $wanted += $missing->flip()->all();

            return [
                'id' => $channel->id,
                'wrap' => $own->get($channel->id),
                // Someone in the conversation has the key, so this device waits for it and makes none.
                'started' => $without->count() < $in->count(),
                'missing' => $missing->all(),
                'backed_up' => $backedUp->has($channel->id),
            ];
        });

        return response()->json([
            // Only the devices a key still has to be given to.
            'devices' => $devices->filter(fn (E2eDevice $device) => isset($wanted[$device->id]))->map(fn (E2eDevice $device) => [
                'id' => $device->id,
                'user_id' => $device->user_id,
                'public_key' => $device->public_key,
            ])->values(),
            'channels' => $answer->values(),
        ]);
    }

    public function show(Request $request, string $workspace, string $channel, ChannelAccess $access)
    {
        $model = $access->find($this->workspace($request), $channel);
        $access->assertCanView($model, $request->user());

        return response()->json($this->bundle($model));
    }

    public function update(Request $request, string $workspace, string $channel, ChannelAccess $access, AblyPublisher $ably)
    {
        $model = $access->find($this->workspace($request), $channel);
        $access->assertCanView($model, $request->user());
        $data = $request->validate([
            'wraps' => ['required', 'array', 'min:1', 'max:200'],
            'wraps.*.device_id' => ['required', 'integer'],
            'wraps.*.wrapped' => ['required', 'string', 'max:400'],
        ]);

        foreach ($data['wraps'] as $wrap) {
            E2eSealer::assertWrapBlob($wrap['wrapped']);
        }

        $shared = false;
        $bundle = DB::transaction(function () use ($request, $model, $data, &$shared) {
            Channel::query()->whereKey($model->id)->lockForUpdate()->first();
            $devices = $this->devices($model)->whereNotIn('user_id', $this->shutOut($model->workspace_id))->keyBy('id');
            $callerDeviceIds = $devices
                ->where('user_id', $request->user()->id)
                ->pluck('id')
                ->all();
            $existing = ChannelKeyWrap::query()
                ->where('channel_id', $model->id)
                ->lockForUpdate()
                ->get();
            $callerHasKey = $existing->contains(fn (ChannelKeyWrap $wrap) => in_array($wrap->device_id, $callerDeviceIds, true));
            $callerHasBackup = E2eChannelBackup::query()
                ->where('channel_id', $model->id)
                ->where('user_id', $request->user()->id)
                ->lockForUpdate()
                ->exists();

            if ($existing->isEmpty()) {
                $includesCaller = collect($data['wraps'])->contains(
                    fn (array $wrap) => in_array((int) $wrap['device_id'], $callerDeviceIds, true)
                );
                if (! $includesCaller) {
                    throw ValidationException::withMessages([
                        'wraps' => 'Register this device before starting the conversation key.',
                    ]);
                }
            } elseif (! $callerHasKey && ! $callerHasBackup) {
                abort(409, 'This conversation key is already held by another device.');
            }

            foreach ($data['wraps'] as $wrap) {
                $deviceId = (int) $wrap['device_id'];
                if (! $devices->has($deviceId)) {
                    throw ValidationException::withMessages([
                        'wraps' => 'One of those devices cannot join this conversation.',
                    ]);
                }

                if (! $callerHasKey && $callerHasBackup && (int) $devices->get($deviceId)->user_id !== $request->user()->id) {
                    throw ValidationException::withMessages([
                        'wraps' => 'Restore this device before sharing keys with teammates.',
                    ]);
                }

                $shared = ChannelKeyWrap::query()->firstOrCreate(
                    [
                        'channel_id' => $model->id,
                        'device_id' => $deviceId,
                    ],
                    ['wrapped' => $wrap['wrapped']]
                )->wasRecentlyCreated || $shared;
            }

            return $this->bundle($model);
        });

        if ($shared) {
            $ably->announce($model->workspace_id, 'keys.shared');
        }

        return response()->json($bundle);
    }

    private function assertChannelMember(Request $request, Channel $channel, ChannelAccess $access): void
    {
        $member = WorkspaceMember::query()
            ->where('workspace_id', $channel->workspace_id)
            ->where('user_id', $request->user()->id)
            ->withAccess()
            ->exists();
        abort_unless($member, 403, 'That conversation is private.');
        $access->assertCanView($channel, $request->user());
    }

    private function bundle(Channel $channel): array
    {
        $all = $this->devices($channel);
        $wraps = ChannelKeyWrap::query()
            ->where('channel_id', $channel->id)
            ->whereIn('device_id', $all->pluck('id'))
            ->get(['device_id', 'wrapped']);
        // Someone whose access was revoked may be the only one with the key, so it still counts as started.
        $devices = $all->whereNotIn('user_id', $this->shutOut($channel->workspace_id));

        return [
            'devices' => $devices->map(fn (E2eDevice $device) => [
                'id' => $device->id,
                'user_id' => $device->user_id,
                'public_key' => $device->public_key,
            ])->values()->all(),
            'wraps' => $wraps->map(fn (ChannelKeyWrap $wrap) => [
                'device_id' => $wrap->device_id,
                'wrapped' => $wrap->wrapped,
            ])->values()->all(),
        ];
    }

    /** @return Collection<int, int> people in the workspace whose access was revoked */
    private function shutOut(int $workspaceId): Collection
    {
        return WorkspaceMember::query()->where('workspace_id', $workspaceId)->whereNotNull('access_revoked_at')->pluck('user_id');
    }

    private function devices(Channel $channel)
    {
        $ids = $channel->isOpen()
            ? DB::table('workspace_members')->where('workspace_id', $channel->workspace_id)->pluck('user_id')
            : $channel->members()->pluck('users.id');

        return E2eDevice::query()
            ->whereIn('user_id', $ids)
            ->orderBy('id')
            ->get(['id', 'user_id', 'public_key']);
    }
}
