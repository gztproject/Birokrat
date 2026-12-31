<?php

namespace App\Tests\Rental;

use App\Service\Rental\PriceListSpreadsheetReader;
use App\Tests\Support\SpreadsheetFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PriceListSpreadsheetReaderTest extends TestCase
{
    /** @var string[] */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    #[DataProvider('formats')]
    public function testOwnerInTheUnnamedFirstColumnHoldsForTheRowsBelow(string $extension): void
    {
        $path = $this->sheet([
            [null, 'Oprema', 'Vrednost', 'kos', '%', 'Najemnina 1. dan', 'Dodatni dan'],
            ['OWN', 'Speaker', 1899, 2, 0.05, 95, '=F2*0.2'],
            [null, 'Stand', 150, 4, null, null, null],
            [null, 'Mixer', '800,00 €', 1, 0.05, '40,00', null],
            [null, null, null, null, null, null, null],
            ['PARTNER', 'Truss 2m', 300, 10, null, 15, 3],
            [null, 'Prevoz 0,5€/km', null, null, null, null, null],
        ], $extension);

        $result = (new PriceListSpreadsheetReader())->read($path, $extension);

        $this->assertSame(['Speaker', 'Mixer', 'Truss 2m'], array_column($result['items'], 'name'));
        $this->assertSame(['OWN', 'OWN', 'PARTNER'], array_column($result['items'], 'owner'));
        [$speaker, $mixer, $truss] = $result['items'];
        $this->assertSame(2, $speaker['row']);
        $this->assertSame(2, $speaker['quantity']);
        $this->assertSame(1899.0, $speaker['replacementValue']);
        $this->assertSame(95.0, $speaker['priceFirstDay']);
        $this->assertSame(19.0, $speaker['priceExtraDay']);
        $this->assertNull($speaker['supplierPriceFirstDay']);
        $this->assertSame(800.0, $mixer['replacementValue']);
        $this->assertSame(40.0, $mixer['priceFirstDay']);
        $this->assertNull($mixer['priceExtraDay']);
        $this->assertSame(10, $truss['quantity']);
        $this->assertSame(3.0, $truss['priceExtraDay']);

        $this->assertSame([
            ['row' => 3, 'message' => 'rentalProduct.import.warning.no_price', 'name' => 'Stand'],
            ['row' => 7, 'message' => 'rentalProduct.import.warning.no_price', 'name' => 'Prevoz 0,5€/km'],
        ], $result['warnings']);
    }

    public static function formats(): array
    {
        return ['xlsx' => ['xlsx'], 'ods' => ['ods']];
    }

    public function testNamedOwnerAndPartnerPriceColumns(): void
    {
        $path = $this->sheet([
            ['Item', 'Supplier', 'Unit', 'First day', 'Extra day', 'Partner price', 'Partner extra day'],
            ['Truss 2m', 'Partner', 'm', 15, 3, 10, 2],
            ['Speaker', null, null, 95, 19, null, null],
        ]);

        $items = (new PriceListSpreadsheetReader())->read($path, 'xlsx')['items'];

        $this->assertSame('Partner', $items[0]['owner']);
        $this->assertSame('m', $items[0]['unit']);
        $this->assertSame(10.0, $items[0]['supplierPriceFirstDay']);
        $this->assertSame(2.0, $items[0]['supplierPriceExtraDay']);
        // An owner named once holds until another one is named.
        $this->assertSame('Partner', $items[1]['owner']);
        $this->assertNull($items[1]['unit']);
        $this->assertNull($items[1]['quantity']);
    }

    public function testWithoutAnOwnerColumnEverythingIsOwn(): void
    {
        $path = $this->sheet([['Oprema', 'Najemnina 1. dan'], ['Speaker', 95]]);

        $items = (new PriceListSpreadsheetReader())->read($path, 'xlsx')['items'];

        $this->assertNull($items[0]['owner']);
    }

    public function testASheetWithoutAPriceColumnIsRefused(): void
    {
        $path = $this->sheet([['Oprema', 'Vrednost'], ['Speaker', 1899]]);

        $this->expectException(\InvalidArgumentException::class);
        (new PriceListSpreadsheetReader())->read($path, 'xlsx');
    }

    private function sheet(array $rows, string $extension = 'xlsx'): string
    {
        return $this->files[] = SpreadsheetFile::write($rows, $extension);
    }
}
