<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\Message;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollVote;
use App\Models\User;
use App\Support\E2eSealer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Polls in channels. The question and the options are sealed in the message; an option is known
 * here by a random key only. The server counts, and decides who may see the count.
 */
class Polls
{
    /** With what people add later. A new poll has 12 at most. */
    public const MAX_OPTIONS = 20;

    public function __construct(
        private AblyPublisher $ably,
        private ChannelAccess $access,
    ) {}

    /** What has to hold before the message of a new poll is saved. */
    public function assertCanStart(Channel $channel, ?int $parentId, array $settings): void
    {
        abort_unless(in_array($channel->type, [Channel::PUBLIC, Channel::PRIVATE], true), 422, 'Polls are for channels.');
        abort_if($parentId !== null, 422, 'A poll goes in the channel, not in a thread.');

        if (! empty($settings['closes_at']) && Carbon::parse($settings['closes_at'])->isPast()) {
            throw ValidationException::withMessages(['poll.closes_at' => 'The time this poll should close has passed.']);
        }
    }

    /** Inside the transaction that saves the message. */
    public function create(Message $message, array $settings): void
    {
        $poll = Poll::query()->create([
            'message_id' => $message->id,
            'max_choices' => $settings['max_choices'] ?? 1,
            'anonymous' => $settings['anonymous'] ?? false,
            'results' => $settings['results'] ?? Poll::RESULTS_ALWAYS,
            'allow_add' => $settings['allow_add'] ?? false,
            'closes_at' => empty($settings['closes_at'])
                ? null
                : Carbon::parse($settings['closes_at'])->setTimezone(config('app.timezone')),
        ]);
        $poll->options()->createMany(array_map(fn (string $key) => ['key' => $key], $settings['options']));
    }

    /**
     * Everything this person votes for, not one more vote: sending it twice changes nothing.
     *
     * @param  array<int, string>  $keys
     */
    public function vote(Message $message, User $voter, array $keys): array
    {
        $this->change($message, function (Poll $poll) use ($voter, $keys) {
            $chosen = $poll->options()->whereIn('key', $keys)->pluck('id');
            $most = $poll->max_choices;

            if ($chosen->count() !== count($keys)) {
                throw ValidationException::withMessages(['options' => 'That option is not in this poll.']);
            }
            if ($most > 0 && $chosen->count() > $most) {
                throw ValidationException::withMessages(['options' => $most === 1 ? 'Choose one option.' : "Choose up to {$most} options."]);
            }

            $before = $poll->votes()->where('user_id', $voter->id)->pluck('poll_option_id');
            $poll->votes()->where('user_id', $voter->id)->whereNotIn('poll_option_id', $chosen)->delete();
            foreach ($chosen->diff($before) as $optionId) {
                $poll->votes()->create(['poll_option_id' => $optionId, 'user_id' => $voter->id]);
            }
        });

        return $this->tell($message, $voter);
    }

    public function addOption(Message $message, User $author, string $key, string $sealed): array
    {
        $this->access->assertCanPost($message->channel, $author);
        E2eSealer::assertMessageBlob($sealed);

        $this->change($message, function (Poll $poll) use ($author, $key, $sealed) {
            abort_unless($poll->allow_add, 403, 'Options cannot be added to this poll.');
            $options = $poll->options()->get();
            // The same request a second time.
            if ($options->contains(fn (PollOption $option) => $option->key === $key && $option->user_id === $author->id)) {
                return;
            }
            abort_if($options->contains('key', $key), 409, 'That option is already there.');
            abort_if($options->count() >= self::MAX_OPTIONS, 422, 'A poll has '.self::MAX_OPTIONS.' options at most.');
            $poll->options()->create(['key' => $key, 'sealed' => $sealed, 'user_id' => $author->id]);
        });

        return $this->tell($message, $author);
    }

    public function close(Message $message, User $actor, bool $asManager): array
    {
        abort_unless($message->user_id === $actor->id || $asManager, 403, 'Only the person who asked or an admin can close this poll.');
        $this->change($message, fn (Poll $poll) => $poll->update(['closed_at' => now()]));

        return $this->tell($message, $actor);
    }

    /** Closes what has reached its time and shows everyone the result. */
    public function closeDue(): int
    {
        $closed = 0;

        Poll::query()
            ->whereNull('closed_at')
            ->where('closes_at', '<=', now())
            ->whereHas('message.channel')
            ->with('message.channel')
            ->eachById(function (Poll $poll) use (&$closed) {
                // Someone may have closed it by hand meanwhile.
                if (! Poll::query()->whereKey($poll->id)->whereNull('closed_at')->update(['closed_at' => $poll->closes_at])) {
                    return;
                }
                $poll->message->touch();
                $this->tell($poll->message, $poll->message->user ?? new User);
                $closed++;
            });

        return $closed;
    }

    /**
     * Who voted for what, by option key. Never for an anonymous poll, whoever asks.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function voters(Message $message, User $viewer): array
    {
        $poll = $this->of($message);
        abort_if($poll->anonymous, 403, 'This poll is anonymous.');
        abort_unless($this->showsResults($poll, $viewer), 403, 'The results are not open yet.');
        $votes = $poll->votes()->with('user')->orderBy('id')->get()->groupBy('poll_option_id');

        return $poll->options->mapWithKeys(fn (PollOption $option) => [
            $option->key => $votes->get($option->id, collect())->map(fn (PollVote $vote) => [
                'id' => $vote->user->id,
                'name' => $vote->user->name,
                'avatar_color' => $vote->user->avatar_color,
                'avatar_url' => $vote->user->avatarUrl(),
            ])->values()->all(),
        ])->all();
    }

    public function present(Poll $poll, User $viewer): array
    {
        $shown = $this->showsResults($poll, $viewer);
        $votes = $poll->votes->groupBy('poll_option_id');

        return [
            'max_choices' => $poll->max_choices,
            'anonymous' => $poll->anonymous,
            'results' => $poll->results,
            'allow_add' => $poll->allow_add,
            'closes_at' => $poll->closes_at?->toIso8601String(),
            'closed' => $poll->isClosed(),
            // False: the options have no `votes`, because this person may not see them yet.
            'results_shown' => $shown,
            'voters' => $poll->votes->unique('user_id')->count(),
            'options' => $poll->options->map(fn (PollOption $option) => [
                'key' => $option->key,
                'sealed' => $option->sealed,
                'added_by' => $poll->anonymous ? null : $option->user_id,
                'votes' => $shown ? $votes->get($option->id, collect())->count() : null,
                'mine' => $votes->get($option->id, collect())->contains('user_id', $viewer->id),
            ])->values()->all(),
        ];
    }

    /**
     * The same for a broadcast, which everyone in the channel hears: without the choice of whoever
     * it was written for, and without a count that some of them may not see yet.
     */
    public static function forEveryone(array $poll): array
    {
        $shown = $poll['closed'] || $poll['results'] === Poll::RESULTS_ALWAYS;

        return [
            ...$poll,
            'results_shown' => $shown,
            'options' => array_map(fn (array $option) => [
                ...$option,
                'mine' => null,
                'votes' => $shown ? $option['votes'] : null,
            ], $poll['options']),
        ];
    }

    private function showsResults(Poll $poll, User $viewer): bool
    {
        return $poll->isClosed()
            || $poll->results === Poll::RESULTS_ALWAYS
            || ($poll->results === Poll::RESULTS_VOTED && $poll->votes->contains('user_id', $viewer->id));
    }

    private function of(Message $message): Poll
    {
        abort_if($message->deleted_at !== null, 422, 'This poll was deleted.');

        return $message->poll ?? abort(404);
    }

    /** One change at a time, or two quick votes could both be the only one. */
    private function change(Message $message, callable $work): void
    {
        $id = $this->of($message)->id;

        DB::transaction(function () use ($id, $message, $work) {
            $poll = Poll::query()->lockForUpdate()->findOrFail($id);
            abort_if($poll->isClosed(), 422, 'This poll is closed.');
            $work($poll);
            // For chats that catch up with `since`: a vote changes the message it is on.
            $message->touch();
        });
    }

    /** Says nothing about who it was: an anonymous poll must not tell, not even on the wire. */
    private function tell(Message $message, User $viewer): array
    {
        $message->load([...Message::PRESENTED, 'channel']);
        $payload = [
            'event' => 'poll.changed',
            'message' => app(MessagePresenter::class)->present($message, $viewer),
        ];
        $this->ably->publish($message->channel->workspace_id, $message->channel_id, $payload);

        return $payload;
    }
}
