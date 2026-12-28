<?php

namespace App\Services\Payroll;

use App\Models\EmployeeRecord;
use App\Models\Payslip;
use App\Models\Workspace;
use App\Services\FileStore;
use App\Support\Money;
use Dompdf\Dompdf;
use Dompdf\Options;
use Throwable;

/** One payslip on paper. Made each time it is asked for, and never kept. */
class PayslipPdf
{
    public function __construct(private FileStore $files) {}

    public function render(Workspace $workspace, Payslip $slip): string
    {
        $options = new Options([
            // The page is ours, but names and notes in it are not: nothing is fetched and nothing runs.
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'defaultFont' => 'DejaVu Sans',
            'tempDir' => sys_get_temp_dir(),
            'fontCache' => sys_get_temp_dir(),
            'chroot' => base_path('vendor/dompdf'),
        ]);
        $lines = collect($slip->figures['lines']);
        $record = $slip->user_id ? EmployeeRecord::query()->where('workspace_id', $workspace->id)->where('user_id', $slip->user_id)->first(['employee_number', 'department']) : null;

        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('payslip', [
            'workspace' => $workspace,
            'slip' => $slip,
            'payroll' => $slip->payroll,
            'title' => $slip->user?->title,
            'record' => $record,
            'logo' => $this->logo($workspace),
            'earned' => $lines->whereIn('kind', ['earning', 'reduction']),
            'taken' => $lines->where('kind', 'deduction'),
            'other' => $lines->whereIn('kind', ['expense', 'advance', 'repayment', 'rounding']),
            'employer' => $lines->where('kind', 'employer'),
            'totals' => $slip->figures['totals'],
            'money' => fn (int $amount) => Money::format($amount, $slip->currency),
        ])->render(), 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return (string) $pdf->output();
    }

    /** As part of the page, or none: a payslip without a logo is better than no payslip. */
    private function logo(Workspace $workspace): ?string
    {
        if (! $workspace->logo_path) {
            return null;
        }

        try {
            $bytes = $this->files->contents($workspace->logo_disk, $workspace->logo_path);
            $picture = $bytes ? imagecreatefromstring($bytes) : false;
            if (! $picture) {
                return null;
            }
            // Always the same format and a small one, whatever was uploaded.
            $small = imagescale($picture, min(320, imagesx($picture)));
            imagesavealpha($small, true);
            ob_start();
            imagepng($small);

            return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        } catch (Throwable) {
            return null;
        }
    }
}
