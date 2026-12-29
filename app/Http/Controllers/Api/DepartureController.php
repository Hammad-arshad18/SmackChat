<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesHr;
use App\Models\Asset;
use App\Models\AssetSetting;
use App\Models\Departure;
use App\Models\DepartureTask;
use App\Models\EmployeeRecord;
use App\Models\HrSetting;
use App\Models\Payroll;
use App\Models\PayrollSetting;
use App\Models\Payslip;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\Hr\Departures;
use App\Services\Hr\People;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** People who leave, and those who left. */
class DepartureController extends ApiController
{
    use HandlesHr;

    public function __construct(private Departures $departures, private People $people) {}

    public function index(Request $request)
    {
        $this->allowed($request, HrSetting::OFFBOARDING, Permissions::EMPLOYEES_VIEW);
        $workspace = $this->workspace($request);
        $manages = $this->membership($request)->allows(Permissions::HR_OFFBOARDING);
        $former = $this->people->former($workspace)->orderBy('name')->get();
        $open = $manages ? Departure::query()->with(['user', 'tasks'])->where('workspace_id', $workspace->id)->where('status', Departure::OPEN)->where('user_id', '!=', $request->user()->id)->orderBy('last_day')->orderBy('id')->get() : collect();
        $latest = $this->people->departures($workspace, $former->modelKeys());
        $today = now()->timezone($workspace->timezone)->toDateString();
        $records = EmployeeRecord::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $former->modelKeys())->get()->keyBy('user_id');
        $members = array_flip(WorkspaceMember::query()->where('workspace_id', $workspace->id)->pluck('user_id')->all());

        return response()->json([
            // Nobody finds out here that their own leaving is being prepared.
            'open' => $open->map(fn (Departure $row) => $this->row($row, isset($members[$row->user_id]))),
            'former' => $former->map(fn (User $person) => [
                'user' => People::present($person),
                'department' => $records->get($person->id)?->department,
                'employee_number' => $records->get($person->id)?->employee_number,
                'reason' => $latest->get($person->id)?->reason,
                'left_on' => People::leftOn($latest->get($person->id), $records->get($person->id), $today),
                'departure' => $manages && $latest->has($person->id) ? OpaqueId::encode($latest[$person->id]->id) : null,
            ])->sortByDesc('left_on')->values(),
            'can' => ['manage' => $manages],
        ]);
    }

    /** Someone who left, for their page: the list of people has only those who are here. */
    public function former(Request $request, string $workspace, string $person)
    {
        $this->allowed($request, HrSetting::OFFBOARDING, Permissions::EMPLOYEES_VIEW);

        return response()->json(['user' => People::present($this->people->former($this->workspace($request))->findOrFail($this->byRef($person)))]);
    }

    public function store(Request $request)
    {
        $this->allowed($request, HrSetting::OFFBOARDING, Permissions::HR_OFFBOARDING);
        $data = $request->validate(['user_id' => ['required', 'integer'], ...$this->rules(true)], $this->words());
        abort_if((int) $data['user_id'] === $request->user()->id, 403, 'Someone else has to look after your own leaving.');
        $person = $this->employee($request, (int) $data['user_id']);
        unset($data['user_id']);

        return $this->present($request, $this->departures->start($this->workspace($request), $person, $data, $request->user()), 201);
    }

    public function show(Request $request, string $workspace, string $departure)
    {
        return $this->present($request, $this->departure($request, $departure));
    }

    public function update(Request $request, string $workspace, string $departure)
    {
        $row = $this->departure($request, $departure);

        return $this->present($request, $this->departures->change($this->workspace($request), $row, $request->validate($this->rules(false), $this->words()), $request->user()));
    }

    public function storeTask(Request $request, string $workspace, string $departure)
    {
        $row = $this->departure($request, $departure);

        return $this->present($request, $this->departures->addTask($this->workspace($request), $row, $request->validate(['title' => ['required', 'string', 'max:160']])['title'], $request->user()));
    }

    public function updateTask(Request $request, string $workspace, string $departure, int $task)
    {
        $row = $this->departure($request, $departure);
        $done = $request->validate(['done' => ['required', 'boolean']])['done'];

        return $this->present($request, $this->departures->mark($this->workspace($request), $row, $this->task($row, $task), (bool) $done, $request->user()));
    }

    public function destroyTask(Request $request, string $workspace, string $departure, int $task)
    {
        $row = $this->departure($request, $departure);

        return $this->present($request, $this->departures->removeTask($this->workspace($request), $row, $this->task($row, $task)));
    }

    public function finish(Request $request, string $workspace, string $departure)
    {
        return $this->present($request, $this->departures->finish($this->workspace($request), $this->departure($request, $departure), $request->user()));
    }

    public function reopen(Request $request, string $workspace, string $departure)
    {
        return $this->present($request, $this->departures->reopen($this->workspace($request), $this->departure($request, $departure), $request->user()));
    }

    public function destroy(Request $request, string $workspace, string $departure)
    {
        $this->departures->cancel($this->workspace($request), $this->departure($request, $departure), $request->user());

        return response()->json(['ok' => true]);
    }

    private function departure(Request $request, string $ref): Departure
    {
        $this->allowed($request, HrSetting::OFFBOARDING, Permissions::HR_OFFBOARDING);
        $row = Departure::query()->where('workspace_id', $this->workspace($request)->id)->findOrFail($this->byRef($ref));
        abort_if($row->user_id === $request->user()->id, 404);

        return $row;
    }

    private function task(Departure $departure, int $id): DepartureTask
    {
        return $departure->tasks()->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function rules(bool $new): array
    {
        $day = ['date_format:Y-m-d', 'after:1950-01-01', 'before:2100-01-01'];

        return [
            'reason' => [$new ? 'required' : 'sometimes', Rule::in(Departure::REASONS)],
            'notice_on' => ['sometimes', 'nullable', ...$day],
            'last_day' => [$new ? 'required' : 'sometimes', ...$day],
            'ended_on' => ['sometimes', 'nullable', ...$day],
            'visa_cancelled_on' => ['sometimes', 'nullable', ...$day],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    private function words(): array
    {
        return ['reason.required' => 'Say why they leave.', 'last_day.required' => 'Say what their last working day is.'];
    }

    /** @return array<string, mixed> */
    private function row(Departure $departure, bool $isMember): array
    {
        return [
            'ref' => OpaqueId::encode($departure->id),
            'user' => People::present($departure->user),
            'status' => $departure->status,
            'reason' => $departure->reason,
            'last_day' => $departure->last_day->toDateString(),
            'is_member' => $isMember,
            'tasks_done' => $departure->tasks->whereNotNull('done_at')->count(),
            'tasks' => $departure->tasks->count(),
        ];
    }

    private function present(Request $request, Departure $departure, int $status = 200)
    {
        $workspace = $this->workspace($request);
        $viewer = $this->membership($request);
        $departure = $departure->fresh(['user', 'tasks', 'starter', 'finisher']);
        $isMember = $this->people->isMember($workspace, $departure->user_id);

        return response()->json(['departure' => [
            ...$this->row($departure, $isMember),
            ...collect(Departure::DATES)->mapWithKeys(fn (string $date) => [$date => $departure->{$date}?->toDateString()])->all(),
            'note' => $departure->note,
            'checklist' => $departure->tasks->map(fn (DepartureTask $task) => ['id' => $task->id, 'title' => $task->title, 'done_at' => $task->done_at?->toIso8601String(), 'done_by' => $task->done_name]),
            'started_by' => $departure->starter?->name,
            'started_at' => $departure->created_at->toIso8601String(),
            'finished_by' => $departure->finisher?->name,
            'finished_at' => $departure->finished_at?->toIso8601String(),
            // Null when the company has no assets here or the viewer may not see them.
            'assets' => AssetSetting::for($workspace)->enabled && $viewer->allows(Permissions::ASSETS_VIEW)
                ? Asset::query()->where('workspace_id', $workspace->id)->where('user_id', $departure->user_id)->count() : null,
            'settlement' => $this->settlement($request, $departure),
        ]], $status);
    }

    /** Which final settlement there is, never what is in it. @return array<string, mixed>|null null without payroll */
    private function settlement(Request $request, Departure $departure): ?array
    {
        $workspace = $this->workspace($request);
        $viewer = $this->membership($request);
        if (! PayrollSetting::for($workspace)->enabled || ! $viewer->allows(Permissions::PAYROLL_VIEW)) {
            return null;
        }
        $slip = Payslip::query()->with('payroll')->where('workspace_id', $workspace->id)->where('user_id', $departure->user_id)
            ->whereHas('payroll', fn ($query) => $query->where('kind', Payroll::SETTLEMENT)->where('status', '!=', Payroll::CANCELLED))->latest('id')->first();

        return [
            'ref' => $slip ? OpaqueId::encode($slip->payroll->id) : null,
            'status' => $slip?->payroll->status,
            'can_make' => ! $slip && $viewer->allows(Permissions::PAYROLL_MANAGE),
        ];
    }
}
