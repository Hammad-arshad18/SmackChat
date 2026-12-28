<?php

namespace App\Services\Assets;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AblyPublisher;
use App\Services\NativePushNotifier;
use App\Services\WebPushNotifier;
use App\Support\PushPayloads;
use Throwable;

/** Tells open tabs that something about assets changed, and people that something is up to them. */
class AssetNotices
{
    public function __construct(private AblyPublisher $ably, private WebPushNotifier $web, private NativePushNotifier $native) {}

    /** Every member hears this, so it carries nothing. */
    public function changed(Workspace $workspace): void
    {
        $this->ably->announce($workspace->id, 'assets.changed');
    }

    /** @param  iterable<int>  $people */
    public function tell(Workspace $workspace, iterable $people, string $what, string $path, string $tag, string $name, ?User $by = null): void
    {
        $ids = collect($people)->unique()->reject($by?->id)->values();
        $payload = PushPayloads::asset($workspace, $what, $path, $tag, $name);
        defer(function () use ($ids, $payload) {
            foreach ($ids as $id) {
                foreach ([$this->web, $this->native] as $notifier) {
                    try {
                        $notifier->tell($id, $payload);
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            }
        });
    }

    /** @return list<int> everyone in the workspace who may do this */
    public function holders(Workspace $workspace, string $permission): array
    {
        return WorkspaceMember::query()->where('workspace_id', $workspace->id)->get()
            ->filter(fn (WorkspaceMember $member) => $member->allows($permission))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
