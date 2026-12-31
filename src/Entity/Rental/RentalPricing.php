<?php

namespace App\Entity\Rental;

/**
 * Prices of a rental: the first day costs the full daily price, every further
 * day a smaller one. Things charged once (transport per kilometre, work) have
 * a single price whatever the length of the rental.
 */
final class RentalPricing
{
    /** A further day costs this share of the first one unless the price list says otherwise. */
    public const EXTRA_DAY_FACTOR = 0.2;

    /**
     * Days of a rental, both the first and the last day counted.
     */
    public static function days(\DateTimeInterface $from, \DateTimeInterface $to): int
    {
        $first = \DateTimeImmutable::createFromInterface($from)->setTime(0, 0);
        $last = \DateTimeImmutable::createFromInterface($to)->setTime(0, 0);
        if ($last < $first) {
            return 1;
        }

        return $first->diff($last)->days + 1;
    }

    public static function defaultExtraDay(float $firstDay): float
    {
        return round($firstDay * self::EXTRA_DAY_FACTOR, 2);
    }

    /**
     * Price of one unit for the whole rental.
     */
    public static function unitPrice(bool $perDay, float $firstDay, ?float $extraDay, int $days): float
    {
        if (!$perDay) {
            return round($firstDay, 2);
        }

        return round($firstDay + max(0, $days - 1) * (float) $extraDay, 2);
    }

    /**
     * @param float $discount percent taken off the line
     */
    public static function lineTotal(float $quantity, float $unitPrice, float $discount = 0.0): float
    {
        return round($quantity * $unitPrice * (1 - $discount / 100), 2);
    }
}
