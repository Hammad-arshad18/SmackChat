<?php

namespace App\Console\Commands;

use App\Models\Payroll;
use App\Models\PayrollSetting;
use App\Services\Payroll\PayrollService;
use Illuminate\Console\Command;

class ShowPayslips extends Command
{
    protected $signature = 'smackchat:show-payslips';

    protected $description = 'Show payslips on payday, in companies that chose that day for them';

    public function handle(PayrollService $service): int
    {
        Payroll::query()
            ->with('workspace')
            ->whereIn('status', [Payroll::APPROVED, Payroll::PAID])
            ->whereNull('released_at')
            // Of tomorrow too: it may be that day already where the company is.
            ->whereDate('pay_on', '<=', now()->addDay()->toDateString())
            ->whereIn('workspace_id', PayrollSetting::query()->where('enabled', true)->select('workspace_id'))
            ->eachById(fn (Payroll $payroll) => $service->show($payroll));

        return self::SUCCESS;
    }
}
