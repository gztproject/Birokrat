<?php

namespace App\Service\Rental;

use App\Service\Equipment\SpreadsheetTable;

/**
 * Reads a rental price list kept in a spreadsheet: one row per item, the
 * columns named in the first row. A column that names the owner splits the
 * list into the organization's own equipment and what is hired from partners;
 * a name there holds for the rows below it until the next one.
 */
final class PriceListSpreadsheetReader
{
    /** Header texts each column is recognised by, lower-case. */
    private const COLUMNS = [
        'owner' => ['lastnik', 'dobavitelj', 'partner', 'owner', 'supplier'],
        'name' => ['oprema', 'naziv', 'artikel', 'equipment', 'item', 'name'],
        'replacementValue' => ['vrednost', 'value', 'replacement value'],
        'quantity' => ['kos', 'količina', 'kolicina', 'quantity', 'qty', 'pcs'],
        'unit' => ['enota', 'em', 'unit'],
        'priceFirstDay' => ['najemnina 1. dan', 'najemnina', '1. dan', 'prvi dan', 'cena', 'first day', 'price', 'rent'],
        'priceExtraDay' => ['dodatni dan', 'vsak dodatni dan', 'extra day', 'additional day'],
        'supplierPriceFirstDay' => ['cena partnerja 1. dan', 'cena partnerja', 'partner 1. dan', 'partner first day', 'partner price', 'cost'],
        'supplierPriceExtraDay' => ['cena partnerja dodatni dan', 'partner dodatni dan', 'partner extra day'],
    ];

    /**
     * @param string $extension of the file as its owner named it (ods, xlsx, xls)
     *
     * @return array{items: array<int, array{row: int, owner: ?string, name: string, unit: ?string, quantity: ?int, replacementValue: ?float, priceFirstDay: float, priceExtraDay: ?float, supplierPriceFirstDay: ?float, supplierPriceExtraDay: ?float}>, warnings: array<int, array{row: int, message: string, name?: string}>}
     *
     * @throws \InvalidArgumentException when the file cannot be read or lacks the name or the price column
     */
    public function read(string $path, string $extension): array
    {
        $table = SpreadsheetTable::load($path, $extension);

        $columns = [];
        foreach (self::COLUMNS as $field => $names) {
            $columns[$field] = $table->column($names);
        }
        if ($columns['name'] === null || $columns['priceFirstDay'] === null) {
            throw new \InvalidArgumentException('The spreadsheet needs an "Oprema" and a "Najemnina 1. dan" column.');
        }
        // The owner is often kept in an unnamed first column, left of the names.
        if ($columns['owner'] === null && $columns['name'] > 1 && $table->header(1) === '') {
            $columns['owner'] = 1;
        }

        $items = [];
        $warnings = [];
        $owner = null;
        foreach ($table->rows() as $rowNumber => $row) {
            $cell = static fn (string $field) => $columns[$field] === null ? null : ($row[$columns[$field]] ?? null);

            $ownerHere = SpreadsheetTable::text($cell('owner'));
            if ($ownerHere !== null) {
                $owner = $ownerHere;
            }

            $name = SpreadsheetTable::text($cell('name'));
            if ($name === null) {
                continue;
            }
            $first = SpreadsheetTable::number($cell('priceFirstDay'));
            if ($first === null) {
                $warnings[] = ['row' => $rowNumber, 'message' => 'rentalProduct.import.warning.no_price', 'name' => $name];
                continue;
            }

            $quantity = SpreadsheetTable::number($cell('quantity'));
            $value = SpreadsheetTable::number($cell('replacementValue'));
            $extra = SpreadsheetTable::number($cell('priceExtraDay'));
            $supplierFirst = SpreadsheetTable::number($cell('supplierPriceFirstDay'));
            $supplierExtra = SpreadsheetTable::number($cell('supplierPriceExtraDay'));
            $items[] = [
                'row' => $rowNumber,
                'owner' => $owner,
                'name' => $name,
                'unit' => SpreadsheetTable::text($cell('unit')),
                'quantity' => $quantity === null ? null : max(0, (int) $quantity),
                'replacementValue' => $value === null ? null : round($value, 2),
                'priceFirstDay' => round($first, 2),
                'priceExtraDay' => $extra === null ? null : round($extra, 2),
                'supplierPriceFirstDay' => $supplierFirst === null ? null : round($supplierFirst, 2),
                'supplierPriceExtraDay' => $supplierExtra === null ? null : round($supplierExtra, 2),
            ];
        }

        return ['items' => $items, 'warnings' => $warnings];
    }
}
