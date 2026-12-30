<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesFeed;
use App\Models\AssistantSetting;
use App\Models\AssistantUsage;
use App\Models\FeedPost;
use App\Services\Assistant\ProviderFailure;
use App\Services\Feed\Feed;
use App\Services\Feed\FeedFiles;
use App\Services\Feed\FeedPosts;
use App\Services\Feed\FeedPresenter;
use App\Services\Feed\FeedWriter;
use App\Support\OpaqueId;
use App\Support\Permissions;
use App\Support\ReactionEmoji;
use App\Support\UploadRules;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The company feed: reading it, posting, and what people do with a post. */
class FeedController extends ApiController
{
    use HandlesFeed;

    /** An open page that asks again after this many changes starts over instead. */
    private const MOST_CHANGES = 30;

    /** The clocks of two requests are never quite the same, so the last moments are asked for again. */
    private const OVERLAP_SECONDS = 10;

    private const STALE_DAYS = 7;

    public function __construct(private Feed $feed, private FeedPosts $posts, private FeedPresenter $presenter) {}

    /** A page: the newest posts, or the ones before `before`. Pinned posts come with the first page, apart. */
    public function index(Request $request, FeedFiles $files)
    {
        $this->feed($request);
        $workspace = $this->workspace($request);
        $viewer = $this->membership($request);
        $data = $request->validate(['before' => ['sometimes', 'integer', 'min:1']]);
        $syncedAt = now()->toIso8601String();
        $size = (int) config('smackchat.feed.page');

        $page = FeedPost::query()
            ->where('workspace_id', $workspace->id)
            ->shown()
            ->whereNull('pinned_at')
            ->when($data['before'] ?? null, fn ($posts, $before) => $posts->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit($size + 1)
            ->get();

        return response()->json([
            ...(isset($data['before']) ? [] : [
                'pinned' => $this->presenter->posts($workspace, $viewer, $this->posts->pinned($workspace)),
                'uploads' => ['direct' => $files->direct($workspace), 'types' => UploadRules::limits(UploadRules::FEED)],
                // The viewer's own posts that wait for their time.
                'scheduled' => $this->posts->waitingOf($workspace, $request->user())->count(),
            ]),
            'posts' => $this->presenter->posts($workspace, $viewer, $page->take($size)),
            'has_more' => $page->count() > $size,
            'synced_at' => $syncedAt,
        ]);
    }

    /**
     * What changed since an earlier answer said `synced_at`: posts that are new or different, and the
     * ids of those that are gone. `reset` means too much changed, and the page starts over.
     */
    public function changes(Request $request)
    {
        $this->feed($request);
        $workspace = $this->workspace($request);
        $data = $request->validate(['since' => ['required', 'date']]);
        $since = Carbon::parse($data['since']);
        $syncedAt = now()->toIso8601String();

        if ($since->lt(now()->subDays(self::STALE_DAYS))) {
            return response()->json(['reset' => true, 'synced_at' => $syncedAt]);
        }

        $changed = FeedPost::query()
            ->where('workspace_id', $workspace->id)
            // One that waits for its time is nobody's news yet.
            ->whereNull('publish_at')
            ->where('updated_at', '>=', $since->subSeconds(self::OVERLAP_SECONDS))
            ->orderByDesc('id')
            ->limit(self::MOST_CHANGES + 1)
            ->get();

        if ($changed->count() > self::MOST_CHANGES) {
            return response()->json(['reset' => true, 'synced_at' => $syncedAt]);
        }

        [$gone, $there] = $changed->partition(fn (FeedPost $post) => $post->deleted_at !== null);

        return response()->json([
            'posts' => $this->presenter->posts($workspace, $this->membership($request), $there->values()),
            'removed' => $gone->pluck('id')->values()->all(),
            'reset' => false,
            'synced_at' => $syncedAt,
        ]);
    }

    /** One post, for a link to it. */
    public function show(Request $request, string $workspace, string $post)
    {
        return $this->answer($request, $this->post($request, $post));
    }

    public function store(Request $request)
    {
        $settings = $this->requirePoster($request);
        $workspace = $this->workspace($request);

        $data = $request->validate([
            // Words, files, or both. `FeedPosts` refuses a post that has neither.
            'document' => ['sometimes', 'nullable', 'array'],
            'files' => ['sometimes', 'array', 'max:'.$settings->max_files],
            'files.*' => ['required', 'string', 'distinct'],
            'client_id' => $this->clientIdRule(),
            // Not now, but then. `FeedPosts` says whether the time will do.
            'publish_at' => ['sometimes', 'nullable', 'date'],
        ], [
            'files.max' => 'A post takes '.$settings->max_files.' files at most.',
        ]);

        $ids = array_map(fn (string $ref) => OpaqueId::decode($ref) ?? 0, $data['files'] ?? []);
        [$post, $replayed] = $this->posts->create($workspace, $request->user(), $data['document'] ?? null, $ids, $data['client_id'] ?? null, isset($data['publish_at']) ? Carbon::parse($data['publish_at']) : null);

        return response()->json(['post' => $this->presenter->post($workspace, $this->membership($request), $post), 'replayed' => $replayed], $replayed ? 200 : 201);
    }

    /** The words only, by whoever wrote them. */
    public function update(Request $request, string $workspace, string $post)
    {
        $model = $this->post($request, $post);
        abort_unless($model->user_id === $request->user()->id, 403, 'Only the person who posted this can change it.');
        $data = $request->validate(['document' => ['present', 'nullable', 'array']]);

        return $this->answer($request, $this->posts->edit($this->workspace($request), $model, $request->user(), $data['document']));
    }

    public function destroy(Request $request, string $workspace, string $post)
    {
        $model = $this->post($request, $post);
        abort_unless($model->user_id === $request->user()->id || $this->moderates($request), 403, 'Only the person who posted this or a moderator can delete it.');
        $this->posts->delete($this->workspace($request), $model, $request->user());

        return response()->json(['ok' => true]);
    }

    public function pin(Request $request, string $workspace, string $post)
    {
        return $this->setPinned($request, $post, true);
    }

    public function unpin(Request $request, string $workspace, string $post)
    {
        return $this->setPinned($request, $post, false);
    }

    /** `on` says how it ends up, so sending it again changes nothing. Taking one back works while reactions are off. */
    public function react(Request $request, string $workspace, string $post)
    {
        $model = $this->post($request, $post);
        $data = $request->validate(['emoji' => ReactionEmoji::rules(), 'on' => ['required', 'boolean']]);
        abort_if($data['on'] && ! $this->feed($request)->reactions, 403, 'Reactions are turned off on the feed.');
        $this->posts->react($this->workspace($request), $model, $request->user(), $data['emoji'], (bool) $data['on']);

        return $this->answer($request, $model->refresh());
    }

    /**
     * The company's own AI writes or improves the words of a post that is being written. Nothing is
     * saved or posted: the text goes back into the editor. It counts as one of the person's messages of the day.
     */
    public function assist(Request $request, FeedWriter $writer)
    {
        $this->requirePoster($request);
        $data = $request->validate([
            'action' => ['required', Rule::in(array_keys(FeedWriter::ACTIONS))],
            'text' => ['nullable', 'string', 'max:'.config('smackchat.feed.caption'), 'required_unless:action,write'],
            'wish' => ['nullable', 'string', 'max:1000', 'required_if:action,write'],
        ], ['wish.required_if' => 'Say what the post should be about.', 'text.required_unless' => 'There is no text to work on yet.']);
        $workspace = $this->workspace($request);
        $setting = AssistantSetting::for($workspace);
        abort_unless($setting->works(), 422, config('smackchat.assistant.name').' is not turned on for this company.');

        $lock = Cache::lock("feed-writer:{$request->user()->id}", 120);
        abort_unless($lock->get(), 409, 'A text is being written already.');

        try {
            $usage = AssistantUsage::query()->createOrFirst(['workspace_id' => $workspace->id, 'user_id' => $request->user()->id, 'day' => now()->timezone($workspace->timezone)->toDateString()])->refresh();
            abort_unless(AssistantUsage::query()->whereKey($usage->id)->where('messages', '<', $setting->daily_messages)->increment('messages'), 429, "You have used your {$setting->daily_messages} messages for today. You can go on tomorrow.");
            set_time_limit(150);

            return response()->json(['text' => $writer->write($setting, $usage, $workspace, ['action' => $data['action'], 'text' => $data['text'] ?? '', 'wish' => $data['wish'] ?? null])]);
        } catch (ProviderFailure $failure) {
            abort(422, $failure->getMessage());
        } finally {
            $lock->release();
        }
    }

    /** The newest post that was on this person's screen. The count in the menu starts after it. */
    public function seen(Request $request)
    {
        $this->feed($request);
        $data = $request->validate(['post_id' => ['required', 'integer', 'min:1']]);
        $known = FeedPost::query()->where('workspace_id', $this->workspace($request)->id)->whereKey($data['post_id'])->whereNull('publish_at')->exists();

        if (! $known) {
            throw ValidationException::withMessages(['post_id' => 'That post is not on this feed.']);
        }

        $this->feed->seen($this->membership($request), (int) $data['post_id']);

        return response()->json(['ok' => true]);
    }

    private function setPinned(Request $request, string $ref, bool $on)
    {
        $model = $this->post($request, $ref);
        $this->requirePermission($request, Permissions::FEED_MODERATE);

        return $this->answer($request, $this->posts->pin($this->workspace($request), $model, $on));
    }

    private function answer(Request $request, FeedPost $post)
    {
        return response()->json(['post' => $this->presenter->post($this->workspace($request), $this->membership($request), $post)]);
    }
}
