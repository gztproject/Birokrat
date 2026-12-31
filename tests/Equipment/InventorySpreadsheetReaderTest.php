<?php

namespace App\Tests\Equipment;

use App\Service\Equipment\InventorySpreadsheetReader;
use App\Tests\Support\SpreadsheetFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InventorySpreadsheetReaderTest extends TestCase
{
    private const HEADER = ['Številka', 'Proizvajalec', 'Model', 'S/N', 'Kategorija', 'Datum nabave', 'Nabavna cena', 'Starost', 'Amortizacija', 'Komentar', 'Odpis'];

    /** @var string[] */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    #[DataProvider('formats')]
    public function testReadsARegisterKeptInASpreadsheet(string $extension): void
    {
        $path = $this->sheet([
            self::HEADER,
            [null, 'Shure', 'SM58', '/', 'Mikrofoni', new \DateTime('2017-04-06'), 105.5, 9, 0, 'rabljen', null],
            [null, 'Cordial', 'XLR 10M 12kos', '-', 'Kabli', '6. 4. 2017', '=1200/3', 9, 0, null, null],
            ['A-7', 'Bose', 'L1 Pro', 123456, 'Zvočniki', '2024-03-15', '1.899,00 €', 2, 0, null, new \DateTime('2025-01-10')],
            [null, 'Zoom', null, null, 'Snemalnik', null, 99, null, null, null, null],
            [null, null, null, null, null, null, null, null, null, null, null],
            [null, 'RCF', 'ART 712', 'SN1', 'Zvočniki', 'kmalu', null, null, null, null, 'da'],
            // The row of totals under the table has neither a maker nor a model.
            [null, null, null, null, null, null, 2503.5, null, null, null, null],
        ], $extension);

        $result = (new InventorySpreadsheetReader())->read($path, $extension);

        $this->assertCount(4, $result['items']);
        [$microphone, $cables, $speaker, $second] = $result['items'];

        $this->assertNull($microphone->inventoryNumber);
        $this->assertSame('Shure', $microphone->manufacturer);
        $this->assertSame('SM58', $microphone->model);
        $this->assertNull($microphone->serialNumber, 'A slash stands for "no serial number".');
        $this->assertSame('Mikrofoni', $microphone->category);
        $this->assertSame('2017-04-06', $microphone->purchaseDate->format('Y-m-d'));
        $this->assertSame(105.5, $microphone->purchasePrice);
        $this->assertSame(1, $microphone->quantity);
        $this->assertSame('rabljen', $microphone->note);
        $this->assertNull($microphone->writtenOffOn);

        $this->assertSame('XLR 10M', $cables->model, 'The count of a lot is taken out of the name.');
        $this->assertSame(12, $cables->quantity);
        $this->assertNull($cables->serialNumber);
        $this->assertSame('2017-04-06', $cables->purchaseDate->format('Y-m-d'));
        $this->assertSame(400.0, $cables->purchasePrice, 'A formula gives its value.');

        $this->assertSame('A-7', $speaker->inventoryNumber);
        $this->assertSame('123456', $speaker->serialNumber);
        $this->assertSame('2024-03-15', $speaker->purchaseDate->format('Y-m-d'));
        $this->assertSame(1899.0, $speaker->purchasePrice);
        $this->assertSame('2025-01-10', $speaker->writtenOffOn->format('Y-m-d'));

        $this->assertSame('ART 712', $second->model);
        $this->assertNull($second->purchaseDate);
        $this->assertNull($second->purchasePrice);
        $this->assertNull($second->writtenOffOn);

        $this->assertSame([
            ['row' => 5, 'message' => 'equipment.import.warning.no_model'],
            ['row' => 7, 'message' => 'equipment.import.warning.bad_date'],
            ['row' => 7, 'message' => 'equipment.import.warning.bad_write_off'],
        ], $result['warnings']);
    }

    public static function formats(): array
    {
        return ['xlsx' => ['xlsx'], 'ods' => ['ods']];
    }

    public function testAQuantityColumnWinsOverTheCountInTheName(): void
    {
        $path = $this->sheet([
            ['Name', 'Qty', 'Price', 'Purchased'],
            ['XLR 5M 4kos', 8, 40, '2026-01-31'],
            ['Stand', null, '35,20', '31/1/2026'],
        ]);

        $items = (new InventorySpreadsheetReader())->read($path, 'xlsx')['items'];

        $this->assertSame('XLR 5M 4kos', $items[0]->model);
        $this->assertSame(8, $items[0]->quantity);
        $this->assertSame(1, $items[1]->quantity);
        $this->assertSame(35.2, $items[1]->purchasePrice);
        $this->assertSame('2026-01-31', $items[1]->purchaseDate->format('Y-m-d'));
    }

    public function testASheetWithoutAModelColumnIsRefused(): void
    {
        $path = $this->sheet([['Proizvajalec', 'Cena'], ['Shure', 100]]);

        $this->expectException(\InvalidArgumentException::class);
        (new InventorySpreadsheetReader())->read($path, 'xlsx');
    }

    public function testWhatIsNotASpreadsheetIsRefused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'birokrat-sheet-');
        $this->files[] = $path;
        file_put_contents($path, "Model;Cena\nSM58;100\n");

        foreach (['xlsx', 'ods', 'csv', 'php'] as $extension) {
            try {
                (new InventorySpreadsheetReader())->read($path, $extension);
                $this->fail("A text file was read as .$extension.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    private function sheet(array $rows, string $extension = 'xlsx'): string
    {
        return $this->files[] = SpreadsheetFile::write($rows, $extension);
    }
}
