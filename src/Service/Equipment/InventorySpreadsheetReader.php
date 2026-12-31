<?php

namespace App\Service\Equipment;

use App\Entity\Equipment\CreateEquipmentItemCommand;

/**
 * Reads an equipment register kept in a spreadsheet: one row per item, the
 * columns named in the first row.
 */
final class InventorySpreadsheetReader
{
    /** Header texts each column is recognised by, lower-case. */
    private const COLUMNS = [
        'inventoryNumber' => ['številka', 'stevilka', 'št.', 'inv. št.', 'inventarna številka', 'number', 'inventory number', 'no.'],
        'manufacturer' => ['proizvajalec', 'znamka', 'manufacturer', 'brand', 'make'],
        'model' => ['model', 'naziv', 'oprema', 'name', 'item'],
        'serialNumber' => ['s/n', 'sn', 'serijska številka', 'serijska', 'serial number', 'serial'],
        'category' => ['kategorija', 'category'],
        'quantity' => ['kos', 'količina', 'kolicina', 'quantity', 'qty', 'pcs'],
        'purchaseDate' => ['datum nabave', 'nabava', 'purchase date', 'purchased', 'date'],
        'purchasePrice' => ['nabavna cena', 'cena', 'purchase price', 'price'],
        'note' => ['komentar', 'opomba', 'opombe', 'comment', 'note', 'notes'],
        'writtenOffOn' => ['odpis', 'odpisano', 'written off', 'write-off'],
    ];

    /**
     * @param string $extension of the file as its owner named it (ods, xlsx, xls)
     *
     * @return array{items: CreateEquipmentItemCommand[], warnings: array<int, array{row: int, message: string}>}
     *         The commands have no organization yet. A warning names the sheet row it is about.
     *
     * @throws \InvalidArgumentException when the file cannot be read or has no column for the model
     */
    public function read(string $path, string $extension): array
    {
        $table = SpreadsheetTable::load($path, $extension);

        $columns = [];
        foreach (self::COLUMNS as $field => $names) {
            $columns[$field] = $table->column($names);
        }
        if ($columns['model'] === null) {
            throw new \InvalidArgumentException('The spreadsheet has no "Model" column.');
        }

        $items = [];
        $warnings = [];
        foreach ($table->rows() as $rowNumber => $row) {
            $cell = static fn (string $field) => $columns[$field] === null ? null : ($row[$columns[$field]] ?? null);

            $model = SpreadsheetTable::text($cell('model'));
            $manufacturer = SpreadsheetTable::text($cell('manufacturer'));
            if ($model === null && $manufacturer === null) {
                // An empty row, or the row of totals under the header.
                continue;
            }
            if ($model === null) {
                $warnings[] = ['row' => $rowNumber, 'message' => 'equipment.import.warning.no_model'];
                continue;
            }

            $c = new CreateEquipmentItemCommand();
            $c->inventoryNumber = SpreadsheetTable::text($cell('inventoryNumber'));
            $c->manufacturer = $manufacturer;
            $c->serialNumber = self::serialNumber(SpreadsheetTable::text($cell('serialNumber')));
            $c->category = SpreadsheetTable::text($cell('category'));
            $c->note = SpreadsheetTable::text($cell('note'));

            // A lot counted in the name ("XLR 10M 12kos") unless the sheet has a column for it.
            $quantity = SpreadsheetTable::number($cell('quantity'));
            if ($quantity === null && preg_match('/^(.*\S)\s+(\d+)\s*kos\.?$/iu', $model, $m)) {
                $model = $m[1];
                $quantity = (float) $m[2];
            }
            $c->model = $model;
            $c->quantity = max(1, (int) ($quantity ?? 1));

            $c->purchaseDate = SpreadsheetTable::date($cell('purchaseDate'));
            if ($c->purchaseDate === null && SpreadsheetTable::text($cell('purchaseDate')) !== null) {
                $warnings[] = ['row' => $rowNumber, 'message' => 'equipment.import.warning.bad_date'];
            }
            $price = SpreadsheetTable::number($cell('purchasePrice'));
            $c->purchasePrice = $price === null ? null : round($price, 2);
            $c->writtenOffOn = SpreadsheetTable::date($cell('writtenOffOn'));
            if ($c->writtenOffOn === null && SpreadsheetTable::text($cell('writtenOffOn')) !== null) {
                $warnings[] = ['row' => $rowNumber, 'message' => 'equipment.import.warning.bad_write_off'];
            }

            $items[] = $c;
        }

        return ['items' => $items, 'warnings' => $warnings];
    }

    /**
     * A slash or a dash in the column says the item has no serial number.
     */
    private static function serialNumber(?string $text): ?string
    {
        return $text === null || in_array($text, ['/', '-', '–', '—'], true) ? null : $text;
    }
}
