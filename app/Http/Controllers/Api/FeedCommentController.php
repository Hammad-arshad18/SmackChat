<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesFeed;
use App\Models\FeedComment;
use App\Services\Feed\FeedPosts;
use App\Services\Feed\FeedPresenter;
use App\Support\OpaqueId;
use Illuminate\Http\Request;

/** What people write under a post of the feed. */
class FeedCommentController extends ApiController
{
    use HandlesFeed;

    private const PAGE = 20;

    public function __construct(private FeedPosts $posts, private FeedPresenter $presenter) {}

    /** The newest ones, oldest first, or the ones before `before`. Still readable after comments were turned off. */
    public function index(Request $request, string $workspace, string $post)
    {
        $model = $this->post($request, $post);
        $data = $request->validate(['before' => ['sometimes', 'integer', 'min:1'], 'limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $size = (int) ($data['limit'] ?? self::PAGE);

        $page = FeedComment::query()
            ->where('feed_post_id', $model->id)
            ->when($data['before'] ?? null, fn ($comments, $before) => $comments->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit($size + 1)
            ->get();

        return response()->json([
            'comments' => $this->presenter->comments($this->workspace($request), $this->membership($request), $page->take($size)->reverse()->values()),
            'has_more' => $page->count() > $size,
            'comments_count' => $model->comments_count,
        ]);
    }

    public function store(Request $request, string $workspace, string $post)
    {
        $model = $this->post($request, $post);
        abort_unless($this->feed($request)->comments, 403, 'Comments are turned off on the feed.');
        $data = $request->validate([
            'text' => ['required', 'string', 'max:'.config('smackchat.feed.comment')],
            'client_id' => $this->clientIdRule(),
        ]);

        [$comment, $replayed] = $this->posts->comment($this->workspace($request), $model, $request->user(), trim($data['text']), $this->named($request), $data['client_id'] ?? null);

        return response()->json([
            'comment' => $this->presenter->comment($this->workspace($request), $this->membership($request), $comment),
            'comments_count' => $model->refresh()->comments_count,
            'replayed' => $replayed,
        ], $replayed ? 200 : 201);
    }

    /** Whoever wrote it, or a moderator. Also while comments are off. */
    public function destroy(Request $request, string $workspace, string $comment)
    {
        $this->feed($request);
        $model = FeedComment::query()
            ->whereHas('post', fn ($post) => $post->where('workspace_id', $this->workspace($request)->id)->shown())
            ->find(OpaqueId::decode($comment) ?? 0) ?? abort(404, 'That comment is not there any more.');
        abort_unless($model->user_id === $request->user()->id || $this->moderates($request), 403, 'Only the person who wrote this or a moderator can delete it.');
        $this->posts->deleteComment($this->workspace($request), $model, $request->user());

        return response()->json(['ok' => true, 'comments_count' => $model->post->refresh()->comments_count]);
    }
}
