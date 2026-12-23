<?php

declare(strict_types=1);

namespace App\Service\Report;

use App\Entity\Organization\Organization;

/**
 * Whether a report selection can be worked out on flat-rate expenses, and with which rules.
 */
final class FlatRateStatus
{
    /** None of the selected organizations is on flat-rate expenses. */
    public const ACTUAL = 'actual';
    /** The period is open-ended or spans calendar years. */
    public const PERIOD = 'period';
    /** The selection mixes taxpayers, regimes or insurance statuses. */
    public const MIXED = 'mixed';
    /** No rules are configured for the tax year. */
    public const NO_RULES = 'no_rules';
    public const OK = 'ok';

    private function __construct(
        public readonly string $state,
        public readonly ?int $year = null,
        public readonly ?FlatRateRules $rules = null,
        public readonly ?Organization $taxpayer = null,
        public readonly bool $insuredFromActivity = true,
        public readonly ?\DateTimeImmutable $from = null,
        public readonly ?\DateTimeImmutable $to = null,
    ) {
    }

    public static function unavailable(string $state, ?int $year = null): self
    {
        return new self($state, $year);
    }

    public static function ok(FlatRateRules $rules, Organization $taxpayer, bool $insured, \DateTimeImmutable $from, \DateTimeImmutable $to): self
    {
        return new self(self::OK, $rules->year, $rules, $taxpayer, $insured, $from, $to);
    }

    public function isOk(): bool
    {
        return $this->state === self::OK;
    }

    /**
     * A regular annual return covers a period that ends with the calendar year.
     */
    public function isExportable(): bool
    {
        return $this->isOk() && $this->to?->format('m-d') === '12-31';
    }
}
