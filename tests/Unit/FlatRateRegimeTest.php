<?php

namespace App\Tests\Unit;

use App\Entity\Organization\Organization;
use App\Entity\Settings\OrganizationSettings;
use App\Service\Report\FlatRateRegime;
use App\Service\Report\FlatRateRulebook;
use App\Service\Report\FlatRateStatus;
use PHPUnit\Framework\TestCase;

/**
 * A flat-rate return is only worked out for one taxpayer and one tax year;
 * anything else must fall back to the actual-expense return and say why.
 */
class FlatRateRegimeTest extends TestCase
{
    private const RULES = [
        2026 => [
            'insured' => [
                'expense_bands' => [['up_to' => 60000, 'percent' => 80]],
                'tax_bands' => [['up_to' => null, 'percent' => 20]],
            ],
        ],
    ];

    public function testOneFlatRateTaxpayerInAConfiguredYearIsWorkedOut(): void
    {
        $status = $this->resolve([$this->organization(11111111, 2026)], '2026-01-01', '2026-12-31');

        self::assertSame(FlatRateStatus::OK, $status->state);
        self::assertSame(2026, $status->year);
        self::assertTrue($status->isExportable());
    }

    public function testTwoOrganizationsOfTheSameTaxpayerCountAsOne(): void
    {
        $status = $this->resolve(
            [$this->organization(11111111, 2026), $this->organization(11111111, 2025)],
            '2026-01-01',
            '2026-12-31',
        );

        self::assertSame(FlatRateStatus::OK, $status->state);
    }

    public function testAPeriodNotEndingWithTheYearIsShownButNotExportable(): void
    {
        $status = $this->resolve([$this->organization(11111111, 2026)], '2026-01-01', '2026-06-30');

        self::assertTrue($status->isOk());
        self::assertFalse($status->isExportable());
    }

    public function testOrganizationsOnActualExpensesKeepTheActualReturn(): void
    {
        $status = $this->resolve([$this->organization(11111111, null)], '2026-01-01', '2026-12-31');

        self::assertSame(FlatRateStatus::ACTUAL, $status->state);
    }

    public function testAYearBeforeTheSwitchKeepsTheActualReturn(): void
    {
        $status = $this->resolve([$this->organization(11111111, 2026)], '2025-01-01', '2025-12-31');

        self::assertSame(FlatRateStatus::ACTUAL, $status->state);
    }

    public function testAnOpenOrMultiYearPeriodIsNotWorkedOut(): void
    {
        $organization = $this->organization(11111111, 2026);

        self::assertSame(FlatRateStatus::PERIOD, $this->resolve([$organization], null, '2026-12-31')->state);
        self::assertSame(FlatRateStatus::PERIOD, $this->resolve([$organization], '2025-07-01', '2026-06-30')->state);
    }

    public function testDifferentTaxpayersAreNotAddedTogether(): void
    {
        $status = $this->resolve(
            [$this->organization(11111111, 2026), $this->organization(22222222, 2026)],
            '2026-01-01',
            '2026-12-31',
        );

        self::assertSame(FlatRateStatus::MIXED, $status->state);
    }

    public function testFlatRateAndActualOrganizationsAreNotAddedTogether(): void
    {
        $status = $this->resolve(
            [$this->organization(11111111, 2026), $this->organization(11111111, null)],
            '2026-01-01',
            '2026-12-31',
        );

        self::assertSame(FlatRateStatus::MIXED, $status->state);
    }

    public function testAYearWithoutRulesIsNotGuessed(): void
    {
        $status = $this->resolve([$this->organization(11111111, 2026)], '2030-01-01', '2030-12-31');

        self::assertSame(FlatRateStatus::NO_RULES, $status->state);
        self::assertSame(2030, $status->year);

        $uninsured = $this->resolve([$this->organization(11111111, 2026, false)], '2026-01-01', '2026-12-31');
        self::assertSame(FlatRateStatus::NO_RULES, $uninsured->state);
    }

    /**
     * @param Organization[] $organizations
     */
    private function resolve(array $organizations, ?string $from, ?string $to): FlatRateStatus
    {
        return (new FlatRateRegime(new FlatRateRulebook(self::RULES)))->resolve(
            $organizations,
            $from === null ? null : new \DateTimeImmutable($from),
            $to === null ? null : new \DateTimeImmutable($to.' 23:59:59'),
        );
    }

    private function organization(int $taxNumber, ?int $flatRateFromYear, bool $insured = true): Organization
    {
        $settings = $this->createStub(OrganizationSettings::class);
        $settings->method('getFlatRateFromYear')->willReturn($flatRateFromYear);
        $settings->method('isFlatRateIn')->willReturnCallback(
            static fn (int $year): bool => $flatRateFromYear !== null && $year >= $flatRateFromYear,
        );
        $settings->method('getInsuredFromActivity')->willReturn($insured);

        $organization = $this->createStub(Organization::class);
        $organization->method('getTaxNumber')->willReturn($taxNumber);
        $organization->method('getOrganizationSettings')->willReturn($settings);

        return $organization;
    }
}
