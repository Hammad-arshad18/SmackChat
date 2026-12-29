<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RunsPayroll;
use App\Models\PayItem;
use App\Models\Payroll;
use App\Models\PayrollAdjustment;
use App\Models\PayrollEntry;
use App\Models\PaySchedule;
use App\Models\Payslip;
use App\Models\PayTerm;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Services\AuditLogger;
use App\Services\Payroll\Deductions;
use App\Services\Payroll\PayrollBuilder;
use App\Services\Payroll\PayrollPresenter;
use App\Services\Payroll\PayrollService;
use App\Services\Payroll\PayrollWorkbook;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Preparing, approving and paying. What may happen when is in PayrollService. */
class PayrollController extends ApiController
{
    use RunsPayroll;

    public function __construct(
        private PayrollService $service,
        private PayrollPresenter $presenter,
        private PayrollBuilder $builder,
        private AuditLogger $audit,
    ) {}

    public function index(Request $request)
    {
        $this->allowed($request, Permissions::PAYROLL_VIEW);
        $workspace = $this->workspace($request);
        $year = $this->year($request);
        $payrolls = Payroll::query()->with(['payslips', 'schedule', 'submitter', 'approver'])->where('workspace_id', $workspace->id)
            ->where(fn ($query) => $query->whereYear('pay_on', $year)->orWhereIn('status', [Payroll::DRAFT, Payroll::SUBMITTED, Payroll::APPROVED]))
            ->orderByDesc('pay_on')->orderByDesc('id')->get();
        $schedules = PaySchedule::query()->where('workspace_id', $workspace->id)->where('active', true)->orderBy('id')->get();
        $today = now()->timezone($workspace->timezone)->toDateString();
        $terms = $this->service->termsOfMembers($workspace);

        return response()->json([
            'year' => $year,
            'payrolls' => $payrolls->map(fn (Payroll $payroll) => $this->presenter->row($payroll)),
            // The period each schedule is due for, to start from.
            'due' => $schedules->map(function (PaySchedule $schedule) use ($today, $terms) {
                [$from, $to] = $this->service->duePeriod($schedule, $today);

                return [
                    'schedule_id' => $schedule->id, 'schedule' => $schedule->name, 'period_from' => $from, 'period_to' => $to,
                    'past' => $this->service->pastPeriods($schedule, $today, $terms),
                ];
            }),
            'without_salary' => $workspace->members()->whereNotIn('users.id', $terms->pluck('user_id')->unique())->orderBy('name')->pluck('name'),
        ]);
    }

    public function store(Request $request)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $workspace = $this->workspace($request);
        $data = $request->validate([
            'kind' => ['required', Rule::in([Payroll::REGULAR, Payroll::EXTRA, Payroll::SETTLEMENT])],
            'schedule_id' => ['required_if:kind,regular', Rule::exists(PaySchedule::class, 'id')->where('workspace_id', $workspace->id)],
            // Any day of the period.
            'date' => ['required_if:kind,regular', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'pay_on' => ['nullable', 'required_if:kind,extra', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'name' => ['nullable', 'required_if:kind,extra', 'string', 'max:120'],
            'people' => ['required_if:kind,extra', 'array', 'max:2000'],
            'people.*' => ['integer', 'distinct'],
            'user_id' => ['required_if:kind,settlement', 'integer'],
            'last_day' => ['required_if:kind,settlement', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
        ]);
        $by = $request->user();
        $payroll = match ($data['kind']) {
            Payroll::REGULAR => $this->service->createRegular($workspace, PaySchedule::query()->findOrFail($data['schedule_id']), $data['date'], $data['pay_on'] ?? null, $by),
            Payroll::EXTRA => $this->service->createExtra($workspace, $data['name'], $data['pay_on'], $this->payable($request, $data['people']), $by),
            default => $this->service->createSettlement($workspace, User::query()->findOrFail($this->payable($request, [$data['user_id']], former: true)[0]), $data['last_day'], $data['pay_on'] ?? null, $by),
        };

        return $this->answer($payroll, $request, 201);
    }

    public function show(Request $request, string $workspace, string $payroll)
    {
        $this->allowed($request, Permissions::PAYROLL_VIEW);

        return $this->answer($this->payroll($request, $payroll), $request);
    }

    /** Works a draft out again, with a change to it when one is sent. */
    public function update(Request $request, string $workspace, string $payroll)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $model = $this->payroll($request, $payroll);
        $data = $request->validate([
            'pay_on' => ['sometimes', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'rates' => ['sometimes', 'array'],
            'rates.*' => ['numeric', 'gt:0', 'max:1000000000'],
            'unused_days' => ['sometimes', 'numeric', 'between:0,1000', 'multiple_of:0.5'],
            'service_from' => ['sometimes', 'date_format:Y-m-d', 'after:1950-01-01', 'before:2100-01-01'],
        ]);
        $change = $data === [] ? null : function (Payroll $fresh) use ($data) {
            $options = array_intersect_key($data, ['unused_days' => 1, 'service_from' => 1]);
            $fresh->update([
                ...array_intersect_key($data, ['pay_on' => 1]),
                ...(isset($data['rates']) ? ['rates' => array_map('floatval', $data['rates'])] : []),
                ...($options !== [] && $fresh->kind === Payroll::SETTLEMENT ? ['options' => [...($fresh->options ?? []), ...$options]] : []),
            ]);
        };

        return $this->answer($this->service->edit($model, $change), $request);
    }

    public function updateSlip(Request $request, string $workspace, string $payroll, Payslip $slip)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $model = $this->payroll($request, $payroll);
        abort_unless($slip->payroll_id === $model->id, 404);
        $status = $request->validate(['status' => ['required', Rule::in([Payslip::INCLUDED, Payslip::HELD, Payslip::LEFT_OUT])]])['status'];

        return $this->answer($this->service->setSlipStatus($model, $slip, $status), $request);
    }

    /** Takes less than the rules make or removes what was added by hand, once someone approves. Without an amount all of it is taken again. */
    public function agree(Request $request, string $workspace, string $payroll, Payslip $slip, Deductions $deductions)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $model = $this->payroll($request, $payroll);
        abort_unless($slip->payroll_id === $model->id, 404);
        $data = $request->validate([
            'line' => ['required', 'string', 'max:40'],
            'remove' => ['sometimes', 'boolean'],
            'amount' => ['present_unless:remove,true', ...$this->amount(false)],
            // Whoever decides, and whoever reads it later, has to know why less was taken.
            'reason' => ['nullable', Rule::requiredIf($request->boolean('remove') || $request->input('amount') !== null), 'string', 'max:300'],
        ]);

        return $this->answer($deductions->ask(
            $model, $slip, $data['line'], $data['amount'] ?? null, (bool) ($data['remove'] ?? false), $data['reason'] ?? null, $this->membership($request), $request->user(), $this->version($request),
        ), $request);
    }

    /** By someone else than whoever asked. The answer is that one deduction: they may not be allowed to see payroll. */
    public function decideDeduction(Request $request, string $workspace, PayrollAdjustment $adjustment, Deductions $deductions)
    {
        $this->allowed($request, Permissions::PAYROLL_DEDUCTIONS);
        abort_unless($adjustment->payroll->workspace_id === $this->workspace($request)->id, 404);
        $data = $request->validate([
            'approve' => ['required', 'boolean'],
            'was' => ['nullable', 'required_if_accepted:approve', 'integer'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $adjustment->payroll->setRelation('workspace', $this->workspace($request));
        $row = $deductions->decide($this->workspace($request), $adjustment, $this->membership($request), $request->user(), (bool) $data['approve'], (int) ($data['was'] ?? 0), $data['note'] ?? null);

        return response()->json(['deduction' => $this->presenter->deduction($row->load(['payroll', 'user', 'creator', 'decider']))]);
    }

    public function withdrawDeduction(Request $request, string $workspace, string $payroll, PayrollAdjustment $adjustment, Deductions $deductions)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $model = $this->payroll($request, $payroll);
        abort_unless($adjustment->payroll_id === $model->id, 404);

        return $this->answer($deductions->withdraw($model, $adjustment, $request->user()), $request);
    }

    // ---- by hand -----------------------------------------------------------------------------

    public function storeEntry(Request $request, string $workspace, string $payroll)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $model = $this->payroll($request, $payroll);
        $units = PayItem::query()->where('workspace_id', $model->workspace_id)->where('active', true)->where('method', 'rate')->get()->where('config.per', 'unit')->keyBy('id');
        $data = $request->validate([
            'people' => ['required', 'array', 'min:1'],
            'people.*' => ['integer', 'distinct', Rule::in($model->payslips()->pluck('user_id')->filter())],
            'item_id' => ['nullable', Rule::in($units->keys())],
            'quantity' => ['nullable', 'required_with:item_id', 'numeric', 'gt:0', 'max:99999', 'decimal:0,2'],
            'kind' => ['required_without:item_id', Rule::in(['earning', 'deduction'])],
            'label' => ['required_without:item_id', 'nullable', 'string', 'max:80'],
            'amount' => ['exclude_with:item_id', ...$this->amount(true, 1)],
            'taxable' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:300'],
            'happened_on' => ['nullable', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'corrects' => ['nullable', 'integer'],
        ]);
        $item = isset($data['item_id']) ? $units[$data['item_id']] : null;
        if (isset($data['corrects'])) {
            // Only a payslip of the same person, and only the one correction is about.
            abort_unless(count($data['people']) === 1 && Payslip::query()->whereKey($data['corrects'])->where('workspace_id', $model->workspace_id)->where('user_id', $data['people'][0])->exists(), 404);
        }
        $made = $this->service->edit($model, function (Payroll $fresh) use ($data, $item, $request) {
            foreach ($data['people'] as $id) {
                $fresh->entries()->create([
                    'user_id' => $id,
                    'pay_item_id' => $item?->id,
                    'kind' => $item && $item->kind !== PayItem::EMPLOYER ? $item->kind : ($data['kind'] ?? 'earning'),
                    'label' => $item?->name ?? $data['label'],
                    'amount' => $item ? 0 : $data['amount'],
                    'quantity' => $data['quantity'] ?? null,
                    'taxable' => $data['taxable'] ?? true,
                    'note' => $data['note'] ?? null,
                    'happened_on' => $data['happened_on'] ?? null,
                    'corrects_payslip_id' => $data['corrects'] ?? null,
                    'created_by' => $request->user()->id,
                ]);
            }
        });
        $this->audit->record('payroll.entry_added', $this->workspace($request), $request->user(), ['payroll' => $model->name, 'member_ids' => $data['people']], $model, $request);

        return $this->answer($made, $request);
    }

    public function destroyEntry(Request $request, string $workspace, string $payroll, PayrollEntry $entry)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $model = $this->payroll($request, $payroll);
        abort_unless($entry->payroll_id === $model->id, 404);
        abort_if($entry->kind === PayItem::DEDUCTION, 422, 'Removing a deduction needs a reason and an approval. Do it on the deduction itself.');
        $done = $this->service->edit($model, fn () => $entry->delete());
        $this->audit->record('payroll.entry_removed', $this->workspace($request), $request->user(), ['payroll' => $model->name, 'member_ids' => [$entry->user_id]], $model, $request);

        return $this->answer($done, $request);
    }

    public function corrections(Request $request, string $workspace, string $payroll)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $model = $this->payroll($request, $payroll);
        abort_unless($model->status === Payroll::DRAFT, 422, 'Only a draft can be changed.');

        return response()->json(['corrections' => $this->service->corrections($model)]);
    }

    // ---- approval and payment ----------------------------------------------------------------

    public function submit(Request $request, string $workspace, string $payroll)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);

        return $this->answer($this->service->submit($this->payroll($request, $payroll), $request->user(), $this->version($request)), $request);
    }

    public function approve(Request $request, string $workspace, string $payroll)
    {
        $this->allowed($request, Permissions::PAYROLL_APPROVE);

        return $this->answer($this->service->approve($this->payroll($request, $payroll), $this->membership($request), $request->user(), $this->version($request)), $request);
    }

    /** By whoever approves, or by whoever submitted it and saw a mistake. */
    public function sendBack(Request $request, string $workspace, string $payroll)
    {
        $this->allowed($request, Permissions::PAYROLL_VIEW);
        $model = $this->payroll($request, $payroll);
        abort_unless($this->maySendBack($request, $model), 403, 'You do not have permission to do that.');
        $note = $request->validate(['note' => ['nullable', 'string', 'max:500']])['note'] ?? null;

        return $this->answer($this->service->sendBack($model, $request->user(), $note), $request);
    }

    public function reopen(Request $request, string $workspace, string $payroll)
    {
        $this->allowed($request, Permissions::PAYROLL_APPROVE);

        return $this->answer($this->service->reopen($this->payroll($request, $payroll), $request->user()), $request);
    }

    /** A draft by whoever prepares payroll. Once it was approved, by whoever approves. */
    public function cancel(Request $request, string $workspace, string $payroll)
    {
        $model = $this->payroll($request, $payroll);
        $this->allowed($request, $model->isFinal() ? Permissions::PAYROLL_APPROVE : Permissions::PAYROLL_MANAGE);

        return $this->answer($this->service->cancel($model, $request->user()), $request);
    }

    public function pay(Request $request, string $workspace, string $payroll)
    {
        $this->allowed($request, Permissions::PAYROLL_MANAGE);
        $data = $request->validate([
            'paid_on' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'reference' => ['nullable', 'string', 'max:120'],
            'slips' => ['nullable', 'array', 'min:1'],
            'slips.*' => ['integer'],
        ]);

        return $this->answer($this->service->pay($this->payroll($request, $payroll), $request->user(), $data['paid_on'], $data['reference'] ?? null, $data['slips'] ?? null), $request);
    }

    // ---- files -------------------------------------------------------------------------------

    public function export(Request $request, string $workspace, string $payroll, PayrollWorkbook $workbook)
    {
        $this->allowed($request, Permissions::PAYROLL_EXPORT);
        $model = $this->payroll($request, $payroll);
        $this->audit->record('payroll.exported', $this->workspace($request), $request->user(), ['payroll' => $model->name, 'file' => 'register'], $model, $request);

        return $this->download($workbook->register($model, $request->user()), 'payroll-'.$model->period_to->toDateString().'.xlsx');
    }

    /** Who gets how much, and where. Only once it is approved: before that it can still change. */
    public function payments(Request $request, string $workspace, string $payroll, PayrollWorkbook $workbook)
    {
        $settings = $this->allowed($request, Permissions::PAYROLL_EXPORT);
        $model = $this->payroll($request, $payroll);
        $format = $request->validate(['format' => ['nullable', Rule::in(['xlsx', 'csv'])]])['format'] ?? 'xlsx';
        abort_unless($model->isFinal(), 422, 'The payment list is ready once the payroll is approved.');
        $this->audit->record('payroll.exported', $this->workspace($request), $request->user(), ['payroll' => $model->name, 'file' => 'payments'], $model, $request);

        return $this->download($workbook->payments($model, $settings->allRules()['payment_columns'], $format), 'payments-'.$model->pay_on->toDateString().'.'.$format);
    }

    public function report(Request $request, PayrollWorkbook $workbook)
    {
        $this->allowed($request, Permissions::PAYROLL_VIEW);

        return response()->json($workbook->year($this->workspace($request), $this->year($request)));
    }

    public function exportReport(Request $request, PayrollWorkbook $workbook)
    {
        $this->allowed($request, Permissions::PAYROLL_EXPORT);
        $year = $this->year($request);
        $this->audit->record('payroll.exported', $this->workspace($request), $request->user(), ['year' => $year, 'file' => 'report'], null, $request);

        return $this->download($workbook->yearFile($this->workspace($request), $year), 'payroll-'.$year.'.xlsx');
    }

    private function year(Request $request): int
    {
        $year = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']])['year'] ?? null;

        return (int) ($year ?? now()->timezone($this->workspace($request)->timezone)->year);
    }

    private function download(string $bytes, string $name)
    {
        return response()->streamDownload(function () use ($bytes) {
            echo $bytes;
        }, $name, [
            'Content-Type' => str_ends_with($name, '.csv') ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    // ---- shared ------------------------------------------------------------------------------

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function payable(Request $request, array $ids, bool $former = false): array
    {
        $workspace = $this->workspace($request);
        $known = WorkspaceMember::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $ids)->pluck('user_id')
            ->concat($former ? PayTerm::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $ids)->pluck('user_id') : [])->unique();
        if ($ids === [] || $known->count() !== count($ids)) {
            throw ValidationException::withMessages(['people' => 'Choose people of this workspace.']);
        }

        return $known->map(fn ($id) => (int) $id)->values()->all();
    }

    private function maySendBack(Request $request, Payroll $payroll): bool
    {
        $member = $this->membership($request);

        return $member->allows(Permissions::PAYROLL_APPROVE)
            || ((int) $payroll->submitted_by === $request->user()->id && $member->allows(Permissions::PAYROLL_MANAGE));
    }

    private function version(Request $request): int
    {
        return (int) $request->validate(['version' => ['required', 'integer']])['version'];
    }

    private function answer(Payroll $payroll, Request $request, int $status = 200)
    {
        $payroll->setRelation('workspace', $this->workspace($request));

        return response()->json(['payroll' => [
            ...$this->presenter->detail($payroll, $this->builder),
            'can' => [
                'approve' => $payroll->status === Payroll::SUBMITTED && $this->service->mayApprove($payroll, $this->membership($request)),
                'send_back' => $payroll->status === Payroll::SUBMITTED && $this->maySendBack($request, $payroll),
            ],
        ]], $status);
    }
}
