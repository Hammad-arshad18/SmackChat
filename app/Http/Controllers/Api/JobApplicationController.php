<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesRecruitment;
use App\Models\AssistantSetting;
use App\Models\AssistantUsage;
use App\Models\CandidateFile;
use App\Models\JobApplication;
use App\Services\Assistant\ProviderFailure;
use App\Services\Recruitment\Applications;
use App\Services\Recruitment\CandidateMails;
use App\Services\Recruitment\CvScreener;
use App\Services\Recruitment\Hiring;
use App\Services\Recruitment\Offers;
use App\Services\Recruitment\Recruitment;
use App\Services\Recruitment\RecruitmentPresenter;
use App\Support\Money;
use App\Support\Permissions;
use App\Support\UploadRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** A candidate on the way through an opening: the stages, the offer, the hire, and what Tock thinks of the CV. */
class JobApplicationController extends ApiController
{
    use HandlesRecruitment;

    private const BULK_MOST = 100;

    public function __construct(private Recruitment $recruitment, private Applications $applications, private RecruitmentPresenter $presenter) {}

    /** Someone from the pool is considered for an opening. */
    public function store(Request $request)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $data = $request->validate(['candidate' => ['required', 'string'], 'opening' => ['required', 'string']]);
        $application = $this->applications->add($this->workspace($request), $this->opening($request, $data['opening']), $this->candidate($request, $data['candidate']), $request->user());

        return $this->present($request, $application, 201);
    }

    public function show(Request $request, string $workspace, string $application)
    {
        $this->allowed($request, Permissions::RECRUITMENT_VIEW);

        return $this->present($request, $this->application($request, $application));
    }

    public function move(Request $request, string $workspace, string $application)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->application($request, $application);
        $data = $request->validate(['stage' => ['required', Rule::in(JobApplication::ACTIVE)]]);

        return $this->present($request, $this->applications->move($this->workspace($request), $row, $request->user(), $data['stage']));
    }

    /** Rejected by the company or withdrawn by the candidate, with an email when the recruiter wrote one. */
    public function end(Request $request, string $workspace, string $application, CandidateMails $mails)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->application($request, $application);
        $data = $request->validate([
            'stage' => ['required', Rule::in(JobApplication::ENDED)],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $mail = $this->mail($request);
        $row = $this->applications->end($this->workspace($request), $row, $request->user(), $data['stage'], $data['reason'] ?? null);
        $mails->send($this->workspace($request), $row, $request->user(), $mail);

        return $this->present($request, $row);
    }

    public function restore(Request $request, string $workspace, string $application)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);

        return $this->present($request, $this->applications->restore($this->workspace($request), $this->application($request, $application), $request->user()));
    }

    /** Several at once, from the list of an opening. What cannot be done to one is left out and counted. */
    public function bulk(Request $request)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $data = $request->validate([
            'applications' => ['required', 'array', 'min:1', 'max:'.self::BULK_MOST],
            'applications.*' => ['required', 'string', 'distinct'],
            'stage' => ['required', Rule::in([...JobApplication::ACTIVE, JobApplication::REJECTED])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $done = 0;
        foreach ($data['applications'] as $ref) {
            $row = $this->application($request, $ref);
            if (! $row->isActive() || $row->stage === $data['stage']) {
                continue;
            }
            $data['stage'] === JobApplication::REJECTED
                ? $this->applications->end($this->workspace($request), $row, $request->user(), JobApplication::REJECTED, $data['reason'] ?? null)
                : $this->applications->move($this->workspace($request), $row, $request->user(), $data['stage']);
            $done++;
        }

        return response()->json(['done' => $done, 'skipped' => count($data['applications']) - $done]);
    }

    public function note(Request $request, string $workspace, string $application)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->application($request, $application);
        $data = $request->validate(['note' => ['required', 'string', 'max:2000']]);

        return $this->present($request, $this->applications->note($this->workspace($request), $row, $request->user(), $data['note']));
    }

    public function offer(Request $request, string $workspace, string $application)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->application($request, $application);
        // Someone who cannot see an amount cannot write one either: it would replace what they do not see.
        abort_if($request->hasAny(['amount', 'currency', 'basis']) && ! $this->membership($request)->allows(Permissions::RECRUITMENT_OFFERS), 403, 'You do not have access to offer amounts.');
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:80'],
            'start_on' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01'],
            'amount' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.Money::MAX],
            'currency' => ['sometimes', 'nullable', 'required_with:amount', 'string', 'regex:/^[A-Z]{3}$/'],
            'basis' => ['sometimes', 'nullable', 'required_with:amount', Rule::in(JobApplication::OFFER_BASES)],
        ]);
        $offer = ['offer_title' => $data['title'] ?? null, 'offer_start_on' => $data['start_on'] ?? null];
        if (array_key_exists('amount', $data)) {
            $has = $data['amount'] !== null;
            $offer += ['offer_amount' => $has ? (string) $data['amount'] : null, 'offer_currency' => $has ? $data['currency'] : null, 'offer_basis' => $has ? $data['basis'] : null];
        }

        return $this->present($request, $this->applications->offer($this->workspace($request), $row, $request->user(), $offer));
    }

    public function answer(Request $request, string $workspace, string $application)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->application($request, $application);
        $data = $request->validate(['status' => ['required', Rule::in(['accepted', 'declined', 'made'])]]);

        return $this->present($request, $this->applications->answer($this->workspace($request), $row, $request->user(), $data['status']));
    }

    /**
     * Emails the offer to the candidate: what the recruiter wrote, the terms as a table, the offer letter, and
     * buttons to accept or decline. All of it was on the recruiter's screen. An offer letter says what someone
     * will earn, so adding one takes access to offer amounts.
     */
    public function sendOffer(Request $request, string $workspace, string $application, Offers $offers)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->application($request, $application);
        $today = now()->timezone($this->workspace($request)->timezone)->toDateString();
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:4000'],
            'details' => ['nullable', 'array', 'max:10'],
            'details.*.label' => ['required', 'string', 'max:60'],
            'details.*.value' => ['required', 'string', 'max:200'],
            'answer' => ['required', 'boolean'],
            'answer_by' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today],
            'attach' => ['sometimes', 'boolean'],
            'letter' => ['nullable', 'file', 'max:10240'],
        ], ['letter.max' => 'An offer letter can be up to 10 MB.', 'answer_by.after_or_equal' => 'Choose today or a later day to answer by.']);
        $letter = $request->file('letter');
        $extension = '';
        if ($letter) {
            abort_unless($this->membership($request)->allows(Permissions::RECRUITMENT_OFFERS), 403, 'You do not have access to offer amounts, so you cannot add an offer letter.');
            $extension = strtolower($letter->getClientOriginalExtension());
            $head = (string) file_get_contents($letter->getRealPath(), length: UploadRules::HEAD_BYTES);
            if (! isset(CandidateFile::TYPES[$extension]) || ! UploadRules::matches($extension, $head)) {
                throw ValidationException::withMessages(['letter' => 'Use a PDF, a Word file or a picture for the offer letter.']);
            }
        }
        // A letter that is there goes out again only when whoever sends it may see it.
        $attach = (bool) ($data['attach'] ?? false) && ($letter || $this->membership($request)->allows(Permissions::RECRUITMENT_OFFERS));

        return $this->present($request, $offers->send($this->workspace($request), $row, $request->user(), [
            'subject' => $data['subject'], 'body' => $data['body'], 'details' => array_values($data['details'] ?? []),
            'answer' => (bool) $data['answer'], 'answer_by' => $data['answer_by'] ?? null, 'attach' => $attach,
        ], $letter, $extension));
    }

    /** Sends the invite of a member. So it takes the permission to invite as well: one permission never brings another. */
    public function hire(Request $request, string $workspace, string $application, Hiring $hiring)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $this->requirePermission($request, Permissions::PEOPLE_INVITE);

        return $this->present($request, $hiring->hire($this->workspace($request), $this->application($request, $application), $request->user()));
    }

    /** The company's own AI reads the CV against the opening. Its opinion is kept beside the application and moves nobody. */
    public function screen(Request $request, string $workspace, string $application, CvScreener $screener)
    {
        $this->allowed($request, Permissions::RECRUITMENT_MANAGE);
        $row = $this->application($request, $application)->load(['candidate', 'opening']);
        abort_unless($row->isActive(), 409, 'This application is not being considered any more.');
        $model = $this->workspace($request);
        $setting = AssistantSetting::for($model);
        abort_unless($setting->works(), 422, 'Turn on '.config('smackchat.assistant.name').' in Settings first, with your own API key.');
        $cv = $row->candidate->files()->where('kind', CandidateFile::CV)->latest('id')->get()->first(fn (CandidateFile $file) => filled($file->text));
        abort_unless($cv, 422, 'There is no CV here that can be read as text. Add one as a PDF with text in it, or as a Word file (.docx).');

        $lock = Cache::lock("cv-screener:{$request->user()->id}", 200);
        abort_unless($lock->get(), 409, 'A CV is being read already.');
        try {
            $usage = AssistantUsage::query()->createOrFirst(['workspace_id' => $model->id, 'user_id' => $request->user()->id, 'day' => now()->timezone($model->timezone)->toDateString()])->refresh();
            abort_unless(AssistantUsage::query()->whereKey($usage->id)->where('messages', '<', $setting->daily_messages)->increment('messages'), 429, "You have used your {$setting->daily_messages} messages for today. You can go on tomorrow.");
            set_time_limit(220);
            $found = $screener->screen($setting, $usage, $row, $cv->text);
        } catch (ProviderFailure $failure) {
            abort(422, $failure->getMessage());
        } finally {
            $lock->release();
        }

        $row = $this->applications->change($model, $row, $request->user(), 'recruitment.screened', function (JobApplication $application) use ($found, $request) {
            $application->update(['screening' => $found, 'screened_at' => now()]);
            $this->applications->wrote($application, 'screened', $request->user());
        });

        return $this->present($request, $row);
    }

    private function present(Request $request, JobApplication $application, int $status = 200)
    {
        return response()->json(['application' => $this->presenter->application($this->workspace($request), $this->membership($request), $application->fresh())], $status);
    }
}
