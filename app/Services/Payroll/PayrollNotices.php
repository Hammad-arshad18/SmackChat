<?php

namespace App\Services\Payroll;

use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AblyPublisher;
use App\Services\NativePushNotifier;
use App\Services\WebPushNotifier;
use App\Support\PushPayloads;
use Throwable;

/** Tells people that something about their pay, or waiting for them, changed. Never what it says. */
class PayrollNotices
{
    public function __construct(private AblyPublisher $ably, private WebPushNotifier $web, private NativePushNotifier $native) {}

    /** Open tabs look again. Every member hears this, so it carries nothing. */
    public function changed(Workspace $workspace): void
    {
        $this->ably->announce($workspace->id, 'payroll.changed');
    }

    /** @param  iterable<int>  $people */
    public function tell(Workspace $workspace, iterable $people, string $what, string $tag, ?User $by = null): void
    {
        $ids = collect($people)->map(fn ($id) => (int) $id)->unique()->reject($by?->id)->values();
        if ($ids->isEmpty()) {
            return;
        }

        $payload = PushPayloads::payroll($workspace, $what, $tag, $by);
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
