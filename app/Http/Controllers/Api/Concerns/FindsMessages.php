<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Message;
use App\Services\ChannelAccess;
use Illuminate\Http\Request;

trait FindsMessages
{
    /** A message of this workspace, in a conversation the person can read, that has not aged out. */
    protected function guardMessage(Request $request, Message $message, ChannelAccess $access): void
    {
        $workspace = $this->workspace($request);
        $message->loadMissing('channel');
        abort_unless($message->channel && $message->channel->workspace_id === $workspace->id, 404);
        $access->assertCanView($message->channel, $request->user());

        if (! $workspace->retainsForever() && $message->created_at->lt(now()->subDays(config('smackchat.retention_days')))) {
            abort(404);
        }
    }
}
