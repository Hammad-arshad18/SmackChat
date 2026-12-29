<?php

namespace App\Services\Payroll;

use App\Models\EmployeeRecord;
use App\Models\ExpenseClaim;
use App\Models\LeaveDay;
use App\Models\LeaveRequest;
use App\Models\PayAccount;
use App\Models\PayItem;
use App\Models\PayLoan;
use App\Models\PayLoanPayment;
use App\Models\Payroll;
use App\Models\PayrollAdjustment;
use App\Models\PayrollEntry;
use App\Models\PayrollSetting;
use App\Models\Payslip;
use App\Models\PayTerm;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\AttendanceTally;
use App\Services\LeaveBalances;
use App\Services\LeaveCalendar;
use App\Services\ScheduleInspector;
use App\Support\Money;
use App\Support\PayPeriods;
use App\Support\PayrollCalculator;
use App\Support\PayrollRules;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Turns salaries, attendance, leave, loans and expenses into the payslips of a draft. It reads all
 * of it again each time. Whoever calls `build` holds the lock of PayrollService.
 */
class PayrollBuilder
{
    /** What has to be put right before a payroll can be submitted. The rest is only pointed out. */
    public const BLOCKING = ['missing_rate', 'below_zero', 'no_salary', 'deduction_waiting'];

    public function __construct(
        private AttendanceTally $tally,
        private LeaveCalendar $leave,
        private LeaveBalances $balances,
        private ScheduleInspector $schedule,
    ) {}

    /** Works out every payslip of a draft again. Returns whether any figure changed. */
    public function build(Payroll $payroll): bool
    {
        $workspace = $payroll->workspace;
        $slips = $payroll->payslips()->get()->keyBy('user_id');
        $before = $slips->map(fn (Payslip $slip) => [$slip->status, $slip->figures])->all();
        $ids = $this->people($payroll, $slips);

        // Someone who is no longer paid on this schedule, or whose account is gone.
        $payroll->payslips()->where(fn ($query) => $query->whereNull('user_id')->orWhereNotIn('user_id', $ids))->get()->each(function (Payslip $gone) {
            $this->release($gone);
            $gone->delete();
        });
        $slips->each(fn (Payslip $slip) => $this->release($slip));

        $context = $this->context($workspace);
        $names = User::query()->whereKey($ids)->pluck('name', 'id');
        $loans = $this->loans($workspace, $ids);
        $claims = ExpenseClaim::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $ids)
            ->where('status', ExpenseClaim::APPROVED)->whereNull('payslip_id')
            ->when($payroll->kind !== Payroll::SETTLEMENT, fn ($query) => $query->where('spent_on', '<', $payroll->period_to->copy()->addDay()->toDateString()))
            ->orderBy('spent_on')->get()->groupBy('user_id');
        $figures = $this->figures($payroll, $ids, $context, $loans, $claims);

        foreach ($ids as $id) {
            $slip = $slips->get($id) ?? new Payslip(['payroll_id' => $payroll->id, 'workspace_id' => $workspace->id, 'user_id' => $id, 'status' => Payslip::INCLUDED]);
            $slip->fill(['name' => $names[$id], 'currency' => $figures[$id]['currency'], 'figures' => $figures[$id]])->save();
            if ($slip->status !== Payslip::LEFT_OUT) {
                $this->reserve($payroll, $slip, $loans->get($id, collect()), $claims->get($id, collect()));
            }
        }

        $payroll->update(['calculated_at' => now(), 'currency' => $context['currency'], 'frozen' => $context]);
        $payroll->unsetRelation('payslips');
        $after = $payroll->payslips()->get()->keyBy('user_id')->map(fn (Payslip $slip) => [$slip->status, $slip->figures])->all();
        ksort($before);
        ksort($after);

        return $before != $after;
    }

    /** Gives back what a payslip had taken: loan installments and expenses can go into another one. */
    public function release(Payslip $slip): void
    {
        PayLoanPayment::query()->where('payslip_id', $slip->id)->delete();
        ExpenseClaim::query()->where('payslip_id', $slip->id)->update(['payslip_id' => null]);
    }

    /**
     * What the rules, attendance and leave as they are now would have made of a finished payroll.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>> figures by user id
     */
    public function again(Payroll $payroll, array $ids): array
    {
        return $this->figures($payroll, $ids, $payroll->frozen, collect(), collect());
    }

    /** The rules a payroll is worked out with. Kept with it, so a later change of a rule does not reach it. */
    public function context(Workspace $workspace): array
    {
        $settings = PayrollSetting::for($workspace);

        return [
            'currency' => $settings->currency,
            'rules' => $settings->allRules(),
            'standard' => $workspace->standardDayMinutes(),
            'items' => PayItem::query()->where('workspace_id', $workspace->id)->where('active', true)->orderBy('position')->orderBy('id')->get()
                ->map(fn (PayItem $item) => $item->present())->all(),
        ];
    }

    /**
     * Currencies this payroll needs a rate for: what people are paid in, and what they spent.
     *
     * @return list<string>
     */
    public function currencies(Payroll $payroll): array
    {
        $slips = $payroll->payslips()->get(['id', 'currency', 'user_id']);

        return $slips->pluck('currency')
            ->concat(ExpenseClaim::query()->where('workspace_id', $payroll->workspace_id)->where('status', ExpenseClaim::APPROVED)->whereIn('user_id', $slips->pluck('user_id')->filter())
                ->where(fn ($query) => $query->whereNull('payslip_id')->orWhereIn('payslip_id', $slips->pluck('id')))->pluck('currency'))
            ->unique()->reject($payroll->currency)->sort()->values()->all();
    }

    // ---- who ---------------------------------------------------------------------------------

    /**
     * @param  Collection<int, Payslip>  $slips
     * @return list<int>
     */
    private function people(Payroll $payroll, Collection $slips): array
    {
        // Chosen when it was made.
        if ($payroll->kind !== Payroll::REGULAR) {
            return $slips->keys()->filter()->map(fn ($id) => (int) $id)->values()->all();
        }

        $members = WorkspaceMember::query()->where('workspace_id', $payroll->workspace_id)->pluck('user_id');

        return PayTerm::query()
            ->where('workspace_id', $payroll->workspace_id)
            ->whereIn('user_id', $members)
            ->where('effective_from', '<', $payroll->period_to->copy()->addDay()->toDateString())
            ->orderByDesc('effective_from')
            ->get(['id', 'user_id', 'pay_schedule_id', 'effective_from'])
            ->unique('user_id')
            ->where('pay_schedule_id', $payroll->pay_schedule_id)
            ->pluck('user_id')->sort()->values()->all();
    }

    // ---- figures -----------------------------------------------------------------------------

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $context
     * @param  Collection<int, Collection<int, PayLoan>>  $loans
     * @param  Collection<int, Collection<int, ExpenseClaim>>  $claims
     * @return array<int, array<string, mixed>>
     */
    private function figures(Payroll $payroll, array $ids, array $context, Collection $loans, Collection $claims): array
    {
        $workspace = $payroll->workspace;
        $workspace->loadMissing('holidays');
        // A rule that was added after an old payroll was kept.
        $context['rules'] = PayrollRules::complete($context['rules']);
        $from = $payroll->period_from->toDateString();
        $to = $payroll->period_to->toDateString();
        $of = fn (string $model) => $model::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $ids);

        $terms = $of(PayTerm::class)->with('schedule')->where('effective_from', '<', $payroll->period_to->copy()->addDay()->toDateString())->orderBy('effective_from')->get()->groupBy('user_id');
        $records = $of(EmployeeRecord::class)->get(['id', 'user_id', 'hired_on'])->keyBy('user_id');
        $members = $of(WorkspaceMember::class)->get(['id', 'user_id', 'created_at'])->keyBy('user_id');
        $accounts = $of(PayAccount::class)->get()->keyBy('user_id');
        $entries = $payroll->entries()->orderBy('id')->get()->groupBy('user_id');
        $adjustments = $payroll->adjustments()->orderBy('id')->get()->groupBy('user_id');
        $leave = $this->leave->between($workspace, $from, $to, $ids)->groupBy('user_id');
        $days = $payroll->kind === Payroll::EXTRA ? [] : $this->tally->days($workspace, $from, $to, $ids, $leave->flatten(1));
        $working = array_flip($this->schedule->workingDates($workspace, $payroll->period_from, $payroll->period_to));
        $pending = $of(LeaveRequest::class)->where('status', LeaveRequest::PENDING)
            ->where('start_date', '<=', $to.' 23:59:59')->where('end_date', '>=', $from)->pluck('user_id')->countBy();
        $today = now()->timezone($workspace->timezone)->toDateString();
        $all = [];

        foreach ($ids as $id) {
            /** @var Collection<int, PayTerm> $theirs */
            $theirs = $terms->get($id, collect());
            $current = $theirs->last();
            $currency = $current?->currency ?? $context['currency'];
            $rate = $this->rate($payroll, $context['currency'], $currency);
            $problems = [];
            $note = function (string $code, int $count = 0) use (&$problems) {
                $problems[] = ['code' => $code, 'blocks' => in_array($code, self::BLOCKING, true), 'count' => $count];
            };
            if (! $current) {
                $note('no_salary');
            }

            $segments = [];
            $facts = $days[$id] ?? [];
            if ($current && $payroll->kind !== Payroll::EXTRA && ($payroll->options['salary'] ?? true)) {
                $joined = $members->get($id)?->created_at?->copy()->timezone($workspace->timezone)->toDateString();
                $absent = $this->tally->absent($working, $today, $joined ?? array_key_first($facts), $facts, $leave->get($id, collect()));
                $segments = $this->segments($payroll, $context, $theirs, $records->get($id)?->hired_on?->toDateString(), $facts, $leave->get($id, collect()), $absent, $working);
            }

            $spent = [];
            foreach ($claims->get($id, []) as $claim) {
                $worth = $this->rate($payroll, $context['currency'], $claim->currency);
                if (! $worth || ! $rate) {
                    $note('missing_rate');

                    continue;
                }
                $main = Money::convert($claim->amount, $claim->currency, $context['currency'], $worth);
                $spent[] = [
                    'id' => $claim->id,
                    'label' => 'Expense: '.$claim->category,
                    'amount' => $claim->currency === $currency ? $claim->amount : Money::convert($main, $context['currency'], $currency, 1 / $rate),
                    'how' => $claim->spent_on->format('j M').($claim->currency === $currency ? '' : ', '.Money::format($claim->amount, $claim->currency)),
                ];
            }

            // The last word on each line. In another currency it would mean something else.
            $asked = $adjustments->get($id, collect());
            $last = $asked->where('status', PayrollAdjustment::APPROVED)->where('removes', false)->keyBy('line')->whereNotNull('amount');
            $agreed = $last->where('currency', $currency);
            if ($asked->contains('status', PayrollAdjustment::WAITING)) {
                $note('deduction_waiting');
            }
            if ($agreed->count() < $last->count()) {
                $note('agreed_changed');
            }

            $result = PayrollCalculator::run([
                'currency' => $currency,
                'main' => $context['currency'],
                'rate' => $rate,
                'frequency' => $current?->schedule->frequency ?? PayPeriods::MONTHLY,
                'kind' => $payroll->kind,
                'rules' => $context['rules'],
                'standard' => $context['standard'],
                'segments' => $segments,
                'items' => $current ? $this->itemsOf($context['items'], $current, $to) : [],
                'entries' => $this->entriesOf($entries->get($id, collect())),
                'expenses' => $spent,
                'loans' => $this->loansOf($payroll, $loans->get($id, collect()), $currency, $note),
                'earns_overtime' => $current?->earns_overtime ?? false,
                'follows_attendance' => $current?->follows_attendance ?? false,
                'leaving' => $payroll->kind === Payroll::SETTLEMENT ? $this->leavingOf($payroll) : null,
                'agreed' => $agreed->map(fn (PayrollAdjustment $row) => [
                    'amount' => $row->amount, 'of' => $row->was, 'reason' => $row->reason, 'by' => $row->created_by, 'approved_by' => $row->decided_by,
                    'on' => ($row->decided_at ?? $row->created_at)->copy()->timezone($workspace->timezone)->toDateString(),
                ])->all(),
            ]);

            // Attendance or a rule moved it after they agreed: the smaller amount may not be right any more.
            foreach ($result['lines'] as $line) {
                if (isset($line['agreed']) && $line['agreed']['was'] !== $agreed[$line['key']]->was) {
                    $note('agreed_changed');
                }
            }

            if (! $rate) {
                $note('missing_rate');
            }
            if ($result['totals']['net'] < 0) {
                $note('below_zero');
            }
            if ($current && $payroll->kind !== Payroll::EXTRA) {
                $this->check($facts, $pending->get($id, 0), $note);
            }
            if (! $accounts->get($id)?->ready()) {
                $note('no_account');
            }

            $all[$id] = [
                ...$result,
                'currency' => $currency,
                'rate' => $rate,
                'time' => $this->together($segments),
                'terms' => $current ? ['id' => $current->id, 'basis' => $current->basis, 'amount' => $current->amount, 'items' => $current->items ?? [], 'from' => $current->effective_from->toDateString(), 'by' => $current->created_by] : null,
                'account' => $accounts->get($id) ? ['changed_at' => $accounts->get($id)->changed_at?->toIso8601String(), 'by' => $accounts->get($id)->updated_by] : null,
                'problems' => collect($problems)->unique('code')->values()->all(),
            ];
        }

        return $all;
    }

    /** What one unit of a currency is worth in the main one, as entered for this payroll; 0 when it was not. */
    private function rate(Payroll $payroll, string $main, string $currency): float
    {
        return $currency === $main ? 1.0 : (float) ($payroll->rates[$currency] ?? 0);
    }

    /** @param  array<string, array<string, mixed>>  $facts */
    private function check(array $facts, int $pending, callable $note): void
    {
        foreach (['missing_checkout', 'needs_review', 'open'] as $code) {
            if ($count = count(array_filter($facts, fn (array $day) => $day[$code]))) {
                $note($code, $count);
            }
        }
        if ($pending) {
            $note('pending_leave', $pending);
        }
    }

    /**
     * The days someone is paid for, cut where their terms change and where a period ends.
     *
     * @param  Collection<int, PayTerm>  $terms  oldest first
     * @param  array<string, array<string, mixed>>  $facts
     * @param  Collection<int, LeaveDay>  $leave
     * @param  array<string, float>  $absent
     * @param  array<string, int>  $working
     * @return list<array<string, mixed>>
     */
    private function segments(Payroll $payroll, array $context, Collection $terms, ?string $hired, array $facts, Collection $leave, array $absent, array $working): array
    {
        $workspace = $payroll->workspace;
        $start = max($payroll->period_from->toDateString(), $terms->first()->effective_from->toDateString(), $hired ?? '');
        $end = $payroll->period_to->toDateString();
        $schedule = $terms->last()->schedule;
        $units = $leave->keyBy(fn (LeaveDay $day) => $day->date->toDateString());
        $segments = [];

        // A regular payroll is one period, also when its schedule was changed since.
        $periods = $payroll->kind === Payroll::REGULAR ? [[$payroll->period_from->toDateString(), $end]] : $schedule->periods()->between($start, $end);
        foreach ($start <= $end ? $periods : [] as [$from, $to]) {
            $period = [
                'key' => $from,
                'working' => $this->schedule->workingDays($workspace, Carbon::parse($from), Carbon::parse($to)),
                'calendar' => (int) Carbon::parse($from)->diffInDays(Carbon::parse($to)) + 1,
            ];
            $first = max($from, $start);
            $last = min($to, $end);
            $whole = $first === $from && $last === $to;

            foreach ($terms as $index => $term) {
                $next = $terms->get($index + 1)?->effective_from->copy()->subDay()->toDateString();
                $begins = max($first, $term->effective_from->toDateString());
                $ends = min($last, $next ?? $last);
                if ($begins > $ends) {
                    continue;
                }
                $segments[] = [
                    'period' => $period,
                    'whole' => $whole,
                    'calendar' => (int) Carbon::parse($begins)->diffInDays(Carbon::parse($ends)) + 1,
                    'working' => $this->schedule->workingDays($workspace, Carbon::parse($begins), Carbon::parse($ends)),
                    'basis' => $term->basis,
                    'amount' => $term->amount,
                    'time' => $this->time($workspace, $context, $schedule->frequency, $begins, $ends, $facts, $units, $absent, $working),
                ];
            }
        }

        return $segments;
    }

    /**
     * @param  Collection<string, LeaveDay>  $leave  by date
     * @return array<string, mixed>
     */
    private function time(Workspace $workspace, array $context, string $frequency, string $from, string $to, array $facts, Collection $leave, array $absent, array $working): array
    {
        $rules = $context['rules'];
        $time = [
            'worked_minutes' => 0, 'regular_minutes' => 0, 'missing_break' => 0, 'present_units' => 0, 'off_units' => 0, 'paid_leave_units' => 0,
            'holiday_units' => 0, 'unpaid_units' => 0, 'absent_units' => 0, 'late_minutes' => 0, 'early_minutes' => 0,
            // What the hours of those days come to, for someone paid by the hour.
            'paid_leave_minutes' => 0, 'holiday_minutes' => 0,
            'overtime' => ['work' => 0, 'off' => 0, 'holiday' => 0],
            // The dates behind each deduction, by the key of its line.
            'days' => [],
        ];
        $everyDay = PayrollRules::dayBasis($rules, $frequency) !== 'working';
        $week = array_map('intval', $workspace->work_days ?? []);

        for ($cursor = Carbon::parse($from); $cursor->toDateString() <= $to; $cursor->addDay()) {
            $date = $cursor->toDateString();
            $isWorking = isset($working[$date]);
            $standard = $workspace->hoursOn($date)['name'] === null ? $context['standard'] : $workspace->standardDayMinutes($date);

            if ($off = $leave->get($date)) {
                $time['paid_leave_units'] += $isWorking ? $off->paid_units : 0;
                $time['paid_leave_minutes'] += $isWorking ? intdiv($standard * $off->paid_units, LeaveDay::FULL) : 0;
                if (($isWorking || $everyDay) && $off->units > $off->paid_units) {
                    $time['unpaid_units'] += $off->units - $off->paid_units;
                    $time['days']['unpaid-leave'][] = ['date' => $date, 'units' => $off->units - $off->paid_units];
                }
            }
            if ($missing = (int) round(($absent[$date] ?? 0) * LeaveDay::FULL)) {
                $time['absent_units'] += $missing;
                $time['days']['absence'][] = ['date' => $date, 'units' => $missing];
            }
            if (! $isWorking && in_array($cursor->dayOfWeekIso, $week, true) && $this->schedule->holidayOn($workspace, $cursor)) {
                $time['holiday_units'] += LeaveDay::FULL;
                $time['holiday_minutes'] += $standard;
            }
            if (! $day = $facts[$date] ?? null) {
                continue;
            }

            // Still running: its hours count once it is over, or the figures would change every minute.
            if ($day['open']) {
                $day = [...$day, 'worked' => 0, 'overtime' => 0, 'missing_break' => 0];
            }
            $overtime = $day['overtime'] < $rules['overtime_minimum'] ? 0 : $day['overtime'] - $day['overtime'] % max(1, (int) $rules['overtime_step']);
            $time['overtime'][$day['kind']] += $overtime;
            $time['worked_minutes'] += $day['worked'];
            $time['regular_minutes'] += $day['worked'] - $overtime;
            $time['missing_break'] += $day['missing_break'];
            foreach (['late', 'early'] as $what) {
                if ($day[$what] > $rules[$what.'_grace']) {
                    $time[$what.'_minutes'] += $day[$what];
                    $time['days'][$what][] = ['date' => $date, 'minutes' => $day[$what]];
                }
            }
            if ($day['kind'] === 'work') {
                $time['present_units'] += LeaveDay::FULL - ($off?->units ?? 0);
            } elseif ($day['worked'] > 0 || $day['missing_checkout'] || $day['open']) {
                $time['off_units'] += LeaveDay::FULL;
            }
        }

        return $time;
    }

    /**
     * @param  list<array<string, mixed>>  $segments
     * @return array<string, mixed>|null
     */
    private function together(array $segments): ?array
    {
        $sum = null;
        foreach (array_column($segments, 'time') as $time) {
            // The days stand with the lines they are for.
            foreach (array_diff_key($time, ['days' => 1]) as $key => $value) {
                $sum[$key] = is_array($value)
                    ? array_map(fn (int $a, int $b) => $a + $b, array_combine(array_keys($value), $value), $sum[$key] ?? [0, 0, 0])
                    : ($sum[$key] ?? 0) + $value;
            }
        }
        if ($sum) {
            $sum['overtime'] = array_combine(['work', 'off', 'holiday'], array_values($sum['overtime']));
        }

        return $sum;
    }

    /**
     * The pay items that are someone's on the last day, with their own amounts.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function itemsOf(array $items, PayTerm $terms, string $on): array
    {
        $mine = $terms->items ?? [];
        $list = [];

        foreach ($items as $item) {
            $own = $mine[$item['id']] ?? null;
            if (($item['starts_on'] && $item['starts_on'] > $on) || ($item['ends_on'] && $item['ends_on'] < $on) || ($own['off'] ?? false) || (! $item['everyone'] && $own === null)) {
                continue;
            }
            if (isset($own['amount'])) {
                $item['own_amount'] = (int) $own['amount'];
            }
            if (isset($own['percent'])) {
                $item['config']['percent'] = $own['percent'];
            }
            $list[] = $item;
        }

        return $list;
    }

    /**
     * @param  Collection<int, PayrollEntry>  $entries
     * @return list<array<string, mixed>>
     */
    private function entriesOf(Collection $entries): array
    {
        return $entries->map(fn (PayrollEntry $entry) => [
            'id' => $entry->id,
            'kind' => $entry->kind,
            'label' => $entry->label,
            'amount' => $entry->amount,
            'taxable' => $entry->taxable,
            'item_id' => $entry->pay_item_id,
            'quantity' => $entry->quantity,
            'note' => implode(' · ', array_filter([$entry->happened_on?->format('j M Y'), $entry->note])) ?: null,
        ])->values()->all();
    }

    // ---- loans and expenses ------------------------------------------------------------------

    /**
     * @param  list<int>  $ids
     * @return Collection<int, Collection<int, PayLoan>>
     */
    private function loans(Workspace $workspace, array $ids): Collection
    {
        return PayLoan::query()->with('payments')->where('workspace_id', $workspace->id)->whereIn('user_id', $ids)
            ->where('status', PayLoan::APPROVED)->orderBy('id')->get()->groupBy('user_id');
    }

    /**
     * @param  Collection<int, PayLoan>  $loans
     * @return list<array<string, mixed>>
     */
    private function loansOf(Payroll $payroll, Collection $loans, string $currency, callable $note): array
    {
        $list = [];
        foreach ($loans as $loan) {
            $waiting = $loan->with_payroll && $loan->sum('out') === 0;
            $started = $loan->starts_on === null || $loan->starts_on->lte($payroll->period_to);
            $row = [
                'id' => $loan->id,
                'label' => $loan->kind === 'advance' ? 'Salary advance' : 'Loan',
                // Not to someone who is leaving.
                'out' => $waiting && $payroll->kind !== Payroll::SETTLEMENT ? $loan->amount : 0,
                'due' => match (true) {
                    $waiting => 0,
                    $payroll->kind === Payroll::SETTLEMENT => $loan->balance(),
                    $payroll->kind === Payroll::REGULAR && $started => $loan->installment(),
                    default => 0,
                },
                'balance' => $loan->balance(),
            ];
            if ($row['out'] === 0 && $row['due'] === 0) {
                continue;
            }
            // Lent in what they were paid in then. Someone has to settle it by hand.
            $loan->currency === $currency ? $list[] = $row : $note('loan_currency');
        }

        return $list;
    }

    /**
     * @param  Collection<int, PayLoan>  $loans
     * @param  Collection<int, ExpenseClaim>  $claims
     */
    private function reserve(Payroll $payroll, Payslip $slip, Collection $loans, Collection $claims): void
    {
        $lines = collect($slip->figures['lines'])->keyBy('key');

        foreach ($loans as $loan) {
            foreach (['out' => 'advance-', 'back' => 'loan-'] as $direction => $prefix) {
                // Nothing is taken when they agreed to skip it.
                if (($line = $lines->get($prefix.$loan->id)) && $line['amount'] > 0) {
                    $loan->payments()->create(['payslip_id' => $slip->id, 'direction' => $direction, 'amount' => $line['amount'], 'happened_on' => $payroll->pay_on]);
                }
            }
        }
        ExpenseClaim::query()->whereKey($claims->filter(fn (ExpenseClaim $claim) => $lines->has('expense-'.$claim->id))->pluck('id'))->update(['payslip_id' => $slip->id]);
    }

    // ---- leaving -----------------------------------------------------------------------------

    /** @return array{unused_units: int, service_days: int} */
    private function leavingOf(Payroll $payroll): array
    {
        $since = $payroll->options['service_from'] ?? null;

        return [
            'unused_units' => (int) round(($payroll->options['unused_days'] ?? 0) * LeaveDay::FULL),
            'service_days' => $since ? (int) Carbon::parse($since)->diffInDays($payroll->period_to) + 1 : 0,
        ];
    }

    /** The first day that counts as service: the start date, else when they joined, else their first salary. */
    public function serviceSince(Workspace $workspace, int $userId): ?string
    {
        $of = fn (string $model) => $model::query()->where('workspace_id', $workspace->id)->where('user_id', $userId);

        return $of(EmployeeRecord::class)->first()?->hired_on?->toDateString()
            ?? $of(WorkspaceMember::class)->first()?->created_at?->toDateString()
            ?? $of(PayTerm::class)->orderBy('effective_from')->first()?->effective_from->toDateString();
    }

    /**
     * A whole month on these terms with nothing taken off, and what leaving would add to it. Nothing is
     * saved. It is the calculation of a real payslip, so an estimate and the settlement that follows agree.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, float|int>  $rates
     * @param  array{unused_units: int, service_days: int}|null  $leaving
     * @return array{lines: list<array<string, mixed>>, totals: array<string, int>}
     */
    public function imagined(array $context, array $rates, PayTerm $terms, string $on, ?array $leaving = null): array
    {
        $none = array_fill_keys([
            'worked_minutes', 'regular_minutes', 'missing_break', 'present_units', 'off_units', 'paid_leave_units', 'holiday_units',
            'unpaid_units', 'absent_units', 'late_minutes', 'early_minutes', 'paid_leave_minutes', 'holiday_minutes',
        ], 0);

        return PayrollCalculator::run([
            'currency' => $terms->currency,
            'main' => $context['currency'],
            'rate' => $terms->currency === $context['currency'] ? 1.0 : (float) ($rates[$terms->currency] ?? 0),
            'frequency' => PayPeriods::MONTHLY,
            'kind' => $leaving ? Payroll::SETTLEMENT : Payroll::REGULAR,
            'rules' => PayrollRules::complete($context['rules']),
            'standard' => $context['standard'],
            'segments' => [[
                'period' => ['key' => $on, 'working' => 1, 'calendar' => 1], 'working' => 1, 'calendar' => 1, 'whole' => true,
                'basis' => $terms->basis, 'amount' => $terms->amount, 'time' => [...$none, 'overtime' => ['work' => 0, 'off' => 0, 'holiday' => 0]],
            ]],
            'items' => $this->itemsOf($context['items'], $terms, $on),
            'entries' => [], 'expenses' => [], 'loans' => [],
            'earns_overtime' => false, 'follows_attendance' => false,
            'leaving' => $leaving,
        ]);
    }

    /** Leave someone earned by their last day and did not take, in days, of the types the company pays out. */
    public function unusedLeave(Workspace $workspace, User $user, string $lastDay, ?string $since): float
    {
        $rules = PayrollSetting::for($workspace)->allRules();
        $day = Carbon::parse($lastDay);
        $units = 0;

        foreach ($workspace->leaveTypes()->with('quotas')->whereKey($rules['leave_payout_types'])->get() as $type) {
            $ledger = $this->balances->ledger($workspace, $type, $user);
            $quota = $ledger->quota($day->year);
            // Without a limit there is nothing that is left.
            if ($quota === null) {
                continue;
            }
            if ($rules['leave_payout_earned']) {
                $begins = max($day->copy()->startOfYear()->toDateString(), $since ?? '');
                $quota = (int) floor($quota * min(1, (Carbon::parse($begins)->diffInDays($day) + 1) / 365));
            }
            $units += max(0, $quota + $ledger->carried($day->year) - $ledger->used($day->year));
        }

        return $units / LeaveDay::FULL;
    }
}
