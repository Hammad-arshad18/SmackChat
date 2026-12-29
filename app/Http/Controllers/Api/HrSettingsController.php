<?php

namespace App\Http\Controllers\Api;

use App\Models\Departure;
use App\Models\HrSetting;
use App\Models\Letter;
use App\Models\LetterTemplate;
use App\Models\PayrollSetting;
use App\Services\AuditLogger;
use App\Services\Hr\HrNotices;
use App\Services\Hr\LetterPdf;
use App\Services\Hr\Letters;
use App\Services\Hr\LetterText;
use App\Services\Payroll\LeavingEstimate;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** HR management on or off, which parts of it, and how they are set up. Off hides and stops things, and deletes nothing. */
class HrSettingsController extends ApiController
{
    private const TEMPLATES = 60;

    public function __construct(private HrNotices $notices, private AuditLogger $audit, private Letters $letters) {}

    public function show(Request $request)
    {
        $this->requirePermission($request, Permissions::HR_SETUP);
        $workspace = $this->workspace($request);
        $settings = HrSetting::for($workspace);

        return response()->json([
            'enabled' => $settings->enabled,
            // What was chosen, also while all of it is off.
            'features' => array_values(array_intersect(HrSetting::FEATURES, $settings->features)),
            'remind_days' => $settings->remindDays(),
            'remind_people' => $settings->remind_people,
            'checklist' => $settings->checklist(),
            'letter_prefix' => $settings->letter_prefix,
            'next_letter' => $settings->next_letter,
            'letter_look' => $settings->letter_look,
            'templates' => LetterTemplate::query()->where('workspace_id', $workspace->id)->orderBy('name')->get()->map->present(),
            // What the gratuity estimate still needs.
            'payroll_on' => PayrollSetting::for($workspace)->enabled,
            'service_pay_set' => app(LeavingEstimate::class)->isSetUp($workspace),
            'kept' => [
                'departures' => Departure::query()->where('workspace_id', $workspace->id)->count(),
                'letters' => Letter::query()->where('workspace_id', $workspace->id)->count(),
            ],
        ]);
    }

    public function update(Request $request)
    {
        $this->requirePermission($request, Permissions::HR_SETUP);
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'features' => ['sometimes', 'array'],
            'features.*' => ['string', 'distinct', Rule::in(HrSetting::FEATURES)],
            'remind_days' => ['sometimes', 'array', 'min:1', 'max:6'],
            'remind_days.*' => ['integer', 'distinct', 'between:1,365'],
            'remind_people' => ['sometimes', 'boolean'],
            'checklist' => ['sometimes', 'array', 'max:40'],
            'checklist.*' => ['required', 'string', 'max:160', 'distinct:ignore_case'],
            'letter_prefix' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^[\pL\pN \/._#-]*$/u'],
            'next_letter' => ['sometimes', 'integer', 'min:1', 'max:9999999'],
            'letter_look' => ['sometimes', Rule::in(HrSetting::LOOKS)],
        ], [
            'letter_prefix.regex' => 'Use letters, numbers, spaces and / . _ # - only.',
            'checklist.*.distinct' => 'The same step is in the list twice.',
            'remind_days.min' => 'Choose at least one number of days.',
        ]);
        if (array_key_exists('letter_prefix', $data)) {
            $data['letter_prefix'] ??= '';
        }
        if (isset($data['remind_days'])) {
            $data['remind_days'] = collect($data['remind_days'])->map(fn ($days) => (int) $days)->sortDesc()->values()->all();
        }

        $changed = $this->letters->locked($workspace, function () use ($workspace, $data) {
            $settings = HrSetting::for($workspace)->fill($data);
            $changed = array_values(array_intersect(array_keys($settings->getDirty()), array_keys($data)));
            if ($settings->has(HrSetting::LETTERS) && ! $settings->templates_made) {
                foreach (LetterTemplate::STARTERS as $starter) {
                    LetterTemplate::query()->create([...$starter, 'workspace_id' => $workspace->id]);
                }
                $settings->templates_made = true;
            }
            $settings->save();

            return $changed;
        });
        if ($changed !== []) {
            $this->audit->record('hr.settings_changed', $workspace, $request->user(), array_intersect_key($data, array_flip($changed)));
            $this->notices->changed($workspace);
        }

        return $this->show($request);
    }

    /** A made-up letter, to see a look before it is chosen. */
    public function sample(Request $request, LetterPdf $paper)
    {
        $this->requirePermission($request, Permissions::HR_SETUP);
        $look = $request->validate(['look' => ['required', Rule::in(HrSetting::LOOKS)]])['look'];

        return response($paper->sample($this->workspace($request), $look), 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store, private']);
    }

    public function storeTemplate(Request $request)
    {
        $this->requirePermission($request, Permissions::HR_SETUP);
        $workspace = $this->workspace($request);
        $data = $this->template($request);
        abort_if(LetterTemplate::query()->where('workspace_id', $workspace->id)->count() >= self::TEMPLATES, 422, 'There is no room for more templates. Delete one first.');
        $template = LetterTemplate::query()->create([...$data, 'workspace_id' => $workspace->id]);
        $this->said($request, 'hr.template_added', $template);

        return $this->show($request)->setStatusCode(201);
    }

    public function updateTemplate(Request $request, string $workspace, int $template)
    {
        $this->requirePermission($request, Permissions::HR_SETUP);
        $row = $this->find($request, $template);
        $row->update($this->template($request));
        $this->said($request, 'hr.template_changed', $row);

        return $this->show($request);
    }

    /** Letters that were made from it keep their words. */
    public function destroyTemplate(Request $request, string $workspace, int $template)
    {
        $this->requirePermission($request, Permissions::HR_SETUP);
        $row = $this->find($request, $template);
        $row->delete();
        $this->said($request, 'hr.template_deleted', $row);

        return $this->show($request);
    }

    /** @return array<string, mixed> */
    private function template(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:8000'],
            'prompt' => ['nullable', 'string', 'max:1000'],
            'facts' => ['present', 'array'],
            'facts.*' => ['string', 'distinct', Rule::in(LetterText::FACTS)],
            'countersign' => ['required', 'boolean'],
            'on_request' => ['required', 'boolean'],
        ]);
    }

    private function find(Request $request, int $id): LetterTemplate
    {
        return LetterTemplate::query()->where('workspace_id', $this->workspace($request)->id)->findOrFail($id);
    }

    private function said(Request $request, string $action, LetterTemplate $template): void
    {
        $this->audit->record($action, $this->workspace($request), $request->user(), ['template' => $template->name], $template);
        $this->notices->changed($this->workspace($request));
    }
}
