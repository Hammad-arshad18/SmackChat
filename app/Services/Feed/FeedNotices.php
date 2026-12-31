<?php

namespace App\Services\Feed;

use App\Models\FeedComment;
use App\Models\FeedPost;
use App\Models\Notice;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\Notices;
use App\Support\PushPayloads;
use Illuminate\Support\Facades\Cache;

/**
 * Tells open tabs that the feed changed, and the few people a post or a comment is for.
 * Nobody is told of a new post as such: in a large company that would be a push to everyone.
 */
class FeedNotices
{
    /** Open pages wait longer than this before they look (`refreshDelay`), so what is not said twice is not missed. */
    private const QUIET_SECONDS = 1;

    public function __construct(private AblyPublisher $ably, private Notices $notices) {}

    /** Something on a post changed. Every member hears it, so it carries nothing, and only an open feed looks. */
    public function changed(Workspace|int $workspace): void
    {
        $this->announce($workspace, 'feed.changed');
    }

    /** A new post: the count in the menu goes up. */
    public function posted(Workspace $workspace): void
    {
        $this->announce($workspace, 'feed.posted');
    }

    /** Turned on or off, or set up differently: it comes with the people of the workspace. */
    public function settingsChanged(Workspace $workspace): void
    {
        $this->ably->announce($workspace->id, 'member.changed');
    }

    /** @param  iterable<int>  $people */
    public function mentionedInPost(Workspace $workspace, FeedPost $post, iterable $people, User $by): void
    {
        $this->notices->send($workspace, $people, PushPayloads::feed($workspace, 'mentioned', $post->ref(), self::tag('m', $post->id), $by->name), $by->id);
    }

    /** The author hears of a comment, and whoever is named in it hears that instead. */
    public function commented(Workspace $workspace, FeedPost $post, FeedComment $comment, User $by): void
    {
        $named = collect($comment->mentions)->pluck('id')->all();
        $this->notices->send($workspace, $named, PushPayloads::feed($workspace, 'mentioned-comment', $post->ref(), self::tag('cm', $comment->id), $by->name), $by->id);

        if ($post->user_id && ! in_array($post->user_id, $named, true)) {
            $this->notices->send($workspace, [$post->user_id], PushPayloads::feed($workspace, 'commented', $post->ref(), self::tag('c', $post->id), $by->name), $by->id);
        }
    }

    /** Once, until they have looked: twenty reactions are not twenty pushes. */
    public function reacted(Workspace $workspace, FeedPost $post, User $by): void
    {
        $tag = self::tag('r', $post->id);

        if (! $post->user_id || $post->user_id === $by->id) {
            return;
        }

        $waiting = Notice::query()->where('workspace_id', $workspace->id)->where('user_id', $post->user_id)->where('tag', $tag)->whereNull('read_at')->exists();

        if (! $waiting) {
            $this->notices->send($workspace, [$post->user_id], PushPayloads::feed($workspace, 'reacted', $post->ref(), $tag, $by->name), $by->id);
        }
    }

    public function nobodyReacts(Workspace $workspace, int $postId): void
    {
        $this->notices->settled($workspace, self::tag('r', $postId));
    }

    public function nobodyComments(Workspace $workspace, int $postId): void
    {
        $this->notices->settled($workspace, self::tag('c', $postId));
    }

    /** @param  int|null  $emptiedPostId  the post, when this was the last comment on it */
    public function commentGone(Workspace $workspace, int $commentId, ?int $emptiedPostId = null): void
    {
        $this->notices->settled($workspace, self::tag('cm', $commentId));

        if ($emptiedPostId) {
            $this->nobodyComments($workspace, $emptiedPostId);
        }
    }

    /**
     * The post is gone: nobody has to look at it any more.
     *
     * @param  iterable<int>  $commentIds
     */
    public function postGone(Workspace $workspace, int $postId, iterable $commentIds): void
    {
        foreach (['m', 'c', 'r'] as $kind) {
            $this->notices->settled($workspace, self::tag($kind, $postId));
        }

        foreach ($commentIds as $id) {
            $this->commentGone($workspace, $id);
        }
    }

    private static function tag(string $kind, int $id): string
    {
        return PushPayloads::feedTag($kind.'-'.$id);
    }

    /** A burst of reactions is one event, not one for each. */
    private function announce(Workspace|int $workspace, string $event): void
    {
        $id = $workspace instanceof Workspace ? $workspace->id : $workspace;

        if (Cache::add('feed-event:'.$id.':'.$event, true, self::QUIET_SECONDS)) {
            $this->ably->announce($id, $event);
        }
    }
}
