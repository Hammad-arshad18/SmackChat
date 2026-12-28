<?php

namespace App\Http\Controllers\Api;

use App\Models\SupplyRequest;
use App\Models\SupplySetting;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Services\Supplies\SupplyNotices;
use App\Services\Supplies\SupplyRequests;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Supplies requests on or off, who approves them, and how they are numbered. Off hides them and deletes nothing. */
class SupplySettingsController extends ApiController
{
    public function __construct(private SupplyRequests $requests, private SupplyNotices $notices) {}

    public function show(Request $request)
    {
        $this->requirePermission($request, Permissions::SUPPLIES_SETUP);
        $workspace = $this->workspace($request);
        $settings = SupplySetting::for($workspace);
        $approver = $this->requests->approverId($workspace, $settings);
        $names = fn (string $permission) => User::query()->whereKey($this->notices->holders($workspace, $permission))->orderBy('name')->pluck('name');

        return response()->json([
            'enabled' => $settings->enabled,
            // Null for the owner, also when whoever was chosen has left.
            'approver_id' => $approver === $settings->approver_id ? $approver : null,
            'approver' => User::query()->whereKey($approver)->value('name'),
            'prefix' => $settings->prefix,
            'next_number' => $settings->next_number,
            'cashier' => $settings->cashier,
            'currency' => $settings->currency,
            'usual_items' => $settings->usualItems(),
            'requests' => SupplyRequest::query()->where('workspace_id', $workspace->id)->count(),
            'cashiers' => $names(Permissions::SUPPLIES_PAY),
            'issuers' => $names(Permissions::SUPPLIES_ISSUE),
        ]);
    }

    public function update(Request $request, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::SUPPLIES_SETUP);
        // An approval spends the company's money, so the owner says whose it is.
        if ($request->has('approver_id')) {
            $this->requireOwner($request);
        }
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'approver_id' => ['sometimes', 'nullable', 'integer', Rule::exists(WorkspaceMember::class, 'user_id')->where('workspace_id', $workspace->id)],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[\pL\pN \/._#-]*$/u'],
            'next_number' => ['sometimes', 'integer', 'min:1', 'max:9999999'],
            'cashier' => ['sometimes', 'boolean'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'usual_items' => ['sometimes', 'array', 'max:100'],
            'usual_items.*' => ['required', 'string', 'max:120', 'distinct:ignore_case'],
        ], [
            'prefix.regex' => 'Use letters, numbers, spaces and / . _ # - only.',
            'usual_items.*.distinct' => 'The same item is in the list twice.',
        ]);
        if (array_key_exists('prefix', $data)) {
            $data['prefix'] ??= '';
        }

        $changed = $this->requests->locked($workspace, function () use ($workspace, $data) {
            $settings = SupplySetting::for($workspace)->fill($data);
            if ($settings->isDirty(['prefix', 'next_number']) && $this->requests->isTaken($workspace, $settings->prefix.$settings->next_number)) {
                throw ValidationException::withMessages(['next_number' => 'There is a request '.$settings->prefix.$settings->next_number.' already. Choose a higher number.']);
            }
            $changed = array_values(array_intersect(array_keys($settings->getDirty()), array_keys($data)));
            $settings->save();

            return $changed;
        });
        if ($changed !== []) {
            $audit->record('supplies.settings_changed', $workspace, $request->user(), array_intersect_key($data, array_flip($changed)));
            $this->notices->changed($workspace);
        }

        return $this->show($request);
    }
}
