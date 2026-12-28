<?php

namespace App\Console\Commands;

use App\Models\AssetSetting;
use App\Models\GatePass;
use App\Services\Assets\GatePasses;
use Illuminate\Console\Command;

class RemindGatePasses extends Command
{
    protected $signature = 'smackchat:remind-gate-passes';

    protected $description = 'Tell the people who manage assets that something on a gate pass should be back by now';

    public function handle(GatePasses $passes): int
    {
        GatePass::query()
            ->with('workspace')
            ->whereIn('workspace_id', AssetSetting::query()->where('enabled', true)->select('workspace_id'))
            ->whereNull('closed_at')
            ->whereNull('cancelled_at')
            ->whereNull('reminded_at')
            // Due today where this server is may be yesterday already where the company is.
            ->whereDate('expected_on', '<=', now()->toDateString())
            ->eachById(fn (GatePass $pass) => $passes->remind($pass));

        return self::SUCCESS;
    }
}
