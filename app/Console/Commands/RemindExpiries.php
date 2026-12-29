<?php

namespace App\Console\Commands;

use App\Models\HrSetting;
use App\Models\Workspace;
use App\Services\Hr\Expiries;
use Illuminate\Console\Command;
use Throwable;

class RemindExpiries extends Command
{
    protected $signature = 'smackchat:remind-expiries';

    protected $description = 'Tell people in time that a contract, probation, ID, passport, visa or document runs out';

    public function handle(Expiries $expiries): int
    {
        $on = HrSetting::query()->where('enabled', true)->get()->filter(fn (HrSetting $settings) => $settings->has(HrSetting::REMINDERS));

        foreach (Workspace::query()->whereKey($on->pluck('workspace_id'))->get() as $workspace) {
            try {
                $expiries->remind($workspace);
            } catch (Throwable $exception) {
                // One company's trouble is not the next one's.
                report($exception);
            }
        }

        return self::SUCCESS;
    }
}
