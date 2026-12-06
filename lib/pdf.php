<?php
declare(strict_types=1);

require_once __DIR__ . '/fpdf/fpdf.php';

/** UTF-8 → Windows-1252, the encoding of the PDF core fonts (unknown characters become "?"). */
function pdf_txt(?string $s): string
{
    return mb_convert_encoding((string)$s, 'Windows-1252', 'UTF-8');
}

/** FPDF with a repeating title, subtitle, table header and "page x / y" footer. */
class StockPdf extends FPDF
{
    public string $title = '';
    public string $subtitle = '';
    /** @var array<int, array{label: string, width: float}> */
    public array $columns = [];
    private float $lineH = 4.2;

    public function Header(): void
    {
        $this->SetFont('Helvetica', 'B', 13);
        $this->Cell(0, 7, pdf_txt($this->title), 0, 1);
        if ($this->subtitle !== '') {
            $this->SetFont('Helvetica', '', 8);
            $this->SetTextColor(100);
            $this->MultiCell(0, 4, pdf_txt($this->subtitle));
            $this->SetTextColor(0);
        }
        $this->Ln(2);
        $this->tableHeader();
    }

    public function Footer(): void
    {
        $this->SetY(-10);
        $this->SetFont('Helvetica', '', 7);
        $this->SetTextColor(120);
        $this->Cell(0, 5, pdf_txt(cfg('app_name') . ' · ' . date('Y-m-d H:i')), 0, 0, 'L');
        $this->Cell(0, 5, 'Page ' . $this->PageNo() . ' / {nb}', 0, 0, 'R');
        $this->SetTextColor(0);
    }

    private function tableHeader(): void
    {
        if (!$this->columns) {
            return;
        }
        $this->SetFont('Helvetica', 'B', 8);
        $this->SetFillColor(230, 233, 240);
        foreach ($this->columns as $col) {
            $this->Cell($col['width'], 6, pdf_txt($col['label']), 0, 0, 'L', true);
        }
        $this->Ln();
        $this->SetFont('Helvetica', '', 8);
    }

    /** A full-width group heading (e.g. a location), kept together with at least one row. */
    public function groupRow(string $text): void
    {
        if ($this->GetY() + 7 + 2 * $this->lineH > $this->PageBreakTrigger) {
            $this->AddPage($this->CurOrientation);
        }
        $this->Ln(1.5);
        $this->SetFont('Helvetica', 'B', 9);
        $this->Cell(0, 6, pdf_txt($text), 'B', 1);
        $this->SetFont('Helvetica', '', 8);
    }

    /**
     * One table row; cells wrap and the row grows to the tallest cell.
     * A cell is text, or ['images' => [file paths], 'size' => mm] for photos.
     */
    public function row(array $cells, bool $shade): void
    {
        $h = $this->lineH + 1.2;
        foreach ($this->columns as $i => $col) {
            $cell = $cells[$i] ?? '';
            $h = max($h, is_array($cell)
                ? $this->imagesHeight($col['width'], $cell) + 1.2
                : $this->nbLines($col['width'], pdf_txt($cell)) * $this->lineH + 1.2);
        }
        if ($this->GetY() + $h > $this->PageBreakTrigger) {
            $this->AddPage($this->CurOrientation);
        }
        $x0 = $this->GetX();
        $y0 = $this->GetY();
        if ($shade) {
            $this->SetFillColor(246, 247, 250);
            $this->Rect($x0, $y0, $this->w - $this->lMargin - $this->rMargin, $h, 'F');
        }
        $x = $x0;
        foreach ($this->columns as $i => $col) {
            $cell = $cells[$i] ?? '';
            if (is_array($cell)) {
                $this->drawImages($x, $y0 + 0.6, $col['width'], $cell);
            } else {
                $this->SetXY($x, $y0 + 0.6);
                $this->MultiCell($col['width'], $this->lineH, pdf_txt($cell), 0, 'L');
            }
            $x += $col['width'];
        }
        $this->SetXY($x0, $y0 + $h);
    }

    /** Photos per line in a cell of width $w. */
    private function imagesPerLine(float $w, float $size): int
    {
        return max(1, (int)floor(($w - 2 * $this->cMargin + 1) / ($size + 1)));
    }

    private function imagesHeight(float $w, array $cell): float
    {
        $n = count($cell['images']);
        if (!$n) {
            return $this->lineH;
        }
        $lines = (int)ceil($n / $this->imagesPerLine($w, $cell['size']));
        return $lines * $cell['size'] + ($lines - 1);
    }

    /** Draw photos into square boxes of $cell['size'] mm, keeping their aspect ratio. */
    private function drawImages(float $x, float $y, float $w, array $cell): void
    {
        $size = $cell['size'];
        $perLine = $this->imagesPerLine($w, $size);
        foreach (array_values($cell['images']) as $n => $path) {
            $bx = $x + $this->cMargin + ($n % $perLine) * ($size + 1);
            $by = $y + intdiv($n, $perLine) * ($size + 1);
            $info = @getimagesize($path);
            if (!$info || !$info[0] || !$info[1]) {
                continue;
            }
            $scale = min($size / $info[0], $size / $info[1]);
            $iw = $info[0] * $scale;
            $ih = $info[1] * $scale;
            try {
                $this->Image($path, $bx + ($size - $iw) / 2, $by + ($size - $ih) / 2, $iw, $ih);
            } catch (Exception $e) {
                // unsupported variant (e.g. 16-bit or interlaced PNG): leave the box empty
            }
        }
    }

    /** Number of lines a MultiCell of width $w needs for $txt (already Windows-1252). */
    private function nbLines(float $w, string $txt): int
    {
        $cw = $this->CurrentFont['cw'];
        $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', $txt);
        $nb = strlen($s);
        if ($nb > 0 && $s[$nb - 1] === "\n") {
            $nb--;
        }
        $sep = -1;
        $i = $j = $l = 0;
        $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c === "\n") {
                $i++;
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
                continue;
            }
            if ($c === ' ') {
                $sep = $i;
            }
            $l += $cw[$c] ?? 500;
            if ($l > $wmax) {
                if ($sep === -1) {
                    if ($i === $j) {
                        $i++;
                    }
                } else {
                    $i = $sep + 1;
                }
                $sep = -1;
                $j = $i;
                $l = 0;
                $nl++;
            } else {
                $i++;
            }
        }
        return $nl;
    }
}
