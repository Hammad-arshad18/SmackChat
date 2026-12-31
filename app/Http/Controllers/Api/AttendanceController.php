<?php

namespace App\Http\Controllers\Api;

use App\Models\AttendanceDay;
use App\Models\LeaveDay;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\AblyPublisher;
use App\Services\AttendanceLedger;
use App\Services\AttendanceService;
use App\Services\AttendanceTally;
use App\Services\AttendanceWorkbook;
use App\Services\AuditLogger;
use App\Services\LeaveCalendar;
use App\Services\MachineAttendance;
use App\Services\MachineWorkbook;
use App\Services\ScheduleInspector;
use App\Services\TimeCardWorkbook;
use App\Support\LedgerFilter;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttendanceController extends ApiController
{
    private const MOST_EXPORTED = 5000;

    /** A time card has a row for every date, also the ones without attendance. */
    private const MOST_CARD_ROWS = 20000;

    private const MOST_PUNCHES = 100000;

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

    /**
     * A month of days: one person's with `user_id`, your own with `mine`. Someone who may not see
     * attendance always gets their own.
     */
    public function month(Request $request, AttendanceService $attendance, AttendanceLedger $ledger, LeaveCalendar $calendar, AttendanceTally $tally, ScheduleInspector $schedule)
    {
        $data = $request->validate([
            'mine' => ['sometimes', 'boolean'],
            'user_id' => ['sometimes', 'integer'],
        ]);
        $workspace = $this->workspace($request);
        [$start, $end] = $this->range($request);
        $person = match (true) {
            (bool) ($data['mine'] ?? false), ! $this->seesEveryone($request) => $request->user()->id,
            default => isset($data['user_id']) ? (int) $data['user_id'] : null,
        };
        $rows = $ledger->days($workspace, new LedgerFilter($start, $end, $person === null ? null : [$person]))
            ->orderBy('work_date')
            ->orderBy('user_id')
            ->get();
        $leave = $calendar->between($workspace, $start->toDateString(), $end->toDateString(), $person);

        return response()->json([
            'month' => $start->format('Y-m'),
            'rows' => $attendance->listDays($rows, $leave),
            'leave' => $this->presentLeave($leave),
            'calendar' => $schedule->calendar($workspace, $start, $end),
            // Working days this person neither came in nor was on leave: the date, and how much of it.
            'absent' => $person === null ? (object) [] : (object) $tally->absent(
                array_flip($schedule->workingDates($workspace, $start, $end)),
                now()->timezone($workspace->timezone)->toDateString(),
                WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $person)->first()?->created_at?->timezone($workspace->timezone)->toDateString(),
                $rows->mapWithKeys(fn (AttendanceDay $day) => [$day->work_date->toDateString() => true])->all(),
                $leave,
            ),
        ]);
    }

    /** One page of days, for any people, dates and status. */
    public function ledger(Request $request, AttendanceLedger $ledger)
    {
        $data = $request->validate([
            'sort' => ['sometimes', Rule::in(['date', 'person', 'worked', 'overtime'])],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', Rule::in([10, 25, 50, 100])],
        ]);

        return response()->json($ledger->page(
            $this->workspace($request),
            $this->filter($request),
            $data['sort'] ?? 'date',
            $data['direction'] ?? 'desc',
            (int) ($data['page'] ?? 1),
            (int) ($data['per_page'] ?? 25),
        ));
    }

    /** What those days add up to, for each person and each date. */
    public function summary(Request $request, AttendanceLedger $ledger, ScheduleInspector $schedule)
    {
        $filter = $this->filter($request);
        $summary = $ledger->summary($this->workspace($request), $filter);

        return response()->json([
            ...$summary,
            'leave' => $this->presentLeave($summary['leave']),
            'calendar' => $schedule->calendar($this->workspace($request), $filter->from, $filter->to),
        ]);
    }

    /** People who left and still have days or leave here, so they can be chosen. */
    public function former(Request $request)
    {
        $workspace = $this->workspace($request);

        if (! $this->seesEveryone($request)) {
            return response()->json(['people' => []]);
        }

        $people = User::query()
            ->where(fn ($known) => $known
                ->whereIn('id', AttendanceDay::query()->where('workspace_id', $workspace->id)->select('user_id'))
                ->orWhereIn('id', LeaveDay::query()->where('workspace_id', $workspace->id)->select('user_id')))
            ->whereNotIn('id', WorkspaceMember::query()->where('workspace_id', $workspace->id)->select('user_id'))
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'avatar_color']);

        return response()->json(['people' => $people->map(fn (User $person) => [
            'id' => $person->id,
            'ref' => OpaqueId::encode($person->id),
            'name' => $person->name,
            'email' => $person->email,
            'avatar_color' => $person->avatar_color,
        ])]);
    }

    /** One day with its timeline: your own, or anyone's for those who see attendance. */
    public function show(Request $request, string $workspace, AttendanceDay $day, AttendanceService $attendance)
    {
        $this->readableDay($request, $day);

        return response()->json(['day' => $attendance->presentDay($day->load(['events', 'user', 'workspace', 'office.connector']))]);
    }

    /** SmackChat's own export: the days as it worked them out, and what they add up to. */
    public function export(Request $request, AttendanceLedger $ledger, AttendanceWorkbook $workbook, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_EXPORT);
        $workspace = $this->workspace($request);
        $filter = $this->filter($request);
        $days = $ledger->days($workspace, $filter);
        $count = (clone $days)->count();

        // One month of a large office is always given.
        if ($count > self::MOST_EXPORTED && ! $filter->wholeMonth()) {
            throw ValidationException::withMessages([
                'from' => 'That is '.number_format($count).' days, and one file holds '.number_format(self::MOST_EXPORTED).'. Choose fewer people or a shorter period.',
            ]);
        }

        // Employee numbers and departments are for those who may see employee details.
        $bytes = $workbook->render($workspace, $filter, $days, $request->user(), $this->membership($request)->allows(Permissions::EMPLOYEES_VIEW));
        $this->recordExport($request, $audit, $filter, $count, 'smackchat');

        return $this->spreadsheet($bytes, 'attendance-'.$workspace->slug.'-'.$filter->period().'.xlsx');
    }

    /** The machine export: every punch the attendance machines recorded, with nothing worked out. */
    public function machineExport(Request $request, MachineWorkbook $workbook, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_EXPORT);
        $workspace = $this->workspace($request);
        $filter = $this->filter($request);
        $count = $workbook->punches($workspace, $filter)->count();

        if ($count === 0) {
            throw ValidationException::withMessages(['from' => 'The attendance machines have no punches for these dates and people.']);
        }
        if ($count > self::MOST_PUNCHES) {
            throw ValidationException::withMessages([
                'from' => 'That is '.number_format($count).' punches, and one file holds '.number_format(self::MOST_PUNCHES).'. Choose fewer people or a shorter period.',
            ]);
        }

        $bytes = $workbook->render($workspace, $filter, $request->user());
        $this->recordExport($request, $audit, $filter, $count, 'machine');

        return $this->spreadsheet($bytes, 'attendance-machine-'.$workspace->slug.'-'.$filter->period().'.xlsx');
    }

    /** The time card: one row for each person and date, laid out like BioTime's own report. */
    public function timeCardExport(Request $request, TimeCardWorkbook $workbook, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::ATTENDANCE_EXPORT);
        $workspace = $this->workspace($request);
        $filter = $this->filter($request);
        $dates = $workbook->dates($workspace, $filter);

        if ($dates === []) {
            throw ValidationException::withMessages(['from' => 'These dates have not come yet, so there is nothing on the time card.']);
        }

        $people = $workbook->people($workspace, $filter, $this->membership($request)->allows(Permissions::EMPLOYEES_VIEW));
        $rows = count($people) * count($dates);
        if ($rows > self::MOST_CARD_ROWS && ! $filter->wholeMonth()) {
            throw ValidationException::withMessages([
                'from' => 'That is '.number_format($rows).' rows, and one file holds '.number_format(self::MOST_CARD_ROWS).'. Choose fewer people or a shorter period.',
            ]);
        }

        $bytes = $workbook->render($workspace, $filter, $people, $dates);
        $this->recordExport($request, $audit, $filter, $rows, 'time-card');

        return $this->spreadsheet($bytes, 'attendance-time-card-'.$workspace->slug.'-'.$filter->period().'.xlsx');
    }

    private function recordExport(Request $request, AuditLogger $audit, LedgerFilter $filter, int $rows, string $kind): void
    {
        $audit->record('attendance.exported', $this->workspace($request), $request->user(), array_filter([
            'kind' => $kind,
            'month' => $filter->wholeMonth() ? $filter->from->format('Y-m') : null,
            'from' => $filter->from->toDateString(),
            'to' => $filter->to->toDateString(),
            'member_ids' => $filter->people,
            'status' => $kind === 'smackchat' ? $filter->status : null,
            'rows' => $rows,
        ], fn ($value) => $value !== null), null, $request);
    }

    private function spreadsheet(string $bytes, string $name)
    {
        return response()->streamDownload(function () use ($bytes) {
            echo $bytes;
        }, $name, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    private function seesEveryone(Request $request): bool
    {
        return $this->membership($request)->allows(Permissions::ATTENDANCE_VIEW);
    }

    /** Days off have no attendance row, so they come on their own. */
    private function presentLeave(Collection $leave): Collection
    {
        return $leave->map(fn (LeaveDay $off) => ['user_id' => $off->user_id, 'date' => $off->date->toDateString(), ...$off->forAttendance()]);
    }

    /** `from` and `to`, or a whole `month`. Someone who may not see attendance gets only their own days. */
    private function filter(Request $request): LedgerFilter
    {
        $data = $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'people' => ['sometimes', 'array', 'max:500'],
            'people.*' => ['integer'],
            'status' => ['nullable', Rule::in(LedgerFilter::STATUSES)],
        ]);
        [$from, $to] = empty($data['from'])
            ? $this->range($request)
            : [Carbon::parse($data['from'])->startOfDay(), Carbon::parse($data['to'])->endOfDay()];

        if ($from->copy()->addYear()->lte($to)) {
            throw ValidationException::withMessages(['to' => 'Choose a period of one year or less.']);
        }

        $people = empty($data['people']) ? null : array_map(intval(...), array_values($data['people']));

        return new LedgerFilter($from, $to, $this->seesEveryone($request) ? $people : [$request->user()->id], $data['status'] ?? null);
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
