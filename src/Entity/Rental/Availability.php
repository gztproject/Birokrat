<?php

namespace App\Entity\Rental;

/**
 * How many units of each price-list item are out at the same time.
 */
final class Availability
{
    /**
     * The largest quantity of each item that is out on any one day of the period.
     *
     * Two rentals that follow each other do not add up: only what overlaps on
     * the same day does.
     *
     * @param iterable<array{product: string, quantity: float|int|string, from: \DateTimeInterface, to: \DateTimeInterface}> $holds
     *
     * @return array<string, float> keyed by price-list item id
     */
    public static function peak(iterable $holds, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $first = \DateTimeImmutable::createFromInterface($from)->setTime(0, 0);
        $last = \DateTimeImmutable::createFromInterface($to)->setTime(0, 0);

        $changes = [];
        foreach ($holds as $hold) {
            $start = max($first, \DateTimeImmutable::createFromInterface($hold['from'])->setTime(0, 0));
            $end = min($last, \DateTimeImmutable::createFromInterface($hold['to'])->setTime(0, 0));
            if ($end < $start) {
                continue;
            }
            $product = (string) $hold['product'];
            $quantity = (float) $hold['quantity'];
            $changes[$product][$start->format('Y-m-d')] = ($changes[$product][$start->format('Y-m-d')] ?? 0.0) + $quantity;
            $after = $end->modify('+1 day')->format('Y-m-d');
            $changes[$product][$after] = ($changes[$product][$after] ?? 0.0) - $quantity;
        }

        $peak = [];
        foreach ($changes as $product => $byDay) {
            ksort($byDay);
            $out = 0.0;
            $most = 0.0;
            foreach ($byDay as $change) {
                $out += $change;
                $most = max($most, $out);
            }
            $peak[$product] = round($most, 2);
        }

        return $peak;
    }
}
