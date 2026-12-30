<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\RunsPayroll;
use App\Models\ExpenseClaim;
use App\Models\PayLoan;
use App\Models\Payslip;
use App\Services\AuditLogger;
use App\Services\Payroll\PayRequests;
use App\Services\Payroll\PayrollPresenter;
use App\Services\Payroll\PayslipPdf;
use App\Support\Permissions;
use Illuminate\Http\Request;

/** What everyone sees of payroll: their own. */
class MyPayController extends ApiController
{
    use RunsPayroll;

    public function __construct(private PayrollPresenter $presenter) {}

    public function show(Request $request, PayRequests $requests)
    {
        $settings = $this->requireOn($request);
        $rules = $settings->allRules();
        $workspace = $this->workspace($request);
        $user = $request->user();
        $mine = fn (string $model) => $model::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id);
        $currency = $requests->currencyOf($workspace, $user);

        return response()->json([
            'payslips' => $mine(Payslip::class)->with('payroll')->where('status', Payslip::INCLUDED)
                ->whereHas('payroll', fn ($query) => $query->whereNotNull('released_at'))->latest('id')->get()
                ->filter(fn (Payslip $slip) => $slip->isOut())->map(fn (Payslip $slip) => $this->presenter->slipRow($slip))->values(),
            'loans' => $mine(PayLoan::class)->with(['user', 'payments', 'decider'])->where('status', '!=', PayLoan::CANCELLED)->latest('id')->get()->map(fn (PayLoan $loan) => $this->presenter->loan($loan)),
            'expenses' => $mine(ExpenseClaim::class)->with(['user', 'decider', 'payslip'])->latest('id')->limit(100)->get()->map(fn (ExpenseClaim $claim) => $this->presenter->claim($claim)),
            // Without a salary there is nothing a loan could be taken back from.
            'can_ask' => $rules['loans'] && $currency !== null,
            'can_claim' => (bool) $rules['expenses'],
            'currency' => $currency ?? $settings->currency,
            'loan_max' => $currency === $settings->currency ? $rules['loan_max'] : null,
            'loan_installments' => (int) $rules['loan_installments'],
            'expense_categories' => $rules['expense_categories'],
            'receipt_required' => (bool) $rules['receipt_required'],
        ]);
    }

    public function slip(Request $request, string $workspace, string $payslip)
    {
        $slip = $this->readable($request, $payslip);
        // The assistant reads it for the person. That is not them opening it.
        if ($slip->user_id === $request->user()->id && $slip->isOut() && ! $slip->seen_at && ! $request->boolean('peek')) {
            $slip->update(['seen_at' => now()]);
        }

        return response()->json(['payslip' => $this->presenter->slipForPerson($slip)]);
    }

    public function pdf(Request $request, string $workspace, string $payslip, PayslipPdf $pdf, AuditLogger $audit)
    {
        $slip = $this->readable($request, $payslip);
        if ($slip->user_id !== $request->user()->id) {
            $audit->record('payroll.payslip_opened', $this->workspace($request), $request->user(), ['member_id' => $slip->user_id, 'payroll' => $slip->payroll->name], $slip, $request);
        }

        return response($pdf->render($this->workspace($request), $slip), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="payslip-'.$slip->payroll->period_to->toDateString().'.pdf"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** One's own once it is out, or anyone's for whoever may see payroll. */
    private function readable(Request $request, string $ref): Payslip
    {
        $this->requireOn($request);
        $slip = $this->findSlip($request, $ref);
        $own = $slip->user_id === $request->user()->id && $slip->isOut();
        // Not 403: it would say that there is one.
        abort_unless($own || $this->membership($request)->allows(Permissions::PAYROLL_VIEW), 404);

        return $slip;
    }
}
