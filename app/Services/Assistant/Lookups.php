<?php

namespace App\Services\Assistant;

use App\Http\Controllers\Api\ApprovalController;
use App\Http\Controllers\Api\AssetController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\ChannelController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\LeaveController;
use App\Http\Controllers\Api\LeaveSettingsController;
use App\Http\Controllers\Api\LetterController;
use App\Http\Controllers\Api\MemberController;
use App\Http\Controllers\Api\MyPayController;
use App\Http\Controllers\Api\NoticeController;
use App\Http\Controllers\Api\ScheduleController;
use App\Http\Controllers\Api\SupplyRequestController;
use App\Models\Notice;
use App\Support\Duration;
use App\Support\Money;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * What the assistant can look up. Each one asks the controller behind the same page of the app, as the
 * person who is asking, because the rules about who sees what are there. Then only named fields are
 * passed on: the answer goes to a company outside.
 *
 * Never pass on ID, passport or visa numbers, addresses, birth dates, private contacts, documents, the
 * reason or note of leave, positions, IP addresses, invite links, or anything out of a chat.
 *
 * Of pay, assets, supplies and HR letters only the person's own is read, through the page that shows
 * them their own. Never a bank detail, the reason or note of a request, a price, or what a letter says.
 */
class Lookups
{
    private const MOST_PEOPLE = 60;

    private const MOST_DAYS = 31;

    private const MOST_NOTICES = 20;

    /** @return array<string, mixed> */
    public function myToday(Asker $asker): array
    {
        $day = $this->read($asker, AttendanceController::class, 'today')['day'];
        $schedule = $this->read($asker, ScheduleController::class, 'show')['schedule'];

        return [
            'now' => now()->timezone($asker->workspace->timezone)->format('Y-m-d H:i'),
            'office_today' => $schedule['today'],
            'my_shift' => $day ? $this->day($asker, $day) : 'No check-in today.',
            'clocks_in_with' => $asker->workspace->officeOf($asker->user)?->attendance_type === 'machine'
                ? 'the attendance machine only'
                : 'SmackChat',
        ];
    }

    /** @return array<string, mixed> */
    public function myAttendance(Asker $asker, array $input): array
    {
        $dates = $this->period($input);
        $own = [...$dates, 'people' => [$asker->user->id]];
        $summary = $this->read($asker, AttendanceController::class, 'summary', $own);
        $days = $this->read($asker, AttendanceController::class, 'ledger', [...$own, 'per_page' => 50, 'direction' => 'desc']);
        $shown = array_slice($days['rows'], 0, self::MOST_DAYS);

        return [
            ...$dates,
            'total' => $this->totals($summary['people'][0] ?? null),
            'days' => array_map(fn (array $day) => $this->day($asker, $day), $shown),
            ...($days['total'] > count($shown) ? ['note' => 'Only the newest '.count($shown).' of '.$days['total'].' days are listed. The total covers all of them.'] : []),
        ];
    }

    /** @return array<string, mixed> */
    public function teamAttendance(Asker $asker, array $input): array
    {
        $this->require($asker, Permissions::ATTENDANCE_VIEW);
        $data = $this->check($input, ['person_ids' => ['sometimes', 'array', 'max:'.self::MOST_PEOPLE], 'person_ids.*' => ['integer']]);
        $dates = $this->period($input);
        $summary = $this->read($asker, AttendanceController::class, 'summary', [...$dates, ...(empty($data['person_ids']) ? [] : ['people' => $data['person_ids']])]);

        return [
            ...$dates,
            ...$this->some($summary['people'], fn (array $person) => [
                'person_id' => $person['user_id'],
                'name' => $person['user_name'],
                ...$this->totals($person),
            ]),
        ];
    }

    /** @return array<string, mixed> */
    public function whoIsIn(Asker $asker): array
    {
        $this->require($asker, Permissions::ATTENDANCE_VIEW);

        return $this->some($this->read($asker, AttendanceController::class, 'floor')['rows'], fn (array $day) => [
            'name' => $day['user_name'],
            ...$this->day($asker, $day),
        ]);
    }

    /** @return array<string, mixed> */
    public function leave(Asker $asker, array $input): array
    {
        $year = $this->check($input, ['year' => ['sometimes', 'integer']]);
        $answer = $this->read($asker, LeaveController::class, 'index', $year);
        $names = $this->names($asker);

        return [
            'types' => $answer['types'],
            'my_balances_in_days' => collect($answer['balances'])->map(fn (array $balance) => collect($balance)->only(['type_id', 'name', 'quota', 'carried', 'used', 'taken', 'upcoming', 'pending', 'remaining'])),
            'my_requests' => collect($answer['mine'])->map(fn (array $item) => collect($item)->only(['id', 'type', 'start_date', 'end_date', 'half', 'status', 'paid_days', 'unpaid_days', 'can_cancel'])),
            'my_approver' => $answer['approver']['name'] ?? null,
            'requests_waiting_for_my_decision' => count($answer['to_decide']),
            'who_is_away_in_the_next_30_days' => collect($answer['away'])->map(fn (array $away) => [
                'name' => $names->get($away['user_id'], 'Someone who left'),
                'type' => $away['type'],
                'half' => $away['half'],
                'from' => $away['from'],
                'until' => $away['until'],
            ]),
        ];
    }

    /** @return array<string, mixed> */
    public function people(Asker $asker, array $input): array
    {
        $wanted = mb_strtolower(trim($this->check($input, ['search' => ['sometimes', 'nullable', 'string', 'max:80']])['search'] ?? ''));
        $work = $asker->membership->allows(Permissions::EMPLOYEES_VIEW)
            ? collect($this->read($asker, EmployeeController::class, 'index')['employees'])->keyBy('user_id')
            : collect();
        $members = collect($this->read($asker, MemberController::class, 'index')['members']);
        $names = $members->pluck('name', 'id');

        $found = $members
            ->map(function (array $member) use ($work, $names) {
                $record = $work->get($member['id']);

                return [
                    'person_id' => $member['id'],
                    'name' => $member['name'],
                    'title' => $member['title'],
                    'email' => $member['email'],
                    'role' => $member['role'],
                    'online_now' => $member['online'],
                    'on_leave_today' => $member['on_leave'] !== null,
                    ...($record ? [
                        'employee_number' => $record['employee_number'],
                        'department' => $record['department'],
                        'employment_type' => $record['employment_type'],
                        'manager' => $names->get($record['manager_id']),
                        'hired_on' => $record['hired_on'],
                    ] : []),
                ];
            })
            ->filter(fn (array $person) => $wanted === '' || str_contains(
                mb_strtolower(implode(' ', array_filter([$person['name'], $person['title'], $person['email'], $person['department'] ?? null]))),
                $wanted,
            ));

        return $this->some($found->values()->all(), fn (array $person) => $person);
    }

    /** @return array<string, mixed> */
    public function myRecord(Asker $asker): array
    {
        $record = $this->read($asker, EmployeeController::class, 'show', [], ['workspace' => $asker->workspace->slug, 'user' => $asker->user])['employee'];

        return [
            ...collect($record)->only(['name', 'title', 'email', 'employee_number', 'department', 'employment_type', 'hired_on', 'probation_ends_on', 'contract_ends_on'])->all(),
            'manager' => $record['manager_id'] ? $this->names($asker)->get($record['manager_id']) : null,
        ];
    }

    /** @return array<string, mixed> */
    public function schedule(Asker $asker): array
    {
        $schedule = $this->read($asker, ScheduleController::class, 'show')['schedule'];
        $days = [1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $today = now()->timezone($asker->workspace->timezone)->toDateString();
        // They come oldest first. The ones that are over would push the next ones off the list.
        $ahead = array_values(array_filter($schedule['holidays'], fn (array $holiday) => $holiday['repeats_yearly'] || $holiday['observed_on'] >= $today));

        return [
            ...collect($schedule)->only(['timezone', 'work_start', 'work_end', 'break_allowance_minutes', 'today'])->all(),
            'work_days' => array_map(fn (int $day) => $days[$day] ?? $day, $schedule['work_days']),
            // Instead of the hours above, on those dates.
            'special_hours' => array_map(fn (array $hours) => collect($hours)->except('id')->all(), array_slice($schedule['special_hours'], -self::MOST_PEOPLE)),
            'holidays' => array_map(fn (array $holiday) => [
                'name' => $holiday['name'],
                'date' => $holiday['observed_on'],
                'every_year' => $holiday['repeats_yearly'],
            ], array_slice($ahead, 0, self::MOST_PEOPLE)),
        ];
    }

    /** @return array<string, mixed> */
    public function channels(Asker $asker): array
    {
        return $this->some($this->read($asker, ChannelController::class, 'index')['channels'], fn (array $channel) => [
            'channel' => $channel['slug'],
            'name' => $channel['label'],
            'type' => $channel['type'],
            'topic' => $channel['topic'],
            'description' => $channel['description'],
            'unread' => $channel['unread'],
            'members' => count($channel['member_ids']),
            'i_can_send' => $channel['can_post'] && $channel['type'] !== 'attendance',
        ]);
    }

    /** @return array<string, mixed> */
    public function leaveToDecide(Asker $asker): array
    {
        return $this->some($this->decidable($asker), fn (array $item) => [
            'request_id' => $item['id'],
            'person_id' => $item['user']['id'],
            'name' => $item['user']['name'],
            'type' => $item['type'],
            'start_date' => $item['start_date'],
            'end_date' => $item['end_date'],
            'half' => $item['half'],
            'days' => $item['days'],
            'days_over_their_quota' => $item['over_days'],
            'days_they_have_left' => $item['available_days'] ?? 'no limit',
            // That there is one, never what it says.
            'gave_a_reason' => $item['reason'] !== null,
        ]);
    }

    /** @return array<string, mixed> */
    public function leaveSetup(Asker $asker): array
    {
        $this->require($asker, Permissions::LEAVE_MANAGE);
        $setup = $this->read($asker, LeaveSettingsController::class, 'index');
        $types = collect($setup['types'])->keyBy('id');
        $names = $this->names($asker);
        $days = fn (int|float|null $days) => $days ?? 'no limit';

        return [
            'year' => $setup['year'],
            'types' => $types->values()->map(fn (array $type) => [
                'leave_type_id' => $type['id'],
                'name' => $type['name'],
                'in_use' => $type['active'],
                'days_a_year' => $days($type['quota_days']),
                'counts' => $type['counting'],
                'carries_over_up_to' => $type['carry_days'],
            ]),
            'people_with_their_own_number' => collect($setup['people'])->flatMap(fn (array $person) => array_map(fn (array $own) => [
                'person_id' => $person['user_id'],
                'name' => $names->get($person['user_id']),
                'type' => $types[$own['type_id']]['name'],
                'days_a_year' => $days($own['quota_days']),
            ], $person['quotas'])),
        ];
    }

    /**
     * What waits for this person to decide, as numbers, and what the bell has for them. The requests
     * themselves stay on the Approvals page: they have amounts, items and reasons of other people.
     *
     * @return array<string, mixed>
     */
    public function waiting(Asker $asker): array
    {
        $kinds = ['leave' => 'leave requests', 'loan' => 'advances and loans', 'expense' => 'expense claims', 'deduction' => 'changes to a deduction', 'payroll' => 'payrolls to approve', 'supplies' => 'supplies requests', 'letter' => 'letter requests', 'document' => 'employee documents to approve'];
        $waiting = collect($this->read($asker, ApprovalController::class, 'index')['items'])->countBy('kind');
        $bell = $this->read($asker, NoticeController::class, 'index');
        // Not those of the feed: nothing of it goes through here, not even that someone reacted.
        $unread = array_values(array_filter($bell['notices'], fn (array $notice) => ! $notice['read'] && $notice['type'] !== 'feed'));
        // Counted apart: the bell's own number has the feed in it, and its list is only the newest.
        $count = Notice::query()->where('workspace_id', $asker->workspace->id)->where('user_id', $asker->user->id)->whereNull('read_at')->where('type', '!=', 'feed')->count();

        return [
            'waiting_for_my_decision' => [
                'count' => $waiting->sum(),
                'by_kind' => $waiting->mapWithKeys(fn (int $count, string $kind) => [$kinds[$kind] ?? $kind => $count])->all(),
                'note' => 'Only leave can be decided here, by whoever may. Everything else is decided on the Approvals page.',
                'page' => "/w/{$asker->workspace->slug}/approvals",
            ],
            'told_and_not_read_yet' => [
                'count' => $count,
                // The words of a notification: they never have an amount, a reason or an item.
                'list' => array_map(fn (array $notice) => ['about' => $notice['type'], 'says' => $notice['body'], 'on' => $this->date($asker, $notice['created_at'])], array_slice($unread, 0, self::MOST_NOTICES)),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function myPay(Asker $asker): array
    {
        $pay = $this->read($asker, MyPayController::class, 'show');
        $money = fn (?int $amount, string $currency) => $amount === null ? null : Money::format($amount, $currency);

        return [
            'payslips' => array_map(fn (array $slip) => [
                'payslip' => $slip['ref'],
                'name' => $slip['name'],
                'from' => $slip['period_from'],
                'to' => $slip['period_to'],
                'payday' => $slip['pay_on'],
                'paid_on' => $slip['paid_on'],
                'net_pay' => $money($slip['net'], $slip['currency']),
                'gross_pay' => $money($slip['gross'], $slip['currency']),
            ], array_slice($pay['payslips'], 0, self::MOST_DAYS)),
            'advances_and_loans' => array_map(fn (array $loan) => [
                'kind' => $loan['kind'],
                'status' => $loan['status'],
                'asked_on' => $this->date($asker, $loan['asked_at']),
                'amount' => $money($loan['amount'], $loan['currency']),
                'paid_back_in' => $loan['installments'].($loan['installments'] === 1 ? ' payslip' : ' payslips'),
                'still_to_pay_back' => $loan['status'] === 'approved' ? $money($loan['balance'], $loan['currency']) : null,
            ], array_slice($pay['loans'], 0, self::MOST_DAYS)),
            'expense_claims' => array_map(fn (array $claim) => [
                'category' => $claim['category'],
                'spent_on' => $claim['spent_on'],
                'status' => $claim['status'],
                'amount' => $money($claim['amount'], $claim['currency']),
            ], array_slice($pay['expenses'], 0, self::MOST_DAYS)),
            'can_ask_for_an_advance_or_loan' => $pay['can_ask'],
            'most_that_can_be_asked_for' => $money($pay['loan_max'], $pay['currency']) ?? 'no limit',
            'most_payslips_to_pay_back_from' => $pay['loan_installments'],
            'can_claim_expenses' => $pay['can_claim'] ? 'Yes, on the page: a claim can need a receipt.' : false,
            'currency' => $pay['currency'],
            'page' => Modules::page($asker->workspace, Modules::PAYROLL),
        ];
    }

    /**
     * The lines of one payslip of their own. Asked with `peek`, so it does not count as opened.
     *
     * @return array<string, mixed>
     */
    public function myPayslip(Asker $asker, array $input): array
    {
        $ref = $this->check($input, ['payslip' => ['required', 'string', 'max:80']])['payslip'];
        $slip = $this->read($asker, MyPayController::class, 'slip', ['peek' => 1], ['workspace' => $asker->workspace->slug, 'payslip' => $ref])['payslip'];
        // Anyone's opens for whoever sees payroll. Here it is only ever their own.
        abort_unless(collect($this->read($asker, MyPayController::class, 'show')['payslips'])->contains('ref', $slip['ref']), 404);
        $money = fn (int $amount) => Money::format($amount, $slip['currency']);

        return [
            'name' => $slip['name'],
            'from' => $slip['period_from'],
            'to' => $slip['period_to'],
            'payday' => $slip['pay_on'],
            'paid_on' => $slip['paid_on'],
            'lines' => array_map(fn (array $line) => [
                'kind' => $line['kind'],
                'what' => $line['label'],
                'amount' => $money($line['amount']),
                // On a line someone added by hand this is their note, and a note stays on the payslip.
                'worked_out_as' => str_starts_with($line['key'], 'entry-') ? null : ($line['how'] ?? null),
                ...(isset($line['days']) ? ['days' => count($line['days'])] : []),
                // That it was made smaller, never why: the reason is on the payslip.
                ...(isset($line['agreed']['was']) ? ['was_before_it_was_reduced' => $money($line['agreed']['was'])] : []),
            ], $slip['lines']),
            'totals' => collect($slip['totals'])->only(['basic', 'earnings', 'gross', 'deductions', 'expenses', 'advances', 'repaid', 'net'])->map($money)->all(),
            'page' => Modules::page($asker->workspace, Modules::PAYROLL),
        ];
    }

    /**
     * Whether this person can ask for an advance or a loan, and within what. For the card of a suggestion.
     *
     * @return array{can_ask: bool, currency: string, loan_max: ?int, loan_installments: int}
     */
    public function loanRules(Asker $asker): array
    {
        return collect($this->read($asker, MyPayController::class, 'show'))->only(['can_ask', 'currency', 'loan_max', 'loan_installments'])->all();
    }

    /** @return array<string, mixed> */
    public function myAssets(Asker $asker): array
    {
        return [
            ...$this->some($this->read($asker, AssetController::class, 'mine')['assets'], fn (array $asset) => [
                'asset' => $asset['ref'],
                'name' => $asset['name'],
                'tag' => $asset['tag'],
                'category' => $asset['category'],
                'serial_number' => $asset['serial'],
                'with_me_since' => $asset['held_since'],
                'reported_problem' => $asset['problem'],
                'out_of_the_office_for' => $asset['out']['reason'] ?? null,
                'expected_back_on' => $asset['out']['expected_on'] ?? null,
            ]),
            'page' => Modules::page($asker->workspace, Modules::ASSETS),
        ];
    }

    /** @return array<string, mixed> */
    public function mySupplies(Asker $asker): array
    {
        $mine = $this->read($asker, SupplyRequestController::class, 'index', ['of' => 'mine']);
        $form = $this->read($asker, SupplyRequestController::class, 'options');
        $next = ['pending' => 'Waits for the approver', 'approved' => 'Approved. Waits to be handed over', 'issued' => 'Handed over. Waits for me to confirm that I have it'];

        return [
            'my_requests' => array_map(fn (array $request) => [
                'request' => $request['ref'],
                'number' => $request['number'],
                'asked_on' => $request['requested_on'],
                'status' => $request['status'],
                'next' => $next[$request['status']] ?? null,
                'items' => collect($request['items'])->map(fn (array $item) => collect($item)->only(['name', 'quantity', 'urgency'])->all())->all(),
            ], $mine['requests']),
            ...($mine['total'] > count($mine['requests']) ? ['note' => 'Only the newest '.count($mine['requests']).' of '.$mine['total'].' requests are listed.'] : []),
            'approver' => $form['approver'],
            'my_department' => $form['department'],
            'items_people_usually_ask_for' => $form['usual_items'],
            'page' => Modules::page($asker->workspace, Modules::SUPPLIES),
        ];
    }

    /**
     * What the form to ask for supplies starts with. For the card of a suggestion.
     *
     * @return array{approver: ?string, department: ?string}
     */
    public function supplyForm(Asker $asker): array
    {
        return collect($this->read($asker, SupplyRequestController::class, 'options'))->only(['approver', 'department'])->all();
    }

    /** @return array<string, mixed> */
    public function myLetters(Asker $asker): array
    {
        $answer = $this->read($asker, LetterController::class, 'index', ['of' => 'mine']);

        return [
            'my_letters' => array_map(fn (array $letter) => [
                'letter' => $letter['name'],
                'number' => $letter['number'],
                'status' => $letter['status'],
                'addressed_to' => $letter['addressed_to'],
                'asked_on' => $this->date($asker, $letter['asked_at']),
                'answered_on' => $this->date($asker, $letter['decided_at']),
            ], $answer['letters']),
            ...($answer['total'] > count($answer['letters']) ? ['note' => 'Only the newest '.count($answer['letters']).' of '.$answer['total'].' letters are listed.'] : []),
            'letters_i_can_ask_for' => array_map(fn (array $template) => ['letter_id' => $template['id'], 'name' => $template['name']], $answer['templates']),
            'page' => Modules::page($asker->workspace, Modules::LETTERS),
        ];
    }

    /**
     * What a leave request would use, and what is left before it. For the card of a suggestion.
     *
     * @return array{quote: array{days: float|int, covered_days: float|int, over_days: float|int, worked_days: int}, available_days: float|int|null}
     */
    public function leaveQuote(Asker $asker, array $input): array
    {
        return $this->read($asker, LeaveController::class, 'preview', $input);
    }

    /**
     * The requests this person may decide on, with the numbers to decide on. As the Leave page has them.
     *
     * @return list<array<string, mixed>>
     */
    public function decidable(Asker $asker): array
    {
        $answer = $this->read($asker, LeaveController::class, 'index');

        // The owner may decide on those of other approvers too.
        return collect([...$answer['to_decide'], ...$answer['all']])->where('can_decide', true)->unique('id')->sortBy('start_date')->values()->all();
    }

    /**
     * Asks a controller as this person. Which one and which method is always written out here, never
     * something the model chose.
     *
     * @param  class-string  $controller
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $route
     * @return array<string, mixed>
     */
    private function read(Asker $asker, string $controller, string $method, array $query = [], array $route = []): array
    {
        $request = Request::create('/', 'GET', $query, server: array_filter(['REMOTE_ADDR' => $asker->ip]));
        $request->setUserResolver(fn () => $asker->user);
        $request->attributes->set('workspace', $asker->workspace);
        $request->attributes->set('membership', $asker->membership);

        return app()->call([app($controller), $method], ['request' => $request, ...$route])->getData(true);
    }

    private function require(Asker $asker, string $permission): void
    {
        abort_unless($asker->membership->allows($permission), 403, 'This person may not see that.');
    }

    /** @return array<string, mixed> */
    private function check(array $input, array $rules): array
    {
        return Validator::make($input, $rules)->validate();
    }

    /** @return array{from: string, to: string} */
    private function period(array $input): array
    {
        $dates = $this->check($input, [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        if (Carbon::parse($dates['from'])->addYear()->lte(Carbon::parse($dates['to']))) {
            throw ValidationException::withMessages(['to' => 'Choose a period of one year or less.']);
        }

        return ['from' => $dates['from'], 'to' => $dates['to']];
    }

    private function date(Asker $asker, ?string $time): ?string
    {
        return $time ? Carbon::parse($time)->timezone($asker->workspace->timezone)->toDateString() : null;
    }

    /** @return Collection<int, string> */
    private function names(Asker $asker): Collection
    {
        return $asker->workspace->members()->pluck('users.name', 'users.id');
    }

    /** @return array<string, mixed> */
    private function day(Asker $asker, array $day): array
    {
        $clock = fn (?string $time) => $time ? Carbon::parse($time)->timezone($asker->workspace->timezone)->format('H:i') : null;

        return [
            'date' => $day['work_date'],
            'status' => $day['status'],
            'check_in' => $clock($day['check_in_at']),
            'check_out' => $clock($day['check_out_at']),
            'worked' => $day['work_label'],
            'break' => $day['break_label'],
            'overtime' => $day['overtime_label'],
            'holiday' => $day['holiday_name'],
            // Only the type. Whether it was paid is for the people who do the payroll.
            'leave' => $day['leave']['type'] ?? null,
            'missing_check_out' => $day['missing_checkout'],
            // From an attendance machine, and the check-out may still arrive: the hours are not final.
            ...(($day['hours_pending'] ?? false) || ($day['provisional'] ?? false) ? ['hours_not_final_yet' => true] : []),
            ...(($day['needs_review'] ?? false) ? ['waits_for_a_manager_to_check_it' => true] : []),
            ...(($day['corrected'] ?? false) ? ['corrected_by_a_manager' => true] : []),
        ];
    }

    /** @return array<string, mixed> */
    private function totals(?array $person): array
    {
        return [
            'days_worked' => $person['days'] ?? 0,
            'worked' => Duration::label($person['worked'] ?? 0),
            'overtime' => Duration::label($person['overtime'] ?? 0),
            'breaks' => Duration::label($person['breaks'] ?? 0),
            'leave_days' => $person['leave'] ?? 0,
        ];
    }

    /**
     * A long list is cut, and says so: the model must not take the part for the whole.
     *
     * @return array<string, mixed>
     */
    private function some(array $rows, callable $present): array
    {
        return [
            'count' => count($rows),
            'list' => array_map($present, array_slice($rows, 0, self::MOST_PEOPLE)),
            ...(count($rows) > self::MOST_PEOPLE ? ['note' => 'Only the first '.self::MOST_PEOPLE.' are listed.'] : []),
        ];
    }
}
