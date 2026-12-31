<?php

namespace App\Tests\Rental;

use App\Entity\Rental\Availability;
use PHPUnit\Framework\TestCase;

class AvailabilityTest extends TestCase
{
    public function testRentalsThatFollowEachOtherDoNotAddUp(): void
    {
        $peak = Availability::peak([
            $this->hold('speaker', 2, '2026-05-01', '2026-05-03'),
            $this->hold('speaker', 2, '2026-05-04', '2026-05-05'),
        ], new \DateTime('2026-05-01'), new \DateTime('2026-05-05'));

        $this->assertSame(['speaker' => 2.0], $peak);
    }

    public function testRentalsThatShareADayAddUp(): void
    {
        $peak = Availability::peak([
            $this->hold('speaker', 2, '2026-05-01', '2026-05-03'),
            $this->hold('speaker', 1, '2026-05-03', '2026-05-05'),
            $this->hold('speaker', 4, '2026-05-06', '2026-05-06'),
        ], new \DateTime('2026-05-01'), new \DateTime('2026-05-05'));

        $this->assertSame(['speaker' => 3.0], $peak);
    }

    public function testOnlyTheDaysAskedAboutCount(): void
    {
        $holds = [
            $this->hold('speaker', 2, '2026-05-01', '2026-05-03'),
            $this->hold('speaker', 1, '2026-05-03', '2026-05-09'),
            $this->hold('mixer', 1, '2026-04-01', '2026-04-30'),
        ];

        $this->assertSame(['speaker' => 1.0], Availability::peak($holds, new \DateTime('2026-05-04'), new \DateTime('2026-05-05')));
        $this->assertSame([], Availability::peak($holds, new \DateTime('2026-06-01'), new \DateTime('2026-06-02')));
        $this->assertSame(['speaker' => 3.0], Availability::peak($holds, new \DateTime('2026-05-03'), new \DateTime('2026-05-03')));
    }

    public function testEachItemIsCountedOnItsOwn(): void
    {
        $peak = Availability::peak([
            $this->hold('speaker', 2, '2026-05-01', '2026-05-03'),
            $this->hold('mixer', 1, '2026-05-02', '2026-05-02'),
            $this->hold('mixer', '1.00', '2026-05-02 18:00', '2026-05-04'),
        ], new \DateTime('2026-05-01'), new \DateTime('2026-05-05'));

        $this->assertSame(['speaker' => 2.0, 'mixer' => 2.0], $peak);
    }

    private function hold(string $product, float|int|string $quantity, string $from, string $to): array
    {
        return ['product' => $product, 'quantity' => $quantity, 'from' => new \DateTime($from), 'to' => new \DateTime($to)];
    }
}
