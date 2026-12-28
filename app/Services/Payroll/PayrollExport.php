<?php

namespace App\Services\Payroll;

use App\Models\ExpenseClaim;
use App\Models\PayAccount;
use App\Models\PayLoan;
use App\Models\Payslip;
use App\Models\PayTerm;
use App\Models\User;

/** Someone's own pay, for the copy of their data. Only what they may see in the app. */
class PayrollExport
{
    public function __construct(private PayrollPresenter $presenter) {}

    /** @return array<string, mixed> */
    public function of(User $user): array
    {
        $mine = fn (string $model) => $model::query()->where('user_id', $user->id)->orderBy('id')->get();

        return [
            'salary' => $mine(PayTerm::class)->map(fn (PayTerm $term) => ['workspace_id' => $term->workspace_id, ...collect($term->present())->except(['id', 'note', 'created_by', 'pay_schedule_id'])]),
            'bank_details' => $mine(PayAccount::class)->map(fn (PayAccount $account) => ['workspace_id' => $account->workspace_id, ...$account->snapshot()]),
            'payslips' => $mine(Payslip::class)->load('payroll')->filter(fn (Payslip $slip) => $slip->isOut())->map(fn (Payslip $slip) => ['workspace_id' => $slip->workspace_id, ...$this->presenter->slipForPerson($slip)])->values(),
            'loans' => $mine(PayLoan::class)->load(['user', 'payments', 'decider'])->map(fn (PayLoan $loan) => ['workspace_id' => $loan->workspace_id, ...collect($this->presenter->loan($loan))->except('user')]),
            'expenses' => $mine(ExpenseClaim::class)->load(['user', 'decider', 'payslip'])->map(fn (ExpenseClaim $claim) => ['workspace_id' => $claim->workspace_id, ...collect($this->presenter->claim($claim))->except('user')]),
        ];
    }
}
