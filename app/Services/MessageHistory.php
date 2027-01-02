<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Reads a conversation a piece at a time. Every piece is in the order the messages were sent.
 *
 * `has_more` says there is something older, `has_newer` something newer. `synced_at` is the
 * moment to hand back as `since` to hear what changed after this answer.
 */
class MessageHistory
{
    private const PAGE = 40;

    private const FORWARD_PAGE = 100;

    private const PERIOD_PAGE = 200;

    private const AROUND_OLDER = 20;

    private const AROUND_NEWER = 80;

    /** More changes than this and it is quicker to load the conversation again. */
    private const CHANGES = 200;

    /** A change being saved right now carries a slightly older time than the answer that missed it. */
    private const OVERLAP_SECONDS = 10;

    public function __construct(private MessagePresenter $presenter) {}

    /** The newest page, or the one before a message. */
    public function page(Builder $query, User $viewer, ?int $before = null): array
    {
        $synced = $this->now();
        $rows = $query
            ->when($before, fn (Builder $older) => $older->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit(self::PAGE + 1)
            ->get();

        return $this->answer($rows->take(self::PAGE)->reverse(), $viewer, $synced, older: $rows->count() > self::PAGE, newer: $before !== null);
    }

    public function after(Builder $query, User $viewer, int $after): array
    {
        $synced = $this->now();
        $rows = $query->where('id', '>', $after)->orderBy('id')->limit(self::FORWARD_PAGE + 1)->get();

        return $this->answer($rows->take(self::FORWARD_PAGE), $viewer, $synced, older: false, newer: $rows->count() > self::FORWARD_PAGE);
    }

    /**
     * The newest messages of a period, or with `before` the ones before those: from a moment or from a
     * message on, and until just before `to`. Without the deleted ones, which have nothing to read.
     */
    public function period(Builder $query, User $viewer, ?Carbon $from, ?Carbon $to, ?int $fromId = null, ?int $before = null): array
    {
        $synced = $this->now();
        $zone = config('app.timezone');
        $rows = $query
            ->whereNull('deleted_at')
            ->when($from, fn (Builder $later) => $later->where('created_at', '>=', $from->copy()->setTimezone($zone)))
            ->when($to, fn (Builder $earlier) => $earlier->where('created_at', '<', $to->copy()->setTimezone($zone)))
            ->when($fromId, fn (Builder $later) => $later->where('id', '>=', $fromId))
            ->when($before, fn (Builder $earlier) => $earlier->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit(self::PERIOD_PAGE + 1)
            ->get();

        return $this->answer($rows->take(self::PERIOD_PAGE)->reverse(), $viewer, $synced, older: $rows->count() > self::PERIOD_PAGE, newer: false);
    }

    /** A message with what was said around it. */
    public function around(Builder $query, User $viewer, int $id): array
    {
        $synced = $this->now();
        $older = (clone $query)->where('id', '<', $id)->orderByDesc('id')->limit(self::AROUND_OLDER + 1)->get();
        $newer = (clone $query)->where('id', '>=', $id)->orderBy('id')->limit(self::AROUND_NEWER + 2)->get();
        $rows = $older->take(self::AROUND_OLDER)->reverse()->concat($newer->take(self::AROUND_NEWER + 1));

        return [
            ...$this->answer($rows, $viewer, $synced, older: $older->count() > self::AROUND_OLDER, newer: $newer->count() > self::AROUND_NEWER + 1),
            'focus_id' => $id,
        ];
    }

    /**
     * New, edited and deleted messages, reactions and reply counts since a moment, replies included.
     * `reset` means there are too many to list: load the conversation again.
     */
    public function changes(Builder $query, User $viewer, Carbon $since): array
    {
        $synced = $this->now();
        $rows = $query
            ->where('updated_at', '>=', $since->copy()->setTimezone(config('app.timezone'))->subSeconds(self::OVERLAP_SECONDS))
            ->orderBy('id')
            ->limit(self::CHANGES + 1)
            ->get();
        $reset = $rows->count() > self::CHANGES;

        return [
            ...$this->answer($reset ? collect() : $rows, $viewer, $synced, older: false, newer: false),
            'reset' => $reset,
        ];
    }

    /** Where this person stopped reading, before this visit. Null when nothing is waiting or they never read here. */
    public function firstUnread(Channel $channel, Workspace $workspace, User $viewer): ?int
    {
        $read = $channel->members()->whereKey($viewer->id)->first()?->pivot->last_read_at;

        return $read ? Message::query()
            ->where('channel_id', $channel->id)
            ->whereNull('parent_id')
            ->whereNull('deleted_at')
            ->where(fn (Builder $others) => $others->where('user_id', '!=', $viewer->id)->orWhereNull('user_id'))
            ->where('created_at', '>', $read)
            ->retained($workspace)
            ->min('id') : null;
    }

    /** @param  Collection<int, Message>  $rows */
    private function answer(Collection $rows, User $viewer, string $synced, bool $older, bool $newer): array
    {
        return [
            'messages' => $rows->map(fn (Message $message) => $this->presenter->present($message, $viewer))->values(),
            'has_more' => $older,
            'has_newer' => $newer,
            'synced_at' => $synced,
        ];
    }

    /** Taken before the rows are read: what is saved while they are must count as later. */
    private function now(): string
    {
        return now()->toIso8601String();
    }
}
