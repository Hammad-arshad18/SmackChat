<?php

namespace App\Services\Feed;

use App\Models\FeedComment;
use App\Models\FeedFile;
use App\Models\FeedPost;
use App\Models\FeedReaction;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\Permissions;
use Illuminate\Support\Collection;

/** The feed as one person sees it. Everything a page of posts needs is asked for once, not once a post. */
class FeedPresenter
{
    /** A card shows this many pictures; the rest is behind "+3". Only these get a link with the page. */
    private const PICTURES_SHOWN = 4;

    /** Who reacted, for the hint on a reaction. */
    private const NAMED = 20;

    public function __construct(private FeedFiles $files) {}

    /**
     * @param  Collection<int, FeedPost>  $posts
     * @return list<array<string, mixed>>
     */
    public function posts(Workspace $workspace, WorkspaceMember $viewer, Collection $posts): array
    {
        $ids = $posts->pluck('id')->all();
        $files = FeedFile::query()->whereIn('feed_post_id', $ids)->orderBy('position')->orderBy('id')->get()->groupBy('feed_post_id');
        $reactions = FeedReaction::query()->whereIn('feed_post_id', $ids)->orderBy('id')->get(['feed_post_id', 'user_id', 'emoji'])->groupBy('feed_post_id');
        $people = $this->people($workspace, $posts->pluck('user_id'));
        $moderates = $viewer->allows(Permissions::FEED_MODERATE);

        return $posts->map(function (FeedPost $post) use ($viewer, $files, $reactions, $people, $moderates) {
            $own = $post->user_id === (int) $viewer->user_id;

            return [
                'id' => $post->id,
                'ref' => $post->ref(),
                'author' => $this->author($people->get($post->user_id), $post->author_name),
                // What the editor made, to show as it was written, and the same as words alone.
                'document' => $post->document(),
                'text' => $post->text(),
                'mentions' => $post->mentions ?? [],
                'pinned_at' => $post->pinned_at?->toIso8601String(),
                'created_at' => $post->created_at?->toIso8601String(),
                'edited_at' => $post->edited_at?->toIso8601String(),
                // Only its author gets a post that waits. `late`: its time went by and it was not posted.
                'scheduled_for' => $post->publish_at?->toIso8601String(),
                'late' => $post->missed(),
                'files' => $this->filesOf($files->get($post->id) ?? collect()),
                'reactions' => $this->reactions($reactions->get($post->id) ?? collect(), (int) $viewer->user_id),
                'comments_count' => $post->comments_count,
                'can' => ['edit' => $own, 'delete' => $own || $moderates, 'pin' => $moderates],
            ];
        })->values()->all();
    }

    /** @return array<string, mixed> */
    public function post(Workspace $workspace, WorkspaceMember $viewer, FeedPost $post): array
    {
        return $this->posts($workspace, $viewer, collect([$post]))[0];
    }

    /**
     * @param  Collection<int, FeedFile>  $files
     * @return list<array<string, mixed>>
     */
    private function filesOf(Collection $files): array
    {
        $pictures = 0;
        $shown = [];

        foreach ($files as $file) {
            $shown[] = $this->file($file, $file->isImage() && $pictures++ < self::PICTURES_SHOWN);
        }

        return $shown;
    }

    /**
     * @param  bool  $linked  with a link to its small copy, when the app can load that from the bucket itself
     * @return array<string, mixed>
     */
    public function file(FeedFile $file, bool $linked = false): array
    {
        return [
            'ref' => $file->ref(),
            'name' => $file->original_name,
            'extension' => $file->extension,
            'kind' => $file->isImage() ? 'image' : 'file',
            'size' => $file->size,
            'width' => $file->width,
            'height' => $file->height,
            // In a bucket the app can reach: ask `…/files/{ref}/link` instead of loading it through this server.
            // `sealed` is the same for an app that opens encrypted files: it asks with `?sealed=1`.
            ...$this->files->reachable($file),
            // Only an app that reads `sealed` uses this for an encrypted file, so its key can come with it.
            'thumb' => $linked ? $this->files->link($file, small: true, opens: true) : null,
        ];
    }

    /**
     * @param  Collection<int, FeedComment>  $comments
     * @return list<array<string, mixed>>
     */
    public function comments(Workspace $workspace, WorkspaceMember $viewer, Collection $comments): array
    {
        $people = $this->people($workspace, $comments->pluck('user_id'));
        $moderates = $viewer->allows(Permissions::FEED_MODERATE);

        return $comments->map(fn (FeedComment $comment) => [
            'id' => $comment->id,
            'ref' => $comment->ref(),
            'author' => $this->author($people->get($comment->user_id), $comment->author_name),
            'text' => $comment->body,
            'mentions' => $comment->mentions ?? [],
            'created_at' => $comment->created_at?->toIso8601String(),
            'can' => ['delete' => $comment->user_id === (int) $viewer->user_id || $moderates],
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    public function comment(Workspace $workspace, WorkspaceMember $viewer, FeedComment $comment): array
    {
        return $this->comments($workspace, $viewer, collect([$comment]))[0];
    }

    /**
     * @param  Collection<int, FeedReaction>  $reactions
     * @return list<array{emoji: string, count: int, mine: bool, user_ids: list<int>}>
     */
    private function reactions(Collection $reactions, int $viewerId): array
    {
        return $reactions->groupBy('emoji')->map(fn (Collection $same, string $emoji) => [
            'emoji' => $emoji,
            'count' => $same->count(),
            'mine' => $same->contains('user_id', $viewerId),
            'user_ids' => $same->take(self::NAMED)->pluck('user_id')->all(),
        ])->values()->all();
    }

    /**
     * Whoever left has the name they posted under, and no photo: their account is not this company's to show.
     *
     * @return array{id: int|null, name: string, avatar_url: string|null, avatar_color: string|null}
     */
    private function author(?User $person, string $name): array
    {
        return [
            'id' => $person?->id,
            'name' => $person?->name ?? ($name !== '' ? $name : 'Former member'),
            'avatar_url' => $person?->avatarUrl(),
            'avatar_color' => $person?->avatar_color,
        ];
    }

    /**
     * @param  Collection<int, int|null>  $ids
     * @return Collection<int, User>
     */
    private function people(Workspace $workspace, Collection $ids): Collection
    {
        $ids = $ids->filter()->unique()->values();

        return $ids->isEmpty() ? collect() : $workspace->members()->whereIn('users.id', $ids)->get()->keyBy('id');
    }
}
