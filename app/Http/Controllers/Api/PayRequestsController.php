<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RunsPayroll;
use App\Models\ExpenseClaim;
use App\Models\PayLoan;
use App\Models\PayrollSetting;
use App\Models\User;
use App\Services\FileStore;
use App\Services\Payroll\PayRequests;
use App\Services\Payroll\PayrollPresenter;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Advances, loans and expenses, asked for by everyone and decided by whoever may. */
class PayRequestsController extends ApiController
{
    use RunsPayroll;

    /** Kilobytes (10 MB), like employee documents. */
    private const MAX_KILOBYTES = 10240;

    public function __construct(private PayRequests $requests, private PayrollPresenter $presenter) {}

    /** What waits, and what was decided lately. */
    public function index(Request $request)
    {
        $this->requireOn($request);
        $member = $this->membership($request);
        abort_unless($member->allows(Permissions::PAYROLL_REQUESTS) || $member->allows(Permissions::PAYROLL_VIEW), 403, 'You do not have permission to do that.');
        $list = fn (string $model, array $with) => $model::query()->with($with)->where('workspace_id', $this->workspace($request)->id)
            ->where('status', '!=', 'cancelled')->orderByRaw("case when status = 'pending' then 0 else 1 end")->latest('id')->limit(200)->get();

        return response()->json([
            'loans' => $list(PayLoan::class, ['user', 'decider', 'payments'])->map(fn (PayLoan $loan) => [...$this->presenter->loan($loan), 'can_decide' => $loan->status === PayLoan::PENDING && $this->requests->mayDecide($member, $loan->user_id)]),
            'expenses' => $list(ExpenseClaim::class, ['user', 'decider', 'payslip'])->map(fn (ExpenseClaim $claim) => [...$this->presenter->claim($claim), 'can_decide' => $claim->status === ExpenseClaim::PENDING && $this->requests->mayDecide($member, $claim->user_id)]),
        ]);
    }

    // ---- loans -------------------------------------------------------------------------------

    /** For oneself, or by whoever prepares payroll for someone else. Either way someone decides on it. */
    public function storeLoan(Request $request)
    {
        $settings = $this->requireOn($request);
        $rules = $settings->allRules();
        $for = $request->user();
        if ($request->filled('user_id') && (int) $request->input('user_id') !== $for->id) {
            $this->requirePermission($request, Permissions::PAYROLL_MANAGE);
            $for = User::query()->findOrFail($request->integer('user_id'));
            $this->requireMember($request, $for);
        }
        abort_unless($rules['loans'] || $this->membership($request)->allows(Permissions::PAYROLL_MANAGE), 403, 'Advances and loans are not offered here.');
        $data = $request->validate([
            'kind' => ['required', Rule::in(PayLoan::KINDS)],
            ...$this->loanTerms($settings, $this->requests->currencyOf($this->workspace($request), $for)),
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $loan = $this->requests->askLoan($this->workspace($request), $for, $request->user(), $data);

        return response()->json(['loan' => $this->presenter->loan($loan->load(['user', 'payments']))], 201);
    }

    public function decideLoan(Request $request, string $workspace, PayLoan $loan)
    {
        $settings = $this->allowed($request, Permissions::PAYROLL_REQUESTS);
        abort_unless($loan->workspace_id === $this->workspace($request)->id, 404);
        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            ...($request->boolean('approve') ? [...$this->loanTerms($settings, null), 'with_payroll' => ['required', 'boolean']] : []),
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $terms = array_intersect_key($data, array_flip(['amount', 'installments', 'starts_on', 'with_payroll']));

        return response()->json(['loan' => $this->presenter->loan(
            $this->requests->decideLoan($this->workspace($request), $loan, $this->membership($request), $request->user(), (bool) $data['approve'], $terms, $data['note'] ?? null)->load(['user', 'payments', 'decider']),
        )]);
    }

    public function cancelLoan(Request $request, string $workspace, PayLoan $loan)
    {
        $this->requireOn($request);
        abort_unless($loan->workspace_id === $this->workspace($request)->id, 404);
        $this->requests->cancelLoan($this->workspace($request), $loan, $this->membership($request));

        return response()->json(['ok' => true]);
    }

    public function repayLoan(Request $request, string $workspace, PayLoan $loan)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        abort_unless($loan->workspace_id === $this->workspace($request)->id && $loan->status === PayLoan::APPROVED, 404);
        $data = $request->validate(['amount' => $this->amount(true, 1), 'happened_on' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01']]);
        $this->requests->repay($this->workspace($request), $loan, $request->user(), $data['amount'], $data['happened_on']);

        return response()->json(['ok' => true]);
    }

    private function loanTerms(PayrollSetting $settings, ?string $currency): array
    {
        $rules = $settings->allRules();
        // The limit is in the main currency. Whoever decides may go over it.
        $limit = $rules['loan_max'] !== null && $currency === $settings->currency ? ['max:'.$rules['loan_max']] : [];

        return [
            'amount' => [...$this->amount(true, 1), ...$limit],
            'installments' => ['required', 'integer', 'between:1,'.max(1, (int) $rules['loan_installments'])],
            'starts_on' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
        ];
    }

    // ---- expenses ----------------------------------------------------------------------------

    public function storeExpense(Request $request)
    {
        $settings = $this->requireOn($request);
        $rules = $settings->allRules();
        abort_unless($rules['expenses'], 403, 'Expenses are not handled here.');
        $workspace = $this->workspace($request);
        $today = now()->timezone($workspace->timezone);
        $data = $request->validate([
            'category' => ['required', Rule::in($rules['expense_categories'])],
            'spent_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString(), 'after:'.$today->copy()->subYear()->toDateString()],
            'currency' => $this->currency(),
            'amount' => $this->amount(true, 1),
            'description' => ['nullable', 'string', 'max:500'],
            'receipt' => [$rules['receipt_required'] ? 'required' : 'nullable', 'file', 'max:'.self::MAX_KILOBYTES],
        ], ['receipt.required' => 'Add a photo or a PDF of the receipt.', 'receipt.max' => 'A receipt can be up to 10 MB.']);
        $claim = $this->requests->claim($workspace, $request->user(), collect($data)->except('receipt')->all(), $request->file('receipt'));

        return response()->json(['expense' => $this->presenter->claim($claim->load('user'))], 201);
    }

    public function decideExpense(Request $request, string $workspace, ExpenseClaim $expense)
    {
        $this->allowed($request, Permissions::PAYROLL_REQUESTS);
        abort_unless($expense->workspace_id === $this->workspace($request)->id, 404);
        $data = $request->validate(['approve' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:500']]);

        return response()->json(['expense' => $this->presenter->claim(
            $this->requests->decideClaim($this->workspace($request), $expense, $this->membership($request), $request->user(), (bool) $data['approve'], $data['note'] ?? null)->load(['user', 'decider']),
        )]);
    }

    public function destroyExpense(Request $request, string $workspace, ExpenseClaim $expense)
    {
        $this->requireOn($request);
        abort_unless($expense->workspace_id === $this->workspace($request)->id && $expense->user_id === $request->user()->id, 404);
        $this->requests->withdrawClaim($this->workspace($request), $expense, $request->user());

        return response()->json(['ok' => true]);
    }

    public function receipt(Request $request, string $workspace, ExpenseClaim $expense, FileStore $store)
    {
        $this->requireOn($request);
        $member = $this->membership($request);
        abort_unless($expense->workspace_id === $this->workspace($request)->id && $expense->path, 404);
        abort_unless($expense->user_id === $request->user()->id || $member->allows(Permissions::PAYROLL_REQUESTS) || $member->allows(Permissions::PAYROLL_VIEW), 403, 'You do not have permission to do that.');

        return $store->response($expense->disk, $expense->path, 'receipt-'.$expense->spent_on->toDateString().'.'.$expense->extension, [
            'Content-Type' => $expense->mime(),
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
