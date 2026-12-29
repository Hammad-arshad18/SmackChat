<?php

namespace App\Services\Feed;

use App\Models\FeedComment;
use App\Models\FeedFile;
use App\Models\FeedPost;
use App\Models\FeedReaction;
use App\Models\FeedUpload;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Services\FileStore;
use App\Support\FeedDocument;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Posting on the feed, and what people do with a post. Whatever changes a post changes its
 * `updated_at`: open pages ask for what changed since they last looked.
 */
class FeedPosts
{
    public function __construct(private FeedFiles $files, private FeedNotices $notices, private AuditLogger $audit, private FileStore $store) {}

    /**
     * A post is what someone wrote, the files they uploaded before, or both. Sent twice, it is made once.
     *
     * @param  array<string, mixed>|null  $document  as the editor made it
     * @param  list<int>  $fileIds  in the order they are shown
     * @return array{FeedPost, bool} the post, and whether it was there already
     */
    public function create(Workspace $workspace, User $by, ?array $document, array $fileIds, ?string $clientId): array
    {
        if ($clientId && $known = $this->sentBefore($workspace, $by, $clientId)) {
            return [$known, true];
        }

        ['document' => $document, 'mentions' => $mentions] = $this->said($workspace, $document);

        if ($document === null && $fileIds === []) {
            throw ValidationException::withMessages(['document' => 'Write something, or add a picture or a document.']);
        }

        try {
            $post = DB::transaction(function () use ($workspace, $by, $document, $fileIds, $mentions, $clientId) {
                $post = FeedPost::query()->create([
                    'workspace_id' => $workspace->id,
                    'user_id' => $by->id,
                    'author_name' => $by->name,
                    'body' => $document ? json_encode($document) : null,
                    'mentions' => $mentions ?: null,
                    'client_id' => $clientId,
                ]);

                foreach ($fileIds as $position => $id) {
                    // Only a file of their own that is in no post yet. Two posts cannot take the same one.
                    $taken = FeedFile::query()
                        ->whereKey($id)
                        ->where('workspace_id', $workspace->id)
                        ->where('user_id', $by->id)
                        ->whereNull('feed_post_id')
                        ->update(['feed_post_id' => $post->id, 'position' => $position]);

                    if ($taken === 0) {
                        throw ValidationException::withMessages(['files' => 'One of the files is no longer waiting to be posted. Add it again.']);
                    }
                }

                return $post;
            });
        } catch (QueryException $exception) {
            // The same post arrived twice at the same moment, and the other one was first.
            if ($clientId && $known = $this->sentBefore($workspace, $by, $clientId)) {
                return [$known, true];
            }

            throw $exception;
        }

        $this->notices->mentionedInPost($workspace, $post, array_column($mentions, 'id'), $by);
        $this->notices->posted($workspace);

        return [$post, false];
    }

    /**
     * Only the words. The pictures are what people reacted to, so they stay as they are.
     *
     * @param  array<string, mixed>|null  $document
     */
    public function edit(Workspace $workspace, FeedPost $post, User $by, ?array $document): FeedPost
    {
        ['document' => $document, 'mentions' => $mentions] = $this->said($workspace, $document);

        if ($document === null && ! FeedFile::query()->where('feed_post_id', $post->id)->exists()) {
            throw ValidationException::withMessages(['document' => 'A post without pictures or documents needs words.']);
        }

        $before = DB::transaction(function () use ($post, $document, $mentions) {
            $post = $this->locked($post->id);
            $before = array_column($post->mentions ?? [], 'id');
            $post->update(['body' => $document ? json_encode($document) : null, 'mentions' => $mentions ?: null, 'edited_at' => now()]);

            return $before;
        });
        $post->refresh();

        $this->notices->mentionedInPost($workspace, $post, array_diff(array_column($mentions, 'id'), $before), $by);
        $this->notices->changed($workspace);

        return $post;
    }

    /**
     * The post becomes a mark that it is gone, which open pages ask for, and its words, comments and
     * reactions go at once. Its files go after the response.
     */
    public function delete(Workspace $workspace, FeedPost $post, User $by): void
    {
        $comments = DB::transaction(function () use ($post) {
            $this->locked($post->id);
            $comments = FeedComment::query()->where('feed_post_id', $post->id)->pluck('id');
            FeedComment::query()->where('feed_post_id', $post->id)->delete();
            FeedReaction::query()->where('feed_post_id', $post->id)->delete();
            $post->update(FeedPost::goneValues());

            return $comments;
        });

        $this->notices->postGone($workspace, $post->id, $comments);

        if ($post->user_id !== $by->id) {
            $this->audit->record('feed.post_deleted_by_moderator', $workspace, $by, ['author_id' => $post->user_id, 'post_ref' => $post->ref()], $post);
        }

        defer(fn () => $this->files->discardOf($post));
        $this->notices->changed($workspace);
    }

    public function pin(Workspace $workspace, FeedPost $post, bool $on): FeedPost
    {
        $changed = DB::transaction(function () use ($workspace, $post, $on) {
            // One pin at a time for a company, or two moderators could pin a fourth and a fifth.
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->value('id');
            $post = $this->locked($post->id);

            if ((bool) $post->pinned_at === $on) {
                return false;
            }

            $most = (int) config('smackchat.feed.pins');

            if ($on && FeedPost::query()->where('workspace_id', $workspace->id)->shown()->whereNotNull('pinned_at')->count() >= $most) {
                throw ValidationException::withMessages(['post' => 'Only '.$most.' posts can be pinned. Unpin one first.']);
            }

            return $post->update(['pinned_at' => $on ? now() : null]);
        });

        if ($changed) {
            $this->notices->changed($workspace);
        }

        return $post->refresh();
    }

    /** On or off, as it was asked for: the same request twice changes nothing more. */
    public function react(Workspace $workspace, FeedPost $post, User $by, string $emoji, bool $on): void
    {
        $mine = FeedReaction::query()->where('feed_post_id', $post->id)->where('user_id', $by->id);

        if ($on) {
            $first = ! (clone $mine)->exists();

            try {
                $made = FeedReaction::query()->firstOrCreate(['feed_post_id' => $post->id, 'user_id' => $by->id, 'emoji' => $emoji])->wasRecentlyCreated;
            } catch (QueryException) {
                // The same request twice at once: it is on either way.
                $made = false;
            }

            // A second emoji from the same person is nothing new to the author.
            if ($made && $first) {
                $this->notices->reacted($workspace, $post, $by);
            }
        } else {
            $made = $mine->where('emoji', $emoji)->delete() > 0;

            if ($made && ! FeedReaction::query()->where('feed_post_id', $post->id)->exists()) {
                $this->notices->nobodyReacts($workspace, $post->id);
            }
        }

        if ($made) {
            $post->touch();
            $this->notices->changed($workspace);
        }
    }

    /**
     * @param  list<int>  $mentionIds
     * @return array{FeedComment, bool} the comment, and whether it was there already
     */
    public function comment(Workspace $workspace, FeedPost $post, User $by, string $text, array $mentionIds, ?string $clientId): array
    {
        $sentBefore = fn () => $clientId ? FeedComment::query()->where('user_id', $by->id)->where('client_id', $clientId)->first() : null;

        if ($known = $sentBefore()) {
            return [$known, true];
        }

        $mentions = $this->mentions($workspace, $text, $mentionIds);

        try {
            $comment = DB::transaction(function () use ($post, $by, $text, $mentions, $clientId) {
                $this->locked($post->id);
                $comment = FeedComment::query()->create([
                    'feed_post_id' => $post->id,
                    'user_id' => $by->id,
                    'author_name' => $by->name,
                    'body' => $text,
                    'mentions' => $mentions ?: null,
                    'client_id' => $clientId,
                ]);
                $this->recount($post->id);

                return $comment;
            });
        } catch (QueryException $exception) {
            if ($known = $sentBefore()) {
                return [$known, true];
            }

            throw $exception;
        }

        $this->notices->commented($workspace, $post, $comment, $by);
        $this->notices->changed($workspace);

        return [$comment, false];
    }

    public function deleteComment(Workspace $workspace, FeedComment $comment, User $by): void
    {
        $left = DB::transaction(function () use ($comment) {
            $this->locked($comment->feed_post_id);
            $comment->delete();

            return $this->recount($comment->feed_post_id);
        });

        $this->notices->commentGone($workspace, $comment->id, $left === 0 ? $comment->feed_post_id : null);

        if ($comment->user_id !== $by->id) {
            $this->audit->record('feed.comment_deleted_by_moderator', $workspace, $by, ['author_id' => $comment->user_id, 'post_ref' => $comment->post?->ref()], $comment);
        }

        $this->notices->changed($workspace);
    }

    /**
     * The account is being deleted, inside the transaction that deletes it and before the rows go.
     * Their posts, comments and files go with them, everywhere; a company they owned alone goes
     * as a whole. The stored files are told to FileStore here, because no row will name them afterwards.
     *
     * @param  list<int>  $ownedAlone  workspaces that are deleted with the account
     * @return list<int> the workspaces whose feed lost something
     */
    public function accountGoing(User $user, array $ownedAlone): array
    {
        $posts = FeedPost::query()->where('user_id', $user->id)->whereNotIn('workspace_id', $ownedAlone)->get();
        $touched = FeedPost::query()
            ->whereNotIn('workspace_id', $ownedAlone)
            ->where(fn ($theirs) => $theirs
                ->whereIn('id', FeedComment::query()->where('user_id', $user->id)->select('feed_post_id'))
                ->orWhereIn('id', FeedReaction::query()->where('user_id', $user->id)->select('feed_post_id')))
            ->pluck('id');

        // Locked, so that a file being moved to another bucket right now is told by the name it ends up with.
        $files = FeedFile::query()
            ->where(fn ($theirs) => $theirs->where('user_id', $user->id)->orWhereIn('workspace_id', $ownedAlone)->orWhereIn('feed_post_id', $posts->modelKeys()))
            ->lockForUpdate()
            ->get();
        $links = FeedUpload::query()->where('user_id', $user->id)->orWhereIn('workspace_id', $ownedAlone)->get(['disk', 'path']);

        $this->store->rememberToDelete([...FeedFiles::objects($files), ...$links->map(fn (FeedUpload $link) => [$link->disk, $link->path])]);
        FeedFile::query()->whereKey($files->modelKeys())->delete();

        $comments = FeedComment::query()->whereIn('feed_post_id', $posts->modelKeys())->orWhere('user_id', $user->id)->get(['id', 'feed_post_id']);
        FeedComment::query()->whereKey($comments->modelKeys())->delete();
        FeedReaction::query()->whereIn('feed_post_id', $posts->modelKeys())->orWhere('user_id', $user->id)->delete();
        // Nothing of the person stays on the mark: not the name either.
        FeedPost::query()->whereKey($posts->modelKeys())->update([...FeedPost::goneValues(), 'author_name' => '']);

        $left = FeedPost::query()->whereKey($touched->diff($posts->modelKeys()))->get(['id', 'workspace_id']);

        // Nobody has to look at what is not there any more.
        $workspaces = Workspace::query()->findMany(FeedPost::query()->whereKey([...$posts->modelKeys(), ...$touched])->distinct()->pluck('workspace_id'))->keyBy('id');
        $homes = FeedPost::query()->whereKey($comments->pluck('feed_post_id')->unique())->pluck('workspace_id', 'id');
        foreach ($posts as $post) {
            $this->notices->postGone($workspaces[$post->workspace_id], $post->id, $comments->where('feed_post_id', $post->id)->pluck('id'));
        }
        foreach ($comments->whereNotIn('feed_post_id', $posts->modelKeys()) as $comment) {
            // Not one in a company that goes as a whole: its notices go with it.
            if ($home = $workspaces->get($homes[$comment->feed_post_id] ?? 0)) {
                $this->notices->commentGone($home, $comment->id);
            }
        }
        // The posts of others that they commented on or reacted to: counted again, and quiet when nothing is left.
        foreach ($left as $post) {
            if ($this->recount($post->id) === 0) {
                $this->notices->nobodyComments($workspaces[$post->workspace_id], $post->id);
            }
            if (! FeedReaction::query()->where('feed_post_id', $post->id)->exists()) {
                $this->notices->nobodyReacts($workspaces[$post->workspace_id], $post->id);
            }
        }

        return $workspaces->keys()->all();
    }

    /**
     * Who the words name: people of this company who can open it, and whose name is really in the text.
     *
     * @param  list<int>  $ids
     * @return list<array{id: int, name: string}>
     */
    private function mentions(Workspace $workspace, ?string $text, array $ids): array
    {
        if (blank($text) || $ids === []) {
            return [];
        }

        return User::query()
            ->whereIn('id', WorkspaceMember::query()->where('workspace_id', $workspace->id)->withAccess()->whereIn('user_id', $ids)->select('user_id'))
            ->orderBy('id')
            ->get(['id', 'name'])
            ->filter(fn (User $person) => str_contains($text, '@'.$person->name))
            ->take((int) config('smackchat.feed.mentions'))
            ->map(fn (User $person) => ['id' => $person->id, 'name' => $person->name])
            ->values()
            ->all();
    }

    /**
     * The post, held until the change around it is done. Two comments at once would otherwise wait for
     * each other for ever on MySQL, and words could be written onto a post that was deleted meanwhile.
     */
    private function locked(int $postId): FeedPost
    {
        return FeedPost::query()->whereKey($postId)->shown()->lockForUpdate()->first() ?? abort(404, 'That post is not there any more.');
    }

    /** Counted, not added up, and under the lock of its post. It also marks the post as changed. */
    private function recount(int $postId): int
    {
        $count = FeedComment::query()->where('feed_post_id', $postId)->count();
        FeedPost::query()->whereKey($postId)->update(['comments_count' => $count, 'updated_at' => now()]);

        return $count;
    }

    /**
     * What a post says, made safe to keep, and who it names: people of this company who can open it.
     *
     * @param  array<string, mixed>|null  $document
     * @return array{document: array<string, mixed>|null, mentions: list<array{id: int, name: string}>}
     */
    private function said(Workspace $workspace, ?array $document): array
    {
        if ($document === null) {
            return ['document' => null, 'mentions' => []];
        }

        $ids = array_slice(FeedDocument::named($document), 0, 200);
        $people = $ids === [] ? [] : User::query()
            ->whereIn('id', WorkspaceMember::query()->where('workspace_id', $workspace->id)->withAccess()->whereIn('user_id', $ids)->select('user_id'))
            ->limit((int) config('smackchat.feed.mentions'))
            ->pluck('name', 'id')
            ->all();

        return FeedDocument::clean($document, $people, (int) config('smackchat.feed.caption'));
    }

    private function sentBefore(Workspace $workspace, User $by, string $clientId): ?FeedPost
    {
        return FeedPost::query()->where('workspace_id', $workspace->id)->where('user_id', $by->id)->where('client_id', $clientId)->shown()->first();
    }

    /** @return Collection<int, FeedPost> */
    public function pinned(Workspace $workspace): Collection
    {
        return FeedPost::query()->where('workspace_id', $workspace->id)->shown()->whereNotNull('pinned_at')->orderByDesc('pinned_at')->orderByDesc('id')->get();
    }
}
