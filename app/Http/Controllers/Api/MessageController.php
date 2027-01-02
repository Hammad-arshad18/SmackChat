<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\FindsMessages;
use App\Models\Channel;
use App\Models\Message;
use App\Models\Poll;
use App\Services\AblyPublisher;
use App\Services\AuditLogger;
use App\Services\ChannelAccess;
use App\Services\MessageCipher;
use App\Services\MessageHistory;
use App\Services\MessagePresenter;
use App\Services\MessageWriter;
use App\Services\ReadReceipts;
use App\Support\OpaqueId;
use App\Support\Permissions;
use App\Support\ReactionEmoji;
use App\Support\RichText;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class MessageController extends ApiController
{
    use FindsMessages;

    /**
     * A piece of a conversation, or of one thread with `parent_id`. `peek` leaves it unread:
     * a client that knows what is really on the screen marks it read itself.
     */
    public function index(Request $request, string $workspace, string $channel, ChannelAccess $access, MessageHistory $history, ReadReceipts $receipts)
    {
        $workspaceModel = $this->workspace($request);
        $user = $request->user();
        $model = $access->find($workspaceModel, $channel);
        $access->assertCanView($model, $user);
        $access->addMember($model, $user);

        $data = $request->validate([
            'parent_id' => ['nullable', 'integer'],
            'before' => ['nullable', 'integer'],
            'after' => ['nullable', 'integer'],
            'focus' => ['nullable', 'string', 'max:80'],
            'since' => ['nullable', 'date'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'from_id' => ['nullable', 'integer'],
            'peek' => ['sometimes', 'boolean'],
        ]);

        $messages = Message::query()
            ->with(Message::PRESENTED)
            ->where('channel_id', $model->id)
            ->retained($workspaceModel);

        if (! empty($data['since'])) {
            return response()->json([
                ...$history->changes($messages, $user, Carbon::parse($data['since'])),
                'receipts' => $receipts->for($model, $user),
            ]);
        }

        $parentId = empty($data['parent_id'])
            ? null
            : (clone $messages)->whereNull('parent_id')->findOrFail($data['parent_id'])->id;
        $query = (clone $messages)->where('parent_id', $parentId);

        // A period to read, for a summary. It marks nothing as read.
        if (array_filter([$data['from'] ?? null, $data['to'] ?? null, $data['from_id'] ?? null])) {
            return response()->json($history->period(
                $query,
                $user,
                empty($data['from']) ? null : Carbon::parse($data['from']),
                empty($data['to']) ? null : Carbon::parse($data['to']),
                empty($data['from_id']) ? null : (int) $data['from_id'],
                empty($data['before']) ? null : (int) $data['before'],
            ));
        }

        if (! empty($data['after'])) {
            return response()->json($history->after($query, $user, (int) $data['after']));
        }

        if (! empty($data['before'])) {
            return response()->json($history->page($query, $user, (int) $data['before']));
        }

        $focusId = OpaqueId::decode($data['focus'] ?? null);
        $target = $focusId ? (clone $messages)->find($focusId) : null;
        // In the conversation a reply stands for its thread. In a thread only its own replies can be found.
        $anchorId = $parentId ? ($target?->parent_id === $parentId ? $target->id : null) : ($target?->parent_id ?? $target?->id);
        $answer = $anchorId ? $history->around($query, $user, $anchorId) : $history->page($query, $user);

        if (! $parentId) {
            $unread = $history->firstUnread($model, $workspaceModel, $user);
            $answer['first_unread_id'] = $unread;
            $answer['first_unread_ref'] = $unread ? OpaqueId::encode($unread) : null;
            $answer['receipts'] = $receipts->for($model, $user);

            if (! ($data['peek'] ?? false)) {
                $model->members()->updateExistingPivot($user->id, ['last_read_at' => now()]);
                if ($last = $answer['messages']->last()) {
                    $receipts->seen($model, $user, $last['id']);
                }
            }
        }

        return response()->json($answer);
    }

    public function search(Request $request, ChannelAccess $access, MessageCipher $cipher, MessagePresenter $presenter)
    {
        $workspace = $this->workspace($request);
        $user = $request->user();
        $data = $request->validate([
            'channel' => ['nullable', 'string', 'max:120'],
        ]);

        $channels = Channel::query()
            ->with('members:id,name,avatar_color')
            ->where('workspace_id', $workspace->id)
            ->where(function ($query) use ($user) {
                $query->where('type', Channel::PUBLIC)
                    ->orWhereHas('members', fn ($members) => $members->where('user_id', $user->id));
            })
            ->when($data['channel'] ?? null, fn ($query, $slug) => $query->where('slug', $slug))
            ->get()
            ->keyBy('id');

        if ($channels->isEmpty()) {
            return response()->json(['results' => []]);
        }

        if (! empty($data['channel'])) {
            $access->assertCanView($channels->first(), $user);
        }

        $rows = Message::query()
            ->with(Message::PRESENTED)
            ->whereIn('channel_id', $channels->keys())
            ->whereNull('deleted_at')
            ->retained($workspace)
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        $results = [];

        foreach ($rows as $message) {
            $channel = $channels->get($message->channel_id);
            $snippet = null;

            if ($message->cipher !== 'e2e') {
                $document = $cipher->decrypt($message->ciphertext);
                $text = $document ? trim(RichText::plain($document)) : '';

                if ($text === '') {
                    continue;
                }

                $snippet = mb_strimwidth(preg_replace('/\s+/', ' ', $text) ?? '', 0, 150, '…');
            }

            $others = $channel->members->where('id', '!=', $user->id)->values();

            $results[] = [
                'message' => $presenter->present($message, $user),
                'channel' => [
                    'id' => $channel->id,
                    'slug' => $channel->slug,
                    'type' => $channel->type,
                    'label' => $channel->type === Channel::DM
                        ? ($others->first()?->name ?? 'Direct message')
                        : $channel->name,
                ],
                'snippet' => $snippet,
            ];

            if (count($results) >= 200) {
                break;
            }
        }

        return response()->json(['results' => $results]);
    }

    public function store(Request $request, string $workspace, string $channel, ChannelAccess $access, MessageWriter $writer)
    {
        $model = $access->find($this->workspace($request), $channel);
        $data = $request->validate([
            'sealed' => ['required', 'string', 'max:64000'],
            'parent_id' => ['nullable', 'integer'],
            'attachment_ids' => ['nullable', 'array', 'max:10'],
            'attachment_ids.*' => ['integer'],
            // Made by the phone's offline outbox so a resend finds the first copy.
            'client_id' => ['nullable', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'sender_id' => ['nullable', 'integer'],
            // A poll. Its question and options are in `sealed`; `options` are the random keys they have there.
            'poll' => ['nullable', 'array'],
            'poll.options' => ['required_with:poll', 'array', 'min:2', 'max:12'],
            'poll.options.*' => ['string', 'distinct:strict', PollController::KEY],
            'poll.max_choices' => ['sometimes', 'integer', 'between:0,12'],
            'poll.anonymous' => ['sometimes', 'boolean'],
            'poll.results' => ['sometimes', Rule::in([Poll::RESULTS_ALWAYS, Poll::RESULTS_VOTED, Poll::RESULTS_CLOSED])],
            'poll.allow_add' => ['sometimes', 'boolean'],
            'poll.closes_at' => ['nullable', 'date', 'before:+1 year'],
        ]);
        // A tab can hold a message of someone whose session was replaced by another person's.
        abort_if(isset($data['sender_id']) && (int) $data['sender_id'] !== $request->user()->id, 401, 'Someone else is signed in now.');

        $payload = $writer->postSealed(
            $model,
            $request->user(),
            $data['sealed'],
            $data['parent_id'] ?? null,
            $data['attachment_ids'] ?? [],
            $data['client_id'] ?? null,
            $data['poll'] ?? null,
        );

        return response()->json($payload, ($payload['replayed'] ?? false) ? 200 : 201);
    }

    public function update(Request $request, string $workspace, Message $message, ChannelAccess $access, MessageWriter $writer)
    {
        $this->guardMessage($request, $message, $access);
        $data = $request->validate(['sealed' => ['required', 'string', 'max:64000']]);

        return response()->json($writer->editSealed($message, $request->user(), $data['sealed']));
    }

    public function destroy(Request $request, string $workspace, Message $message, ChannelAccess $access, MessageWriter $writer, AuditLogger $audit)
    {
        $this->guardMessage($request, $message, $access);
        $authorId = $message->user_id;
        $payload = $writer->delete(
            $message,
            $request->user(),
            $this->membership($request)->allows(Permissions::CHAT_MODERATE)
        );

        if ($authorId !== $request->user()->id) {
            $audit->record('message.deleted_by_manager', $this->workspace($request), $request->user(), [
                'author_id' => $authorId,
                'message_ref' => OpaqueId::encode($message->id),
            ], $message, $request);
        }

        return response()->json($payload);
    }

    public function react(Request $request, string $workspace, Message $message, ChannelAccess $access, AblyPublisher $ably)
    {
        $this->guardMessage($request, $message, $access);
        abort_if($message->deleted_at !== null, 422, 'Deleted messages cannot take reactions.');

        $data = $request->validate([
            'emoji' => ReactionEmoji::rules(),
            // Without `on` this toggles. With it, the reaction ends up on or off,
            // so the offline outbox can send it again without flipping it back.
            'on' => ['sometimes', 'boolean'],
        ]);

        $existing = $message->reactions()
            ->where('user_id', $request->user()->id)
            ->where('emoji', $data['emoji'])
            ->first();
        $want = array_key_exists('on', $data) ? (bool) $data['on'] : ! $existing;

        if ($existing && ! $want) {
            $existing->delete();
        } elseif (! $existing && $want) {
            try {
                $message->reactions()->create([
                    'user_id' => $request->user()->id,
                    'emoji' => $data['emoji'],
                ]);
            } catch (QueryException $exception) {
                // A second copy of the same request got there first; the reaction is on either way.
                if (! array_key_exists('on', $data)) {
                    throw $exception;
                }
            }
        }

        // For chats that catch up with `since`: a reaction changes the message it is on.
        $message->touch();
        $message->load([...Message::PRESENTED, 'channel']);
        $presenter = app(MessagePresenter::class);
        $payload = [
            'event' => 'message.reacted',
            'actor_id' => $request->user()->id,
            'message' => $presenter->present($message, $request->user()),
        ];
        $ably->publish($message->channel->workspace_id, $message->channel_id, $payload);

        return response()->json($payload);
    }
}
