<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesFeed;
use App\Models\FeedPost;
use App\Services\Feed\FeedPosts;
use App\Services\Feed\FeedPresenter;
use App\Support\OpaqueId;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Posts that wait for their time. Each is there only for whoever wrote it. */
class FeedScheduleController extends ApiController
{
    use HandlesFeed;

    public function __construct(private FeedPosts $posts, private FeedPresenter $presenter) {}

    public function index(Request $request)
    {
        $this->feed($request);
        $workspace = $this->workspace($request);

        return response()->json(['posts' => $this->presenter->posts($workspace, $this->membership($request), $this->posts->waitingOf($workspace, $request->user()))]);
    }

    /** Other words, another time, or both. */
    public function update(Request $request, string $workspace, string $post)
    {
        $this->requirePoster($request);
        $model = $this->waiting($request, $post);
        $data = $request->validate([
            'document' => ['sometimes', 'nullable', 'array'],
            'publish_at' => ['sometimes', 'required', 'date'],
        ]);

        return $this->answer($request, $this->posts->reschedule($this->workspace($request), $model, [
            ...(array_key_exists('document', $data) ? ['document' => $data['document']] : []),
            ...(isset($data['publish_at']) ? ['publish_at' => Carbon::parse($data['publish_at'])] : []),
        ]));
    }

    /** Without waiting any longer. */
    public function publish(Request $request, string $workspace, string $post)
    {
        $this->requirePoster($request);

        return $this->answer($request, $this->posts->publish($this->workspace($request), $this->waiting($request, $post), $request->user()));
    }

    public function destroy(Request $request, string $workspace, string $post)
    {
        $this->posts->unschedule($this->waiting($request, $post));

        return response()->json(['ok' => true]);
    }

    /** To everyone else it is not there. */
    private function waiting(Request $request, string $ref): FeedPost
    {
        $this->feed($request);

        return FeedPost::query()
            ->where('workspace_id', $this->workspace($request)->id)
            ->where('user_id', $request->user()->id)
            ->waiting()
            ->find(OpaqueId::decode($ref) ?? 0) ?? abort(404, 'That post is not waiting any more.');
    }

    private function answer(Request $request, FeedPost $post)
    {
        return response()->json(['post' => $this->presenter->post($this->workspace($request), $this->membership($request), $post)]);
    }
}
