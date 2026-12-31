<?php

namespace App\Tests\Rental;

use App\Entity\Rental\RentalPricing;
use PHPUnit\Framework\TestCase;

class RentalPricingTest extends TestCase
{
    public function testDaysCountBothTheFirstAndTheLastDay(): void
    {
        $this->assertSame(1, RentalPricing::days(new \DateTime('2026-05-08'), new \DateTime('2026-05-08')));
        $this->assertSame(3, RentalPricing::days(new \DateTime('2026-05-08'), new \DateTime('2026-05-10')));
        $this->assertSame(32, RentalPricing::days(new \DateTime('2026-12-31'), new \DateTime('2027-01-31')));
        // The time of day does not matter, and neither does a clock change in between.
        $this->assertSame(2, RentalPricing::days(new \DateTime('2026-05-08 23:00'), new \DateTime('2026-05-09 01:00')));
        $this->assertSame(3, RentalPricing::days(new \DateTime('2026-03-28', new \DateTimeZone('Europe/Ljubljana')), new \DateTime('2026-03-30', new \DateTimeZone('Europe/Ljubljana'))));
        // A period that ends before it starts is still one day.
        $this->assertSame(1, RentalPricing::days(new \DateTime('2026-05-10'), new \DateTime('2026-05-08')));
    }

    public function testAFurtherDayCostsAFifthOfTheFirst(): void
    {
        $this->assertSame(16.0, RentalPricing::defaultExtraDay(80));
        $this->assertSame(2.5, RentalPricing::defaultExtraDay(12.5));
        $this->assertSame(0.67, RentalPricing::defaultExtraDay(3.33));
    }

    public function testUnitPriceOfARentalOfSeveralDays(): void
    {
        $this->assertSame(80.0, RentalPricing::unitPrice(true, 80, 16, 1));
        $this->assertSame(96.0, RentalPricing::unitPrice(true, 80, 16, 2));
        $this->assertSame(112.0, RentalPricing::unitPrice(true, 80, 16, 3));
        // Without a price for further days only the first one is charged.
        $this->assertSame(80.0, RentalPricing::unitPrice(true, 80, null, 3));
    }

    public function testWhatIsChargedOnceIgnoresTheDays(): void
    {
        $this->assertSame(0.5, RentalPricing::unitPrice(false, 0.5, null, 1));
        $this->assertSame(0.5, RentalPricing::unitPrice(false, 0.5, 0.1, 9));
    }

    public function testLineTotal(): void
    {
        $this->assertSame(224.0, RentalPricing::lineTotal(2, 112));
        $this->assertSame(201.6, RentalPricing::lineTotal(2, 112, 10));
        $this->assertSame(60.0, RentalPricing::lineTotal(120, 0.5));
        $this->assertSame(0.0, RentalPricing::lineTotal(3, 112, 100));
    }
}
