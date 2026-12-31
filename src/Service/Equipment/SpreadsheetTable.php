<?php

namespace App\Service\Equipment;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The first sheet of a spreadsheet read as a table: the first row names the
 * columns, each further row is a record. Formulas give the value the
 * spreadsheet program last worked out for them.
 */
final class SpreadsheetTable
{
    public const EXTENSIONS = ['ods' => 'Ods', 'xlsx' => 'Xlsx', 'xls' => 'Xls'];

    /** Rows of a sheet that is longer than this are not read. */
    private const MAX_ROWS = 5000;

    private const MAX_COLUMNS = 40;

    /**
     * @param array<int, string>              $header column number => header text, trimmed and lower-cased
     * @param array<int, array<int, mixed>>   $rows   sheet row number => column number => value
     */
    private function __construct(private readonly array $header, private readonly array $rows)
    {
    }

    /**
     * @param string $extension of the file as it was named by its owner; the path itself may have none
     *
     * @throws \InvalidArgumentException when the file is not a spreadsheet that can be read
     */
    public static function load(string $path, string $extension): self
    {
        $type = self::EXTENSIONS[strtolower($extension)] ?? null;
        if ($type === null) {
            throw new \InvalidArgumentException('Unsupported spreadsheet type.');
        }

        try {
            $reader = IOFactory::createReader($type);
            $reader->setReadDataOnly(true);
            $sheet = $reader->load($path)->getSheet(0);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('The spreadsheet could not be read.', 0, $e);
        }

        $lastRow = min($sheet->getHighestDataRow(), self::MAX_ROWS);
        $lastColumn = min(Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), self::MAX_COLUMNS);

        $header = [];
        for ($column = 1; $column <= $lastColumn; ++$column) {
            $header[$column] = mb_strtolower(trim((string) self::value($sheet, $column, 1)));
        }

        $rows = [];
        for ($row = 2; $row <= $lastRow; ++$row) {
            $values = [];
            for ($column = 1; $column <= $lastColumn; ++$column) {
                $values[$column] = self::value($sheet, $column, $row);
            }
            $rows[$row] = $values;
        }

        return new self($header, $rows);
    }

    /**
     * The number of the first column whose header is one of the names, or null.
     *
     * @param string[] $names lower-case
     */
    public function column(array $names): ?int
    {
        foreach ($this->header as $column => $text) {
            if ($text !== '' && in_array($text, $names, true)) {
                return $column;
            }
        }

        return null;
    }

    public function header(int $column): ?string
    {
        return $this->header[$column] ?? null;
    }

    /**
     * @return array<int, array<int, mixed>> sheet row number => column number => value
     */
    public function rows(): array
    {
        return $this->rows;
    }

    public static function text(mixed $value): ?string
    {
        if ($value === null || is_bool($value)) {
            return null;
        }
        // A whole number read from a cell comes as a float: 42.0 is the text "42".
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            $value = (int) $value;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    public static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $text = self::text($value);
        if ($text === null) {
            return null;
        }
        // "1.234,50 €", "€ 22,657.32", "35,20": the last separator is the decimal one.
        $text = preg_replace('/[^\d,.\-]/u', '', $text);
        if ($text === '' || $text === '-') {
            return null;
        }
        $comma = strrpos($text, ',');
        $dot = strrpos($text, '.');
        if ($comma !== false && $dot !== false) {
            $text = $comma > $dot
                ? str_replace(',', '.', str_replace('.', '', $text))
                : str_replace(',', '', $text);
        } elseif ($comma !== false) {
            $text = str_replace(',', '.', $text);
        }

        return is_numeric($text) ? (float) $text : null;
    }

    /**
     * A date cell, or a date written as text the Slovenian (6. 4. 2017) or the ISO way.
     */
    public static function date(mixed $value): ?\DateTime
    {
        if (is_int($value) || is_float($value)) {
            // Day numbers of a spreadsheet; anything outside 1950–2100 is not a date.
            if ($value < 18264 || $value > 73415) {
                return null;
            }

            return new \DateTime(Date::excelToDateTimeObject($value)->format('Y-m-d'));
        }
        $text = self::text($value);
        if ($text === null) {
            return null;
        }
        if (preg_match('/^(\d{1,2})\s*[.\/]\s*(\d{1,2})\s*[.\/]\s*(\d{4})\.?$/', $text, $m)) {
            [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $text, $m)) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }
        if (!checkdate($month, $day, $year)) {
            return null;
        }

        return new \DateTime(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    private static function value(Worksheet $sheet, int $column, int $row): mixed
    {
        // Asking for a cell that is not there would create it.
        if (!$sheet->cellExists([$column, $row])) {
            return null;
        }
        $cell = $sheet->getCell([$column, $row]);
        if (!$cell->isFormula()) {
            return $cell->getValue();
        }
        $stored = $cell->getOldCalculatedValue();
        if ($stored !== null) {
            return $stored;
        }
        try {
            return $cell->getCalculatedValue();
        } catch (\Throwable) {
            return null;
        }
    }
}
