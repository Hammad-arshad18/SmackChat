<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesRecruitment;
use App\Models\Candidate;
use App\Models\EmployeeRecord;
use App\Models\JobApplication;
use App\Models\JobOpening;
use App\Models\Office;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\Hr\People;
use App\Services\Recruitment\Recruitment;
use App\Services\Recruitment\RecruitmentPresenter;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The positions a company wants to fill, and the candidates of each. */
class JobOpeningController extends ApiController
{
    use HandlesRecruitment;

    public function __construct(private Recruitment $recruitment, private RecruitmentPresenter $presenter) {}

    public function index(Request $request)
    {
        $this->allowed($request, Permissions::RECRUITMENT_VIEW);
        $data = $request->validate(['show' => ['nullable', Rule::in(['current', 'past'])]]);
        $current = [JobOpening::DRAFT, JobOpening::OPEN, JobOpening::ON_HOLD];
        $openings = $this->openings($request)->with('office')
            ->when(($data['show'] ?? 'current') === 'current', fn ($query) => $query->whereIn('status', $current), fn ($query) => $query->whereNotIn('status', $current))
            ->orderByDesc('id')->limit(200)->get();
        // Their own application is not counted for someone who applied.
        $counts = $this->applications($request)->whereIn('job_opening_id', $openings->modelKeys())
            ->selectRaw('job_opening_id, stage, count(*) as total')->groupBy('job_opening_id', 'stage')->get()->groupBy('job_opening_id');

        return response()->json([
            'openings' => $openings->map(fn (JobOpening $opening) => $this->presenter->opening($opening, ($counts[$opening->id] ?? collect())->pluck('total', 'stage'))),
            'can' => ['add' => $this->membership($request)->allows(Permissions::RECRUITMENT_MANAGE)],
        ]);
    }

    /** What the forms offer: offices, the departments in use, colleagues to interview with, and where candidates come from. */
    public function options(Request $request)
    {
        $settings = $this->allowed($request, Permissions::RECRUITMENT_VIEW);
        $workspace = $this->workspace($request);
        $departments = EmployeeRecord::query()->where('workspace_id', $workspace->id)->whereNotNull('department')->distinct()->pluck('department')
            ->concat(JobOpening::query()->where('workspace_id', $workspace->id)->whereNotNull('department')->distinct()->pluck('department'))
            ->unique()->sort()->values();

        return response()->json([
            'offices' => Office::query()->where('workspace_id', $workspace->id)->orderBy('id')->get(['id', 'name']),
            'departments' => $departments,
            'employment_types' => EmployeeRecord::EMPLOYMENT_TYPES,
            'sources' => Candidate::SOURCES,
            'people' => User::query()->whereIn('id', WorkspaceMember::query()->where('workspace_id', $workspace->id)->withAccess()->select('user_id'))
                ->orderBy('name')->get()->map(People::present(...)),
            'openings' => $this->openings($request)->whereIn('status', [JobOpening::DRAFT, JobOpening::OPEN, JobOpening::ON_HOLD])
                ->orderBy('title')->get()->map(fn (JobOpening $opening) => ['ref' => OpaqueId::encode($opening->id), 'title' => $opening->title]),
            'currency' => $settings->currency,
            'emails' => $settings->email_candidates,
        ]);
    }

    public function store(Request $request)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $data = $request->validate([...$this->rules($request, true), 'status' => ['nullable', Rule::in([JobOpening::DRAFT, JobOpening::OPEN])]]);

        return $this->present($request, $this->recruitment->open($this->workspace($request), $request->user(), $data), 201);
    }

    public function show(Request $request, string $workspace, string $opening)
    {
        $this->allowed($request, Permissions::RECRUITMENT_VIEW);

        return $this->present($request, $this->opening($request, $opening));
    }

    public function update(Request $request, string $workspace, string $opening)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->opening($request, $opening);

        return $this->present($request, $this->recruitment->editOpening($this->workspace($request), $row, $request->user(), $request->validate($this->rules($request, false))));
    }

    public function status(Request $request, string $workspace, string $opening)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->opening($request, $opening);
        $data = $request->validate(['status' => ['required', Rule::in(JobOpening::CHOSEN)]]);

        return $this->present($request, $this->recruitment->setStatus($this->workspace($request), $row, $request->user(), $data['status']));
    }

    public function destroy(Request $request, string $workspace, string $opening)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $this->recruitment->deleteOpening($this->workspace($request), $this->opening($request, $opening), $request->user());

        return response()->json(['ok' => true]);
    }

    /** @return array<string, list<mixed>> */
    private function rules(Request $request, bool $new): array
    {
        $must = $new ? 'required' : 'sometimes';

        return [
            'title' => [$must, 'string', 'max:120'],
            'department' => ['sometimes', 'nullable', 'string', 'max:80'],
            'office_id' => ['sometimes', 'nullable', 'integer', Rule::exists(Office::class, 'id')->where('workspace_id', $this->workspace($request)->id)],
            'employment_type' => ['sometimes', 'nullable', Rule::in(EmployeeRecord::EMPLOYMENT_TYPES)],
            'positions' => ['sometimes', 'integer', 'min:1', 'max:500'],
            'description' => ['sometimes', 'nullable', 'string', 'max:6000'],
            'requirements' => ['sometimes', 'nullable', 'string', 'max:6000'],
        ];
    }

    /** The opening with its candidates, stage by stage. */
    private function present(Request $request, JobOpening $opening, int $status = 200)
    {
        $opening = $opening->fresh('office');
        $applications = $this->applications($request)->with(['candidate.files', 'interviews.panelists', 'invitation'])
            ->where('job_opening_id', $opening->id)->orderByDesc('stage_changed_at')->orderByDesc('id')->get();

        return response()->json([
            'opening' => $this->presenter->openingFull($this->membership($request), $opening, $applications->countBy('stage')),
            'applications' => $applications->map(fn (JobApplication $application) => $this->presenter->row($application)),
        ], $status);
    }
}
