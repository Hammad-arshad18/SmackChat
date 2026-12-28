<?php

namespace App\Services;

use App\Models\Workspace;
use Dompdf\Dompdf;
use Dompdf\Options;
use Throwable;

/** What the company's PDFs have in common. */
class Paper
{
    public function __construct(private FileStore $files) {}

    /** The page is ours, but names and notes in it are not: nothing is fetched and nothing runs. */
    public function options(): Options
    {
        return new Options([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'defaultFont' => 'DejaVu Sans',
            'tempDir' => sys_get_temp_dir(),
            'fontCache' => sys_get_temp_dir(),
            'chroot' => base_path('vendor/dompdf'),
        ]);
    }

    /** Portrait, with page numbers when there is more than one. */
    public function a4(string $html): string
    {
        $pdf = new Dompdf($this->options());
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('a4');
        $pdf->render();
        $canvas = $pdf->getCanvas();
        if ($canvas->get_page_count() > 1) {
            $canvas->page_text($canvas->get_width() - 90, $canvas->get_height() - 30, '{PAGE_NUM} of {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('Helvetica'), 7, [0.4, 0.44, 0.42]);
        }

        return (string) $pdf->output();
    }

    /** Helvetica has the letters of Western Europe. The rest is in DejaVu, which has more of them. */
    public static function wide(?string $text): bool
    {
        return mb_convert_encoding(mb_convert_encoding((string) $text, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252') !== (string) $text;
    }

    /** As part of the page, or none: a paper without a logo is better than no paper. */
    public function logo(Workspace $workspace): ?string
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
