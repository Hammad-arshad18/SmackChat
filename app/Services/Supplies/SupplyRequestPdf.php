<?php

namespace App\Services\Supplies;

use App\Models\SupplyRequest;
use App\Models\SupplySetting;
use App\Models\Workspace;
use App\Services\Paper;
use App\Support\AmountInWords;
use App\Support\Money;

/** The request form to print, with the signature of whoever approved it. Made each time it is asked for, and never kept. */
class SupplyRequestPdf
{
    public function __construct(private Paper $paper) {}

    public function render(Workspace $workspace, SupplyRequest $request): string
    {
        $request->loadMissing('items');

        return $this->paper->a4(view('supply-request', [
            'workspace' => $workspace,
            'request' => $request,
            'accent' => $this->paper->accent($workspace),
            'logo' => $this->paper->logo($workspace),
            'wide' => Paper::wide(...),
            'cashier' => SupplySetting::for($workspace)->cashier || $request->amount !== null,
            'amount' => $request->amount === null ? null : Money::format($request->amount, $request->currency),
            'words' => $request->amount === null ? null : AmountInWords::write($request->amount, $request->currency),
        ])->render());
    }
}
