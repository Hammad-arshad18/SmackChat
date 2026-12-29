<?php

namespace App\Services\Payroll;

use App\Models\Payroll;
use App\Models\PayrollSetting;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\Permissions;

/** What every open tab knows of payroll: whether it is on, and how much waits for this person. */
class PayrollStatus
{
    public function __construct(private PayRequests $requests, private PayrollService $service, private Deductions $deductions) {}

    /** @return array{enabled: bool, waiting: int} */
    public function status(Workspace $workspace, WorkspaceMember $member): array
    {
        if (! PayrollSetting::for($workspace)->enabled) {
            return ['enabled' => false, 'waiting' => 0];
        }
        $toApprove = $member->allows(Permissions::PAYROLL_APPROVE)
            ? Payroll::query()->with('workspace')->where('workspace_id', $workspace->id)->where('status', Payroll::SUBMITTED)->get()->filter(fn (Payroll $payroll) => $this->service->mayApprove($payroll, $member))->count()
            : 0;

        return ['enabled' => true, 'waiting' => $toApprove + $this->requests->waitingFor($member) + $this->deductions->waitingFor($workspace, $member)->count()];
    }
}
