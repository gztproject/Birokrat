<?php

namespace App\Service\Rental;

use App\Pdf\IssuerLogo;
use Qipsius\TCPDFBundle\Controller\TCPDFController;

/**
 * Draws a rental document as an A4 PDF, under the same letterhead as the
 * invoice. Every text is written as plain text, never as markup, so nothing
 * stored in a name or an address can make the PDF library fetch a resource.
 */
final class RentalPdfWriter
{
    private const FONT = 'dejavusans';
    private const MARGIN = 15.0;
    private const TOP = 20.0;
    private const BOTTOM = 20.0;
    /** Where the right-hand half of the page starts, from the left margin. */
    private const RIGHT_HALF = 95.0;

    public function __construct(private readonly TCPDFController $tcpdf)
    {
    }

    /**
     * @return string the bytes of the PDF
     */
    public function write(RentalDocument $document): string
    {
        $pdf = $this->tcpdf->create('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator('Birokrat');
        $pdf->SetAuthor($document->author);
        $pdf->SetTitle($document->heading);
        $pdf->SetSubject($document->title);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(self::MARGIN, self::TOP, self::MARGIN);
        $pdf->SetAutoPageBreak(true, self::BOTTOM);
        $pdf->SetFont(self::FONT, '', 10);
        $pdf->AddPage();

        $this->letterhead($pdf, $document);
        $this->heading($pdf, $document);
        $this->table($pdf, $document);
        $this->sums($pdf, $document);
        $this->paragraphs($pdf, $document);
        $this->signatures($pdf, $document);

        return (string) $pdf->Output($document->fileName, 'S');
    }

    private function letterhead(\TCPDF $pdf, RentalDocument $document): void
    {
        $top = $pdf->GetY();
        $pdf->Image('@'.IssuerLogo::png(), self::MARGIN, $top, IssuerLogo::WIDTH, IssuerLogo::HEIGHT, 'png');

        $x = self::MARGIN + IssuerLogo::WIDTH + 4;
        $width = self::RIGHT_HALF - IssuerLogo::WIDTH - 8;
        $pdf->SetFont(self::FONT, 'B', 14);
        $pdf->MultiCell($width, 0, $document->issuer['name'], 0, 'L', false, 1, $x, $top);
        $pdf->Ln(1);
        $pdf->SetFont(self::FONT, 'B', 10);
        foreach ($document->issuer['lines'] as $line) {
            $pdf->MultiCell($width, 0, $line, 0, 'L', false, 1, $x);
        }
        $bottom = $pdf->GetY();

        $pdf->SetFont(self::FONT, '', 8);
        $y = $top;
        foreach ($document->issuer['contact'] as [$label, $value]) {
            $pdf->MultiCell(22, 0, $label.':', 0, 'R', false, 0, self::MARGIN + self::RIGHT_HALF, $y);
            $pdf->MultiCell($this->width($pdf) - self::RIGHT_HALF - 22, 0, $value, 0, 'L', false, 1, self::MARGIN + self::RIGHT_HALF + 22, $y);
            $y = $pdf->GetY();
        }

        $pdf->SetXY(self::MARGIN, max($bottom, $y, $top + IssuerLogo::HEIGHT) + 12);
    }

    /**
     * Who the paper is for on the left; what it is, its number and its dates on the right.
     */
    private function heading(\TCPDF $pdf, RentalDocument $document): void
    {
        $top = $pdf->GetY();
        $left = self::RIGHT_HALF - 8;

        $pdf->SetFont(self::FONT, '', 8);
        $pdf->SetTextColor(90, 90, 90);
        $pdf->MultiCell($left, 0, $document->party['label'].':', 0, 'L', false, 1, self::MARGIN, $top);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Ln(1);
        $pdf->SetFont(self::FONT, 'B', 11);
        $pdf->MultiCell($left, 0, $document->party['name'], 0, 'L', false, 1, self::MARGIN);
        $pdf->Ln(1);
        $pdf->SetFont(self::FONT, '', 10);
        foreach ($document->party['lines'] as $line) {
            $pdf->MultiCell($left, 0, $line, 0, 'L', false, 1, self::MARGIN);
        }
        $bottom = $pdf->GetY();

        $x = self::MARGIN + self::RIGHT_HALF;
        $width = $this->width($pdf) - self::RIGHT_HALF;
        // The name of the paper and its number stay on one line; a long name is set smaller rather than broken.
        $size = 13.0;
        $pdf->SetFont(self::FONT, 'B', $size);
        while ($size > 9 && $pdf->GetStringWidth($document->heading) > $width - 2) {
            $size -= 0.5;
            $pdf->SetFontSize($size);
        }
        $pdf->MultiCell($width, 0, $document->heading, 0, 'L', false, 1, $x, $top);
        $y = $pdf->GetY() + 3;
        foreach ($document->details as [$label, $value]) {
            $pdf->SetFont(self::FONT, '', 8);
            $pdf->SetTextColor(90, 90, 90);
            $pdf->MultiCell(26, 0, $label.':', 0, 'L', false, 0, $x, $y + 0.4);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont(self::FONT, '', 9);
            $pdf->MultiCell($width - 26, 0, $value, 0, 'L', false, 1, $x + 26, $y);
            $y = $pdf->GetY() + 0.6;
        }

        $pdf->SetXY(self::MARGIN, max($bottom, $y) + 10);
    }

    private function table(\TCPDF $pdf, RentalDocument $document): void
    {
        $this->tableHead($pdf, $document);

        $shaded = false;
        foreach ($document->rows as $row) {
            // A row to write in by hand gets the height a pen needs.
            $height = $document->grid ? 9.0 : 6.0;
            foreach ($row as $i => $text) {
                $height = max($height, $pdf->getStringHeight($document->columns[$i]['width'], $text) + 1.5);
            }
            if ($pdf->GetY() + $height > $this->limit($pdf)) {
                $pdf->AddPage();
                $this->tableHead($pdf, $document);
            }
            foreach ($row as $i => $text) {
                $column = $document->columns[$i];
                $pdf->MultiCell($column['width'], $height, $text, $document->grid ? 1 : 0, $column['align'], !$document->grid && $shaded, 0, null, null, true, 0, false, true, $height, 'M');
            }
            $pdf->Ln($height);
            $shaded = !$shaded;
        }
        if (!$document->grid) {
            $pdf->Line(self::MARGIN, $pdf->GetY(), self::MARGIN + $this->width($pdf), $pdf->GetY());
        }
        $pdf->Ln(4);
    }

    private function tableHead(\TCPDF $pdf, RentalDocument $document): void
    {
        $pdf->SetFont(self::FONT, 'B', 8);
        $pdf->SetFillColor(215, 215, 215);
        $height = 7.0;
        foreach ($document->columns as $column) {
            $height = max($height, $pdf->getStringHeight($column['width'], $column['label']) + 1.5);
        }
        foreach ($document->columns as $column) {
            $pdf->MultiCell($column['width'], $height, $column['label'], $document->grid ? 1 : 0, $column['align'], true, 0, null, null, true, 0, false, true, $height, 'M');
        }
        $pdf->Ln($height);
        $pdf->SetFont(self::FONT, '', $document->grid ? 9 : 8);
        $pdf->SetFillColor(242, 242, 242);
    }

    private function sums(\TCPDF $pdf, RentalDocument $document): void
    {
        if ($document->sums === []) {
            return;
        }
        $this->room($pdf, 7.0 * count($document->sums));
        $label = 45.0;
        $value = 32.0;
        foreach ($document->sums as $sum) {
            $pdf->SetFont(self::FONT, $sum['strong'] ? 'B' : '', $sum['strong'] ? 10 : 9);
            $pdf->SetX(self::MARGIN + $this->width($pdf) - $label - $value);
            $pdf->Cell($label, 7, $sum['label'], $sum['strong'] ? 'T' : 0, 0, 'L');
            $pdf->Cell($value, 7, $sum['value'], $sum['strong'] ? 'T' : 0, 1, 'R');
        }
        $pdf->Ln(4);
    }

    private function paragraphs(\TCPDF $pdf, RentalDocument $document): void
    {
        $pdf->SetFont(self::FONT, '', 9);
        foreach ($document->paragraphs as $paragraph) {
            $this->room($pdf, $pdf->getStringHeight($this->width($pdf), $paragraph));
            $pdf->MultiCell($this->width($pdf), 0, $paragraph, 0, 'L', false, 1, self::MARGIN);
            $pdf->Ln(2);
        }
        if ($document->preparedBy !== null) {
            $pdf->Ln(6);
            $this->room($pdf, 6);
            $pdf->MultiCell($this->width($pdf), 0, $document->preparedBy, 0, 'L', false, 1, self::MARGIN);
        }
    }

    /**
     * A line for the place and the date, and under it a line for each signature with the signer's name below.
     */
    private function signatures(\TCPDF $pdf, RentalDocument $document): void
    {
        if ($document->signatures === []) {
            return;
        }
        // Kept together: a signature alone at the top of a page signs for nothing.
        $this->room($pdf, 52);
        $pdf->SetFont(self::FONT, '', 9);

        if ($document->placeAndDate !== null) {
            $pdf->Ln(8);
            $y = $pdf->GetY();
            $pdf->Cell(0, 5, $document->placeAndDate.':', 0, 1, 'L');
            $start = self::MARGIN + $pdf->GetStringWidth($document->placeAndDate.':') + 4;
            $pdf->Line($start, $y + 4.6, $start + 70, $y + 4.6);
        }

        $pdf->Ln(10);
        $y = $pdf->GetY();
        $width = 78.0;
        $gap = ($this->width($pdf) - $width * count($document->signatures)) / max(1, count($document->signatures) - 1);
        foreach ($document->signatures as $i => $signature) {
            $x = self::MARGIN + $i * ($width + $gap);
            $pdf->SetFont(self::FONT, '', 9);
            $pdf->MultiCell($width, 0, $signature['label'].':', 0, 'L', false, 1, $x, $y);
            $pdf->Line($x, $y + 20, $x + $width, $y + 20);
            $pdf->SetFont(self::FONT, '', 8);
            $pdf->MultiCell($width, 0, $signature['name'], 0, 'L', false, 1, $x, $y + 21);
        }
    }

    /**
     * Starts a new page when less than that many millimetres are left on this one.
     */
    private function room(\TCPDF $pdf, float $needed): void
    {
        if ($pdf->GetY() + $needed > $this->limit($pdf)) {
            $pdf->AddPage();
        }
    }

    private function limit(\TCPDF $pdf): float
    {
        return $pdf->getPageHeight() - self::BOTTOM;
    }

    private function width(\TCPDF $pdf): float
    {
        return $pdf->getPageWidth() - 2 * self::MARGIN;
    }
}
