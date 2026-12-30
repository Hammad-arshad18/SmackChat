<?php

namespace App\Services;

use App\Models\EmployeeDocument;
use App\Models\ExpenseClaim;
use App\Models\HrSetting;
use App\Models\LeaveRequest;
use App\Models\Letter;
use App\Models\PayLoan;
use App\Models\Payroll;
use App\Models\PayrollAdjustment;
use App\Models\PayrollSetting;
use App\Models\SupplyRequest;
use App\Models\SupplySetting;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Services\Hr\Letters;
use App\Services\Payroll\Deductions;
use App\Services\Payroll\PayRequests;
use App\Services\Payroll\PayrollPresenter;
use App\Services\Payroll\PayrollService;
use App\Services\Supplies\SupplyPresenter;
use App\Services\Supplies\SupplyRequests;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Everything that waits for one person to decide, whatever it is about, and what they decided. It only
 * gathers: who may decide, and deciding itself, stay with the service of each kind.
 */
class Approvals
{
    private const DECIDED_SHOWN = 50;

    public function __construct(
        private LeaveService $leave,
        private LeavePresenter $leavePresenter,
        private PayRequests $payRequests,
        private PayrollService $payrolls,
        private Deductions $deductions,
        private PayrollPresenter $payrollPresenter,
        private SupplyRequests $supplies,
        private SupplyPresenter $supplyPresenter,
        private Letters $letters,
        private EmployeeDocuments $documents,
    ) {}

    /**
     * For the menu. The leave and payroll counts are what the members list has worked out already.
     *
     * @param  array{enabled: bool, waiting: int}  $payroll
     * @return array{shown: bool, waiting: int}
     */
    public function status(Workspace $workspace, WorkspaceMember $member, User $user, int $leave, array $payroll): array
    {
        $settings = SupplySetting::for($workspace);
        $waiting = $leave + $payroll['waiting'] + ($settings->enabled ? $this->supplies->waitingFor($workspace, $settings, $member)->count() : 0)
            + $this->letters->waitingFor($workspace, $member)->count()
            + $this->documents->waitingFor($workspace, $member)->count();

        return [
            // Someone who never decides on anything has no use for the page.
            'shown' => $waiting > 0
                || $member->role === WorkspaceMember::OWNER
                || ($payroll['enabled'] && ($member->allows(Permissions::PAYROLL_APPROVE) || $member->allows(Permissions::PAYROLL_REQUESTS) || $member->allows(Permissions::PAYROLL_DEDUCTIONS)))
                || ($settings->enabled && $this->supplies->decides($workspace, $settings, $member))
                || ($member->allows(Permissions::HR_LETTERS) && HrSetting::for($workspace)->has(HrSetting::LETTERS))
                || $member->allows(Permissions::EMPLOYEES_APPROVE)
                || $this->leave->decidesFor($workspace, $user)->isNotEmpty(),
            'waiting' => $waiting,
        ];
    }

    /** @return Collection<int, array<string, mixed>> what waits longest first */
    public function waiting(Workspace $workspace, WorkspaceMember $member, User $user): Collection
    {
        $settings = SupplySetting::for($workspace);
        $payroll = PayrollSetting::for($workspace)->enabled;

        return $this->leave->waitingFor($workspace, $user)->load(['user', 'type.quotas', 'decider:id,name', 'days'])
            ->map(fn (LeaveRequest $item) => $this->item('leave', $item->id, $item->created_at, $this->leavePresenter->present($workspace, $member, $item)))
            ->toBase()
            ->concat($payroll ? $this->payRequestsOf($workspace, PayLoan::class, ['user', 'payments', 'decider'])->where('status', PayLoan::PENDING)->get()
                ->filter(fn (PayLoan $loan) => $this->payRequests->mayDecide($member, $loan->user_id))
                ->map(fn (PayLoan $loan) => $this->item('loan', $loan->id, $loan->created_at, $this->payrollPresenter->loan($loan))) : [])
            ->concat($payroll ? $this->payRequestsOf($workspace, ExpenseClaim::class, ['user', 'payslip', 'decider'])->where('status', ExpenseClaim::PENDING)->get()
                ->filter(fn (ExpenseClaim $claim) => $this->payRequests->mayDecide($member, $claim->user_id))
                ->map(fn (ExpenseClaim $claim) => $this->item('expense', $claim->id, $claim->created_at, $this->payrollPresenter->claim($claim))) : [])
            ->concat($payroll ? $this->deductions->waitingFor($workspace, $member)
                ->map(fn (PayrollAdjustment $row) => $this->item('deduction', $row->id, $row->created_at, $this->payrollPresenter->deduction($row))) : [])
            ->concat($payroll ? $this->payrollsOf($workspace)->where('status', Payroll::SUBMITTED)->get()
                ->filter(fn (Payroll $run) => $this->payrolls->mayApprove($run, $member))
                ->map(fn (Payroll $run) => $this->item('payroll', $run->id, $run->submitted_at, $this->payrollPresenter->row($run))) : [])
            ->concat($settings->enabled ? $this->supplies->waitingFor($workspace, $settings, $member)->load('items')
                ->map(fn (SupplyRequest $request) => $this->item('supplies', $request->id, $request->created_at, $this->supplyPresenter->full($workspace, $settings, $member, $request))) : [])
            ->concat($this->letters->waitingFor($workspace, $member)->map(fn (Letter $letter) => $this->item('letter', $letter->id, $letter->created_at, $this->letters->present($member, $letter))))
            ->concat($this->documents->waitingFor($workspace, $member)->map(fn (EmployeeDocument $document) => $this->item('document', $document->id, $document->created_at, $this->documents->row($member, $document))))
            ->sortBy('at')->values();
    }

    /** @return Collection<int, array<string, mixed>> what this person decided, the latest first, of kinds they may still see */
    public function decided(Workspace $workspace, WorkspaceMember $member, User $user): Collection
    {
        $settings = SupplySetting::for($workspace);
        $payroll = PayrollSetting::for($workspace)->enabled;
        $requests = $payroll && $member->allows(Permissions::PAYROLL_REQUESTS);
        $latest = fn (Builder $query, string $by = 'decided_by', string $at = 'decided_at') => $query->where('workspace_id', $workspace->id)->where($by, $user->id)->whereNotNull($at)->latest($at)->limit(self::DECIDED_SHOWN)->get()->toBase();

        return $latest(LeaveRequest::query()->with(['user', 'type.quotas', 'decider:id,name', 'days']))
            ->map(fn (LeaveRequest $item) => $this->item('leave', $item->id, $item->decided_at, $this->leavePresenter->present($workspace, $member, $item)))
            ->concat($requests ? $latest(PayLoan::query()->with(['user', 'payments', 'decider']))->map(fn (PayLoan $loan) => $this->item('loan', $loan->id, $loan->decided_at, $this->payrollPresenter->loan($loan))) : [])
            ->concat($requests ? $latest(ExpenseClaim::query()->with(['user', 'payslip', 'decider']))->map(fn (ExpenseClaim $claim) => $this->item('expense', $claim->id, $claim->decided_at, $this->payrollPresenter->claim($claim))) : [])
            // What the owner changed without asking anyone was not a decision.
            ->concat($payroll && $member->allows(Permissions::PAYROLL_DEDUCTIONS) ? PayrollAdjustment::query()->with(['payroll', 'user', 'creator', 'decider'])->where('decided_by', $user->id)->whereColumn('created_by', '!=', 'decided_by')
                ->whereHas('payroll', fn (Builder $query) => $query->where('workspace_id', $workspace->id))->latest('decided_at')->limit(self::DECIDED_SHOWN)->get()->toBase()
                ->map(fn (PayrollAdjustment $row) => $this->item('deduction', $row->id, $row->decided_at, $this->payrollPresenter->deduction($row))) : [])
            ->concat($payroll && $member->allows(Permissions::PAYROLL_APPROVE) ? $latest(Payroll::query()->with(['payslips', 'schedule', 'submitter', 'approver']), 'approved_by', 'approved_at')->map(fn (Payroll $run) => $this->item('payroll', $run->id, $run->approved_at, $this->payrollPresenter->row($run))) : [])
            ->concat($settings->enabled && $this->supplies->seesAll($settings, $member) ? $latest(SupplyRequest::query()->with('items'))->map(fn (SupplyRequest $request) => $this->item('supplies', $request->id, $request->decided_at, $this->supplyPresenter->full($workspace, $settings, $member, $request))) : [])
            ->concat($member->allows(Permissions::HR_LETTERS) && HrSetting::for($workspace)->has(HrSetting::LETTERS)
                // What HR wrote without being asked was not a decision.
                ? $latest(Letter::query()->with('user')->whereColumn('requested_by', 'user_id'))->map(fn (Letter $letter) => $this->item('letter', $letter->id, $letter->decided_at, $this->letters->present($member, $letter))) : [])
            // Only what was approved: a declined document is deleted, and one added by an approver was never asked about.
            ->concat($member->allows(Permissions::EMPLOYEES_APPROVE)
                ? $latest(EmployeeDocument::query()->with(['user', 'uploader:id,name']))->map(fn (EmployeeDocument $document) => $this->item('document', $document->id, $document->decided_at, $this->documents->row($member, $document))) : [])
            ->sortByDesc('at')->take(self::DECIDED_SHOWN)->values();
    }

    /** @param  class-string<PayLoan|ExpenseClaim>  $model */
    private function payRequestsOf(Workspace $workspace, string $model, array $with): Builder
    {
        return $model::query()->with($with)->where('workspace_id', $workspace->id);
    }

    private function payrollsOf(Workspace $workspace): Builder
    {
        return Payroll::query()->with(['workspace', 'payslips', 'schedule', 'submitter', 'approver'])->where('workspace_id', $workspace->id);
    }

    /** @return array{key: string, kind: string, at: ?string, data: array<string, mixed>} */
    private function item(string $kind, int $id, $at, array $data): array
    {
        return ['key' => $kind.'-'.$id, 'kind' => $kind, 'at' => $at?->toIso8601String(), 'data' => $data];
    }
}
