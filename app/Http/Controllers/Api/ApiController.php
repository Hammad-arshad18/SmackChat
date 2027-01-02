<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Http\Request;

abstract class ApiController extends Controller
{
    protected function workspace(Request $request): Workspace
    {
        return $request->attributes->get('workspace');
    }

    protected function membership(Request $request): WorkspaceMember
    {
        return $request->attributes->get('membership');
    }

    protected function requireManager(Request $request): void
    {
        abort_unless($this->membership($request)->managesOffice(), 403, 'Only the owner or an admin can do that.');
    }

    /** One of App\Support\Permissions: owners, admins, and members the owner gave it to. */
    protected function requirePermission(Request $request, string $permission): void
    {
        abort_unless($this->membership($request)->allows($permission), 403, 'You do not have permission to do that.');
    }

    protected function requireOwner(Request $request): void
    {
        abort_unless($this->membership($request)->role === WorkspaceMember::OWNER, 403, 'Only the workspace owner can do that.');
    }

    /**
     * The position the device chose to send, if any. It only feeds the office
     * presence check.
     *
     * @return array{latitude: mixed, longitude: mixed, accuracy: mixed}
     */
    protected function sharedLocation(Request $request): array
    {
        $data = $request->validate([
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0'],
        ]);

        return [
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'accuracy' => $data['accuracy'] ?? null,
        ];
    }

    protected function userPayload(User $user): array
    {
        $workspaces = $user->allWorkspaces()->orderBy('name')->get();
        [$closed, $open] = $workspaces->partition(fn (Workspace $workspace) => $workspace->pivot->access_revoked_at !== null);
        $current = $open->firstWhere('id', $user->current_workspace_id);

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'title' => $user->title,
            'timezone' => $user->timezone,
            'avatar_color' => $user->avatar_color,
            'avatar_url' => $user->avatarUrl(),
            'status_text' => $user->status_text,
            'status_emoji' => $user->status_emoji,
            'read_receipts' => $user->read_receipts,
            'menu' => $user->menu,
            'welcome_seen' => $user->welcome_seen,
            'last_seen_at' => optional($user->last_seen_at)?->toIso8601String(),
            'current_workspace' => $current ? [
                'name' => $current->name,
                'slug' => $current->slug,
                'logo_url' => $current->logoUrl(),
            ] : null,
            'workspaces' => $open->map(fn (Workspace $workspace) => [
                'id' => $workspace->id,
                'name' => $workspace->name,
                'slug' => $workspace->slug,
                'logo_url' => $workspace->logoUrl(),
                'role' => $workspace->pivot->role,
            ])->values()->all(),
            // Still a member there, but it does not open for them.
            'revoked_workspaces' => $closed->pluck('name')->values()->all(),
        ];
    }
}
