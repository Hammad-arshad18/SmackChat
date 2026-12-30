<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesRecruitment;
use App\Models\Interview;
use App\Services\Recruitment\CandidateMails;
use App\Services\Recruitment\InterviewCalendar;
use App\Services\Recruitment\Interviews;
use App\Services\Recruitment\Recruitment;
use App\Services\Recruitment\RecruitmentPresenter;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** Interviews: recruiters plan them, and the colleagues who take part read the CV and say what they thought. */
class InterviewController extends ApiController
{
    use HandlesRecruitment;

    private const LISTED = 100;

    public function __construct(private Recruitment $recruitment, private Interviews $interviews, private RecruitmentPresenter $presenter) {}

    /** Their own, for everyone who interviews. All of them, for recruiters who ask. */
    public function index(Request $request)
    {
        $this->on($request);
        $data = $request->validate(['of' => ['nullable', Rule::in(['mine', 'all'])], 'show' => ['nullable', Rule::in(['coming', 'past'])]]);
        $all = ($data['of'] ?? 'mine') === 'all';
        abort_if($all && ! $this->recruitment->sees($this->membership($request)), 403, 'You do not have permission to do that.');
        $coming = ($data['show'] ?? 'coming') === 'coming';
        $query = $all
            ? Interview::query()->where('interviews.workspace_id', $this->workspace($request)->id)->whereHas('application.candidate', fn (Builder $candidate) => $candidate->notAbout($request->user()))
            : $this->recruitment->interviews($this->workspace($request), $request->user());
        // Coming: still to happen, or over and waiting for what this person thought.
        $query->when($coming, fn (Builder $open) => $open->where('status', Interview::SCHEDULED), fn (Builder $over) => $over->where('status', '!=', Interview::SCHEDULED))
            ->orderBy('starts_at', $coming ? 'asc' : 'desc')->limit(self::LISTED);
        $sees = $this->recruitment->sees($this->membership($request));

        return response()->json([
            'interviews' => $query->with(['panelists.user', 'application.candidate.files', 'application.opening'])->get()
                ->map(fn (Interview $interview) => $this->presenter->seat($this->membership($request), $interview, $sees)),
        ]);
    }

    public function store(Request $request, string $workspace, string $application, CandidateMails $mails, InterviewCalendar $calendar)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->application($request, $application);
        $data = $request->validate($this->rules(true));
        $mail = $this->mail($request);
        $interview = $this->interviews->schedule($this->workspace($request), $row, $request->user(), $this->details($request, $data), $data['panel']);
        $this->tell($request, $interview, $mail, $mails, $calendar);

        return $this->present($request, $interview, 201);
    }

    public function show(Request $request, string $workspace, string $interview)
    {
        $this->on($request);

        return $this->present($request, $this->interview($request, $interview));
    }

    public function update(Request $request, string $workspace, string $interview, CandidateMails $mails, InterviewCalendar $calendar)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->interviewOf($request, $interview);
        $data = $request->validate($this->rules(false));
        $mail = $this->mail($request);
        $row = $this->interviews->change($this->workspace($request), $row, $request->user(), $this->details($request, $data), $data['panel'] ?? null);
        $this->tell($request, $row, $mail, $mails, $calendar);

        return $this->present($request, $row);
    }

    public function cancel(Request $request, string $workspace, string $interview, CandidateMails $mails)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->interviewOf($request, $interview);
        $mail = $this->mail($request);
        $row = $this->interviews->cancel($this->workspace($request), $row, $request->user());
        $mails->send($this->workspace($request), $row->application->load('candidate'), $request->user(), $mail);

        return $this->present($request, $row);
    }

    public function feedback(Request $request, string $workspace, string $interview)
    {
        $this->on($request);
        $row = $this->interview($request, $interview);
        $data = $request->validate([
            'rating' => ['required', 'integer', Rule::in(Interview::RATINGS)],
            'feedback' => ['required', 'string', 'max:4000'],
        ], ['feedback.required' => 'Say in a few words what you thought.']);

        return $this->present($request, $this->interviews->feedback($this->workspace($request), $row, $request->user(), (int) $data['rating'], $data['feedback']));
    }

    /** For the calendar of whoever takes part. It names the candidate, so it is only for people who see the interview. */
    public function ics(Request $request, string $workspace, string $interview, InterviewCalendar $calendar)
    {
        $this->on($request);
        $row = $this->interview($request, $interview)->load(['application.candidate', 'application.opening']);

        return response($calendar->ics($this->workspace($request), $row, 'Interview: '.$row->application->candidate->name.' ('.$row->application->opening->title.')'), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="interview.ics"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** One they take part in, or any for a recruiter. For everyone else it is not there. */
    private function interview(Request $request, string $ref): Interview
    {
        $row = $this->interviewOf($request, $ref);
        abort_unless($this->recruitment->sees($this->membership($request)) || $row->panelists()->where('user_id', $request->user()->id)->exists(), 404);

        return $row;
    }

    /** @return array<string, list<mixed>> */
    private function rules(bool $new): array
    {
        $must = $new ? 'required' : 'sometimes';

        return [
            // In the company's own time, as the page shows it.
            'starts_at' => [$must, 'date_format:Y-m-d H:i'],
            'minutes' => ['sometimes', 'integer', 'min:5', 'max:600'],
            'kind' => [$must, Rule::in(Interview::KINDS)],
            'place' => ['sometimes', 'nullable', 'string', 'max:300'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'panel' => [$must, 'array', 'min:1', 'max:'.Interviews::PANEL_MOST],
            'panel.*' => ['integer', 'distinct'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function details(Request $request, array $data): array
    {
        $details = array_intersect_key($data, array_flip(['minutes', 'kind', 'place', 'note']));
        if (isset($data['starts_at'])) {
            $details['starts_at'] = Carbon::createFromFormat('Y-m-d H:i', $data['starts_at'], $this->workspace($request)->timezone)->setTimezone(config('app.timezone'));
        }

        return $details;
    }

    /** @param  array{subject: string, body: string}|null  $mail */
    private function tell(Request $request, Interview $interview, ?array $mail, CandidateMails $mails, InterviewCalendar $calendar): void
    {
        $application = $interview->application->load(['candidate', 'opening']);
        $workspace = $this->workspace($request);
        // The candidate's own entry does not say who else is being interviewed, only where they are going.
        $mails->send($workspace, $application, $request->user(), $mail, $calendar->ics($workspace, $interview, 'Interview with '.$workspace->name.': '.$application->opening->title));
    }

    private function present(Request $request, Interview $interview, int $status = 200)
    {
        $interview = $interview->fresh(['panelists.user', 'application.candidate.files', 'application.opening']);

        return response()->json(['interview' => $this->presenter->seat($this->membership($request), $interview, $this->recruitment->sees($this->membership($request)))], $status);
    }
}
