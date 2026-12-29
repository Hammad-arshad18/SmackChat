<?php

namespace App\Services\Hr;

use App\Models\HrSetting;
use App\Models\Letter;
use App\Models\LetterTemplate;
use App\Models\PayslipDesign;
use App\Models\Workspace;
use App\Services\FileStore;
use App\Services\Paper;
use Dompdf\Dompdf;

/** A letter to print and sign, on the letterhead of the payslips when the company has one. Made each time, never kept. */
class LetterPdf
{
    /** Millimetres. The classic one has a frame to stay clear of, and the plain one leaves room for a head that is on the paper already. */
    private const MARGINS = [
        'modern' => ['top' => 17, 'bottom' => 24, 'left' => 23, 'right' => 23],
        'classic' => ['top' => 24, 'bottom' => 30, 'left' => 30, 'right' => 30],
        'plain' => ['top' => 48, 'bottom' => 26, 'left' => 24, 'right' => 24],
    ];

    public function __construct(private FileStore $files, private Paper $paper) {}

    public function render(Workspace $workspace, Letter $letter): string
    {
        return $this->draw($workspace, $letter, HrSetting::for($workspace)->letter_look);
    }

    /** Of a letter that is still being written. */
    public function draft(Workspace $workspace, Letter $letter): string
    {
        return $this->render($workspace, $letter);
    }

    /** About someone who does not exist, to see a look with. */
    public function sample(Workspace $workspace, string $look): string
    {
        return $this->draw($workspace, new Letter([
            'status' => Letter::ISSUED, 'number' => 'HR-123', 'name' => 'Employment certificate', 'signer_name' => 'Name of the signer', 'signer_title' => 'HR manager', 'code' => 'ABCD-EFGH-JKMN', 'decided_at' => now(),
            'page' => ['to' => [], 'facts' => [
                ['label' => 'Full name', 'value' => 'Alex Example'], ['label' => 'Job title', 'value' => 'Designer'], ['label' => 'Department', 'value' => 'Product'],
                ['label' => 'Employee number', 'value' => 'E-042'], ['label' => 'Start date', 'value' => '1 March 2022'],
            ]],
            'body' => LetterText::put(LetterTemplate::STARTERS[0]['body'], ['addressed_to' => 'whom it may concern', 'name' => 'Alex Example', 'company' => $workspace->name, 'job_title' => 'Designer', 'start_date' => '1 March 2022']),
        ]), $look);
    }

    private function draw(Workspace $workspace, Letter $letter, string $look): string
    {
        $design = PayslipDesign::inUse($workspace->id);
        $letterhead = $design ? $this->files->contents($design->disk, $design->path) : null;
        $size = $letterhead === null ? 'a4' : $design->paper;

        $pdf = new Dompdf($this->paper->options());
        $pdf->loadHtml(view('hr-letter', [
            'workspace' => $workspace,
            'letter' => $letter,
            'look' => $look,
            'serif' => $look === 'classic',
            'accent' => $this->paper->accent($workspace),
            // The letterhead has its own.
            'logo' => $letterhead === null ? $this->paper->logo($workspace) : null,
            'letterhead' => $letterhead === null ? null : 'data:image/jpeg;base64,'.base64_encode($letterhead),
            'page' => PayslipDesign::PAPERS[$size],
            'margin' => $letterhead === null ? self::MARGINS[$look] : [
                'top' => $design->design['top'], 'bottom' => $design->design['bottom'] + 14, 'left' => max(20, $design->design['left']), 'right' => max(20, $design->design['right']),
            ],
            'paragraphs' => preg_split('/\R\s*\R/', trim((string) $letter->body)),
            'wide' => Paper::wide(...),
        ])->render(), 'UTF-8');
        $pdf->setPaper($size);
        $pdf->render();
        $canvas = $pdf->getCanvas();
        if ($canvas->get_page_count() > 1) {
            $canvas->page_text($canvas->get_width() / 2 - 12, $canvas->get_height() - 40, '{PAGE_NUM} of {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('Helvetica'), 7, [0.4, 0.44, 0.42]);
        }

        return (string) $pdf->output();
    }
}
