<?php

namespace App\Services\Feed;

use App\Models\FeedPost;
use App\Models\FeedSetting;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\Permissions;

/** Whether a company has a feed, what someone may do on it, and how much of it is new to them. */
class Feed
{
    /** The menu says "99+" long before this. */
    private const COUNTED = 100;

    /**
     * For the menu, and for what the page may offer. It comes with the people of the workspace, which
     * every tab asks for, so it is one small question while the feed is on and none while it is off.
     *
     * @return array{enabled: bool, can_post: bool, comments: bool, reactions: bool, max_files: int, unseen: int}
     */
    public function status(Workspace $workspace, WorkspaceMember $member): array
    {
        $settings = FeedSetting::for($workspace);

        return [
            'enabled' => $settings->enabled,
            'can_post' => $settings->enabled && $this->canPost($settings, $member),
            'comments' => $settings->comments,
            'reactions' => $settings->reactions,
            'max_files' => $settings->max_files,
            'unseen' => $settings->enabled ? $this->unseen($workspace, $member) : 0,
        ];
    }

    public function canPost(FeedSetting $settings, WorkspaceMember $member): bool
    {
        return $settings->posting === FeedSetting::EVERYONE || $member->allows(Permissions::FEED_POST);
    }

    /** Posts of others that came after the newest one this person had on the screen, or after they joined. */
    public function unseen(Workspace $workspace, WorkspaceMember $member): int
    {
        return FeedPost::query()
            ->where('workspace_id', $workspace->id)
            ->shown()
            ->when(
                $member->feed_seen_post_id,
                fn ($posts, $seen) => $posts->where('id', '>', $seen),
                fn ($posts) => $posts->where('created_at', '>=', $member->created_at ?? now()),
            )
            ->where(fn ($posts) => $posts->whereNull('user_id')->orWhere('user_id', '!=', $member->user_id))
            ->limit(self::COUNTED)
            ->pluck('id')
            ->count();
    }

    /** It only goes up: an older tab must not bring back what was seen. */
    public function seen(WorkspaceMember $member, int $postId): void
    {
        WorkspaceMember::query()
            ->whereKey($member->id)
            ->where(fn ($marker) => $marker->whereNull('feed_seen_post_id')->orWhere('feed_seen_post_id', '<', $postId))
            ->update(['feed_seen_post_id' => $postId]);
    }
}
