<?php

declare(strict_types=1);

namespace App\Service\Report;

/**
 * The flat-rate ("normiranec") rules of one tax year for one insurance status.
 * Amounts are in cents.
 */
final class FlatRateRules
{
    /**
     * @param list<array{upTo: ?int, percent: int}> $expenseBands revenue bands, ascending; revenue above the last earns no expenses
     * @param list<array{upTo: ?int, percent: int}> $taxBands     tax-base bands, ascending; the last may be open-ended
     */
    private function __construct(
        public readonly int $year,
        public readonly array $expenseBands,
        public readonly array $taxBands,
    ) {
    }

    /**
     * @param array{expense_bands: list<array{up_to: int|float|null, percent: int}>, tax_bands: list<array{up_to: int|float|null, percent: int}>} $config amounts in euros
     */
    public static function fromConfig(int $year, array $config): self
    {
        return new self($year, self::bands($config['expense_bands'], false), self::bands($config['tax_bands'], true));
    }

    /**
     * Flat-rate expenses recognised on the given tax-recognised revenue.
     */
    public function expensesOn(int $revenue): int
    {
        return self::apply($this->expenseBands, $revenue);
    }

    public function taxOn(int $base): int
    {
        return self::apply($this->taxBands, $base);
    }

    /**
     * The headline share of revenue recognised as expenses (first band), in percent.
     */
    public function nominalExpensePercent(): int
    {
        return $this->expenseBands[0]['percent'];
    }

    /**
     * @param list<array{upTo: ?int, percent: int}> $bands
     */
    private static function apply(array $bands, int $amount): int
    {
        $total = 0;
        $from = 0;
        foreach ($bands as $band) {
            if ($amount <= $from) {
                break;
            }
            $to = $band['upTo'] === null ? $amount : min($amount, $band['upTo']);
            $total += intdiv(($to - $from) * $band['percent'] + 50, 100);
            if ($band['upTo'] === null) {
                break;
            }
            $from = $band['upTo'];
        }

        return $total;
    }

    /**
     * @param list<array{up_to: int|float|null, percent: int}> $config
     *
     * @return list<array{upTo: ?int, percent: int}>
     */
    private static function bands(array $config, bool $openEndAllowed): array
    {
        if ($config === []) {
            throw new \InvalidArgumentException('A flat-rate rule needs at least one band.');
        }

        $bands = [];
        $previous = 0;
        $last = array_key_last($config);
        foreach ($config as $index => $band) {
            $percent = $band['percent'] ?? null;
            if (!is_int($percent) || $percent < 0 || $percent > 100) {
                throw new \InvalidArgumentException('A flat-rate band needs a whole percent between 0 and 100.');
            }
            $upTo = $band['up_to'] ?? null;
            if ($upTo === null) {
                if (!$openEndAllowed || $index !== $last) {
                    throw new \InvalidArgumentException('Only the last tax band may be open-ended.');
                }
                $bands[] = ['upTo' => null, 'percent' => $percent];
                continue;
            }
            $cents = (int) round(((float) $upTo) * 100);
            if ($cents <= $previous) {
                throw new \InvalidArgumentException('Flat-rate bands must rise.');
            }
            $bands[] = ['upTo' => $cents, 'percent' => $percent];
            $previous = $cents;
        }

        return $bands;
    }
}
