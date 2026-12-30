<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesRecruitment;
use App\Models\AssistantSetting;
use App\Models\AssistantUsage;
use App\Models\EmployeeRecord;
use App\Services\Assistant\ProviderFailure;
use App\Services\Recruitment\RecruitmentWriter;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The company's own AI helps a recruiter with the words of an opening or of an email to a candidate. */
class RecruitmentAssistController extends ApiController
{
    use HandlesRecruitment;

    /**
     * Nothing is saved or sent: the text goes back into the field it came from. It counts as one of the
     * person's messages of the day.
     */
    public function store(Request $request, RecruitmentWriter $writer)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $kind = $request->validate(['kind' => ['required', Rule::in(array_keys(RecruitmentWriter::KINDS))]])['kind'];
        $email = $kind === 'email';
        $data = $request->validate([
            'action' => ['required', Rule::in(array_keys(RecruitmentWriter::ACTIONS))],
            'text' => ['nullable', 'string', 'max:'.RecruitmentWriter::KINDS[$kind], 'required_unless:action,write'],
            'wish' => ['nullable', 'string', 'max:1000', ...($email ? ['required_if:action,write'] : [])],
            'title' => ['nullable', 'string', 'max:120'],
            'department' => ['nullable', 'string', 'max:80'],
            'employment_type' => ['nullable', Rule::in(EmployeeRecord::EMPLOYMENT_TYPES)],
            'other' => ['nullable', 'string', 'max:6000'],
            'application' => [$email ? 'required' : 'nullable', 'string', 'max:200'],
            'about' => ['nullable', Rule::in(array_keys(RecruitmentWriter::ABOUT))],
        ], ['wish.required_if' => 'Say what the email should say.', 'text.required_unless' => 'There is no text to work on yet.']);

        if (! $email && $data['action'] === 'write' && blank($data['title'] ?? null) && blank($data['wish'] ?? null)) {
            throw ValidationException::withMessages(['title' => 'Enter the job title first, or say what the job is about.']);
        }

        // Their own candidacy is not there for them, so neither is an email about it.
        $application = $email ? $this->application($request, $data['application'])->load(['candidate', 'opening']) : null;
        $workspace = $this->workspace($request);
        $setting = AssistantSetting::for($workspace);
        abort_unless($setting->works(), 422, config('smackchat.assistant.name').' is not turned on for this company.');

        $lock = Cache::lock("recruitment-writer:{$request->user()->id}", 120);
        abort_unless($lock->get(), 409, 'A text is being written already.');

        try {
            $usage = AssistantUsage::query()->createOrFirst(['workspace_id' => $workspace->id, 'user_id' => $request->user()->id, 'day' => now()->timezone($workspace->timezone)->toDateString()])->refresh();
            abort_unless(AssistantUsage::query()->whereKey($usage->id)->where('messages', '<', $setting->daily_messages)->increment('messages'), 429, "You have used your {$setting->daily_messages} messages for today. You can go on tomorrow.");
            set_time_limit(150);

            return response()->json(['text' => $writer->write($setting, $usage, $workspace, [
                'kind' => $kind, 'action' => $data['action'], 'text' => $data['text'] ?? '', 'wish' => $data['wish'] ?? null,
                'title' => $data['title'] ?? null, 'department' => $data['department'] ?? null, 'employment_type' => $data['employment_type'] ?? null,
                'other' => $data['other'] ?? null, 'about' => $data['about'] ?? null,
            ], $application)]);
        } catch (ProviderFailure $failure) {
            abort(422, $failure->getMessage());
        } finally {
            $lock->release();
        }
    }
}
