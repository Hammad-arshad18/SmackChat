<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Candidate;
use App\Models\Interview;
use App\Models\JobApplication;
use App\Models\JobOpening;
use App\Models\RecruitmentSetting;
use App\Support\OpaqueId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/** What the recruitment controllers share. */
trait HandlesRecruitment
{
    /** Nothing about recruitment is reachable while it is off, apart from the settings. */
    protected function on(Request $request): RecruitmentSetting
    {
        $settings = RecruitmentSetting::for($this->workspace($request));
        abort_unless($settings->enabled, 404, 'Recruitment is not turned on.');

        return $settings;
    }

    protected function allowed(Request $request, string $permission): RecruitmentSetting
    {
        $settings = $this->on($request);
        $this->requirePermission($request, $permission);

        return $settings;
    }

    /**
     * An opening someone applied for themself is not there for them: a list without them in it, and a
     * count that still has them, would say that they are.
     */
    protected function openings(Request $request): Builder
    {
        return JobOpening::query()->where('job_openings.workspace_id', $this->workspace($request)->id)
            ->whereDoesntHave('applications.candidate', fn (Builder $candidate) => $candidate->about($request->user()));
    }

    protected function opening(Request $request, string $ref): JobOpening
    {
        return $this->openings($request)->findOrFail(OpaqueId::decode($ref) ?? 0);
    }

    /** Nobody finds themself in the pool: for them their own profile is not there. */
    protected function candidates(Request $request): Builder
    {
        return Candidate::query()->where('candidates.workspace_id', $this->workspace($request)->id)->notAbout($request->user());
    }

    protected function candidate(Request $request, string $ref): Candidate
    {
        return $this->candidates($request)->findOrFail(OpaqueId::decode($ref) ?? 0);
    }

    protected function applications(Request $request): Builder
    {
        return JobApplication::query()->where('job_applications.workspace_id', $this->workspace($request)->id)
            ->whereHas('candidate', fn (Builder $candidate) => $candidate->notAbout($request->user()));
    }

    protected function application(Request $request, string $ref): JobApplication
    {
        return $this->applications($request)->findOrFail(OpaqueId::decode($ref) ?? 0);
    }

    protected function interviewOf(Request $request, string $ref): Interview
    {
        return Interview::query()->where('interviews.workspace_id', $this->workspace($request)->id)
            ->whereHas('application.candidate', fn (Builder $candidate) => $candidate->notAbout($request->user()))
            ->findOrFail(OpaqueId::decode($ref) ?? 0);
    }

    /** Any of the columns has these words in it. `!` escapes: SQLite has no escape of its own and MySQL's is a backslash. */
    protected function contains(Builder $query, array $columns, string $words): Builder
    {
        return $query->where(function (Builder $any) use ($columns, $words) {
            foreach ($columns as $column) {
                $any->orWhereRaw($column." like ? escape '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $words).'%']);
            }
        });
    }

    /** @return array{subject: string, body: string}|null what to email the candidate, when the recruiter chose to */
    protected function mail(Request $request): ?array
    {
        $data = $request->validate([
            'email' => ['nullable', 'array'],
            'email.subject' => ['required_with:email', 'string', 'max:160'],
            'email.body' => ['required_with:email', 'string', 'max:4000'],
        ]);

        return isset($data['email']) ? ['subject' => $data['email']['subject'], 'body' => $data['email']['body']] : null;
    }
}
