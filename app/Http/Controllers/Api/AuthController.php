<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\KeepsAvatars;
use App\Http\Controllers\Api\Concerns\SignsPeopleIn;
use App\Mail\RegistrationCodeMail;
use App\Models\Asset;
use App\Models\AssetFile;
use App\Models\AssistantAction;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Attachment;
use App\Models\AttachmentUpload;
use App\Models\AttendanceDay;
use App\Models\AttendanceIdentity;
use App\Models\AttendancePunch;
use App\Models\CandidateFile;
use App\Models\EmployeeDocument;
use App\Models\EmployeeRecord;
use App\Models\ExpenseClaim;
use App\Models\FeedComment;
use App\Models\FeedPost;
use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Models\Letter;
use App\Models\Message;
use App\Models\PayslipDesign;
use App\Models\PollVote;
use App\Models\PushSubscription;
use App\Models\RegistrationChallenge;
use App\Models\StorageBucket;
use App\Models\SupplyRequest;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\AuditLogger;
use App\Services\BiotimeCommands;
use App\Services\ChatFiles;
use App\Services\EmployeeDocuments;
use App\Services\Feed\FeedNotices;
use App\Services\Feed\FeedPosts;
use App\Services\FileStore;
use App\Services\OfficePresence;
use App\Services\Payroll\PayrollExport;
use App\Services\Recruitment\Recruitment;
use App\Services\Supplies\SupplyRequests;
use App\Services\WorkspaceProvisioner;
use App\Support\OpaqueId;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AuthController extends ApiController
{
    use KeepsAvatars;
    use SignsPeopleIn;

    public function register(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'workspace_name' => ['required', 'string', 'max:80'],
            'timezone' => ['nullable', 'timezone:all'],
        ]);

        $email = strtolower($data['email']);
        $code = $this->makeCode();
        $challenge = RegistrationChallenge::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => $data['name'],
                'password' => $data['password'],
                'workspace_name' => $data['workspace_name'],
                'timezone' => $data['timezone'] ?? 'UTC',
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes(10),
                'attempts' => 0,
                'verified_at' => null,
            ]
        );

        defer(fn () => Mail::to($email)->send(new RegistrationCodeMail($code)));

        return response()->json([
            'pending' => true,
            'email' => $email,
            'expires_at' => $challenge->expires_at->toIso8601String(),
            'message' => 'A six-digit verification code is on its way to '.$email.'.',
        ], 202);
    }

    public function verifyRegistration(Request $request, WorkspaceProvisioner $provisioner)
    {
        $result = $this->completeRegistration($request, $provisioner);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        [$user, $workspace] = $result;
        $this->establishSession($request, $user);

        return response()->json([
            'user' => $this->userPayload($user->fresh()),
            'workspace_slug' => $workspace->slug,
        ], 201);
    }

    public function resendRegistrationCode(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email']]);
        $email = strtolower($data['email']);
        $challenge = RegistrationChallenge::query()->where('email', $email)->latest('id')->first();

        if (! $challenge) {
            return response()->json(['message' => 'Start a new workspace registration first.'], 422);
        }

        $code = $this->issueCode($challenge);
        defer(fn () => Mail::to($email)->send(new RegistrationCodeMail($code)));

        return response()->json([
            'pending' => true,
            'email' => $email,
            'expires_at' => $challenge->expires_at->toIso8601String(),
            'message' => 'A fresh code is on its way.',
        ]);
    }

    private function issueCode(RegistrationChallenge $challenge): string
    {
        $code = $this->makeCode();
        $challenge->forceFill([
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(10),
            'attempts' => 0,
        ])->save();

        return $code;
    }

    private function makeCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    public function login(Request $request)
    {
        $user = $this->checkCredentials($request);

        if ($user instanceof JsonResponse) {
            return $user;
        }

        $this->establishSession($request, $user);

        return response()->json([
            'user' => $this->userPayload($user->fresh()),
        ]);
    }

    public function forgotPassword(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email']]);
        $email = strtolower($data['email']);

        // Never reveal whether the address exists, and do not fail the
        // request when mail is briefly down. Deferred so a slow SMTP server
        // cannot stall the response.
        defer(function () use ($email): void {
            try {
                PasswordBroker::sendResetLink(['email' => $email]);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });

        return response()->json([
            'message' => 'If that email belongs to an account, a reset link is on its way.',
        ]);
    }

    public function resetPassword(Request $request)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:191'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);
        $location = $this->sharedLocation($request);

        $status = PasswordBroker::reset(
            [
                'email' => strtolower($data['email']),
                'password' => $data['password'],
                'password_confirmation' => $data['password_confirmation'] ?? $data['password'],
                'token' => $data['token'],
            ],
            function (User $user, string $password) use ($request, $location): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                // A reset signs every other device out.
                $user->tokens()->delete();

                event(new PasswordReset($user));

                // The new password stands either way, but a reset link must
                // not be a way past an office that guards sign-in.
                if (app(OfficePresence::class)->maySignIn($user, $location, $request->ip())) {
                    $this->establishSession($request, $user);
                }
            }
        );

        if ($status !== PasswordBroker::PASSWORD_RESET) {
            return response()->json(['message' => __($status)], 422);
        }

        return response()->json([
            'ok' => true,
            'user' => $request->user() ? $this->userPayload($request->user()->fresh()) : null,
        ]);
    }

    public function logout(Request $request)
    {
        // A phone signs out with its bearer token; take that token with it.
        $this->revokeBearerToken($request);
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Personal data export. Message bodies that were sealed end-to-end are
     * included as ciphertext; the browser is the only place they can be read.
     */
    public function export(Request $request)
    {
        $user = $request->user();
        $limit = 5000;

        $messages = Message::query()
            ->with('channel:id,workspace_id,slug,name')
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();

        $truncated = $messages->count() > $limit;
        $messages = $messages->take($limit);

        $days = AttendanceDay::query()
            ->where('user_id', $user->id)
            ->orderBy('work_date')
            ->get();

        $payload = [
            'exported_at' => now()->toIso8601String(),
            'profile' => $this->userPayload($user->fresh()),
            'workspaces' => $user->allWorkspaces()->orderBy('name')->get()->map(fn (Workspace $workspace) => [
                'name' => $workspace->name,
                'slug' => $workspace->slug,
                'role' => $workspace->pivot->role,
                'joined_at' => optional($workspace->pivot->created_at)?->toIso8601String(),
            ])->values(),
            'messages' => $messages->map(fn (Message $message) => [
                'ref' => OpaqueId::encode($message->id),
                'channel' => $message->channel?->slug,
                'cipher' => $message->cipher,
                'ciphertext' => $message->ciphertext,
                'created_at' => optional($message->created_at)?->toIso8601String(),
                'edited_at' => optional($message->edited_at)?->toIso8601String(),
                'deleted' => $message->deleted_at !== null,
            ])->values(),
            'messages_truncated' => $truncated,
            'poll_votes' => PollVote::query()
                ->with(['poll:id,message_id', 'option:id,key'])
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (PollVote $vote) => [
                    'message_ref' => OpaqueId::encode($vote->poll->message_id),
                    'option' => $vote->option->key,
                    'created_at' => $vote->created_at?->toIso8601String(),
                ]),
            'attendance' => $days->map(fn (AttendanceDay $day) => [
                'date' => $day->work_date?->toDateString(),
                'status' => $day->status,
                'check_in_at' => optional($day->check_in_at)?->toIso8601String(),
                'check_out_at' => optional($day->check_out_at)?->toIso8601String(),
                'work_minutes' => (int) $day->work_minutes,
                'break_minutes' => (int) $day->break_minutes,
            ])->values(),
            'machine_punches' => AttendancePunch::query()
                ->whereIn('attendance_identity_id', AttendanceIdentity::query()->where('user_id', $user->id)->select('id'))
                ->orderBy('punched_at')
                ->get()
                ->map(fn (AttendancePunch $punch) => ['punched_at' => $punch->punched_at->toIso8601String()]),
            'employee_details' => EmployeeRecord::query()
                ->whereIn('workspace_id', $user->allWorkspaces()->select('workspaces.id'))
                ->where('user_id', $user->id)
                ->get()
                ->map(fn (EmployeeRecord $record) => ['workspace_id' => $record->workspace_id, ...$record->details()]),
            'payroll' => app(PayrollExport::class)->of($user),
            'assets' => Asset::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Asset $asset) => [
                    'workspace_id' => $asset->workspace_id,
                    'tag' => $asset->tag,
                    'name' => $asset->name,
                    'serial' => $asset->serial,
                    'since' => $asset->held_since?->toDateString(),
                ]),
            // What they wrote on a company feed. The pictures and documents are named, not included.
            'feed_posts' => FeedPost::query()
                ->with('files:id,feed_post_id,original_name')
                ->where('user_id', $user->id)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get()
                ->map(fn (FeedPost $post) => [
                    'workspace_id' => $post->workspace_id,
                    'text' => $post->text(),
                    'files' => $post->files->pluck('original_name'),
                    'created_at' => $post->created_at?->toIso8601String(),
                    // Written and not posted yet.
                    'scheduled_for' => $post->publish_at?->toIso8601String(),
                ]),
            'feed_comments' => FeedComment::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (FeedComment $comment) => [
                    'post_ref' => OpaqueId::encode($comment->feed_post_id),
                    'text' => $comment->body,
                    'created_at' => $comment->created_at?->toIso8601String(),
                ]),
            'supply_requests' => SupplyRequest::query()
                ->with('items')
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (SupplyRequest $supply) => [
                    'workspace_id' => $supply->workspace_id,
                    'number' => $supply->number,
                    'status' => $supply->status,
                    'requested_on' => $supply->requested_on->toDateString(),
                    'department' => $supply->department,
                    'items' => $supply->items->map->only(['name', 'quantity', 'urgency', 'remarks']),
                    'decision_note' => $supply->decision_note,
                ]),
            // Not one that HR chose to keep to itself: that would be the back door to it.
            'letters' => Letter::query()
                ->where('user_id', $user->id)
                ->where('shared', true)
                ->orderBy('id')
                ->get()
                ->map(fn (Letter $letter) => [
                    'workspace_id' => $letter->workspace_id,
                    'name' => $letter->name,
                    'number' => $letter->number,
                    'status' => $letter->status,
                    'addressed_to' => $letter->addressed_to,
                    'purpose' => $letter->purpose,
                    'body' => $letter->body,
                    'decided_at' => $letter->decided_at?->toIso8601String(),
                ]),
            'leave_requests' => LeaveRequest::query()
                ->with(['type', 'days'])
                ->where('user_id', $user->id)
                ->orderBy('start_date')
                ->get()
                ->map(fn (LeaveRequest $leave) => [
                    'workspace_id' => $leave->workspace_id,
                    'type' => $leave->type->name,
                    'start_date' => $leave->start_date->toDateString(),
                    'end_date' => $leave->end_date->toDateString(),
                    'half' => $leave->half,
                    'status' => $leave->status,
                    'reason' => $leave->reason,
                    'note' => $leave->note,
                    'days' => $leave->days->map(fn (LeaveDay $day) => ['date' => $day->date->toDateString(), 'days' => $day->units / 2, 'paid' => $day->paid_units / 2]),
                ]),
            'assistant_conversations' => AssistantConversation::query()
                ->with('messages.actions')
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (AssistantConversation $conversation) => [
                    'workspace_id' => $conversation->workspace_id,
                    'title' => $conversation->title,
                    'messages' => $conversation->messages->map(fn (AssistantMessage $message) => [
                        'role' => $message->role,
                        'text' => $message->body,
                        'suggestions' => $message->actions->map(fn (AssistantAction $action) => ['title' => $action->details['title'], 'status' => $action->currentStatus()]),
                        'created_at' => $message->created_at?->toIso8601String(),
                    ]),
                ]),
            'push_subscriptions' => PushSubscription::query()->where('user_id', $user->id)->count(),
        ];

        return response()->json($payload, 200, [
            'Content-Disposition' => 'attachment; filename="smackchat-export-'.$user->id.'.json"',
        ]);
    }

    /**
     * Delete the account. Workspaces where this person is the only member go
     * with it; workspaces they share must be handed over first.
     */
    public function destroy(Request $request, AuditLogger $audit, FileStore $store, BiotimeCommands $machine, SupplyRequests $supplies, FeedPosts $feed, FeedNotices $feedNotices, EmployeeDocuments $employeeDocuments, Recruitment $recruitment)
    {
        $data = $request->validate(['password' => ['required', 'string']]);
        $user = $request->user();

        if (! Hash::check($data['password'], $user->password)) {
            return response()->json(['message' => 'That password is not correct.'], 422);
        }

        $ownedAlone = Workspace::query()
            ->where('owner_id', $user->id)
            ->whereDoesntHave('members', fn ($query) => $query->where('users.id', '!=', $user->id))
            ->get();

        $ownedWithOthers = Workspace::query()
            ->where('owner_id', $user->id)
            ->whereHas('members', fn ($query) => $query->where('users.id', '!=', $user->id))
            ->exists();

        if ($ownedWithOthers) {
            return response()->json([
                'message' => 'Hand the workspace to another owner before deleting your account.',
            ], 422);
        }

        // The rows go with the account or the workspace; the files have to be told.
        $documents = EmployeeDocument::query()
            ->where('user_id', $user->id)
            ->orWhereIn('workspace_id', $ownedAlone->modelKeys())
            ->get(['disk', 'path']);
        $receipts = ExpenseClaim::query()->whereNotNull('path')
            ->where(fn ($query) => $query->where('user_id', $user->id)->orWhereIn('workspace_id', $ownedAlone->modelKeys()))
            ->get(['disk', 'path']);
        $theirs = fn ($query) => $query
            ->where('user_id', $user->id)
            ->orWhereHas('channel', fn ($channels) => $channels->whereIn('workspace_id', $ownedAlone->modelKeys()));
        $files = $theirs(Attachment::query())->get(['disk', 'path'])
            ->toBase()
            ->concat($theirs(AttachmentUpload::query())->get(['disk', 'path']))
            ->concat($documents)
            ->concat($receipts)
            ->concat(AssetFile::query()->whereIn('workspace_id', $ownedAlone->modelKeys())->get(['disk', 'path']))
            ->concat(CandidateFile::query()->whereIn('workspace_id', $ownedAlone->modelKeys())->get(['disk', 'path']))
            ->concat(PayslipDesign::query()->whereIn('workspace_id', $ownedAlone->modelKeys())->get(['disk', 'path']))
            ->map(fn ($file) => [$file->disk, $file->path])
            ->concat($ownedAlone->where('logo_path', '!=', null)->map(fn (Workspace $workspace) => [$workspace->logo_disk, $workspace->logo_path]))
            ->when($user->avatar_path, fn ($files) => $files->push([$user->avatar_disk ?: FileStore::LOCAL, $user->avatar_path]))
            ->all();

        $feeds = DB::transaction(function () use ($user, $ownedAlone, $files, $store, $machine, $supplies, $feed, $employeeDocuments, $recruitment): array {
            // Documents of theirs that waited for approval go with the rest.
            $employeeDocuments->accountGoing($user);
            // What companies kept about them as a candidate, the files included.
            $recruitment->accountGoing($user);
            // There may be thousands, more than one request can delete. What it does not get to goes at night,
            // and the keys of the company's bucket are kept until then.
            $store->rememberToDelete($files);
            // What they posted on a feed goes with them, and says so to the pages that have it open.
            $feeds = $feed->accountGoing($user, $ownedAlone->modelKeys());
            StorageBucket::query()->whereIn('workspace_id', $ownedAlone->modelKeys())->update(['active' => false]);

            foreach ($ownedAlone as $workspace) {
                $workspace->delete();
            }

            // The companies they were in: the attendance machine has to forget them too.
            foreach ($user->allWorkspaces()->get() as $workspace) {
                $machine->personLeft($workspace, $user, $user);
                $supplies->personLeft($workspace, $user);
                $recruitment->personLeft($workspace, $user);
            }

            $user->tokens()->delete();
            $user->forceFill(['current_workspace_id' => null])->saveQuietly();
            $user->delete();

            return $feeds;
        });

        foreach ($feeds as $workspaceId) {
            $feedNotices->changed($workspaceId);
        }

        defer(fn () => $store->sweep());

        $audit->record('account.deleted', null, null, [
            'email' => $user->email,
            'user_id' => $user->id,
            'owned_workspaces_removed' => $ownedAlone->pluck('slug')->all(),
        ], null, $request);

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['ok' => true]);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        if (! $user->last_seen_at || $user->last_seen_at->lt(now()->subMinute())) {
            $user->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return response()->json([
            'user' => $this->userPayload($user->fresh()),
        ]);
    }

    public function updateProfile(Request $request, AblyPublisher $ably)
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'title' => ['nullable', 'string', 'max:80'],
            'timezone' => ['sometimes', 'timezone:all'],
            'status_text' => ['nullable', 'string', 'max:60'],
            'status_emoji' => ['nullable', 'string', 'max:12'],
            'read_receipts' => ['sometimes', 'boolean'],
            // Keys of resources/js/lib/menu.js. The browser leaves out those it does not know.
            'menu' => ['sometimes', 'nullable', 'array', 'max:40'],
            'menu.*' => ['string', 'max:20', 'regex:/^[a-z]+$/', 'distinct'],
            'welcome_seen' => ['sometimes', 'integer', 'between:1,'.User::WELCOME],
        ]);

        $request->user()->update($data);
        // Nobody else sees how someone arranged their menu, or whether they closed the welcome.
        if (array_diff(array_keys($data), ['menu', 'welcome_seen']) !== []) {
            $ably->announce($request->user()->workspaces()->pluck('workspaces.id'), 'member.changed');
        }

        return response()->json([
            'user' => $this->userPayload($request->user()->fresh()),
        ]);
    }

    public function updateAvatar(Request $request, AblyPublisher $ably)
    {
        $user = $request->user();
        $this->storeAvatar($request, $user, $user->currentWorkspace);
        $ably->announce($request->user()->workspaces()->pluck('workspaces.id'), 'member.changed');

        return response()->json([
            'user' => $this->userPayload($user->fresh()),
        ]);
    }

    public function destroyAvatar(Request $request, AblyPublisher $ably)
    {
        $user = $request->user();
        $this->clearAvatar($user);
        $ably->announce($request->user()->workspaces()->pluck('workspaces.id'), 'member.changed');

        return response()->json([
            'user' => $this->userPayload($user->fresh()),
        ]);
    }

    public function avatar(Request $request, User $user, ChatFiles $files)
    {
        abort_unless($this->sharesWorkspace($request->user(), $user), 403);
        abort_unless($user->avatar_path, 404);

        $etag = '"'.sha1($user->id.'|'.$user->avatar_path).'"';

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => 'private, max-age=604800',
            ]);
        }

        return $files->avatar($user, [
            'Cache-Control' => 'private, max-age=604800',
            'ETag' => $etag,
        ]);
    }

    public function heartbeat(Request $request)
    {
        $request->user()->forceFill(['last_seen_at' => now()])->save();

        return response()->json(['ok' => true]);
    }

    private function sharesWorkspace(User $viewer, User $subject): bool
    {
        if ($viewer->id === $subject->id) {
            return true;
        }

        $workspaceIds = $viewer->workspaces()->pluck('workspaces.id');

        return $subject->allWorkspaces()->whereIn('workspaces.id', $workspaceIds)->exists();
    }

    protected function establishSession(Request $request, User $user): void
    {
        $user->forceFill(['last_seen_at' => now()])->saveQuietly();

        if (! $request->hasSession()) {
            return;
        }

        Auth::login($user, true);
        $request->session()->regenerate();
    }
}
