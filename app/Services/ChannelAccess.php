<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ChannelAccess
{
    public function find(Workspace $workspace, string $slug): Channel
    {
        return Channel::query()
            ->where('workspace_id', $workspace->id)
            ->where('slug', $slug)
            ->firstOrFail();
    }

    public function assertCanView(Channel $channel, User $user): void
    {
        if ($channel->isOpen()) {
            return;
        }

        $allowed = $channel->members()->where('user_id', $user->id)->exists();
        abort_unless($allowed, 403, 'That conversation is private.');
    }

    /**
     * Sending, editing, attaching a file and starting a huddle. A private channel
     * can keep these for chosen people; owners, admins and anyone who may
     * moderate chat always can. It does not check that the person is in the channel.
     */
    public function canPost(Channel $channel, User $user): bool
    {
        if (! $channel->limitsPosting()) {
            return true;
        }

        return $channel->members()->where('user_id', $user->id)->wherePivot('can_post', true)->exists()
            || (bool) WorkspaceMember::query()
                ->where('workspace_id', $channel->workspace_id)
                ->where('user_id', $user->id)
                ->first()
                ?->allows(Permissions::CHAT_MODERATE);
    }

    public function assertCanPost(Channel $channel, User $user): void
    {
        abort_unless($this->canPost($channel, $user), 403, 'Only chosen people can send messages in this channel.');
    }

    /**
     * @param  array<int, int>  $posterIds  People in the channel; ignored when everyone can send.
     */
    public function setPosting(Channel $channel, string $posting, array $posterIds): void
    {
        DB::transaction(function () use ($channel, $posting, $posterIds) {
            $channel->update(['posting' => $posting]);
            $channel->members()->newPivotStatement()
                ->where('channel_id', $channel->id)
                ->update(['can_post' => false]);

            if ($posting === Channel::POSTING_CHOSEN) {
                $channel->members()->newPivotStatement()
                    ->where('channel_id', $channel->id)
                    ->whereIn('user_id', $posterIds)
                    ->update(['can_post' => true]);
            }
        });
    }

    public function uniqueSlug(Workspace $workspace, string $name): string
    {
        $base = Str::slug($name);
        $base = $base !== '' ? $base : 'channel';
        $slug = $base;
        $suffix = 2;

        while (
            Channel::query()
                ->where('workspace_id', $workspace->id)
                ->where('slug', $slug)
                ->exists()
        ) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    public function addMember(Channel $channel, User $user): void
    {
        $channel->members()->syncWithoutDetaching([$user->id]);
    }
}
