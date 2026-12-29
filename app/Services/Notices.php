<?php

namespace App\Services;

use App\Models\Notice;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Telling chosen people something, everywhere at once: in the bell, live in their open tabs, and as a
 * push. The words come from PushPayloads, which has nothing private in them.
 */
class Notices
{
    /** The bell shows this many. */
    public const SHOWN = 30;

    /** Each live event is a request to Ably. With more people than this, every tab is told to look instead. */
    private const LIVE_EACH = 25;

    public function __construct(private AblyPublisher $ably, private WebPushNotifier $web, private NativePushNotifier $native) {}

    /**
     * @param  iterable<int|null>  $people
     * @param  array<string, mixed>  $payload  from PushPayloads. `web_url` is where a browser goes when that is not where the phone app does.
     * @param  int|null  $except  whoever did it knows already
     */
    public function send(Workspace $workspace, iterable $people, array $payload, ?int $except = null): void
    {
        $ids = collect($people)->filter()->map(fn ($id) => (int) $id)->unique()->reject($except)->values();
        if ($ids->isEmpty()) {
            return;
        }
        $url = $payload['web_url'] ?? $payload['url'];
        unset($payload['web_url']);

        $this->unread($workspace, $payload['tag'])->whereIn('user_id', $ids)->update(['read_at' => now()]);
        $notices = $ids->map(fn (int $id) => Notice::query()->create([
            'workspace_id' => $workspace->id, 'user_id' => $id, 'type' => $payload['type'], 'body' => mb_substr($payload['body'], 0, 255), 'url' => $url, 'tag' => $payload['tag'],
        ]));

        // Someone whose access was revoked finds it in the bell if they are let in again, and hears nothing until then.
        $reachable = WorkspaceMember::query()->where('workspace_id', $workspace->id)->withAccess()->pluck('user_id');
        $notices = $notices->whereIn('user_id', $reachable)->values();

        defer(function () use ($workspace, $notices, $payload, $url) {
            $this->live($workspace, $notices);
            foreach ($notices as $notice) {
                $this->quietly(fn () => $this->web->tell($notice->user_id, [...$payload, 'url' => $url]));
                $this->quietly(fn () => $this->native->tell($notice->user_id, $payload));
            }
        });
    }

    /** Decided or taken back: nobody has to look at it any more. */
    public function settled(Workspace $workspace, string $tag): void
    {
        $this->unread($workspace, $tag)->update(['read_at' => now()]);
    }

    /** @return array{unread: int, latest: int} so an open tab knows whether to look */
    public function status(Workspace $workspace, int $userId): array
    {
        $mine = Notice::query()->where('workspace_id', $workspace->id)->where('user_id', $userId);

        return ['unread' => (clone $mine)->whereNull('read_at')->count(), 'latest' => (int) $mine->max('id')];
    }

    /** @return list<int> everyone in the workspace who may do one of these */
    public function holders(Workspace $workspace, string ...$permissions): array
    {
        return WorkspaceMember::query()->where('workspace_id', $workspace->id)->withAccess()->get()
            ->filter(fn (WorkspaceMember $member) => collect($permissions)->contains(fn (string $permission) => $member->allows($permission)))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** @param  Collection<int, Notice>  $notices */
    private function live(Workspace $workspace, Collection $notices): void
    {
        if ($notices->count() > self::LIVE_EACH) {
            $this->ably->publishWorkspace($workspace->id, 'notices.changed');

            return;
        }
        foreach ($notices as $notice) {
            $this->ably->publishNotice($workspace->id, $notice->user_id, $notice->present());
        }
    }

    private function unread(Workspace $workspace, string $tag)
    {
        return Notice::query()->where('workspace_id', $workspace->id)->where('tag', $tag)->whereNull('read_at');
    }

    private function quietly(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
