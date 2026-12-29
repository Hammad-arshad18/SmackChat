<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\HandlesHr;
use App\Models\AssistantSetting;
use App\Models\AssistantUsage;
use App\Models\HrSetting;
use App\Models\Letter;
use App\Models\LetterTemplate;
use App\Models\User;
use App\Services\Assistant\ProviderFailure;
use App\Services\AuditLogger;
use App\Services\Hr\LetterPdf;
use App\Services\Hr\Letters;
use App\Services\Hr\LetterText;
use App\Services\Hr\LetterWriter;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/** HR letters: everyone asks for theirs and opens them, and HR writes and issues them. */
class LetterController extends ApiController
{
    use HandlesHr;

    private const PER_PAGE = 25;

    public function __construct(private Letters $letters, private LetterText $text) {}

    public function index(Request $request)
    {
        $this->requireFeature($request, HrSetting::LETTERS);
        $workspace = $this->workspace($request);
        $viewer = $this->membership($request);
        $data = $request->validate([
            'of' => ['nullable', Rule::in(['mine', 'all'])],
            'user_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $all = ($data['of'] ?? 'mine') === 'all';
        abort_if($all && ! $viewer->allows(Permissions::HR_LETTERS), 403, 'You do not have permission to do that.');
        $mine = $request->user()->id;
        $page = Letter::query()->with('user')->where('workspace_id', $workspace->id)
            ->when(! $all, fn ($query) => $query->where('user_id', $mine)->where('shared', true))
            // One about the viewer that was not shared with them is not shown by the back door either.
            ->when($all, fn ($query) => $query->where(fn ($any) => $any->where('shared', true)->orWhere('user_id', '!=', $mine)))
            ->when($data['user_id'] ?? null, fn ($query, $id) => $query->where('user_id', $id))
            ->when($data['q'] ?? null, function ($query, string $words) {
                // `!` escapes: SQLite has no escape of its own and MySQL's is a backslash.
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $words).'%';
                $query->where(fn ($any) => $any->whereRaw("number like ? escape '!'", [$like])->orWhereRaw("name like ? escape '!'", [$like])
                    // The code at the foot of a printed letter, to see whether it is real.
                    ->orWhere('code', strtoupper(trim($words)))
                    ->orWhereHas('user', fn ($user) => $user->whereRaw("name like ? escape '!'", [$like])));
            })
            ->orderByDesc('id')->paginate(self::PER_PAGE);

        return response()->json([
            'letters' => collect($page->items())->map(fn (Letter $letter) => $this->letters->present($viewer, $letter)),
            'total' => $page->total(),
            'per_page' => self::PER_PAGE,
            'to_decide' => $this->letters->waitingFor($workspace, $viewer)->count(),
            // What people may ask for, and what HR may start from.
            'templates' => LetterTemplate::query()->where('workspace_id', $workspace->id)->when(! $all, fn ($query) => $query->where('on_request', true))->orderBy('name')->get()
                ->map(fn (LetterTemplate $template) => ['id' => $template->id, 'name' => $template->name, 'tells_pay' => LetterText::tellsPay($template->body)]),
        ]);
    }

    public function ask(Request $request)
    {
        $this->requireFeature($request, HrSetting::LETTERS);
        $data = $request->validate([
            'template_id' => ['required', 'integer'],
            'addressed_to' => ['nullable', 'string', 'max:160'],
            'purpose' => ['nullable', 'string', 'max:500'],
        ]);
        $template = $this->template($request, (int) $data['template_id']);
        abort_unless($template->on_request, 404);
        $letter = $this->letters->ask($this->workspace($request), $request->user(), $template, $data['addressed_to'] ?? null, $data['purpose'] ?? null);

        return $this->present($request, $letter, 201);
    }

    /** The text to start from, for one that was asked for or for a new one. Nothing is saved. */
    public function draft(Request $request)
    {
        $this->allowed($request, HrSetting::LETTERS, Permissions::HR_LETTERS);
        $data = $request->validate([
            'letter' => ['nullable', 'string'],
            'user_id' => ['required_without:letter', 'integer'],
            'template_id' => ['required_without:letter', 'integer'],
            'addressed_to' => ['nullable', 'string', 'max:160'],
        ]);
        $letter = isset($data['letter']) ? $this->letter($request, $data['letter']) : null;
        $person = $letter ? $letter->user : $this->employee($request, (int) $data['user_id']);
        $template = $letter ? $letter->template : $this->template($request, (int) $data['template_id']);
        // Its template may be gone since it was asked for. Then there is nothing to start from.
        $body = (string) $template?->body;
        $this->requireWriter($request, $person, ($letter?->has_pay ?? false) || LetterText::tellsPay($body));

        $known = $this->text->known($this->workspace($request), $person, $letter ? $letter->addressed_to : ($data['addressed_to'] ?? null), $this->membership($request)->allows(Permissions::PAYROLL_VIEW));

        return response()->json([
            // With what is not known still in it: the page turns that into fields.
            'body' => LetterText::put($body, $known),
            'known' => array_intersect_key($known, array_flip(LetterText::FACTS)),
            'facts' => $template?->facts ?? [],
            'countersign' => (bool) $template?->countersign,
            'prompt' => LetterText::put($template?->prompt() ?? 'Write the letter “'.$letter?->name.'” for {name}.', $known).($letter?->purpose ? ' They need it for this: '.$letter->purpose : ''),
            // As letters call them, for the AI on the device to leave alone.
            'name' => $known['name'],
        ]);
    }

    /** The page as it would be printed, of a letter that is still being written. Nothing is saved. */
    public function preview(Request $request, LetterPdf $paper)
    {
        $this->allowed($request, HrSetting::LETTERS, Permissions::HR_LETTERS);
        $data = $request->validate([
            'letter' => ['nullable', 'string'],
            'user_id' => ['required_without:letter', 'integer'],
            'name' => ['nullable', 'string', 'max:80'],
            'body' => ['nullable', 'string', 'max:10000'],
            ...$this->page(),
        ]);
        $letter = isset($data['letter']) ? $this->letter($request, $data['letter']) : null;
        $person = $letter ? $letter->user : $this->employee($request, (int) $data['user_id']);
        $this->requireWriter($request, $person, $letter?->has_pay ?? false);
        $page = $this->pageOf($request, $person, $data);

        return response($paper->draft($this->workspace($request), new Letter([
            'status' => Letter::ISSUED, 'number' => $this->letters->comingNumber($this->workspace($request)), 'name' => $letter ? $letter->name : ($data['name'] ?? ''),
            'body' => $data['body'] ?? '', 'page' => $page,
            'signer_name' => $request->user()->name, 'signer_title' => $request->user()->title, 'decided_at' => now(),
        ])), 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store, private']);
    }

    /**
     * The company's own AI writes or improves the text. Without a person or a letter it is a template.
     * Nothing is saved: whoever asked reads it first.
     */
    public function assist(Request $request, LetterWriter $writer)
    {
        $this->requireFeature($request, HrSetting::LETTERS);
        $data = $request->validate([
            'letter' => ['nullable', 'string'],
            'user_id' => ['nullable', 'integer'],
            'action' => ['required', Rule::in(array_keys(LetterWriter::ACTIONS))],
            'name' => ['nullable', 'string', 'max:80'],
            'body' => ['nullable', 'string', 'max:10000', 'required_unless:action,write'],
            'wish' => ['nullable', 'string', 'max:1000', 'required_if:action,write'],
            'addressed_to' => ['nullable', 'string', 'max:160'],
        ], ['wish.required_if' => 'Say what the letter should say.', 'body.required_unless' => 'There is no text to work on yet.']);
        $letter = isset($data['letter']) ? $this->letter($request, $data['letter']) : null;
        $person = $letter ? $letter->user : (isset($data['user_id']) ? $this->employee($request, (int) $data['user_id']) : null);
        if ($person) {
            $this->requirePermission($request, Permissions::HR_LETTERS);
            $this->requireWriter($request, $person, $letter?->has_pay ?? false);
        } else {
            $this->requirePermission($request, Permissions::HR_SETUP);
        }
        $model = $this->workspace($request);
        $setting = AssistantSetting::for($model);
        abort_unless($setting->works(), 422, 'Turn on '.config('smackchat.assistant.name').' in Settings first, with your own API key.');

        $lock = Cache::lock("letter-writer:{$request->user()->id}", 200);
        abort_unless($lock->get(), 409, 'A text is being written already.');
        try {
            $usage = AssistantUsage::query()->createOrFirst(['workspace_id' => $model->id, 'user_id' => $request->user()->id, 'day' => now()->timezone($model->timezone)->toDateString()])->refresh();
            abort_unless(AssistantUsage::query()->whereKey($usage->id)->where('messages', '<', $setting->daily_messages)->increment('messages'), 429, "You have used your {$setting->daily_messages} messages for today. You can go on tomorrow.");
            set_time_limit(220);

            return response()->json(['body' => $writer->write($setting, $usage, $model, $person, [
                'action' => $data['action'], 'name' => $letter ? $letter->name : ($data['name'] ?? ''), 'body' => $data['body'] ?? '', 'wish' => $data['wish'] ?? null,
                'addressed_to' => $letter ? $letter->addressed_to : ($data['addressed_to'] ?? null),
            ], $this->membership($request)->allows(Permissions::PAYROLL_VIEW))]);
        } catch (ProviderFailure $failure) {
            abort(422, $failure->getMessage());
        } finally {
            $lock->release();
        }
    }

    public function store(Request $request)
    {
        $this->allowed($request, HrSetting::LETTERS, Permissions::HR_LETTERS);
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'template_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'max:80'],
            'addressed_to' => ['nullable', 'string', 'max:160'],
            'shared' => ['required', 'boolean'],
            ...$this->body(),
            ...$this->page(),
        ]);
        $person = $this->employee($request, (int) $data['user_id']);
        $template = isset($data['template_id']) ? $this->template($request, (int) $data['template_id']) : null;
        $hasPay = $template !== null && LetterText::tellsPay($template->body);
        $this->requireWriter($request, $person, $hasPay);
        $page = $this->pageOf($request, $person, $data);
        $hasPay = $hasPay || $this->saysPay($request, $person, $data['body'], $page);

        return $this->present($request, $this->letters->write($this->workspace($request), $person, [
            'name' => $data['name'], 'body' => $data['body'], 'page' => $page, 'shared' => (bool) $data['shared'], 'has_pay' => $hasPay,
            'template_id' => $template?->id, 'addressed_to' => $data['addressed_to'] ?? null,
        ], $request->user()), 201);
    }

    public function decide(Request $request, string $workspace, string $letter)
    {
        $this->allowed($request, HrSetting::LETTERS, Permissions::HR_LETTERS);
        $row = $this->letter($request, $letter);
        $this->requireWriter($request, $row->user, $row->has_pay);
        $data = $request->validate([
            'issue' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
            ...($request->boolean('issue') ? [...$this->body(), ...$this->page()] : []),
        ]);

        if ($data['issue']) {
            $page = $this->pageOf($request, $row->user, $data);

            return $this->present($request, $this->letters->issue($this->workspace($request), $row, $data['body'], $page, $this->saysPay($request, $row->user, $data['body'], $page), $request->user()));
        }

        return $this->present($request, $this->letters->decline($this->workspace($request), $row, $data['note'] ?? null, $request->user()));
    }

    public function cancel(Request $request, string $workspace, string $letter)
    {
        $row = $this->letter($request, $letter);
        abort_unless($this->letters->present($this->membership($request), $row)['can']['cancel'], 403, 'You cannot cancel this letter.');

        return $this->present($request, $this->letters->cancel($this->workspace($request), $row, $request->user()));
    }

    public function pdf(Request $request, string $workspace, string $letter, LetterPdf $paper, AuditLogger $audit)
    {
        $row = $this->letter($request, $letter);
        abort_unless($this->letters->mayRead($this->membership($request), $row), 404);
        if ($row->user_id !== $request->user()->id) {
            $audit->record('hr.letter_opened', $this->workspace($request), $request->user(), ['member_id' => $row->user_id, 'letter' => $row->name, 'number' => $row->number], $row);
        }

        return response($paper->render($this->workspace($request), $row), 200, [
            'Content-Type' => 'application/pdf',
            // A number may have slashes in it.
            'Content-Disposition' => 'inline; filename="'.(trim(preg_replace('/[^A-Za-z0-9.-]+/', '-', (string) $row->number), '-') ?: 'letter').'.pdf"',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** One's own, or any for those who write them. For everyone else it is not there. */
    private function letter(Request $request, string $ref): Letter
    {
        $this->requireFeature($request, HrSetting::LETTERS);
        $row = Letter::query()->with('user')->where('workspace_id', $this->workspace($request)->id)->findOrFail($this->byRef($ref));
        $mine = $row->user_id === $request->user()->id;
        abort_unless($mine ? $row->shared : $this->membership($request)->allows(Permissions::HR_LETTERS), 404);

        return $row;
    }

    private function template(Request $request, int $id): LetterTemplate
    {
        return LetterTemplate::query()->where('workspace_id', $this->workspace($request)->id)->findOrFail($id);
    }

    private function requireWriter(Request $request, User $person, bool $hasPay): void
    {
        $member = $this->membership($request);
        abort_unless($this->letters->mayWrite($member, $person->id, false), 403, 'Someone else has to write your own letter.');
        abort_unless($this->letters->mayWrite($member, $person->id, $hasPay), 403, 'This letter says what someone earns, so it is for people who may see payroll.');
    }

    /** Asked only for someone who sees pay: anyone else could find an amount out by trying. */
    private function saysPay(Request $request, User $person, string $body, array $page): bool
    {
        return $this->membership($request)->allows(Permissions::PAYROLL_VIEW)
            && $this->text->saysPayOf($this->workspace($request), $person, implode("\n", [$body, ...array_column($page['facts'], 'value')]));
    }

    /** @return array<string, mixed> */
    private function page(): array
    {
        return [
            // The table of details: what stands there now, which whoever writes may have put right.
            'facts' => ['sometimes', 'array', 'max:'.count(LetterText::FACTS)],
            'facts.*.place' => ['required', 'distinct', Rule::in(LetterText::FACTS)],
            'facts.*.value' => ['nullable', 'string', 'max:200'],
            'countersign' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{facts: list<array{label: string, value: string}>, to: list<string>, signs: ?string}
     */
    private function pageOf(Request $request, User $person, array $data): array
    {
        $facts = $data['facts'] ?? [];
        // Someone who may not see pay does not write a line for it either.
        abort_if(array_intersect(array_column($facts, 'place'), LetterText::PAY) !== [] && ! $this->membership($request)->allows(Permissions::PAYROLL_VIEW), 403, 'This letter says what someone earns, so it is for people who may see payroll.');
        $known = $this->text->known($this->workspace($request), $person, null, false);

        return [
            'facts' => array_map(fn (array $fact) => ['label' => LetterText::PLACES[$fact['place']], 'value' => (string) ($fact['value'] ?? '')], array_values($facts)),
            // One that greets the person has their name and place in the company above it. A certificate for a bank does not.
            'to' => ! $this->greets($known['name'].' '.$person->name, $data['body'] ?? '') ? [] : array_values(array_filter([$known['name'], $known['job_title'] ?? null, $known['department'] ?? null])),
            // Under the second line, for whoever has to sign as well.
            'signs' => ($data['countersign'] ?? false) ? $known['name'] : null,
        ];
    }

    private function greets(string $names, string $body): bool
    {
        $greeting = mb_strtolower(strtok(ltrim($body), "\n") ?: '');

        // A greeting is a line of its own, and a sentence about the person is not one.
        return mb_strlen($greeting) < 120 && ! str_starts_with($greeting, 'to ')
            && collect(preg_split('/\s+/u', mb_strtolower($names)))->contains(fn (string $name) => mb_strlen($name) > 2 && str_contains($greeting, $name));
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        return ['body' => ['required', 'string', 'max:10000']];
    }

    private function present(Request $request, Letter $letter, int $status = 200)
    {
        return response()->json(['letter' => $this->letters->present($this->membership($request), $letter->fresh('user'))], $status);
    }
}
