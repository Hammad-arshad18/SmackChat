<?php

namespace App\Services\Recruitment;

use App\Models\Candidate;
use App\Models\CandidateFile;
use App\Models\Interview;
use App\Models\InterviewPanelist;
use App\Models\JobApplication;
use App\Models\JobApplicationEvent;
use App\Models\JobOpening;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Hr\People;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Illuminate\Support\Collection;

/** What the pages get of openings, candidates, applications and interviews. What someone may not see is not in it. */
class RecruitmentPresenter
{
    public function __construct(private Hiring $hiring, private CandidateMails $mails, private Offers $offers) {}

    /**
     * @param  Collection<string, int>|null  $stages  how many applications are in each stage
     * @return array<string, mixed>
     */
    public function opening(JobOpening $opening, ?Collection $stages = null): array
    {
        return [
            'ref' => OpaqueId::encode($opening->id),
            'title' => $opening->title,
            'department' => $opening->department,
            'office' => $opening->office ? ['id' => $opening->office->id, 'name' => $opening->office->name] : null,
            'employment_type' => $opening->employment_type,
            'positions' => $opening->positions,
            'status' => $opening->status,
            'opened_on' => $opening->opened_on?->toDateString(),
            'closed_on' => $opening->closed_on?->toDateString(),
            'added_by' => $opening->creator_name,
            'stages' => $stages === null ? null : collect(JobApplication::STAGES)->mapWithKeys(fn (string $stage) => [$stage => (int) ($stages[$stage] ?? 0)]),
        ];
    }

    /** @return array<string, mixed> */
    public function openingFull(WorkspaceMember $member, JobOpening $opening, Collection $stages): array
    {
        $manages = $member->allows(Permissions::RECRUITMENT_MANAGE);

        return [
            ...$this->opening($opening, $stages),
            'description' => $opening->description,
            'requirements' => $opening->requirements,
            'can' => [
                'edit' => $manages,
                'add' => $manages && $opening->takesCandidates(),
                'delete' => $manages && $stages->sum() === 0,
            ],
        ];
    }

    /** @return array<string, mixed> one line of the pool; `applications.opening` and `files` have to be loaded */
    public function candidate(Candidate $candidate): array
    {
        return [
            'ref' => OpaqueId::encode($candidate->id),
            'name' => $candidate->name,
            'headline' => $candidate->headline,
            'email' => $candidate->email,
            'location' => $candidate->location,
            'source' => $candidate->source,
            'has_cv' => $candidate->files->contains('kind', CandidateFile::CV),
            'added_at' => $candidate->created_at?->toIso8601String(),
            'applications' => $candidate->applications->map(fn (JobApplication $application) => [
                'ref' => OpaqueId::encode($application->id),
                'stage' => $application->stage,
                'opening' => ['ref' => OpaqueId::encode($application->job_opening_id), 'title' => $application->opening->title],
            ])->values(),
        ];
    }

    /** @return array<string, mixed> */
    public function candidateFull(Workspace $workspace, WorkspaceMember $member, Candidate $candidate): array
    {
        $manages = $member->allows(Permissions::RECRUITMENT_MANAGE);
        $hired = $candidate->applications->contains('stage', JobApplication::HIRED);

        return [
            ...$this->candidate($candidate),
            'phone' => $candidate->phone,
            'link' => $candidate->link,
            'notes' => $candidate->notes,
            // The page of the employee they became, for whoever may open it.
            'person' => $candidate->user_id ? OpaqueId::encode($candidate->user_id) : null,
            // Without an offer letter for someone who does not see amounts, and nothing in its place.
            'files' => $candidate->files->filter(fn (CandidateFile $file) => $file->kind !== CandidateFile::OFFER || $member->allows(Permissions::RECRUITMENT_OFFERS))->map->present()->values(),
            'applications' => $candidate->applications->map(fn (JobApplication $application) => $this->application($workspace, $member, $application))->values(),
            'can' => ['edit' => $manages, 'delete' => $manages && ! $hired],
        ];
    }

    /** @return array<string, mixed> one line of an opening's list; `candidate.files` and `interviews.panelists` have to be loaded */
    public function row(JobApplication $application): array
    {
        $ratings = $application->interviews->where('status', '!=', Interview::CANCELLED)->flatMap->panelists->pluck('rating')->filter();
        $next = $application->interviews->where('status', Interview::SCHEDULED)->first();

        return [
            'ref' => OpaqueId::encode($application->id),
            'stage' => $application->stage,
            'stage_changed_at' => $application->stage_changed_at?->toIso8601String(),
            'source' => $application->source,
            'candidate' => [
                'ref' => OpaqueId::encode($application->candidate_id),
                'name' => $application->candidate->name,
                'headline' => $application->candidate->headline,
                'email' => $application->candidate->email,
                'has_cv' => $application->candidate->files->contains('kind', CandidateFile::CV),
                'readable' => $application->candidate->files->contains(fn (CandidateFile $file) => $file->kind === CandidateFile::CV && filled($file->text)),
            ],
            'match' => $application->screening['rating'] ?? null,
            'feedback' => ['given' => $ratings->count(), 'average' => $ratings->isEmpty() ? null : round($ratings->avg(), 1)],
            'next_interview' => $next?->starts_at?->toIso8601String(),
            'offer_status' => $application->stage === JobApplication::OFFER ? $application->offer_status : null,
            'hire' => $this->hiring->inviteState($application),
        ];
    }

    /** @return array<string, mixed> everything about one application, for a recruiter */
    public function application(Workspace $workspace, WorkspaceMember $member, JobApplication $application): array
    {
        $application->loadMissing(['opening', 'candidate.files', 'interviews.panelists.user', 'events', 'invitation']);
        $manages = $member->allows(Permissions::RECRUITMENT_MANAGE);
        $amounts = $member->allows(Permissions::RECRUITMENT_OFFERS);
        $active = $application->isActive();
        $state = $this->hiring->inviteState($application);

        return [
            ...$this->row($application),
            'opening' => [
                'ref' => OpaqueId::encode($application->job_opening_id), 'title' => $application->opening->title, 'status' => $application->opening->status,
                // What an offer says about the job.
                'department' => $application->opening->department, 'employment_type' => $application->opening->employment_type, 'office' => $application->opening->office?->name,
            ],
            'reason' => $application->reason,
            'screening' => $application->screening ? [...$application->screening, 'at' => $application->screened_at?->toIso8601String()] : null,
            'offer' => $application->offer_status === null ? null : [
                'status' => $application->offer_status,
                'title' => $application->offer_title,
                'start_on' => $application->offer_start_on?->toDateString(),
                'sent_at' => $application->offer_sent_at?->toIso8601String(),
                // Whether the candidate can still answer from the email, and until when.
                'link' => $application->offer_token !== null && ! $this->offers->late($workspace, $application),
                'answer_by' => $application->offer_answer_by?->toDateString(),
                // When the candidate answered themself. Null when a recruiter noted it.
                'answered_at' => $application->offer_answered_at?->toIso8601String(),
                // Only with access to amounts, and nothing in their place without it.
                ...($amounts ? ['amount' => $application->offerAmount(), 'currency' => $application->offer_currency, 'basis' => $application->offer_basis, 'letter' => $this->offers->letter($application)?->present()] : []),
            ],
            'interviews' => $application->interviews->map(fn (Interview $interview) => $this->interview($member, $interview, true))->values(),
            'events' => $application->events->map(fn (JobApplicationEvent $event) => [
                'id' => $event->id, 'type' => $event->type, 'stage' => $event->stage, 'note' => $event->note, 'by' => $event->actor_name, 'at' => $event->created_at?->toIso8601String(),
            ])->values(),
            'can' => [
                'move' => $manages && $active,
                'end' => $manages && $active,
                'restore' => $manages && in_array($application->stage, JobApplication::ENDED, true) && $application->opening->takesCandidates(),
                'interview' => $manages && $active,
                'offer' => $manages && $active,
                'amounts' => $amounts,
                'answer' => $manages && $application->stage === JobApplication::OFFER,
                'send' => $manages && $this->offers->canSend($workspace, $application),
                'hire' => $manages && $member->allows(Permissions::PEOPLE_INVITE) && $application->offer_status !== 'declined'
                    && ($state === 'expired' || ($application->stage === JobApplication::OFFER && $application->opening->takesCandidates())),
                'note' => $manages,
                'screen' => $manages && $active,
                'email' => $manages && $this->mails->can($workspace, $application),
            ],
        ];
    }

    /**
     * @param  bool  $all  a recruiter reads everyone's feedback. An interviewer reads the others' once they gave their own.
     * @return array<string, mixed>
     */
    public function interview(WorkspaceMember $member, Interview $interview, bool $all): array
    {
        $mine = $interview->panelists->firstWhere('user_id', $member->user_id);
        $reads = $all || $mine?->given_at !== null;

        return [
            'ref' => OpaqueId::encode($interview->id),
            'round' => $interview->round,
            'starts_at' => $interview->starts_at?->toIso8601String(),
            'minutes' => $interview->minutes,
            'kind' => $interview->kind,
            'place' => $interview->place,
            'status' => $interview->status,
            'note' => $interview->note,
            'panel' => $interview->panelists->map(fn (InterviewPanelist $seat) => [
                'user' => $seat->user ? People::present($seat->user) : null,
                'given' => $seat->given_at !== null,
                ...($reads || $seat->user_id === $member->user_id ? ['rating' => $seat->rating, 'feedback' => $seat->feedback] : []),
            ])->values(),
            'mine' => $mine ? ['rating' => $mine->rating, 'feedback' => $mine->feedback, 'given' => $mine->given_at !== null] : null,
            'can' => [
                'feedback' => $mine !== null && $interview->status !== Interview::CANCELLED && $interview->application->isActive(),
                'edit' => $member->allows(Permissions::RECRUITMENT_MANAGE) && $interview->status === Interview::SCHEDULED,
            ],
        ];
    }

    /**
     * An interview with as much of the candidate as an interviewer needs: who it is, for which job, and the CV.
     * No contacts, no notes, no offer.
     *
     * @return array<string, mixed>
     */
    public function seat(WorkspaceMember $member, Interview $interview, bool $all): array
    {
        $candidate = $interview->application->candidate;

        return [
            ...$this->interview($member, $interview, $all),
            'application' => $all ? OpaqueId::encode($interview->job_application_id) : null,
            'opening' => ['title' => $interview->application->opening->title, 'department' => $interview->application->opening->department],
            'candidate' => [
                'ref' => OpaqueId::encode($candidate->id),
                'name' => $candidate->name,
                'headline' => $candidate->headline,
                'files' => $candidate->files->where('kind', CandidateFile::CV)->map->present()->values(),
            ],
        ];
    }
}
