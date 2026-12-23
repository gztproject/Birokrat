<?php

declare(strict_types=1);

namespace App\Service\Report;

use App\Entity\Organization\Organization;

/**
 * Decides whether the organizations picked in a report filter form one
 * flat-rate taxpayer for the chosen period.
 */
final class FlatRateRegime
{
    public function __construct(private readonly FlatRateRulebook $rulebook)
    {
    }

    /**
     * @param Organization[] $organizations
     */
    public function resolve(array $organizations, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to): FlatRateStatus
    {
        $everFlatRate = array_filter(
            $organizations,
            static fn (Organization $o): bool => $o->getOrganizationSettings()?->getFlatRateFromYear() !== null,
        );
        if ($everFlatRate === []) {
            return FlatRateStatus::unavailable(FlatRateStatus::ACTUAL);
        }

        if ($from === null || $to === null || $from > $to || $from->format('Y') !== $to->format('Y')) {
            return FlatRateStatus::unavailable(FlatRateStatus::PERIOD);
        }
        $year = (int) $from->format('Y');

        $inRegime = array_filter(
            $organizations,
            static fn (Organization $o): bool => (bool) $o->getOrganizationSettings()?->isFlatRateIn($year),
        );
        if ($inRegime === []) {
            return FlatRateStatus::unavailable(FlatRateStatus::ACTUAL, $year);
        }

        $taxNumbers = [];
        $insurance = [];
        foreach ($organizations as $organization) {
            $taxNumbers[(string) $organization->getTaxNumber()] = true;
            $insurance[(int) (bool) $organization->getOrganizationSettings()?->getInsuredFromActivity()] = true;
        }
        if (count($inRegime) !== count($organizations) || count($taxNumbers) !== 1 || count($insurance) !== 1) {
            return FlatRateStatus::unavailable(FlatRateStatus::MIXED, $year);
        }

        $insured = (bool) array_key_first($insurance);
        $rules = $this->rulebook->for($year, $insured);
        if ($rules === null) {
            return FlatRateStatus::unavailable(FlatRateStatus::NO_RULES, $year);
        }

        return FlatRateStatus::ok($rules, array_values($organizations)[0], $insured, $from, $to);
    }
}
