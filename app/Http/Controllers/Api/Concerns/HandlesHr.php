<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\HrSetting;
use App\Models\User;
use App\Services\Hr\People;
use App\Support\OpaqueId;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** What the HR controllers share. */
trait HandlesHr
{
    /** Nothing of a part is reachable while it, or HR management altogether, is off. */
    protected function requireFeature(Request $request, string $feature): HrSetting
    {
        $settings = HrSetting::for($this->workspace($request));
        abort_unless($settings->has($feature), 404, 'This part of HR management is not turned on.');

        return $settings;
    }

    protected function allowed(Request $request, string $feature, string $permission): HrSetting
    {
        $settings = $this->requireFeature($request, $feature);
        $this->requirePermission($request, $permission);

        return $settings;
    }

    protected function employee(Request $request, int $id): User
    {
        $workspace = $this->workspace($request);
        $people = app(People::class);
        if (! $people->isMember($workspace, $id) && ! $people->opensFormer($workspace, $id)) {
            throw ValidationException::withMessages(['user_id' => 'Choose someone who works here, or who did.']);
        }

        return User::query()->findOrFail($id);
    }

    protected function byRef(string $ref): int
    {
        return OpaqueId::decode($ref) ?? 0;
    }
}
