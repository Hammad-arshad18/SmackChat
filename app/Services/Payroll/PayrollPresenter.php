<?php

namespace App\Services\Payroll;

use App\Models\ExpenseClaim;
use App\Models\PayItem;
use App\Models\PayLoan;
use App\Models\Payroll;
use App\Models\PayrollAdjustment;
use App\Models\PayrollEntry;
use App\Models\PayrollSetting;
use App\Models\Payslip;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Money;
use App\Support\OpaqueId;
use App\Support\PayrollCalculator;
use Illuminate\Support\Collection;

/** Payrolls, payslips and requests as the apps get them. */
class PayrollPresenter
{
    /** @return array<string, mixed> */
    public function person(?User $user, ?string $name = null): array
    {
        return [
            'id' => $user?->id,
            // For the address bar.
            'ref' => $user ? OpaqueId::encode($user->id) : null,
            'name' => $user?->name ?? $name ?? 'Former teammate',
            'title' => $user?->title,
            'avatar_color' => $user?->avatar_color,
            'avatar_url' => $user?->avatarUrl(),
        ];
    }

    /** @return array<string, mixed> */
    public function row(Payroll $payroll): array
    {
        return [
            'ref' => OpaqueId::encode($payroll->id),
            'kind' => $payroll->kind,
            'name' => $payroll->name,
            'schedule' => $payroll->schedule?->name,
            'period_from' => $payroll->period_from->toDateString(),
            'period_to' => $payroll->period_to->toDateString(),
            'pay_on' => $payroll->pay_on->toDateString(),
            'status' => $payroll->status,
            'version' => $payroll->version,
            'currency' => $payroll->currency,
            'totals' => $this->totals($payroll),
            'people' => $payroll->payslips->where('status', '!=', Payslip::LEFT_OUT)->count(),
            'submitted_by' => $payroll->submitter?->name,
            'submitted_at' => $payroll->submitted_at?->toIso8601String(),
            'approved_by' => $payroll->approver?->name,
            'approved_at' => $payroll->approved_at?->toIso8601String(),
            'paid_at' => $payroll->paid_at?->toIso8601String(),
        ];
    }

    /**
     * Added up in the main currency. Without a rate for one of the currencies there is no total.
     *
     * @return array<string, int>|null
     */
    public function totals(Payroll $payroll): ?array
    {
        $sum = array_fill_keys(['gross', 'deductions', 'expenses', 'advances', 'repaid', 'employer', 'net', 'cost'], 0);

        foreach ($payroll->payslips->where('status', '!=', Payslip::LEFT_OUT) as $slip) {
            $rate = $slip->figures['rate'] ?? 0;
            if (! $rate) {
                return null;
            }
            foreach (array_keys($sum) as $key) {
                $sum[$key] += Money::convert($slip->total($key), $slip->currency, $payroll->currency, $rate);
            }
        }

        return $sum;
    }

    /** What the person sees, and one line of a list. */
    public function slipRow(Payslip $slip): array
    {
        return [
            'ref' => OpaqueId::encode($slip->id),
            'name' => $slip->payroll->name,
            'kind' => $slip->payroll->kind,
            'period_from' => $slip->payroll->period_from->toDateString(),
            'period_to' => $slip->payroll->period_to->toDateString(),
            'pay_on' => $slip->payroll->pay_on->toDateString(),
            'paid_on' => $slip->paid_on?->toDateString(),
            'currency' => $slip->currency,
            'net' => $slip->total('net'),
            'gross' => $slip->total('gross'),
            'seen' => $slip->seen_at !== null,
        ];
    }

    /** Every line of one payslip, for the person themself. No problems and no notes of whoever prepared it. */
    public function slipForPerson(Payslip $slip): array
    {
        return [
            ...$this->slipRow($slip),
            'person' => $slip->name,
            'lines' => array_map($this->withoutWho(...), $slip->figures['lines']),
            'totals' => $slip->figures['totals'],
            'time' => $slip->figures['time'],
        ];
    }

    /**
     * A line has the id of whoever agreed on it. Whoever prepares payroll finds the name in the history.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function withoutWho(array $line): array
    {
        return isset($line['agreed']) ? [...$line, 'agreed' => array_diff_key($line['agreed'], ['by' => 1, 'approved_by' => 1])] : $line;
    }

    /**
     * One payroll with everyone in it, for whoever prepares or approves it.
     *
     * @return array<string, mixed>
     */
    public function detail(Payroll $payroll, PayrollBuilder $builder): array
    {
        $payroll->load(['payslips.user', 'schedule', 'submitter', 'approver', 'creator', 'entries.creator', 'adjustments.creator', 'adjustments.decider']);
        $entries = $payroll->entries->groupBy('user_id');
        $history = $payroll->adjustments->sortByDesc('id')->groupBy('user_id');
        $items = $payroll->frozen['items'] ?? [];
        $changes = $this->changes($payroll, $entries, $payroll->adjustments->where('removes', true)->where('status', PayrollAdjustment::APPROVED)->groupBy('user_id'));

        return [
            ...$this->row($payroll),
            'rates' => (object) ($payroll->rates ?? []),
            'currencies' => $builder->currencies($payroll),
            'options' => $payroll->options,
            'note' => $payroll->note,
            'created_by' => $payroll->creator?->name,
            'calculated_at' => $payroll->calculated_at?->toIso8601String(),
            'payslips_out' => $payroll->released_at !== null,
            'items' => collect($payroll->frozen['items'] ?? [])->where('method', 'rate')->where('config.per', 'unit')->map(fn (array $item) => ['id' => $item['id'], 'name' => $item['name'], 'kind' => $item['kind']])->values(),
            'slips' => $payroll->payslips->sortBy(fn (Payslip $slip) => mb_strtolower($slip->name))->map(fn (Payslip $slip) => [
                'id' => $slip->id,
                'ref' => OpaqueId::encode($slip->id),
                'user' => $this->person($slip->user, $slip->name),
                'status' => $slip->status,
                'currency' => $slip->currency,
                'paid_on' => $slip->paid_on?->toDateString(),
                'paid_reference' => $slip->paid_reference,
                'lines' => array_map(fn (array $line) => [...$this->withoutWho($line), 'can_agree' => $slip->user_id && PayrollCalculator::canAgree($line, $items)], $slip->figures['lines'] ?? []),
                'totals' => $slip->figures['totals'] ?? [],
                'time' => $slip->figures['time'] ?? null,
                'terms' => isset($slip->figures['terms']) ? collect($slip->figures['terms'])->except('by') : null,
                'problems' => $slip->figures['problems'] ?? [],
                'changes' => $changes[$slip->id] ?? [],
                'entries' => $entries->get($slip->user_id, collect())->map(fn (PayrollEntry $entry) => [
                    'id' => $entry->id,
                    'kind' => $entry->kind,
                    'label' => $entry->label,
                    'amount' => $entry->amount,
                    'quantity' => $entry->quantity,
                    'item_id' => $entry->pay_item_id,
                    'taxable' => $entry->taxable,
                    'note' => $entry->note,
                    'happened_on' => $entry->happened_on?->toDateString(),
                    'at' => $entry->created_at->toIso8601String(),
                    'by' => $entry->creator?->name,
                    // What removing it would let go. By the unit it is a part of a line.
                    'taken' => $entry->kind === PayItem::DEDUCTION ? Deductions::lineOf($slip, 'entry-'.$entry->id)['amount'] ?? 0 : null,
                ])->values(),
                // Every smaller deduction that was agreed on, newest first, also the ones that no longer count.
                'agreed' => $history->get($slip->user_id, collect())->map(fn (PayrollAdjustment $row) => [
                    'id' => $row->id,
                    'label' => $row->label,
                    'currency' => $row->currency,
                    'was' => $row->was,
                    'amount' => $row->amount,
                    'removes' => $row->removes,
                    'line' => $row->line,
                    'status' => $row->status,
                    'reason' => $row->reason,
                    'at' => $row->created_at->toIso8601String(),
                    'by' => $row->creator?->name,
                    'decided_at' => $row->decided_at?->toIso8601String(),
                    'decided_by' => $row->decider?->name,
                    'note' => $row->note,
                ])->values(),
            ])->values(),
        ];
    }

    /**
     * What an approver should look at: everything about a payslip that is not like the one before.
     *
     * @param  Collection<int, Collection<int, PayrollEntry>>  $entries  by user id
     * @param  Collection<int, Collection<int, PayrollAdjustment>>  $removed  deductions that were taken out, by user id
     * @return array<int, list<array<string, mixed>>> by payslip id
     */
    private function changes(Payroll $payroll, Collection $entries, Collection $removed): array
    {
        $ids = $payroll->payslips->pluck('user_id')->filter();
        $before = Payslip::query()->with('payroll')->where('workspace_id', $payroll->workspace_id)->whereIn('user_id', $ids)->where('status', '!=', Payslip::LEFT_OUT)
            ->whereHas('payroll', fn ($query) => $query->where('kind', Payroll::REGULAR)->whereIn('status', [Payroll::APPROVED, Payroll::PAID])->whereDate('period_to', '<', $payroll->period_to)->whereKeyNot($payroll->id))
            ->get()->sortBy(fn (Payslip $slip) => $slip->payroll->period_to)->keyBy('user_id');
        $percent = PayrollSetting::for($payroll->workspace)->allRules()['change_percent'];
        $first = $before->isEmpty();
        $all = [];

        foreach ($payroll->payslips as $slip) {
            $id = $slip->user_id;
            $old = $before->get($id);
            $terms = $slip->figures['terms'] ?? null;
            $account = $slip->figures['account'] ?? null;
            $list = [];

            if (! $old && ! $first) {
                $list[] = ['code' => 'new'];
            }
            // The salary they set themself is worth a look, also the first time.
            $last = $old->figures['terms'] ?? null;
            // Saving the same date again changes the row it was in, so the number of the row says too little.
            $changed = $old && $terms && array_intersect_key($terms, ['id' => 1, 'basis' => 1, 'amount' => 1]) != array_intersect_key($last ?? [], ['id' => 1, 'basis' => 1, 'amount' => 1]);
            $own = $terms && $terms['by'] === $id;
            if ($changed || ($own && ! $old)) {
                $list[] = ['code' => 'salary', 'own' => $own, 'before' => $changed ? ($old->figures['terms']['amount'] ?? null) : null, 'by' => $terms['by']];
            }
            if (isset($terms['items'], $last['items']) && $terms['items'] != $last['items']) {
                $list[] = ['code' => 'items', 'own' => $own, 'by' => $terms['by']];
            }
            if ($old && ($account['changed_at'] ?? null) !== ($old->figures['account']['changed_at'] ?? null)) {
                $list[] = ['code' => 'account', 'own' => ($account['by'] ?? null) === $id, 'by' => $account['by'] ?? null];
            }
            foreach ($entries->get($id, []) as $entry) {
                $list[] = ['code' => 'entry', 'label' => $entry->label, 'own' => (int) $entry->created_by === $id, 'by' => $entry->created_by];
            }
            foreach ($removed->get($id, []) as $row) {
                $list[] = ['code' => 'removed', 'label' => $row->label, 'own' => $row->created_by === $id, 'before' => $row->was, 'reason' => $row->reason, 'by' => $row->created_by, 'approved_by' => $row->decided_by];
            }
            foreach (array_filter($slip->figures['lines'] ?? [], fn (array $line) => isset($line['agreed'])) as $line) {
                $list[] = ['code' => 'agreed', 'label' => $line['label'], 'own' => $line['agreed']['by'] === $id, 'before' => $line['agreed']['was'], 'now' => $line['amount'], 'reason' => $line['agreed']['reason'], 'by' => $line['agreed']['by'], 'approved_by' => $line['agreed']['approved_by'] ?? null];
            }
            if ($old && $payroll->kind === Payroll::REGULAR && $old->currency === $slip->currency && $old->total('net') > 0) {
                $moved = ($slip->total('net') - $old->total('net')) / $old->total('net') * 100;
                if (abs($moved) > $percent) {
                    $list[] = ['code' => 'net', 'percent' => (int) round($moved), 'before' => $old->total('net')];
                }
            }
            $all[$slip->id] = $list;
        }

        $people = collect($all)->flatten(1);
        $names = User::query()->whereKey($people->pluck('by')->concat($people->pluck('approved_by'))->filter()->unique())->pluck('name', 'id');

        return array_map(fn (array $list) => array_map(fn (array $change) => [
            ...$change,
            ...(isset($change['by']) ? ['by' => $names[$change['by']] ?? null] : []),
            ...(isset($change['approved_by']) ? ['approved_by' => $names[$change['approved_by']] ?? null] : []),
        ], $list), $all);
    }

    /**
     * What was taken off someone's pay, payslip by payslip: when, why, and what was agreed on instead.
     *
     * @param  Collection<int, Payslip>  $slips  finished ones, newest first
     * @return list<array<string, mixed>>
     */
    public function deductions(Workspace $workspace, Collection $slips): array
    {
        $removed = PayrollAdjustment::query()->whereIn('payroll_id', $slips->pluck('payroll_id'))->whereIn('user_id', $slips->pluck('user_id'))
            ->where('removes', true)->where('status', PayrollAdjustment::APPROVED)->orderBy('id')->get()
            ->map(fn (PayrollAdjustment $row) => ['payroll_id' => $row->payroll_id, 'kind' => 'deduction', 'key' => 'removed-'.$row->id, 'label' => $row->label, 'amount' => 0, 'how' => 'Removed', 'agreed' => [
                'was' => $row->was, 'reason' => $row->reason, 'by' => $row->created_by, 'approved_by' => $row->decided_by, 'on' => $row->decided_at->copy()->timezone($workspace->timezone)->toDateString(),
            ]])->groupBy('payroll_id');
        $taken = $slips->map(fn (Payslip $slip) => [
            'ref' => OpaqueId::encode($slip->id),
            'name' => $slip->payroll->name,
            'pay_on' => $slip->payroll->pay_on->toDateString(),
            'currency' => $slip->currency,
            'lines' => [
                ...array_values(array_filter($slip->figures['lines'] ?? [], fn (array $line) => in_array($line['kind'], ['reduction', 'deduction', 'repayment'], true))),
                ...$removed->get($slip->payroll_id, collect())->map(fn (array $line) => array_diff_key($line, ['payroll_id' => 1])),
            ],
        ])->filter(fn (array $slip) => $slip['lines'] !== [])->values();
        $agreed = $taken->pluck('lines')->flatten(1)->pluck('agreed')->filter();
        $names = User::query()->whereKey($agreed->pluck('by')->concat($agreed->pluck('approved_by'))->filter()->unique())->pluck('name', 'id');

        return $taken->map(fn (array $slip) => [...$slip, 'lines' => array_map(
            fn (array $line) => isset($line['agreed']) ? [...$line, 'agreed' => [...$line['agreed'], 'by' => $names[$line['agreed']['by']] ?? null, 'approved_by' => $names[$line['agreed']['approved_by'] ?? null] ?? null]] : $line, $slip['lines'],
        )])->all();
    }

    /**
     * One change that was asked for, for whoever decides on it. They may not be allowed to see payroll, so
     * there is nothing else of the payslip in it.
     *
     * @return array<string, mixed>
     */
    public function deduction(PayrollAdjustment $row): array
    {
        $slip = Payslip::query()->where('payroll_id', $row->payroll_id)->where('user_id', $row->user_id)->first();
        $line = $slip ? Deductions::lineOf($slip, $row->line) : null;
        $waiting = $row->status === PayrollAdjustment::WAITING;

        return [
            'id' => $row->id,
            'user' => $this->person($row->user),
            'payroll' => $row->payroll->name,
            'label' => $row->label,
            'currency' => $row->currency,
            // As it is now while it waits, and as it was once somebody decided. Null: it is gone.
            'was' => $waiting ? ($line ? $line['agreed']['was'] ?? $line['amount'] : null) : $row->was,
            'taken' => $waiting ? $line['amount'] ?? null : null,
            'amount' => $row->amount,
            'removes' => $row->removes,
            'loan' => str_starts_with($row->line, 'loan-'),
            'how' => ($line['kind'] ?? null) === 'repayment' ? null : $line['how'] ?? null,
            'days' => $line['days'] ?? [],
            'reason' => $row->reason,
            'status' => $row->status,
            'asked_by' => $row->creator?->name,
            'decided_by' => $row->decider?->name,
            'note' => $row->note,
        ];
    }

    // ---- requests ----------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function loan(PayLoan $loan): array
    {
        return [
            'id' => $loan->id,
            'user' => $this->person($loan->user),
            'kind' => $loan->kind,
            'status' => $loan->status,
            'currency' => $loan->currency,
            'amount' => $loan->amount,
            'installments' => $loan->installments,
            'installment' => intdiv($loan->amount + $loan->installments - 1, $loan->installments),
            'starts_on' => $loan->starts_on?->toDateString(),
            'with_payroll' => $loan->with_payroll,
            'handed_over' => $loan->sum('out') > 0,
            'returned' => $loan->sum('back'),
            'balance' => $loan->status === PayLoan::APPROVED && $loan->sum('out') === 0 ? $loan->amount : $loan->balance(),
            'reason' => $loan->reason,
            'note' => $loan->note,
            'decided_by' => $loan->decider?->name,
            'asked_at' => $loan->created_at->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function claim(ExpenseClaim $claim): array
    {
        return [
            'id' => $claim->id,
            'user' => $this->person($claim->user),
            'category' => $claim->category,
            'spent_on' => $claim->spent_on->toDateString(),
            'status' => $claim->payslip?->paid_on ? 'paid' : $claim->status,
            'currency' => $claim->currency,
            'amount' => $claim->amount,
            'description' => $claim->description,
            'note' => $claim->note,
            'receipt' => $claim->path ? ['extension' => $claim->extension, 'size' => $claim->size] : null,
            'decided_by' => $claim->decider?->name,
            'asked_at' => $claim->created_at->toIso8601String(),
        ];
    }
}
