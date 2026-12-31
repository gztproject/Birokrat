<?php

namespace App\Tests\Support;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * Writes a small spreadsheet for a test to read back.
 */
final class SpreadsheetFile
{
    /**
     * @param array<int, array<int, mixed>> $rows      the first row is the header; a \DateTimeInterface becomes a date cell,
     *                                                 a text starting with "=" a formula
     * @param string                        $extension xlsx, ods or xls
     *
     * @return string path of the file; the caller removes it
     */
    public static function write(array $rows, string $extension = 'xlsx'): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach (array_values($rows) as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $cell = $sheet->getCell([$c + 1, $r + 1]);
                if ($value instanceof \DateTimeInterface) {
                    $cell->setValue(Date::PHPToExcel($value));
                    $cell->getStyle()->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_DDMMYYYY);
                } else {
                    $cell->setValue($value);
                }
            }
        }

        // Named with its extension, as an uploaded file would be.
        $path = sys_get_temp_dir().'/birokrat-sheet-'.bin2hex(random_bytes(6)).'.'.strtolower($extension);
        IOFactory::createWriter($spreadsheet, ucfirst(strtolower($extension)))->save($path);
        $spreadsheet->disconnectWorksheets();

        return $path;
    }
}
