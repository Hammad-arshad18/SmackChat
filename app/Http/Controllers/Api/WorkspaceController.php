<?php

namespace App\Http\Controllers\Api;

use App\Models\AssistantSetting;
use App\Models\AttendanceConnector;
use App\Models\Office;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AblyPublisher;
use App\Services\Assets\AssetService;
use App\Services\AuditLogger;
use App\Services\CallIceServers;
use App\Services\ChatFiles;
use App\Services\Feed\Feed;
use App\Services\FileStore;
use App\Services\Hr\HrStatus;
use App\Services\OfficePresence;
use App\Services\Payroll\PayrollStatus;
use App\Services\Recruitment\Recruitment;
use App\Services\Supplies\SupplyRequests;
use App\Services\WorkspaceProvisioner;
use App\Support\Permissions;
use App\Support\UploadRules;
use Illuminate\Http\Request;

class WorkspaceController extends ApiController
{
    public function index(Request $request)
    {
        return response()->json([
            'workspaces' => $this->userPayload($request->user())['workspaces'],
        ]);
    }

    public function store(Request $request, WorkspaceProvisioner $provisioner)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'timezone' => ['nullable', 'timezone:all'],
        ]);

        $workspace = $provisioner->create(
            $request->user(),
            $data['name'],
            $data['timezone'] ?? $request->user()->timezone
        );

        return response()->json(['slug' => $workspace->slug], 201);
    }

    public function show(Request $request, AblyPublisher $ably)
    {
        $workspace = $this->workspace($request);
        $seats = $workspace->members()->count();
        // Today's, which special hours can make shorter. The normal ones are in the schedule.
        $today = now()->timezone($workspace->timezone)->toDateString();
        $hours = $workspace->hoursOn($today);

        return response()->json([
            'workspace' => [
                'id' => $workspace->id,
                'name' => $workspace->name,
                'slug' => $workspace->slug,
                'logo_url' => $workspace->logoUrl(),
                'paper' => $workspace->paperDetails(),
                'timezone' => $workspace->timezone,
                'plan' => $workspace->plan,
                'role' => $this->membership($request)->role,
                'permissions' => $this->membership($request)->effectivePermissions(),
                'standard_day_minutes' => $workspace->standardDayMinutes($today),
                'break_allowance_minutes' => $hours['break_allowance_minutes'],
                'window_minutes' => $workspace->windowMinutes($today),
                'retention_days' => config('smackchat.retention_days'),
                'archive_price_cents' => config('smackchat.archive_price_cents'),
                'seats' => $seats,
                'monthly_cents' => $seats * config('smackchat.archive_price_cents'),
                'work_start' => $workspace->clockLabel($hours['work_start']),
                'work_end' => $workspace->clockLabel($hours['work_end']),
                'hours_name' => $hours['name'],
                'work_days' => $workspace->work_days,
                'attendance' => $this->attendanceFor($workspace, $request->user()),
                'location_restricted' => (bool) $workspace->location_restricted,
                'location_mode' => app(OfficePresence::class)->mode($workspace),
                'location_guards_login' => (bool) $workspace->location_guards_login,
                'location_latitude' => $workspace->location_latitude,
                'location_longitude' => $workspace->location_longitude,
                'location_radius_m' => (int) ($workspace->location_radius_m ?? 250),
                'location_allowed_ips' => array_values($workspace->location_allowed_ips ?? []),
                'plan_activated_at' => optional($workspace->plan_activated_at)?->toIso8601String(),
                'realtime' => $ably->status($workspace),
                'assistant' => AssistantSetting::for($workspace)->status(),
                'payroll' => app(PayrollStatus::class)->status($workspace, $this->membership($request)),
                'assets' => app(AssetService::class)->status($workspace, $this->membership($request)),
                'supplies' => app(SupplyRequests::class)->status($workspace, $this->membership($request)),
                'hr' => app(HrStatus::class)->status($workspace),
                'feed' => app(Feed::class)->status($workspace, $this->membership($request)),
                'recruitment' => app(Recruitment::class)->status($workspace, $this->membership($request), $request->user()),
                'uploads' => [
                    'direct' => app(ChatFiles::class)->direct($workspace),
                    'types' => UploadRules::limits(),
                ],
                'calls' => [
                    'limit' => $workspace->callLimit(),
                    // Whether a channel can be called, not only a person.
                    'channels' => (bool) config('smackchat.channel_calls'),
                    'group_enabled' => $workspace->plan === 'archive',
                    'ice_servers' => app(CallIceServers::class)->all(),
                ],
            ],
        ]);
    }

    /** How this person punches: the type of their own office. */
    private function attendanceFor(Workspace $workspace, User $user): array
    {
        $office = $workspace->officeOf($user);

        return [
            'type' => $office?->attendance_type ?? Office::APP,
            'office' => $office ? ['id' => $office->id, 'name' => $office->name] : null,
            // Whether an office here has ever been given a connector: only then is there a machine export.
            'has_machines' => AttendanceConnector::query()->where('workspace_id', $workspace->id)->exists(),
        ];
    }

    public function update(Request $request, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::WORKSPACE_MANAGE);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'timezone' => ['required', 'timezone:all'],
        ]);

        $workspace = $this->workspace($request);
        $before = ['name' => $workspace->name, 'timezone' => $workspace->timezone];
        $workspace->update($data);

        $audit->record('workspace.updated', $workspace, $request->user(), [
            'before' => $before,
            'after' => $data,
        ], $workspace, $request);

        return $this->show($request, app(AblyPublisher::class));
    }

    /** What stands at the head of the company's papers: letters, gate passes and supplies forms. */
    public function updatePaper(Request $request, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::WORKSPACE_MANAGE);
        $data = $request->validate([
            'address' => ['nullable', 'string', 'max:240'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:120'],
            'website' => ['nullable', 'string', 'max:120'],
            'registration' => ['nullable', 'string', 'max:80'],
        ]);
        $workspace = $this->workspace($request);
        $workspace->forceFill(['paper_details' => array_filter($data, filled(...))])->save();
        $audit->record('workspace.paper_changed', $workspace, $request->user(), ['fields' => array_keys($data)], $workspace, $request);

        return $this->show($request, app(AblyPublisher::class));
    }

    public function updateLogo(Request $request, AuditLogger $audit, FileStore $files)
    {
        $this->requirePermission($request, Permissions::WORKSPACE_MANAGE);
        $data = $request->validate([
            'logo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
        ]);

        $workspace = $this->workspace($request);
        [$oldDisk, $oldPath] = [$workspace->logo_disk, $workspace->logo_path];
        $extension = $files->imageExtension($data['logo']);
        $disk = $files->diskFor($workspace);
        $path = FileStore::newPath('logos/'.$workspace->id, $extension);
        $files->keep($disk, $path, $data['logo'], UploadRules::mime($extension), fn () => $workspace->forceFill(['logo_disk' => $disk, 'logo_path' => $path])->save());

        if ($oldPath) {
            $files->eraseOrRemember($oldDisk, $oldPath, $workspace->id);
        }

        $audit->record('workspace.logo_changed', $workspace, $request->user(), [], $workspace, $request);

        return $this->show($request, app(AblyPublisher::class));
    }

    public function destroyLogo(Request $request, AuditLogger $audit, FileStore $files)
    {
        $this->requirePermission($request, Permissions::WORKSPACE_MANAGE);
        $workspace = $this->workspace($request);
        [$oldDisk, $oldPath] = [$workspace->logo_disk, $workspace->logo_path];
        $workspace->forceFill(['logo_disk' => FileStore::LOCAL, 'logo_path' => null])->save();

        if ($oldPath) {
            $files->eraseOrRemember($oldDisk, $oldPath, $workspace->id);
        }

        $audit->record('workspace.logo_removed', $workspace, $request->user(), [], $workspace, $request);

        return $this->show($request, app(AblyPublisher::class));
    }

    public function logo(Request $request, FileStore $files)
    {
        $workspace = $this->workspace($request);
        abort_unless($workspace->logo_path, 404);

        $etag = '"'.sha1($workspace->id.'|'.$workspace->logo_path.'|'.$workspace->updated_at).'"';

        if ($request->headers->get('If-None-Match') === $etag) {
            return response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => 'private, max-age=604800',
            ]);
        }

        return $files->image($workspace->logo_disk, $workspace->logo_path, [
            'Cache-Control' => 'private, max-age=604800',
            'ETag' => $etag,
        ]);
    }
}
