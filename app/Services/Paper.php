<?php

namespace App\Services;

use App\Models\PayslipDesign;
use App\Models\Workspace;
use App\Support\Colour;
use Dompdf\Dompdf;
use Dompdf\Options;
use GdImage;
use Throwable;

/** What the company's PDFs have in common. */
class Paper
{
    private const ACCENT = '#0e7c66';

    /** @var array<string, GdImage|null> */
    private array $pictures = [];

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
        if (! $picture = $this->picture($workspace)) {
            return null;
        }
        ob_start();
        imagepng($picture);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    /** Whether the logo brings its own background, so that it can stand on a colour as it is. */
    public function logoIsFramed(Workspace $workspace): bool
    {
        if (! $picture = $this->picture($workspace)) {
            return false;
        }
        [$right, $bottom] = [imagesx($picture) - 1, imagesy($picture) - 1];
        foreach ([[0, 0], [$right, 0], [0, $bottom], [$right, $bottom]] as [$x, $y]) {
            if (imagecolorsforindex($picture, imagecolorat($picture, $x, $y))['alpha'] > 0) {
                return false;
            }
        }

        return true;
    }

    /** The company's own colour, dark enough to read white on: that of its letterhead, else of its logo, else ours. */
    public function accent(Workspace $workspace): string
    {
        $picture = PayslipDesign::inUse($workspace->id) ? null : $this->picture($workspace);

        return Colour::readable(PayslipDesign::inUse($workspace->id)?->design['accent'] ?? ($picture ? Colour::main($picture) : null) ?? self::ACCENT);
    }

    /** Always the same format and a small one, whatever was uploaded. Read once for one paper. */
    private function picture(Workspace $workspace): ?GdImage
    {
        if (! $workspace->logo_path) {
            return null;
        }
        if (array_key_exists($workspace->logo_path, $this->pictures)) {
            return $this->pictures[$workspace->logo_path];
        }

        try {
            $bytes = $this->files->contents($workspace->logo_disk, $workspace->logo_path);
            $picture = $bytes ? imagecreatefromstring($bytes) : false;
            $small = $picture ? imagescale($picture, min(320, imagesx($picture))) : null;
            $small && imagesavealpha($small, true);
        } catch (Throwable) {
            $small = null;
        }

        return $this->pictures[$workspace->logo_path] = $small ?: null;
    }
}
