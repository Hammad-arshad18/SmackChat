<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RunsPayroll;
use App\Models\EmployeeRecord;
use App\Models\PayAccount;
use App\Models\PayItem;
use App\Models\PayLoan;
use App\Models\Payroll;
use App\Models\PaySchedule;
use App\Models\Payslip;
use App\Models\PayTerm;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AuditLogger;
use App\Services\Payroll\PayrollNotices;
use App\Services\Payroll\PayrollPresenter;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** What each person earns and where it is paid. */
class PayTermsController extends ApiController
{
    use RunsPayroll;

    public function __construct(private AuditLogger $audit, private PayrollNotices $notices, private PayrollPresenter $presenter) {}

    public function index(Request $request)
    {
        $this->allowed($request, Permissions::PAYROLL_VIEW);
        $workspace = $this->workspace($request);
        $today = now()->timezone($workspace->timezone)->toDateString();
        $terms = PayTerm::query()->where('workspace_id', $workspace->id)->orderBy('effective_from')->get()->groupBy('user_id');
        $accounts = PayAccount::query()->where('workspace_id', $workspace->id)->get()->keyBy('user_id');
        $records = EmployeeRecord::query()->where('workspace_id', $workspace->id)->get(['user_id', 'employee_number', 'department'])->keyBy('user_id');
        $loans = PayLoan::query()->with('payments')->where('workspace_id', $workspace->id)->where('status', PayLoan::APPROVED)->get()->groupBy('user_id');
        $members = $workspace->members()->orderBy('name')->get();
        // People who left stay in the list while there is something of theirs to look up.
        $former = User::query()->whereKey($terms->keys()->diff($members->modelKeys()))->orderBy('name')->get();

        return response()->json(['people' => $members->map(fn (User $user) => [$user, true])->concat($former->map(fn (User $user) => [$user, false]))->map(function (array $row) use ($terms, $accounts, $records, $loans, $today) {
            [$user, $here] = $row;
            $theirs = $terms->get($user->id, collect());
            $now = $theirs->last(fn (PayTerm $term) => $term->effective_from->toDateString() <= $today) ?? $theirs->first();
            $next = $theirs->first(fn (PayTerm $term) => $term->effective_from->toDateString() > $today && $term->isNot($now));
            $account = $accounts->get($user->id);

            return [
                'user' => $this->presenter->person($user),
                'member' => $here,
                'department' => $records->get($user->id)?->department,
                'employee_number' => $records->get($user->id)?->employee_number,
                'terms' => $now ? collect($now->present())->except('note', 'created_by') : null,
                'next_change' => $next?->effective_from->toDateString(),
                'account_ready' => (bool) $account?->ready(),
                'left_on' => $account?->left_on?->toDateString(),
                'owes' => $loans->get($user->id, collect())->filter(fn (PayLoan $loan) => $loan->balance() > 0)
                    ->groupBy('currency')->map(fn ($group, $currency) => ['currency' => $currency, 'amount' => $group->sum(fn (PayLoan $loan) => $loan->balance())])->values(),
            ];
        })->values()]);
    }

    public function show(Request $request, string $workspace, User $user)
    {
        $this->allowed($request, Permissions::PAYROLL_VIEW);
        $model = $this->known($request, $user);
        $account = PayAccount::query()->where('workspace_id', $model->id)->where('user_id', $user->id)->first();
        $full = $this->membership($request)->allows(Permissions::PAYROLL_MANAGE);
        $details = $account?->snapshot();
        if ($details && ! $full) {
            $details['account_number'] = PayAccount::masked($details['account_number']);
        }

        $slips = Payslip::query()->with('payroll')->where('workspace_id', $model->id)->where('user_id', $user->id)->where('status', '!=', Payslip::LEFT_OUT)
            ->whereHas('payroll', fn ($query) => $query->whereIn('status', [Payroll::APPROVED, Payroll::PAID]))->latest('id')->limit(36)->get();

        return response()->json([
            'user' => $this->presenter->person($user),
            'terms' => PayTerm::query()->with('creator')->where('workspace_id', $model->id)->where('user_id', $user->id)->orderByDesc('effective_from')->get()->map(fn (PayTerm $term) => $term->present()),
            'account' => $account ? [...$details, 'ready' => $account->ready(), 'changed_at' => $account->changed_at?->toIso8601String(), 'left_on' => $account->left_on?->toDateString()] : null,
            'loans' => PayLoan::query()->with(['payments', 'user', 'decider'])->where('workspace_id', $model->id)->where('user_id', $user->id)->latest('id')->get()->map(fn (PayLoan $loan) => $this->presenter->loan($loan)),
            'deductions' => $this->presenter->deductions($model, $slips),
            'payslips' => $slips->map(fn (Payslip $slip) => $this->presenter->slipRow($slip)),
            'hired_on' => EmployeeRecord::query()->where('workspace_id', $model->id)->where('user_id', $user->id)->first()?->hired_on?->toDateString(),
        ]);
    }

    /** What someone earns from a date on. The same date again puts a mistake right. */
    public function storeTerms(Request $request, string $workspace, User $user)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $model = $this->known($request, $user);
        $items = PayItem::query()->where('workspace_id', $model->id)->get()->keyBy('id');
        $data = $request->validate([
            'effective_from' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'pay_schedule_id' => ['required', Rule::exists(PaySchedule::class, 'id')->where('workspace_id', $model->id)],
            'currency' => $this->currency(),
            'basis' => ['required', Rule::in(PayTerm::BASES)],
            'amount' => $this->amount(),
            'items' => ['nullable', 'array'],
            'items.*' => ['array:amount,percent,off'],
            'items.*.amount' => $this->amount(false),
            'items.*.percent' => ['nullable', 'numeric', 'between:0,1000', 'decimal:0,3'],
            'items.*.off' => ['nullable', 'boolean'],
            'earns_overtime' => ['required', 'boolean'],
            'follows_attendance' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        // From the request: Laravel leaves out an item without an amount of its own, and that means "as set up".
        $own = array_map(fn (array $item) => array_filter($item, fn ($value) => $value !== null && $value !== false), (array) $request->input('items', []));
        if (array_diff(array_keys($own), $items->keys()->all()) !== []) {
            throw ValidationException::withMessages(['items' => 'One of those pay items is not there any more.']);
        }
        $data['items'] = $own;

        $term = PayTerm::query()->where('workspace_id', $model->id)->where('user_id', $user->id)->whereDate('effective_from', $data['effective_from'])->first()
            ?? new PayTerm(['workspace_id' => $model->id, 'user_id' => $user->id]);
        $term->fill([...$data, 'created_by' => $request->user()->id])->save();
        $this->audit->record('payroll.salary_changed', $model, $request->user(), ['member_id' => $user->id, 'from' => $data['effective_from']], $user, $request);
        $this->notices->changed($model);

        return $this->show($request, $workspace, $user);
    }

    public function destroyTerms(Request $request, string $workspace, User $user, PayTerm $term)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $model = $this->known($request, $user);
        abort_unless($term->workspace_id === $model->id && $term->user_id === $user->id, 404);
        $used = Payslip::query()->where('workspace_id', $model->id)->where('user_id', $user->id)
            ->whereHas('payroll', fn ($query) => $query->whereIn('status', [Payroll::SUBMITTED, Payroll::APPROVED, Payroll::PAID])->whereDate('period_to', '>=', $term->effective_from))->exists();
        abort_if($used, 422, 'They were already paid with this salary. Add a new one instead.');
        $term->delete();
        $this->audit->record('payroll.salary_removed', $model, $request->user(), ['member_id' => $user->id, 'from' => $term->effective_from->toDateString()], $user, $request);
        $this->notices->changed($model);

        return $this->show($request, $workspace, $user);
    }

    public function updateAccount(Request $request, string $workspace, User $user)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $model = $this->known($request, $user);
        $data = $request->validate([
            'method' => ['required', Rule::in(PayAccount::METHODS)],
            'account_name' => ['nullable', 'string', 'max:120'],
            'account_number' => ['nullable', 'string', 'max:60', Rule::requiredIf($request->input('method') === 'bank')],
            'bank' => ['nullable', 'string', 'max:120'],
            'branch' => ['nullable', 'string', 'max:120'],
            'swift' => ['nullable', 'string', 'max:20'],
        ]);
        $account = PayAccount::query()->firstOrNew(['workspace_id' => $model->id, 'user_id' => $user->id]);
        $before = $account->exists ? $account->snapshot() : null;
        $account->fill(['method' => $data['method'], 'details' => collect($data)->only(PayAccount::DETAILS)->all()]);
        // Whoever approves the next payroll is shown that it changed, and by whom.
        if ($account->snapshot() !== $before) {
            $account->fill(['updated_by' => $request->user()->id, 'changed_at' => now()])->save();
            $this->audit->record('payroll.account_changed', $model, $request->user(), ['member_id' => $user->id], $user, $request);
            $this->notices->changed($model);
        }

        return $this->show($request, $workspace, $user);
    }

    /** In the workspace, or paid by it before. */
    private function known(Request $request, User $user): Workspace
    {
        $workspace = $this->workspace($request);
        abort_unless($workspace->members()->whereKey($user->id)->exists() || PayTerm::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)->exists(), 404);

        return $workspace;
    }
}
