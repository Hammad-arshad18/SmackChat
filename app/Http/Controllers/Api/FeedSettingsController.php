<?php

namespace App\Http\Controllers\Api;

use App\Models\FeedPost;
use App\Models\FeedSetting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Feed\FeedNotices;
use App\Services\Notices;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The feed on or off, who posts on it, and whether people comment and react. Off hides it and deletes nothing. */
class FeedSettingsController extends ApiController
{
    public function show(Request $request, Notices $notices)
    {
        $this->requirePermission($request, Permissions::FEED_SETUP);
        $workspace = $this->workspace($request);
        $settings = FeedSetting::for($workspace);

        return response()->json([
            'enabled' => $settings->enabled,
            'posting' => $settings->posting,
            'comments' => $settings->comments,
            'reactions' => $settings->reactions,
            'max_files' => $settings->max_files,
            'most_files' => FeedSetting::MOST_FILES,
            'posts' => FeedPost::query()->where('workspace_id', $workspace->id)->shown()->count(),
            // Who posts while only chosen people do: the owner and admins are among them.
            'posters' => User::query()->whereKey($notices->holders($workspace, Permissions::FEED_POST))->orderBy('name')->pluck('name'),
        ]);
    }

    public function update(Request $request, AuditLogger $audit, FeedNotices $feedNotices, Notices $notices)
    {
        $this->requirePermission($request, Permissions::FEED_SETUP);
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'posting' => ['sometimes', Rule::in([FeedSetting::EVERYONE, FeedSetting::CHOSEN])],
            'comments' => ['sometimes', 'boolean'],
            'reactions' => ['sometimes', 'boolean'],
            'max_files' => ['sometimes', 'integer', 'min:1', 'max:'.FeedSetting::MOST_FILES],
        ]);

        $settings = FeedSetting::for($workspace)->fill($data);
        $changed = array_values(array_intersect(array_keys($settings->getDirty()), array_keys($data)));
        $settings->save();

        if ($changed !== []) {
            $audit->record('feed.settings_changed', $workspace, $request->user(), array_intersect_key($data, array_flip($changed)));
            $feedNotices->settingsChanged($workspace);
        }

        return $this->show($request, $notices);
    }
}
