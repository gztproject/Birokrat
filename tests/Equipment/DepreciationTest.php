<?php

namespace App\Tests\Equipment;

use App\Entity\Equipment\Depreciation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DepreciationTest extends TestCase
{
    public function testEquipmentUpToTheLimitIsWrittenOffAtPurchase(): void
    {
        $this->assertNull(Depreciation::defaultRate(null));
        $this->assertNull(Depreciation::defaultRate(89.90));
        $this->assertNull(Depreciation::defaultRate(500.00));
        $this->assertSame(50.0, Depreciation::defaultRate(500.01));
    }

    public function testYearlyChargesAddUpToThePrice(): void
    {
        $this->assertSame([500.0, 500.0], Depreciation::yearlyCharges(1000, 50));
        // The last year takes what is left, cents included.
        $this->assertSame([500.0, 499.99], Depreciation::yearlyCharges(999.99, 50));
        $this->assertSame([333.3, 333.3, 333.3, 0.1], Depreciation::yearlyCharges(1000, 33.33));
        $this->assertSame([250.0, 250.0, 250.0, 250.0], Depreciation::yearlyCharges(1000, 25));

        foreach ([[1234.56, 50.0], [777.77, 33.33], [2599.0, 20.0], [501.0, 12.5]] as [$price, $rate]) {
            $this->assertEqualsWithDelta($price, array_sum(Depreciation::yearlyCharges($price, $rate)), 0.001);
        }
    }

    public function testWithoutARateTheWholePriceGoesInTheFirstYear(): void
    {
        $this->assertSame([300.0], Depreciation::yearlyCharges(300, null));
        $this->assertSame([300.0], Depreciation::yearlyCharges(300, 0));
        $this->assertSame([], Depreciation::yearlyCharges(null, 50));
        $this->assertSame([], Depreciation::yearlyCharges(0, 50));
    }

    public function testBookValueDropsOnEachAnniversary(): void
    {
        $bought = new \DateTime('2024-03-15');

        // Not bought yet: the full price.
        $this->assertSame(1000.0, Depreciation::bookValue(1000, 50, $bought, new \DateTime('2024-03-14')));
        // One charge down from the day of purchase.
        $this->assertSame(500.0, Depreciation::bookValue(1000, 50, $bought, new \DateTime('2024-03-15')));
        $this->assertSame(500.0, Depreciation::bookValue(1000, 50, $bought, new \DateTime('2025-03-14')));
        $this->assertSame(0.0, Depreciation::bookValue(1000, 50, $bought, new \DateTime('2025-03-15')));
        $this->assertSame(0.0, Depreciation::bookValue(1000, 50, $bought, new \DateTime('2031-01-01')));

        $this->assertSame(750.0, Depreciation::bookValue(1000, 25, $bought, new \DateTime('2024-12-31')));
        $this->assertSame(250.0, Depreciation::bookValue(1000, 25, $bought, new \DateTime('2026-03-15')));
    }

    public function testNothingIsLeftOfWhatIsWrittenOffAtPurchase(): void
    {
        $this->assertSame(0.0, Depreciation::bookValue(300, null, new \DateTime('2026-01-01'), new \DateTime('2026-01-01')));
        $this->assertSame(0.0, Depreciation::bookValue(null, 50, new \DateTime('2026-01-01'), new \DateTime('2026-01-01')));
        $this->assertSame(0.0, Depreciation::bookValue(1000, 50, null, new \DateTime('2026-01-01')));
    }

    /**
     * The register replaces a spreadsheet that works the value out as
     * IF(price > 500; MAX(price - (years + 1) * price * 0.5; 0); 0).
     */
    #[DataProvider('spreadsheetCases')]
    public function testDefaultRateGivesTheSpreadsheetValue(float $price, string $bought, string $asOf): void
    {
        $purchasedOn = new \DateTime($bought);
        $day = new \DateTime($asOf);
        $years = $purchasedOn->diff($day)->y;
        $expected = $price > 500 ? max($price - ($years + 1) * $price * 0.5, 0) : 0;

        $actual = Depreciation::bookValue($price, Depreciation::defaultRate($price), $purchasedOn, $day);

        $this->assertEqualsWithDelta($expected, $actual, 0.005);
    }

    public static function spreadsheetCases(): array
    {
        return [
            'new, above the limit' => [1899.00, '2026-06-01', '2026-12-31'],
            'one year old' => [1899.00, '2025-06-01', '2026-12-31'],
            'two years old' => [1899.00, '2024-06-01', '2026-12-31'],
            'odd cents' => [649.99, '2026-02-28', '2026-12-31'],
            'at the limit' => [500.00, '2026-06-01', '2026-12-31'],
            'small' => [35.20, '2020-06-01', '2026-12-31'],
        ];
    }

    public function testYearsInUseCountsFullYears(): void
    {
        $bought = new \DateTime('2020-02-29 14:30');

        $this->assertNull(Depreciation::yearsInUse($bought, new \DateTime('2020-02-28')));
        $this->assertSame(0, Depreciation::yearsInUse($bought, new \DateTime('2020-02-29 08:00')));
        $this->assertSame(0, Depreciation::yearsInUse($bought, new \DateTime('2021-02-28')));
        $this->assertSame(1, Depreciation::yearsInUse($bought, new \DateTime('2021-03-01')));
        $this->assertSame(6, Depreciation::yearsInUse($bought, new \DateTime('2026-12-31')));
    }
}
