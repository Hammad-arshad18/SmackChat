<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Payroll;
use App\Models\PayrollSetting;
use App\Models\Payslip;
use App\Models\User;
use App\Models\WorkspaceMember;
use App\Support\Money;
use App\Support\OpaqueId;
use Illuminate\Http\Request;

/** What the payroll controllers share. */
trait RunsPayroll
{
    protected function settings(Request $request): PayrollSetting
    {
        return PayrollSetting::for($this->workspace($request));
    }

    /** Nothing of payroll is reachable while it is off, apart from its settings. */
    protected function requireOn(Request $request): PayrollSetting
    {
        $settings = $this->settings($request);
        abort_unless($settings->enabled, 404, 'Payroll is not turned on.');

        return $settings;
    }

    protected function allowed(Request $request, string $permission): PayrollSetting
    {
        $this->requirePermission($request, $permission);

        return $this->requireOn($request);
    }

    protected function payroll(Request $request, string $ref): Payroll
    {
        return Payroll::query()->where('workspace_id', $this->workspace($request)->id)->findOrFail(OpaqueId::decode($ref) ?? 0)
            ->setRelation('workspace', $this->workspace($request));
    }

    protected function findSlip(Request $request, string $ref): Payslip
    {
        return Payslip::query()->with('payroll')->where('workspace_id', $this->workspace($request)->id)->findOrFail(OpaqueId::decode($ref) ?? 0);
    }

    protected function requireMember(Request $request, User $user): void
    {
        abort_unless(WorkspaceMember::query()->where('workspace_id', $this->workspace($request)->id)->where('user_id', $user->id)->exists(), 404);
    }

    /** @return list<mixed> an amount in the smallest unit of its currency */
    protected function amount(bool $required = true, int $min = 0): array
    {
        return [$required ? 'required' : 'nullable', 'integer', 'min:'.$min, 'max:'.Money::MAX];
    }

    /** @return list<mixed> */
    protected function currency(): array
    {
        return ['required', 'string', 'regex:/^[A-Z]{3}$/'];
    }
}
