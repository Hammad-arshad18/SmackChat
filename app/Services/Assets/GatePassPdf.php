<?php

namespace App\Services\Assets;

use App\Models\GatePass;
use App\Models\Workspace;
use App\Services\Paper;

/** A gate pass to print and sign. Made each time it is asked for, and never kept. No prices: a guard reads it. */
class GatePassPdf
{
    public function __construct(private Paper $paper) {}

    public function render(Workspace $workspace, GatePass $pass): string
    {
        $pass->loadMissing('items.asset');

        return $this->paper->a4(view('gate-pass', [
            'workspace' => $workspace,
            'pass' => $pass,
            'number' => GatePass::label($pass->number),
            'reason' => match ($pass->reason) {
                GatePass::REPAIR => 'Repair',
                GatePass::TRANSFER => 'Office transfer',
                GatePass::HOME => 'Taken home',
                'sold' => 'Sold',
                'scrapped' => 'Scrapped',
                default => 'Other',
            },
            'accent' => $this->paper->accent($workspace),
            'logo' => $this->paper->logo($workspace),
            'wide' => Paper::wide(...),
        ])->render());
    }
}
