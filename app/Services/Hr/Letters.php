<?php

namespace App\Services\Hr;

use App\Models\HrSetting;
use App\Models\Letter;
use App\Models\LetterTemplate;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Support\OpaqueId;
use App\Support\Permissions;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** HR letters: people ask for one, HR writes and issues it. What was issued is never changed, only withdrawn. */
class Letters
{
    /** Without letters and digits that look alike. */
    private const CODE_LETTERS = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private const WAITING_AT_ONCE = 10;

    public function __construct(private HrNotices $notices, private AuditLogger $audit) {}

    // ---- who may ---------------------------------------------------------------------------------

    /** Nobody but the owner issues their own letter, and one with pay in it is for people who may see pay. */
    public function mayDecide(WorkspaceMember $member, Letter $letter): bool
    {
        return $letter->status === Letter::PENDING && $this->mayWrite($member, $letter->user_id, $letter->has_pay);
    }

    public function mayWrite(WorkspaceMember $member, int $userId, bool $hasPay): bool
    {
        return $member->allows(Permissions::HR_LETTERS)
            && ($member->role === WorkspaceMember::OWNER || $member->user_id !== $userId)
            && (! $hasPay || $member->allows(Permissions::PAYROLL_VIEW));
    }

    public function mayRead(WorkspaceMember $member, Letter $letter): bool
    {
        return $letter->status !== Letter::PENDING && $letter->body !== null
            && (($letter->user_id === $member->user_id && $letter->shared) || $this->mayWrite($member, $letter->user_id, $letter->has_pay));
    }

    /** @return Collection<int, Letter> what waits for this person, the oldest first */
    public function waitingFor(Workspace $workspace, WorkspaceMember $member): Collection
    {
        if (! $member->allows(Permissions::HR_LETTERS) || ! HrSetting::for($workspace)->has(HrSetting::LETTERS)) {
            return collect();
        }

        return Letter::query()->with('user')->where('workspace_id', $workspace->id)->where('status', Letter::PENDING)->orderBy('id')->get()
            ->toBase()->filter(fn (Letter $letter) => $this->mayDecide($member, $letter))->values();
    }

    // ---- asking ----------------------------------------------------------------------------------

    public function ask(Workspace $workspace, User $person, LetterTemplate $template, ?string $addressedTo, ?string $purpose): Letter
    {
        $letter = $this->locked($workspace, function () use ($workspace, $person, $template, $addressedTo, $purpose) {
            if (Letter::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)->where('status', Letter::PENDING)->count() >= self::WAITING_AT_ONCE) {
                throw ValidationException::withMessages(['template_id' => 'You have enough requests waiting. Cancel one you no longer need.']);
            }

            return Letter::query()->create([
                'workspace_id' => $workspace->id, 'user_id' => $person->id, 'letter_template_id' => $template->id, 'status' => Letter::PENDING,
                'name' => $template->name, 'addressed_to' => $addressedTo, 'purpose' => $purpose, 'has_pay' => LetterText::tellsPay($template->body),
                'shared' => true, 'requested_by' => $person->id,
            ]);
        });
        $deciders = WorkspaceMember::query()->where('workspace_id', $workspace->id)->withAccess()->get()->filter(fn (WorkspaceMember $member) => $this->mayDecide($member, $letter))->pluck('user_id');
        $this->audit->record('hr.letter_asked', $workspace, $person, ['member_id' => $person->id, 'letter' => $letter->name], $letter);
        $this->notices->tell($workspace, 'letter-asked', $deciders, 'letter-'.$letter->id, $person->name, $person->id);
        $this->notices->changed($workspace);

        return $letter;
    }

    // ---- issuing ---------------------------------------------------------------------------------

    /**
     * Written by HR without anyone asking.
     *
     * @param  array{name: string, body: string, page: array<string, mixed>, shared: bool, has_pay: bool, template_id: ?int, addressed_to: ?string}  $data
     */
    public function write(Workspace $workspace, User $person, array $data, User $by): Letter
    {
        $letter = $this->locked($workspace, fn () => $this->sign($workspace, new Letter([
            'workspace_id' => $workspace->id, 'user_id' => $person->id, 'letter_template_id' => $data['template_id'], 'name' => $data['name'],
            'addressed_to' => $data['addressed_to'], 'has_pay' => $data['has_pay'], 'requested_by' => $by->id,
        ]), $data['body'], $data['page'], $data['shared'], $by));

        return $this->issued($workspace, $letter, $by);
    }

    /**
     * What someone asked for. They see it: they asked.
     *
     * @param  array<string, mixed>  $page
     */
    public function issue(Workspace $workspace, Letter $letter, string $body, array $page, bool $hasPay, User $by): Letter
    {
        $letter = $this->locked($workspace, fn () => $this->sign($workspace, $this->waiting($letter)->fill(['has_pay' => $letter->has_pay || $hasPay]), $body, $page, true, $by));

        return $this->issued($workspace, $letter, $by);
    }

    public function decline(Workspace $workspace, Letter $letter, ?string $note, User $by): Letter
    {
        $this->locked($workspace, fn () => $this->waiting($letter)->update(['status' => Letter::DECLINED, 'decision_note' => $note, 'decided_by' => $by->id, 'decided_at' => now()]));
        $this->audit->record('hr.letter_declined', $workspace, $by, ['member_id' => $letter->user_id, 'letter' => $letter->name], $letter);
        $this->notices->settled($workspace, 'letter-'.$letter->id);
        $this->notices->tell($workspace, 'letter-declined', [$letter->user_id], 'letter-'.$letter->id, except: $by->id);
        $this->notices->changed($workspace);

        return $letter->refresh();
    }

    /** By the person before it is decided, or by HR after: a letter that went out wrong is withdrawn, never rewritten. */
    public function cancel(Workspace $workspace, Letter $letter, User $by): Letter
    {
        $this->locked($workspace, function () use ($letter) {
            $status = $letter->status;
            abort_unless($letter->refresh()->status === $status && in_array($status, [Letter::PENDING, Letter::ISSUED], true), 409, 'This letter was changed meanwhile.');
            $letter->update(['status' => Letter::CANCELLED]);
        });
        $this->audit->record('hr.letter_cancelled', $workspace, $by, ['member_id' => $letter->user_id, 'letter' => $letter->name, 'number' => $letter->number], $letter);
        $this->notices->settled($workspace, 'letter-'.$letter->id);
        $this->notices->changed($workspace);

        return $letter;
    }

    /** Nobody has to decide on what someone who left asked for. */
    public function personLeft(Workspace $workspace, User $person): void
    {
        foreach (Letter::query()->where('workspace_id', $workspace->id)->where('user_id', $person->id)->where('status', Letter::PENDING)->get() as $letter) {
            $letter->update(['status' => Letter::CANCELLED]);
            $this->notices->settled($workspace, 'letter-'.$letter->id);
        }
    }

    private function waiting(Letter $letter): Letter
    {
        abort_unless($letter->refresh()->status === Letter::PENDING, 409, 'This request was already settled.');

        return $letter;
    }

    /** @param  array{facts: list<array{label: string, value: string}>, to: list<string>, signs: ?string}  $page */
    private function sign(Workspace $workspace, Letter $letter, string $body, array $page, bool $shared, User $by): Letter
    {
        if ($left = array_unique([...LetterText::gapsIn($body), ...collect($page['facts'])->filter(fn (array $fact) => blank($fact['value']))->pluck('label')->all()])) {
            throw ValidationException::withMessages(['body' => 'Fill in first: '.implode(', ', $left).'.']);
        }
        $letter->fill([
            'status' => Letter::ISSUED, 'number' => $this->nextNumber($workspace), 'body' => $body, 'page' => $page, 'shared' => $shared, 'decided_by' => $by->id, 'decided_at' => now(),
            'signer_name' => $by->name, 'signer_title' => $by->title, 'code' => $this->code(),
        ])->save();

        return $letter;
    }

    private function issued(Workspace $workspace, Letter $letter, User $by): Letter
    {
        $this->audit->record('hr.letter_issued', $workspace, $by, ['member_id' => $letter->user_id, 'letter' => $letter->name, 'number' => $letter->number], $letter);
        $this->notices->settled($workspace, 'letter-'.$letter->id);
        if ($letter->shared) {
            $this->notices->tell($workspace, 'letter-ready', $this->stillHere($workspace, $letter->user_id), 'letter-'.$letter->id, except: $by->id);
        }
        $this->notices->changed($workspace);

        return $letter;
    }

    /** @return list<int> a former employee has no workspace to open it in */
    private function stillHere(Workspace $workspace, int $userId): array
    {
        return WorkspaceMember::query()->where('workspace_id', $workspace->id)->where('user_id', $userId)->pluck('user_id')->all();
    }

    public function comingNumber(Workspace $workspace): string
    {
        $settings = HrSetting::for($workspace);

        return $settings->letter_prefix.$settings->next_letter;
    }

    private function nextNumber(Workspace $workspace): string
    {
        $settings = HrSetting::for($workspace);
        $next = $settings->next_letter;
        while (Letter::query()->where('workspace_id', $workspace->id)->where('number', $settings->letter_prefix.$next)->exists()) {
            $next++;
        }
        $settings->update(['next_letter' => $next + 1]);

        return $settings->letter_prefix.$next;
    }

    private function code(): string
    {
        return collect(range(1, 3))
            ->map(fn () => implode('', array_map(fn () => self::CODE_LETTERS[random_int(0, strlen(self::CODE_LETTERS) - 1)], range(1, 4))))
            ->implode('-');
    }

    // ---- shown -----------------------------------------------------------------------------------

    /** @return array<string, mixed> without its words, which are in the PDF */
    public function present(WorkspaceMember $viewer, Letter $letter): array
    {
        $mine = $letter->user_id === $viewer->user_id;

        return [
            'ref' => OpaqueId::encode($letter->id),
            'user' => People::present($letter->user),
            'mine' => $mine,
            'status' => $letter->status,
            'number' => $letter->number,
            'name' => $letter->name,
            'addressed_to' => $letter->addressed_to,
            'purpose' => $letter->purpose,
            'decision_note' => $letter->decision_note,
            'signed_by' => $letter->signer_name,
            'shared' => $letter->shared,
            'asked_at' => $letter->created_at->toIso8601String(),
            'decided_at' => $letter->decided_at?->toIso8601String(),
            'can' => [
                'decide' => $this->mayDecide($viewer, $letter),
                'open' => $this->mayRead($viewer, $letter),
                'cancel' => $letter->status === Letter::PENDING ? $mine : $letter->status === Letter::ISSUED && $this->mayWrite($viewer, $letter->user_id, $letter->has_pay),
            ],
        ];
    }

    public function locked(Workspace $workspace, Closure $work): mixed
    {
        return DB::transaction(function () use ($workspace, $work) {
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->value('id');

            return $work();
        });
    }
}
