<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\FeedPost;
use App\Models\FeedSetting;
use App\Services\Feed\Feed;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Http\Request;

/** What the controllers of the feed share. */
trait HandlesFeed
{
    /** Nothing of the feed is reachable while it is off, apart from the settings. */
    protected function feed(Request $request): FeedSetting
    {
        $settings = FeedSetting::for($this->workspace($request));
        abort_unless($settings->enabled, 404, 'The feed is not turned on.');

        return $settings;
    }

    /** A post of this company that was not deleted. */
    protected function post(Request $request, string $ref): FeedPost
    {
        $this->feed($request);

        return FeedPost::query()->where('workspace_id', $this->workspace($request)->id)->shown()->find(OpaqueId::decode($ref) ?? 0)
            ?? abort(404, 'That post is not there any more.');
    }

    /** Whoever may post here: everyone, or the people the owner chose. The feed has to be on. */
    protected function requirePoster(Request $request): FeedSetting
    {
        $settings = $this->feed($request);
        abort_unless(app(Feed::class)->canPost($settings, $this->membership($request)), 403, 'Only people the owner chose can post here.');

        return $settings;
    }

    protected function moderates(Request $request): bool
    {
        return $this->membership($request)->allows(Permissions::FEED_MODERATE);
    }

    /** @return list<int> the people the app says are named. The server checks each against the words. */
    protected function named(Request $request): array
    {
        return array_map('intval', $request->validate([
            'mentions' => ['sometimes', 'array', 'max:'.config('smackchat.feed.mentions')],
            'mentions.*' => ['integer'],
        ])['mentions'] ?? []);
    }

    /** @return list<mixed> */
    protected function clientIdRule(): array
    {
        return ['sometimes', 'nullable', 'string', 'regex:/^[A-Za-z0-9_-]{8,64}$/'];
    }
}
