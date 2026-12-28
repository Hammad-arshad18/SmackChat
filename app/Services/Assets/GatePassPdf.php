<?php

namespace App\Services\Assets;

use App\Models\GatePass;
use App\Models\Workspace;
use App\Services\Paper;
use Dompdf\Dompdf;

/** A gate pass to print and sign. Made each time it is asked for, and never kept. No prices: a guard reads it. */
class GatePassPdf
{
    public function __construct(private Paper $paper) {}

    public function render(Workspace $workspace, GatePass $pass): string
    {
        $pass->loadMissing('items.asset');
        $pdf = new Dompdf($this->paper->options());
        $pdf->loadHtml(view('gate-pass', [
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
            'logo' => $this->paper->logo($workspace),
            'wide' => Paper::wide(...),
        ])->render(), 'UTF-8');
        $pdf->setPaper('a4');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        if ($canvas->get_page_count() > 1) {
            $canvas->page_text($canvas->get_width() - 90, $canvas->get_height() - 30, '{PAGE_NUM} of {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('Helvetica'), 7, [0.4, 0.44, 0.42]);
        }

        return (string) $pdf->output();
    }
}
