<?php

namespace App\Http\Controllers\Api;

use App\Mail\InvitationMail;
use App\Mail\PasswordResetByWorkspaceMail;
use App\Models\Asset;
use App\Models\AssistantSetting;
use App\Models\DevicePushToken;
use App\Models\EmployeeRecord;
use App\Models\Invitation;
use App\Models\PayAccount;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AblyPublisher;
use App\Services\Approvals;
use App\Services\Assets\AssetService;
use App\Services\AuditLogger;
use App\Services\BiotimeCommands;
use App\Services\CallService;
use App\Services\EmployeeDocuments;
use App\Services\Feed\Feed;
use App\Services\FileMover;
use App\Services\Hr\HrStatus;
use App\Services\Hr\Letters;
use App\Services\LeaveCalendar;
use App\Services\LeaveService;
use App\Services\Notices;
use App\Services\Payroll\PayrollStatus;
use App\Services\Supplies\SupplyRequests;
use App\Services\WorkspaceProvisioner;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class MemberController extends ApiController
{
    public function index(Request $request, LeaveCalendar $calendar, LeaveService $leave, PayrollStatus $payroll, AssetService $assets, SupplyRequests $supplies, Approvals $approvals, Notices $notices)
    {
        $workspace = $this->workspace($request);
        $viewer = $this->membership($request);
        $granted = $viewer->managesOffice()
            ? WorkspaceMember::query()->where('workspace_id', $workspace->id)->get()->keyBy('user_id')
            : collect();
        $onLeave = $calendar->awayToday($workspace);
        $seesRevoked = $viewer->allows(Permissions::PEOPLE_REMOVE);
        $members = $workspace->members()->orderBy('name')->get()->map(fn (User $user) => [
            'id' => $user->id,
            // For the address bar.
            'ref' => OpaqueId::encode($user->id),
            'name' => $user->name,
            'email' => $user->email,
            'title' => $user->title,
            'role' => $user->pivot->role,
            'office_id' => $user->pivot->office_id,
            // Who holds extra access is for the people who run the workspace.
            ...($viewer->managesOffice() ? ['permissions' => $granted->get($user->id)?->grantedPermissions() ?? []] : []),
            'avatar_color' => $user->avatar_color,
            'avatar_url' => $user->avatarUrl(),
            'status_text' => $user->status_text,
            'status_emoji' => $user->status_emoji,
            'last_seen_at' => optional($user->last_seen_at)?->toIso8601String(),
            'on_leave' => $onLeave->get($user->id),
            'joined_at' => optional($user->pivot->created_at)?->toIso8601String(),
            'online' => $user->id === $request->user()?->id || ($user->pivot->access_revoked_at === null && $user->isOnline()),
            // For the people who can change it. To the others this person is away.
            ...($seesRevoked ? ['access_revoked' => $user->pivot->access_revoked_at !== null] : []),
        ]);

        $invitations = ! $viewer->allows(Permissions::PEOPLE_INVITE) ? [] : $workspace->invitations()
            // The link is the invite: whoever opens an admin's could become one.
            ->when(! $viewer->managesOffice(), fn ($query) => $query->where('role', WorkspaceMember::MEMBER))
            ->whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->latest()
            ->get()
            ->map(fn (Invitation $invitation) => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'role' => $invitation->role,
                'url' => rtrim((string) config('app.url'), '/').'/invite/'.$invitation->token,
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ]);

        $payrollStatus = $payroll->status($workspace, $viewer);
        $leaveToDecide = $leave->waitingFor($workspace, $request->user())->count();

        return response()->json([
            'members' => $members,
            'invitations' => $invitations,
            // The client polls this list, so a change of access reaches an open tab.
            'viewer' => [
                'role' => $viewer->role,
                'permissions' => $viewer->effectivePermissions(),
            ],
            'payroll' => $payrollStatus,
            'assets' => $assets->status($workspace, $viewer),
            'supplies' => $supplies->status($workspace, $viewer),
            'hr' => app(HrStatus::class)->status($workspace),
            'feed' => app(Feed::class)->status($workspace, $viewer),
            'leave_to_decide' => $leaveToDecide,
            'approvals' => $approvals->status($workspace, $viewer, $request->user(), $leaveToDecide, $payrollStatus),
            // The bell: a tab without live events finds out here.
            'notices' => $notices->status($workspace, $request->user()->id),
            // Here as well, so an open tab learns that it was turned on or off.
            'assistant' => AssistantSetting::for($workspace)->status(),
        ]);
    }

    public function invite(Request $request, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::PEOPLE_INVITE);
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'role' => ['required', Rule::in([WorkspaceMember::ADMIN, WorkspaceMember::MEMBER])],
        ]);

        abort_if($data['role'] !== WorkspaceMember::MEMBER && ! $this->membership($request)->managesOffice(), 403, 'Only the owner or an admin can invite an admin.');

        $email = strtolower($data['email']);
        $existing = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if ($existing && $workspace->members()->where('user_id', $existing->id)->exists()) {
            return response()->json(['message' => 'That person is already in this workspace.'], 422);
        }

        $pending = $workspace->invitations()
            ->whereRaw('lower(email) = ?', [$email])
            ->whereNull('accepted_at')
            ->where('expires_at', '>', now())
            ->exists();

        if ($pending) {
            return response()->json(['message' => 'An invite is already waiting for that email.'], 422);
        }

        $invitation = $workspace->invitations()->create([
            'email' => $email,
            'role' => $data['role'],
            'token' => Str::random(48),
            'invited_by' => $request->user()->id,
            'expires_at' => now()->addDays(14),
        ]);

        $url = rtrim((string) config('app.url'), '/').'/invite/'.$invitation->token;

        $audit->record('member.invited', $workspace, $request->user(), [
            'email' => $invitation->email,
            'role' => $invitation->role,
        ], $invitation, $request);

        $inviterName = $request->user()->name;

        defer(function () use ($inviterName, $invitation, $url) {
            try {
                Mail::to($invitation->email)->send(new InvitationMail($invitation, $inviterName, $url));
            } catch (\Throwable $exception) {
                report($exception);
            }
        });

        return response()->json([
            'invitation' => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'role' => $invitation->role,
                'url' => $url,
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * People in the other workspaces this owner owns who are not here yet, each with the role
     * and extra access they have there, so adding them can start from that.
     */
    public function elsewhere(Request $request)
    {
        $this->requireOwner($request);
        $workspace = $this->workspace($request);
        $owned = $this->ownedBesides($request);
        $here = $workspace->members()->pluck('users.id');

        $people = WorkspaceMember::query()
            ->whereIn('workspace_id', $owned->keys())
            ->whereNotIn('user_id', $here)
            ->with('user')
            ->get()
            ->groupBy('user_id')
            ->map(fn ($memberships) => [
                'id' => $memberships->first()->user->id,
                'name' => $memberships->first()->user->name,
                'email' => $memberships->first()->user->email,
                'title' => $memberships->first()->user->title,
                'avatar_color' => $memberships->first()->user->avatar_color,
                'avatar_url' => $memberships->first()->user->avatarUrl(),
                'in' => $memberships->map(fn (WorkspaceMember $membership) => [
                    'workspace' => $owned[$membership->workspace_id]->name,
                    'slug' => $owned[$membership->workspace_id]->slug,
                    'role' => $membership->role,
                    'permissions' => $membership->grantedPermissions(),
                ])->sortBy('workspace')->values(),
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return response()->json(['people' => $people]);
    }

    /**
     * Add someone from another workspace of the same owner. They keep their account and are in
     * at once: no invite and no second sign-in.
     */
    public function add(Request $request, WorkspaceProvisioner $provisioner, AuditLogger $audit, AblyPublisher $ably)
    {
        $this->requireOwner($request);
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'role' => ['required', Rule::in([WorkspaceMember::ADMIN, WorkspaceMember::MEMBER])],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(Permissions::ALL)],
        ]);

        // Only someone the owner already has in a workspace of their own. Anyone else needs an invite.
        $known = WorkspaceMember::query()
            ->whereIn('workspace_id', $this->ownedBesides($request)->keys())
            ->where('user_id', $data['user_id'])
            ->exists();
        abort_unless($known, 404);
        $person = User::query()->findOrFail($data['user_id']);

        // An admin has the rest by being one.
        $permissions = array_values(array_intersect(Permissions::normalize($data['permissions'] ?? []), Permissions::givenTo($data['role'])));

        $added = DB::transaction(function () use ($workspace, $person, $data, $permissions, $provisioner) {
            // Locked, so the same person is not added twice by two clicks.
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->first();

            // Admitting someone who is here would change their role.
            if ($workspace->members()->where('user_id', $person->id)->exists()) {
                return false;
            }

            $provisioner->admit($workspace, $person, $data['role']);
            WorkspaceMember::query()
                ->where('workspace_id', $workspace->id)
                ->where('user_id', $person->id)
                ->firstOrFail()
                ->update(['permissions' => $permissions ?: null]);
            // An invite still waiting for them would set the role again when it is opened.
            $workspace->invitations()->whereRaw('lower(email) = ?', [strtolower($person->email)])->whereNull('accepted_at')->delete();

            return true;
        });

        if (! $added) {
            return response()->json(['message' => 'That person is already in this workspace.'], 422);
        }

        $audit->record('member.added', $workspace, $request->user(), [
            'member_id' => $person->id,
            'role' => $data['role'],
            'permissions' => $permissions,
        ], $person, $request);
        // Their devices have no keys for the channels here yet. The people who do hand them over.
        $ably->announce($workspace->id, 'keys.needed');
        $ably->announce($workspace->id, 'member.changed');

        return response()->json([
            'member' => [
                'id' => $person->id,
                'name' => $person->name,
                'role' => $data['role'],
                'permissions' => $permissions,
            ],
        ], 201);
    }

    /**
     * The other workspaces the person asking owns, by id.
     *
     * @return Collection<int, Workspace>
     */
    private function ownedBesides(Request $request): Collection
    {
        return $request->user()->workspaces()
            ->wherePivot('role', WorkspaceMember::OWNER)
            ->where('workspaces.id', '!=', $this->workspace($request)->id)
            ->get()
            ->keyBy('id');
    }

    public function updateRole(Request $request, string $workspace, User $user, AuditLogger $audit, AblyPublisher $ably)
    {
        $this->requireOwner($request);
        $workspaceModel = $this->workspace($request);
        $data = $request->validate([
            'role' => ['required', Rule::in([WorkspaceMember::ADMIN, WorkspaceMember::MEMBER])],
        ]);

        $target = WorkspaceMember::query()
            ->where('workspace_id', $workspaceModel->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        abort_if($target->role === WorkspaceMember::OWNER, 422, 'The owner role cannot be changed.');
        $previous = $target->role;
        // A new role starts with nothing extra, rather than with an old set.
        $target->update(['role' => $data['role'], ...($previous !== $data['role'] ? ['permissions' => null] : [])]);

        $audit->record('member.role_changed', $workspaceModel, $request->user(), [
            'member_id' => $user->id,
            'from' => $previous,
            'to' => $target->role,
        ], $user, $request);
        $ably->announce($workspaceModel->id, 'member.changed');

        return response()->json([
            'member' => [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $target->role,
            ],
        ]);
    }

    /** Extra access for one person, on top of the role. The list sent replaces the one before. */
    public function updatePermissions(Request $request, string $workspace, User $user, AuditLogger $audit, AblyPublisher $ably)
    {
        $this->requireOwner($request);
        $workspaceModel = $this->workspace($request);
        $data = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in(Permissions::ALL)],
        ]);

        $target = WorkspaceMember::query()
            ->where('workspace_id', $workspaceModel->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        abort_if($target->role === WorkspaceMember::OWNER, 422, 'The owner already has every permission.');
        abort_if(array_diff($data['permissions'], Permissions::givenTo($target->role)) !== [], 422, 'An admin already has that. Only payroll and approving documents are given to admins separately.');
        $previous = $target->grantedPermissions();
        $next = Permissions::normalize($data['permissions']);

        if ($next !== $previous) {
            $target->update(['permissions' => $next ?: null]);
            $audit->record('member.permissions_changed', $workspaceModel, $request->user(), [
                'member_id' => $user->id,
                'from' => $previous,
                'to' => $next,
            ], $user, $request);
            $ably->announce($workspaceModel->id, 'member.changed');
        }

        return response()->json([
            'member' => [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $target->role,
                'permissions' => $next,
            ],
        ]);
    }

    public function revokeInvitation(Request $request, string $workspace, Invitation $invitation, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::PEOPLE_INVITE);
        abort_unless($invitation->workspace_id === $this->workspace($request)->id, 404);
        abort_if($invitation->role !== WorkspaceMember::MEMBER && ! $this->membership($request)->managesOffice(), 403, 'Only the owner or an admin can revoke that invite.');
        $audit->record('invitation.revoked', $this->workspace($request), $request->user(), [
            'email' => $invitation->email,
        ], $invitation, $request);
        $invitation->delete();

        return response()->json(['ok' => true]);
    }

    /**
     * Emails the person a link to choose a new password. Whoever asks never sees it: with it they
     * could sign in as this person. An account that is only here is signed out as well, and its old
     * password stops working. One that is also in another workspace is not this one's to lock.
     */
    public function resetPassword(Request $request, string $workspace, User $user, AuditLogger $audit)
    {
        $workspaceModel = $this->workspace($request);
        $this->managed($request, $user);
        $signOut = $user->allWorkspaces()->count() === 1;

        try {
            // Sent before anything changes: without the email they would be locked out for nothing.
            $status = PasswordBroker::sendResetLink(['email' => $user->email], function (User $user, string $token) use ($workspaceModel, $signOut) {
                $url = rtrim((string) config('app.url'), '/').'/login?mode=reset&token='.urlencode($token).'&email='.urlencode($user->email);
                Mail::to($user->email)->send(new PasswordResetByWorkspaceMail($workspaceModel->name, $url, $signOut));
            });
        } catch (\Throwable $exception) {
            report($exception);
            // Or trying again would be refused as too soon.
            PasswordBroker::deleteToken($user);

            return response()->json(['message' => 'The email could not be sent, so nothing was changed. Try again in a moment.'], 503);
        }

        if ($status === PasswordBroker::RESET_THROTTLED) {
            return response()->json(['message' => 'A link was sent to '.$user->email.' less than a minute ago. Wait a moment before sending another.'], 429);
        }
        abort_unless($status === PasswordBroker::RESET_LINK_SENT, 422, 'The link could not be sent.');

        if ($signOut) {
            DB::transaction(function () use ($user) {
                // Browser sessions end by themselves: each one is tied to the password it began with.
                $user->forceFill(['password' => Str::random(64), 'remember_token' => Str::random(60)])->save();
                $user->tokens()->delete();
                DevicePushToken::query()->where('user_id', $user->id)->delete();
                PushSubscription::query()->where('user_id', $user->id)->delete();
            });
        }

        $audit->record('member.password_reset', $workspaceModel, $request->user(), ['member_id' => $user->id, 'signed_out' => $signOut], $user, $request);

        return response()->json(['ok' => true, 'email' => $user->email, 'signed_out' => $signOut]);
    }

    /** The workspace closes for them at once. They stay a member, and everything of theirs stays as it is. */
    public function revokeAccess(Request $request, string $workspace, User $user, AuditLogger $audit, AblyPublisher $ably, CallService $calls)
    {
        $workspaceModel = $this->workspace($request);
        $target = $this->managed($request, $user);

        if ($target->access_revoked_at === null) {
            $target->update(['access_revoked_at' => now()]);
            if ($user->current_workspace_id === $workspaceModel->id) {
                $user->forceFill(['current_workspace_id' => null])->saveQuietly();
            }
            $calls->leaveAll($workspaceModel, $user);
            $audit->record('member.access_revoked', $workspaceModel, $request->user(), ['member_id' => $user->id], $user, $request);
            $ably->announce($workspaceModel->id, 'member.changed');
        }

        return response()->json(['ok' => true, 'access_revoked' => true]);
    }

    public function restoreAccess(Request $request, string $workspace, User $user, AuditLogger $audit, AblyPublisher $ably)
    {
        $workspaceModel = $this->workspace($request);
        $target = $this->managed($request, $user);

        if ($target->access_revoked_at !== null) {
            $target->update(['access_revoked_at' => null]);
            $audit->record('member.access_restored', $workspaceModel, $request->user(), ['member_id' => $user->id], $user, $request);
            // Keys of conversations that began while they were out.
            $ably->announce($workspaceModel->id, 'keys.needed');
            $ably->announce($workspaceModel->id, 'member.changed');
        }

        return response()->json(['ok' => true, 'access_revoked' => false]);
    }

    /** Someone else's membership that the person asking may close, reopen or reset. */
    private function managed(Request $request, User $user): WorkspaceMember
    {
        $target = WorkspaceMember::query()
            ->where('workspace_id', $this->workspace($request)->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        abort_if($target->user_id === $request->user()->id, 422, 'You cannot do this to yourself.');
        abort_if($target->role === WorkspaceMember::OWNER, 422, 'This cannot be done to the owner.');
        $this->assertStandsAbove($this->membership($request), $target);

        return $target;
    }

    /** The same people who may remove someone: the owner, admins for members, and `people.remove` for members without extra access. */
    private function assertStandsAbove(WorkspaceMember $actor, WorkspaceMember $target): void
    {
        abort_unless($actor->allows(Permissions::PEOPLE_REMOVE), 403, 'You do not have permission to do that.');
        abort_if($actor->role !== WorkspaceMember::OWNER && $target->role !== WorkspaceMember::MEMBER, 403, 'Only the owner can do that to an admin.');
        abort_if(! $actor->managesOffice() && $target->grantedPermissions() !== [], 403, 'Only the owner or an admin can do that to someone with extra access.');
    }

    public function destroy(Request $request, string $workspace, User $user, AuditLogger $audit, AblyPublisher $ably, LeaveService $leave, FileMover $files, BiotimeCommands $machine, SupplyRequests $supplies, Letters $letters, EmployeeDocuments $documents)
    {
        $block = (bool) ($request->validate(['block_on_machine' => ['sometimes', 'boolean']])['block_on_machine'] ?? true);
        $workspaceModel = $this->workspace($request);
        $actor = $this->membership($request);
        $target = WorkspaceMember::query()
            ->where('workspace_id', $workspaceModel->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        abort_if($target->role === WorkspaceMember::OWNER, 422, 'The owner stays with the workspace.');

        $self = $actor->user_id === $user->id;

        if (! $self) {
            $this->assertStandsAbove($actor, $target);
        }

        $onMachine = DB::transaction(function () use ($request, $workspaceModel, $user, $target, $leave, $machine, $block, $supplies, $letters, $documents) {
            $channelIds = $workspaceModel->channels()->pluck('id');
            DB::table('channel_user')->where('user_id', $user->id)->whereIn('channel_id', $channelIds)->delete();
            $target->delete();
            $leave->removePerson($workspaceModel, $user, $request->user());
            $supplies->personLeft($workspaceModel, $user);
            $letters->personLeft($workspaceModel, $user);
            $documents->personLeft($workspaceModel, $user);
            // Their machine punches stay with the company, but no longer make days here.
            $onMachine = $machine->personLeft($workspaceModel, $user, $request->user(), $block);
            // What they earned stays with the company, and a final settlement can still be made.
            PayAccount::query()->where('workspace_id', $workspaceModel->id)->where('user_id', $user->id)->whereNull('left_on')
                ->update(['left_on' => $today = now()->timezone($workspaceModel->timezone)->toDateString()]);
            // For the list of former employees. The rest of their record stays as it is.
            EmployeeRecord::query()->updateOrCreate(['workspace_id' => $workspaceModel->id, 'user_id' => $user->id], ['left_on' => $today]);

            if ($user->current_workspace_id === $workspaceModel->id) {
                $user->forceFill(['current_workspace_id' => null])->save();
            }

            return $onMachine;
        });

        // Their photo is theirs. The company they left does not keep it.
        defer(fn () => $files->takeOutPhoto($user, $workspaceModel->id));

        $audit->record($self ? 'member.left' : 'member.removed', $workspaceModel, $request->user(), [
            'member_id' => $user->id,
            'role' => $target->role,
        ], $user, $request);
        $ably->announce($workspaceModel->id, 'member.changed');
        // What they still have is listed as to be returned from now on.
        if (Asset::query()->where('workspace_id', $workspaceModel->id)->where('user_id', $user->id)->exists()) {
            $ably->announce($workspaceModel->id, 'assets.changed');
        }

        return response()->json(['ok' => true, 'machine' => $onMachine]);
    }
}
