<?php

namespace App\Http\Controllers\Api;

use App\Models\Candidate;
use App\Models\JobOpening;
use App\Models\RecruitmentSetting;
use App\Services\AuditLogger;
use App\Services\Recruitment\Recruitment;
use App\Services\Recruitment\RecruitmentNotices;
use App\Support\Permissions;
use Illuminate\Http\Request;

/** Recruitment on or off, how long candidates are kept, and whether SmackChat emails them. Off hides it and deletes nothing. */
class RecruitmentSettingsController extends ApiController
{
    public function __construct(private Recruitment $recruitment, private RecruitmentNotices $notices) {}

    public function show(Request $request)
    {
        $this->requirePermission($request, Permissions::RECRUITMENT_SETUP);
        $workspace = $this->workspace($request);
        $settings = RecruitmentSetting::for($workspace);

        return response()->json([
            'enabled' => $settings->enabled,
            'keep_months' => $settings->keep_months,
            'email_candidates' => $settings->email_candidates,
            'currency' => $settings->currency,
            // Without what is about themself, like every list.
            'openings' => JobOpening::query()->where('workspace_id', $workspace->id)->whereDoesntHave('applications.candidate', fn ($candidate) => $candidate->about($request->user()))->count(),
            'candidates' => Candidate::query()->where('workspace_id', $workspace->id)->notAbout($request->user())->count(),
        ]);
    }

    public function update(Request $request, AuditLogger $audit)
    {
        $this->requirePermission($request, Permissions::RECRUITMENT_SETUP);
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'keep_months' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:120'],
            'email_candidates' => ['sometimes', 'boolean'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
        ]);

        $changed = $this->recruitment->locked($workspace, function () use ($workspace, $data) {
            $settings = RecruitmentSetting::for($workspace)->fill($data);
            $changed = array_values(array_intersect(array_keys($settings->getDirty()), array_keys($data)));
            $settings->save();

            return $changed;
        });
        if ($changed !== []) {
            $audit->record('recruitment.settings_changed', $workspace, $request->user(), array_intersect_key($data, array_flip($changed)));
            $this->notices->changed($workspace);
        }

        return $this->show($request);
    }
}
