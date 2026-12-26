<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Query\Builder;

/**
 * How far each person has read a conversation, for the others in it. One place per person: whoever
 * saw a message saw the ones before it. Replies are not covered, because opening a conversation
 * does not open its threads.
 *
 * Someone who turned receipts off leaves no trace while they are off, and sees nobody else's.
 */
class ReadReceipts
{
    public function __construct(private AblyPublisher $ably) {}

    /** The person had this message on the screen, or the newest one when the app does not say which. */
    public function seen(Channel $channel, User $user, ?int $messageId = null): void
    {
        if (! $user->read_receipts) {
            return;
        }

        $newest = Message::query()
            ->where('channel_id', $channel->id)
            ->whereNull('parent_id')
            ->when($messageId, fn ($query) => $query->where('id', '<=', $messageId))
            ->max('id');

        if (! $newest) {
            return;
        }

        // Only ever forward: a second device may still be further up.
        $moved = $channel->members()->newPivotStatementForId($user->id)
            ->where(fn (Builder $place) => $place->whereNull('last_seen_message_id')->orWhere('last_seen_message_id', '<', $newest))
            ->update(['last_seen_message_id' => $newest]);

        if ($moved && $channel->type === Channel::DM) {
            $this->tell($channel, $user, (int) $newest);
        }
    }

    /**
     * What this person may know about the others. Null when they do not share their own.
     *
     * @return array{seen: list<array{user_id: int, message_id: int|null}>, hidden: list<int>}|null
     */
    public function for(Channel $channel, User $viewer): ?array
    {
        if (! $viewer->read_receipts) {
            return null;
        }

        [$sharing, $hidden] = $channel->members()
            ->whereKeyNot($viewer->id)
            ->orderBy('users.id')
            ->get(['users.id', 'users.read_receipts'])
            ->partition('read_receipts');

        return [
            'seen' => $sharing->map(fn (User $person) => [
                'user_id' => $person->id,
                'message_id' => $person->pivot->last_seen_message_id === null ? null : (int) $person->pivot->last_seen_message_id,
            ])->values()->all(),
            'hidden' => $hidden->pluck('id')->values()->all(),
        ];
    }

    /**
     * Live in a direct message only. In a channel everyone would hear about everyone for each
     * message, so there it comes with the next look at the conversation.
     */
    private function tell(Channel $channel, User $reader, int $messageId): void
    {
        $shared = ! $channel->members()->whereKeyNot($reader->id)->where('read_receipts', false)->exists();

        if ($shared) {
            defer(fn () => $this->ably->publishRead($channel->workspace_id, $channel->id, [
                'user_id' => $reader->id,
                'message_id' => $messageId,
            ]));
        }
    }
}
