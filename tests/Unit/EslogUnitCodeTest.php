<?php

namespace App\Tests\Unit;

use App\Service\Invoice\EslogUnitCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An e-invoice names the unit of a line with a code from UN/ECE Recommendation 20.
 */
class EslogUnitCodeTest extends TestCase
{
    #[DataProvider('units')]
    public function testUnitAsTypedBecomesItsStandardCode(?string $typed, string $code): void
    {
        self::assertSame($code, EslogUnitCode::for($typed));
    }

    /**
     * @return iterable<string, array{0: ?string, 1: string}>
     */
    public static function units(): iterable
    {
        yield 'the default unit' => ['x', 'C62'];
        yield 'no unit' => [null, 'C62'];
        yield 'blank' => ['  ', 'C62'];
        yield 'hour' => ['h', 'HUR'];
        yield 'hour, written out' => ['ura', 'HUR'];
        yield 'month' => ['mes', 'MON'];
        yield 'month with a full stop' => ['mes.', 'MON'];
        yield 'piece' => ['kos', 'H87'];
        yield 'capitals' => ['KOS', 'H87'];
        yield 'kilometre' => ['km', 'KMT'];
        yield 'day' => ['dan', 'DAY'];
        yield 'square metre' => ['m²', 'MTK'];
        yield 'lump sum' => ['pavš', 'LS'];
        yield 'a code typed as it is' => ['HUR', 'HUR'];
        yield 'a code in small letters' => ['kwh', 'KWH'];
        yield 'a unit the list does not know' => ['palet', 'C62'];
    }
}
