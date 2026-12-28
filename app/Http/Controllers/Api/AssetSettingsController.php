<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesAssets;
use App\Models\Asset;
use App\Models\AssetSetting;
use App\Services\Assets\AssetNotices;
use App\Services\AuditLogger;
use App\Support\Permissions;
use Illuminate\Http\Request;

/** Turning assets on or off. Off hides them and deletes nothing. */
class AssetSettingsController extends ApiController
{
    use HandlesAssets;

    public function show(Request $request)
    {
        $this->requirePermission($request, Permissions::ASSETS_SETUP);
        $settings = AssetSetting::for($this->workspace($request));

        return response()->json([
            'enabled' => $settings->enabled,
            'currency' => $settings->currency,
            'assets' => Asset::query()->where('workspace_id', $this->workspace($request)->id)->count(),
        ]);
    }

    public function update(Request $request, AuditLogger $audit, AssetNotices $notices)
    {
        $this->requirePermission($request, Permissions::ASSETS_SETUP);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
        ]);
        $workspace = $this->workspace($request);
        $settings = AssetSetting::for($workspace)->fill($data);
        $changed = array_keys($settings->getDirty());
        $settings->save();
        if (array_intersect($changed, array_keys($data)) !== []) {
            $audit->record('asset.settings_changed', $workspace, $request->user(), $data, $settings);
            $notices->changed($workspace);
        }

        return $this->show($request);
    }
}
