<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\FindsMessages;
use App\Models\Message;
use App\Services\AuditLogger;
use App\Services\ChannelAccess;
use App\Services\Polls;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Http\Request;

/** Votes on a poll. The poll itself is posted as a message, see `MessageController::store`. */
class PollController extends ApiController
{
    use FindsMessages;

    public const KEY = 'regex:/^[A-Za-z0-9_-]{8,36}$/';

    /** Voting is open to everyone who reads the channel, like reacting. */
    public function vote(Request $request, string $workspace, Message $message, ChannelAccess $access, Polls $polls)
    {
        $this->guardMessage($request, $message, $access);
        $data = $request->validate([
            'options' => ['present', 'array', 'max:'.Polls::MAX_OPTIONS],
            'options.*' => ['string', 'distinct:strict', self::KEY],
        ]);

        return response()->json($polls->vote($message, $request->user(), $data['options']));
    }

    public function votes(Request $request, string $workspace, Message $message, ChannelAccess $access, Polls $polls)
    {
        $this->guardMessage($request, $message, $access);

        return response()->json(['votes' => (object) $polls->voters($message, $request->user())]);
    }

    public function addOption(Request $request, string $workspace, Message $message, ChannelAccess $access, Polls $polls)
    {
        $this->guardMessage($request, $message, $access);
        $data = $request->validate([
            'key' => ['required', 'string', self::KEY],
            'sealed' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json($polls->addOption($message, $request->user(), $data['key'], $data['sealed']), 201);
    }

    public function close(Request $request, string $workspace, Message $message, ChannelAccess $access, Polls $polls, AuditLogger $audit)
    {
        $this->guardMessage($request, $message, $access);
        $payload = $polls->close($message, $request->user(), $this->membership($request)->allows(Permissions::CHAT_MODERATE));

        if ($message->user_id !== $request->user()->id) {
            $audit->record('poll.closed_by_manager', $this->workspace($request), $request->user(), [
                'author_id' => $message->user_id,
                'message_ref' => OpaqueId::encode($message->id),
            ], $message, $request);
        }

        return response()->json($payload);
    }
}
