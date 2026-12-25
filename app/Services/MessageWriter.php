<?php

namespace App\Services;

use App\Models\Attachment;
use App\Models\Channel;
use App\Models\Message;
use App\Models\User;
use App\Support\E2eSealer;
use App\Support\RichText;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class MessageWriter
{
    public function __construct(
        private MessageCipher $cipher,
        private MessagePresenter $presenter,
        private AblyPublisher $ably,
        private ChannelAccess $access,
        private ChatFiles $files,
    ) {}

    public function post(
        Channel $channel,
        User $author,
        array $document,
        ?int $parentId = null,
        ?string $systemType = null,
        bool $internal = false,
        array $attachmentIds = [],
    ): array {
        if (! $internal) {
            $this->access->assertCanView($channel, $author);
            $this->access->assertCanPost($channel, $author);
        }
        $document = RichText::document($document, ! empty($attachmentIds));
        $parent = $this->parent($channel, $parentId);

        $message = DB::transaction(function () use ($channel, $author, $document, $parent, $systemType, $attachmentIds) {
            $message = Message::query()->create([
                'channel_id' => $channel->id,
                'user_id' => $author->id,
                'parent_id' => $parent?->id,
                'ciphertext' => $this->cipher->encrypt($document),
                'cipher' => 'server',
                'system_type' => $systemType,
            ]);

            $this->attach($channel, $author, $message, $attachmentIds);

            if ($parent) {
                $parent->update([
                    'reply_count' => $parent->replies()->count(),
                    'last_reply_at' => $message->created_at,
                ]);
            }

            return $message;
        });

        $message->load(['user', 'reactions', 'attachments']);
        $payload = [
            'event' => 'message.created',
            'message' => $this->presenter->present($message, $author),
            'parent' => $parent ? [
                'id' => $parent->id,
                'reply_count' => $parent->fresh()->reply_count,
                'last_reply_at' => optional($parent->fresh()->last_reply_at)?->toIso8601String(),
            ] : null,
        ];

        $this->ably->publish($channel->workspace_id, $channel->id, $payload);

        $this->notify($channel, $author, $message, (string) ($payload['message']['excerpt'] ?? ''));

        return $payload;
    }

    public function postSealed(
        Channel $channel,
        User $author,
        string $sealed,
        ?int $parentId = null,
        array $attachmentIds = [],
        ?string $clientId = null,
    ): array {
        $this->access->assertCanView($channel, $author);
        E2eSealer::assertMessageBlob($sealed);

        // A resend from the phone's outbox: answer with the first copy, post nothing.
        if ($clientId !== null && ($existing = $this->sentBefore($channel, $author, $clientId))) {
            return $existing;
        }

        $this->access->assertCanPost($channel, $author);
        $parent = $this->parent($channel, $parentId);

        try {
            $message = DB::transaction(function () use ($channel, $author, $sealed, $parent, $attachmentIds, $clientId) {
                $message = Message::query()->create([
                    'channel_id' => $channel->id,
                    'user_id' => $author->id,
                    'client_id' => $clientId,
                    'parent_id' => $parent?->id,
                    'ciphertext' => $sealed,
                    'cipher' => 'e2e',
                ]);

                $this->attach($channel, $author, $message, $attachmentIds);

                if ($parent) {
                    $parent->update([
                        'reply_count' => $parent->replies()->count(),
                        'last_reply_at' => $message->created_at,
                    ]);
                }

                return $message;
            });
        } catch (QueryException $exception) {
            // Two copies raced; the other one won the unique index.
            if ($clientId === null || ! ($existing = $this->sentBefore($channel, $author, $clientId))) {
                throw $exception;
            }

            return $existing;
        }

        $message->load(['user', 'reactions', 'attachments']);
        $payload = [
            'event' => 'message.created',
            'message' => $this->presenter->present($message, $author),
            'parent' => $parent ? [
                'id' => $parent->id,
                'reply_count' => $parent->fresh()->reply_count,
                'last_reply_at' => optional($parent->fresh()->last_reply_at)?->toIso8601String(),
            ] : null,
        ];

        $this->ably->publish($channel->workspace_id, $channel->id, $payload);
        $this->notify($channel, $author, $message, '');

        return $payload;
    }

    public function edit(Message $message, User $editor, array $document): array
    {
        $this->guardAuthor($message, $editor);
        abort_if($message->system_type !== null, 422, 'System posts stay as they were written.');
        $document = RichText::document($document);

        $message->update([
            'ciphertext' => $this->cipher->encrypt($document),
            'cipher' => 'server',
            'edited_at' => now(),
        ]);

        $message->load(['user', 'reactions', 'attachments']);
        $payload = [
            'event' => 'message.updated',
            'message' => $this->presenter->present($message, $editor),
        ];
        $this->ably->publish($message->channel->workspace_id, $message->channel_id, $payload);

        return $payload;
    }

    public function editSealed(Message $message, User $editor, string $sealed): array
    {
        $this->guardAuthor($message, $editor);
        abort_if($message->system_type !== null, 422, 'System posts stay as they were written.');
        abort_unless($message->cipher === 'e2e', 422, 'That message cannot be edited.');
        $this->access->assertCanPost($message->channel, $editor);
        E2eSealer::assertMessageBlob($sealed);

        $message->update([
            'ciphertext' => $sealed,
            'edited_at' => now(),
        ]);

        $message->load(['user', 'reactions', 'attachments']);
        $payload = [
            'event' => 'message.updated',
            'message' => $this->presenter->present($message, $editor),
        ];
        $this->ably->publish($message->channel->workspace_id, $message->channel_id, $payload);

        return $payload;
    }

    public function delete(Message $message, User $actor, bool $asManager): array
    {
        $owns = $message->user_id === $actor->id;
        abort_unless($owns || $asManager, 403, 'Only the sender or an admin can delete this message.');
        abort_if($message->deleted_at !== null, 422, 'That message is already deleted.');

        $message->update([
            'ciphertext' => '',
            'deleted_at' => now(),
        ]);

        if ($message->parent_id) {
            $parent = $message->parent;
            $parent?->update([
                'reply_count' => $parent->replies()->whereNull('deleted_at')->count(),
            ]);
        }

        $message->load(['user', 'reactions', 'attachments']);
        $payload = [
            'event' => 'message.updated',
            'message' => $this->presenter->present($message, $actor),
        ];
        $this->ably->publish($message->channel->workspace_id, $message->channel_id, $payload);
        // After the response, so deleting a message never waits on file storage.
        defer(fn () => $this->files->deleteFrom($message));

        return $payload;
    }

    /** Tells open tabs that a message has one file fewer. */
    public function attachmentRemoved(Message $message, User $actor): array
    {
        $message->load(['user', 'reactions', 'attachments', 'channel']);
        $payload = [
            'event' => 'message.updated',
            'message' => $this->presenter->present($message, $actor),
        ];
        $this->ably->publish($message->channel->workspace_id, $message->channel_id, $payload);

        return $payload;
    }

    /**
     * The message this person already posted under that client id, presented
     * like a fresh post with `replayed: true`. Nothing is published or pushed again.
     */
    private function sentBefore(Channel $channel, User $author, string $clientId): ?array
    {
        $message = Message::query()
            ->where('user_id', $author->id)
            ->where('client_id', $clientId)
            ->first();

        if (! $message) {
            return null;
        }

        abort_if($message->channel_id !== $channel->id, 409, 'That client id was already used for a message in another conversation.');

        $message->load(['user', 'reactions', 'attachments']);
        $parent = $message->parent_id ? $message->parent()->first() : null;

        return [
            'event' => 'message.created',
            'message' => $this->presenter->present($message, $author),
            'parent' => $parent ? [
                'id' => $parent->id,
                'reply_count' => $parent->reply_count,
                'last_reply_at' => optional($parent->last_reply_at)?->toIso8601String(),
            ] : null,
            'replayed' => true,
        ];
    }

    private function attach(Channel $channel, User $author, Message $message, array $attachmentIds): void
    {
        if ($attachmentIds === []) {
            return;
        }

        $ids = collect($attachmentIds)->map(fn ($id) => (int) $id)->unique()->take(10)->values();
        $attached = Attachment::query()
            ->where('channel_id', $channel->id)
            ->where('user_id', $author->id)
            ->whereNull('message_id')
            ->whereIn('id', $ids)
            ->count();

        if ($attached !== $ids->count()) {
            throw ValidationException::withMessages([
                'attachment_ids' => 'One of those attachments is no longer available. Please upload it again.',
            ]);
        }

        Attachment::query()->whereIn('id', $ids)->update(['message_id' => $message->id]);
    }

    private function notify(Channel $channel, User $author, Message $message, string $excerpt): void
    {
        // Push fan-out can take seconds. Send it after the response so posting a
        // message never waits on a phone's push service.
        defer(function () use ($channel, $author, $message, $excerpt): void {
            try {
                app(WebPushNotifier::class)->notify($channel, $author, $message, $excerpt);
            } catch (Throwable $exception) {
                report($exception);
            }

            try {
                app(NativePushNotifier::class)->notify($channel, $author, $message, $excerpt);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private function parent(Channel $channel, ?int $parentId): ?Message
    {
        if ($parentId === null) {
            return null;
        }

        $parent = Message::query()
            ->where('channel_id', $channel->id)
            ->whereKey($parentId)
            ->first();

        if (! $parent || $parent->parent_id !== null || $parent->deleted_at !== null) {
            throw ValidationException::withMessages([
                'parent_id' => 'Reply to the original message in the thread.',
            ]);
        }

        if (! $channel->workspace->retainsForever() && $parent->created_at->lt(now()->subDays(config('smackchat.retention_days')))) {
            throw ValidationException::withMessages([
                'parent_id' => 'That thread has aged out of the 90-day history.',
            ]);
        }

        return $parent;
    }

    private function guardAuthor(Message $message, User $editor): void
    {
        abort_if($message->deleted_at !== null, 422, 'That message was deleted.');
        abort_unless($message->user_id === $editor->id, 403, 'You can only edit your own messages.');
    }
}
