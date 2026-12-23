<?php

declare(strict_types=1);

namespace App\Entity\Report;

use App\Service\Report\FlatRateRules;

/**
 * The flat-rate part of the DDD-DDD return (Priloga 1 - VI). Properties are
 * named after the FURS schema elements (E10 is line 1, E810 is line 23) and
 * hold cents.
 */
final class FlatRateReturn
{
    /** An advance above this is paid monthly, otherwise quarterly (EUR 400). */
    private const MONTHLY_INSTALMENT_ABOVE = 40000;

    /** 1. Revenue under accounting rules */
    public readonly int $e10;
    /** 1.1 Of which income with tax withheld at source */
    public readonly int $e20;
    /** 4. Tax-recognised revenue */
    public readonly int $e130;
    /** 8. Tax-recognised (flat-rate) expenses */
    public readonly int $e500;
    /** 9. Difference between revenue and flat-rate expenses */
    public readonly int $e510;
    /** 13. Tax base */
    public readonly int $e630;
    /** 16. Base for income tax */
    public readonly int $e763;
    /** 20. Income tax */
    public readonly int $e780;
    /** 23. Tax liability */
    public readonly int $e810;
    /** 24. Withheld tax already paid */
    public readonly int $e820;
    /** 25. Advances charged during the year */
    public readonly int $e830;
    /** 26. Still to pay */
    public readonly int $e840;
    /** 27. Overpaid */
    public readonly int $e850;
    /** 28. Base for next year's advance */
    public readonly int $e860;
    /** 29. Next year's advance */
    public readonly int $e870;
    /** 30. Monthly instalment */
    public readonly int $e880;
    /** 31. Quarterly instalment */
    public readonly int $e890;

    public function __construct(
        public readonly FlatRateRules $rules,
        int $revenue,
        int $advancesCharged = 0,
        int $withheldIncome = 0,
        int $withheldTaxPaid = 0,
    ) {
        $this->e10 = $revenue;
        $this->e20 = $withheldIncome;
        $this->e130 = $revenue;
        $this->e500 = $rules->expensesOn(max(0, $this->e130));
        $this->e510 = $this->e130 - $this->e500;
        $this->e630 = $this->e510;
        $this->e763 = $this->e630;
        $this->e780 = $rules->taxOn(max(0, $this->e763));
        $this->e810 = $this->e780;
        $this->e820 = $withheldTaxPaid;
        $this->e830 = $advancesCharged;

        $difference = $this->e810 - $this->e820 - $this->e830;
        $this->e840 = max(0, $difference);
        $this->e850 = max(0, -$difference);

        $this->e860 = $this->e763;
        $this->e870 = $rules->taxOn(max(0, $this->e860));
        $monthly = $this->e870 > self::MONTHLY_INSTALMENT_ABOVE;
        $this->e880 = $monthly ? intdiv($this->e870 * 2 + 12, 24) : 0;
        $this->e890 = $monthly ? 0 : intdiv($this->e870 * 2 + 4, 8);
    }

    /**
     * Ledger amounts arrive as euros; everything here is worked out in cents.
     */
    public static function cents(float|int|string|null $euros): int
    {
        return (int) round(((float) $euros) * 100);
    }

    /**
     * A line as a plain decimal ("1234.50"), for display filters and the XML export.
     */
    public function amount(string $line): string
    {
        return self::decimal($this->{$line});
    }

    public static function decimal(int $cents): string
    {
        return sprintf('%s%d.%02d', $cents < 0 ? '-' : '', intdiv(abs($cents), 100), abs($cents) % 100);
    }
}
