<?php

namespace App\Entity\Equipment;

/**
 * How the value of a piece of equipment is written off.
 *
 * Nothing here is posted to the ledger: the register only shows the values, and
 * the write-offs are still booked by hand. The yearly charges are worked out in
 * one place so that a later booking run can post exactly what the register shows.
 */
final class Depreciation
{
    /** Equipment bought for this much or less is written off in full when it is bought. */
    public const SMALL_ASSET_LIMIT = 500.0;

    /** Yearly write-off, in percent of the purchase price, of equipment above the limit. */
    public const DEFAULT_RATE = 50.0;

    /**
     * The rate an item gets when none is entered for it: null (written off at once)
     * up to the limit, the default rate above it.
     */
    public static function defaultRate(?float $purchasePrice): ?float
    {
        return $purchasePrice !== null && $purchasePrice > self::SMALL_ASSET_LIMIT ? self::DEFAULT_RATE : null;
    }

    /**
     * The amount written off in each year of use. Index 0 is the year that starts
     * on the day of purchase; the last year takes what is left.
     *
     * Without a rate the whole price is written off in year 0.
     *
     * @return float[]
     */
    public static function yearlyCharges(?float $purchasePrice, ?float $rate): array
    {
        $price = round((float) $purchasePrice, 2);
        if ($price <= 0) {
            return [];
        }
        if ($rate === null || $rate <= 0) {
            return [$price];
        }

        $charge = round($price * min($rate, 100.0) / 100, 2);
        $charges = [];
        $left = $price;
        while ($left > 0.004) {
            $step = min($charge, $left);
            $charges[] = round($step, 2);
            $left = round($left - $step, 2);
        }

        return $charges;
    }

    /**
     * What is left of the purchase price on a day. The charge of a year counts
     * from the first day of that year, so an item is already one charge down on
     * the day it is bought.
     */
    public static function bookValue(?float $purchasePrice, ?float $rate, ?\DateTimeInterface $purchasedOn, \DateTimeInterface $asOf): float
    {
        $price = round((float) $purchasePrice, 2);
        if ($price <= 0 || $rate === null || $rate <= 0 || $purchasedOn === null) {
            return 0.0;
        }

        $years = self::yearsInUse($purchasedOn, $asOf);
        if ($years === null) {
            return $price;
        }

        $writtenOff = array_sum(array_slice(self::yearlyCharges($price, $rate), 0, $years + 1));

        return max(0.0, round($price - $writtenOff, 2));
    }

    /**
     * Full years between the purchase and the day asked about; null before the purchase.
     */
    public static function yearsInUse(\DateTimeInterface $purchasedOn, \DateTimeInterface $asOf): ?int
    {
        $from = \DateTimeImmutable::createFromInterface($purchasedOn)->setTime(0, 0);
        $to = \DateTimeImmutable::createFromInterface($asOf)->setTime(0, 0);
        if ($to < $from) {
            return null;
        }

        return $from->diff($to)->y;
    }
}
