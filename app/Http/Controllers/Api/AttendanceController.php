<?php

namespace App\Http\Controllers\Api;

use App\Models\AttendanceDay;
use App\Models\LeaveDay;
use App\Services\AblyPublisher;
use App\Services\AttendanceService;
use App\Services\AttendanceWorkbook;
use App\Services\AuditLogger;
use App\Services\LeaveCalendar;
use App\Services\MachineAttendance;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class AttendanceController extends ApiController
{
    public function today(Request $request, AttendanceService $attendance)
    {
        $day = $attendance->today($this->workspace($request), $request->user());

        return response()->json([
            'day' => $day ? $attendance->presentDay($day) : null,
        ]);
    }

    public function floor(Request $request, AttendanceService $attendance)
    {
        $workspace = $this->workspace($request);

        if (! $this->membership($request)->allows(Permissions::ATTENDANCE_VIEW)) {
            return response()->json(['rows' => []]);
        }

        $date = now()->timezone($workspace->timezone)->toDateString();

        $rows = AttendanceDay::query()
            ->with(['user', 'events', 'workspace', 'office.connector'])
            ->where('workspace_id', $workspace->id)
            ->whereDate('work_date', $date)
            ->orderBy('user_id')
            ->get();

        return response()->json([
            'date' => $date,
            'rows' => $attendance->presentDays($workspace, $rows),
        ]);
    }

    public function punch(Request $request, AttendanceService $attendance, MachineAttendance $machine, AblyPublisher $ably)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['check_in', 'break_in', 'break_out', 'check_out'])],
            // A punch the phone saved offline: how long ago it was pressed (phone clock), and its outbox id.
            'age_seconds' => ['nullable', 'integer', 'min:0'],
            'client_id' => ['nullable', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);

        $workspace = $this->workspace($request);
        $result = $attendance->punch(
            $workspace,
            $request->user(),
            $data['action'],
            $this->sharedLocation($request),
            $request->ip(),
            isset($data['age_seconds']) ? (int) $data['age_seconds'] : null,
            $data['client_id'] ?? null,
        );
        // Where the machine is used too, its punches and this one make the day together.
        if ($result['day']->source === 'both' && ! ($result['replayed'] ?? false)) {
            $result['day'] = $machine->combine($workspace, $request->user(), $result['day']);
        }
        $day = $attendance->presentDay($result['day']);
        if (! ($result['replayed'] ?? false)) {
            $ably->publishShift($workspace->id, $request->user()->id, $day);
            // Whoever watches the floor sees this punch without asking for it.
            $ably->announce($workspace->id, 'attendance.changed');
        }

        return response()->json([
            'day' => $day,
            'message' => $result['message'],
        ]);
    }

    /** A manager sets the times of a day. Later machine punches do not change it. */
    public function correct(Request $request, string $workspace, AttendanceDay $day, AttendanceService $attendance, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_CORRECT);
        $this->ownDay($request, $day);
        $data = $request->validate([
            'check_in_at' => ['required', 'date'],
            'check_out_at' => ['required', 'date', 'after:check_in_at'],
        ]);

        $before = ['check_in_at' => $day->check_in_at?->toIso8601String(), 'check_out_at' => $day->check_out_at?->toIso8601String()];
        $day = $attendance->correct($day, $request->user(), Carbon::parse($data['check_in_at']), Carbon::parse($data['check_out_at']));
        $audit->record('attendance.corrected', $this->workspace($request), $request->user(), [
            'member_id' => $day->user_id,
            'work_date' => $day->work_date->toDateString(),
            'before' => $before,
            'after' => ['check_in_at' => $day->check_in_at->toIso8601String(), 'check_out_at' => $day->check_out_at->toIso8601String()],
        ], $day, $request);

        return response()->json(['day' => $attendance->presentDay($day)]);
    }

    /** An imported day clashes with one SmackChat already had: keep ours, or take the machine's. */
    public function review(Request $request, string $workspace, AttendanceDay $day, AttendanceService $attendance, MachineAttendance $machine, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_CORRECT);
        $this->ownDay($request, $day);
        abort_unless($day->needs_review, 422, 'This day has nothing to review.');
        $use = $request->validate(['use' => ['required', Rule::in(['app', 'machine'])]])['use'];

        if ($use === 'machine') {
            $day = $machine->rebuild($this->workspace($request), $day->user, $day->work_date->toDateString(), true) ?? $day->fresh();
        } else {
            // Settled by a person, so another import does not ask again.
            $day->update(['needs_review' => false, 'corrected_at' => now(), 'corrected_by' => $request->user()->id]);
        }

        $audit->record('attendance.reviewed', $this->workspace($request), $request->user(), [
            'member_id' => $day->user_id,
            'work_date' => $day->work_date->toDateString(),
            'kept' => $use,
        ], $day, $request);

        return response()->json(['day' => $attendance->presentDay($day->load(['events', 'user', 'workspace']))]);
    }

    /** Every punch the attendance machine has for a day: your own day, or anyone's for those who see attendance. */
    public function touches(Request $request, string $workspace, AttendanceDay $day, MachineAttendance $machine)
    {
        $this->readableDay($request, $day);

        return response()->json(['touches' => $machine->touches($day)]);
    }

    private function readableDay(Request $request, AttendanceDay $day): void
    {
        $this->ownDay($request, $day);
        abort_unless($day->user_id === $request->user()->id || $this->membership($request)->allows(Permissions::ATTENDANCE_VIEW), 403);
    }

    private function ownDay(Request $request, AttendanceDay $day): void
    {
        abort_unless($day->workspace_id === $this->workspace($request)->id, 404);
    }

    public function month(Request $request, AttendanceService $attendance, LeaveCalendar $calendar)
    {
        [$start, $end] = $this->range($request);
        $workspace = $this->workspace($request);
        // `mine=1`: Today shows a person their own week, and does not need the whole team's month for it.
        $mine = (bool) ($request->validate(['mine' => ['sometimes', 'boolean']])['mine'] ?? false)
            || ! $this->membership($request)->allows(Permissions::ATTENDANCE_VIEW);
        $rows = $this->query($request, $start, $end)
            ->when($mine, fn ($query) => $query->where('user_id', $request->user()->id))
            ->get();
        $leave = $calendar->between($workspace, $start->toDateString(), $end->toDateString(), $mine ? $request->user()->id : null);

        return response()->json([
            'month' => $start->format('Y-m'),
            'rows' => $attendance->listDays($rows, $leave),
            // Days off have no attendance row, so they come on their own.
            'leave' => $leave->map(fn (LeaveDay $off) => ['user_id' => $off->user_id, 'date' => $off->date->toDateString(), ...$off->forAttendance()]),
        ]);
    }

    /** One day with its timeline: your own, or anyone's for those who see attendance. */
    public function show(Request $request, string $workspace, AttendanceDay $day, AttendanceService $attendance)
    {
        $this->readableDay($request, $day);

        return response()->json(['day' => $attendance->presentDay($day->load(['events', 'user', 'workspace', 'office.connector']))]);
    }

    public function export(Request $request, AttendanceWorkbook $workbook, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_EXPORT);
        [$start, $end] = $this->range($request);
        $workspace = $this->workspace($request);
        $rows = $this->query($request, $start, $end)->get();
        $filename = 'attendance-'.$workspace->slug.'-'.$start->format('Y-m').'.xlsx';
        $bytes = $workbook->render($workspace, $start, $end, $rows);

        $audit->record('attendance.exported', $workspace, $request->user(), [
            'month' => $start->format('Y-m'),
            'rows' => $rows->count(),
        ], null, $request);

        return response()->streamDownload(function () use ($bytes) {
            echo $bytes;
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function query(Request $request, Carbon $start, Carbon $end)
    {
        $query = AttendanceDay::query()
            ->with(['user', 'events', 'workspace', 'office.connector'])
            ->where('workspace_id', $this->workspace($request)->id)
            ->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])
            ->orderBy('work_date')
            ->orderBy('user_id');

        if (! $this->membership($request)->allows(Permissions::ATTENDANCE_VIEW)) {
            $query->where('user_id', $request->user()->id);
        }

        return $query;
    }

    private function range(Request $request): array
    {
        $month = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
        ])['month'] ?? now()->format('Y-m');

        $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfMonth();

        return [$start, $start->copy()->endOfMonth()];
    }
}
