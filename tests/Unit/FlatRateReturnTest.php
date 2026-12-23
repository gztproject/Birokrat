<?php

namespace App\Tests\Unit;

use App\Entity\Report\FlatRateReturn;
use App\Service\Report\FlatRateRulebook;
use App\Service\Report\FlatRateRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The flat-rate return must follow the configured yearly bands exactly: the
 * expense cap, the second tax band and the instalment split all change what
 * the taxpayer owes.
 */
class FlatRateReturnTest extends TestCase
{
    /**
     * @return iterable<string, array{bool, string, string, string, string}>
     */
    public static function returns2026(): iterable
    {
        // insured, revenue, flat-rate expenses, tax base, income tax
        yield 'insured below the expense cap' => [true, '50000.00', '40000.00', '10000.00', '2000.00'];
        yield 'insured exactly at the expense cap' => [true, '60000.00', '48000.00', '12000.00', '2400.00'];
        yield 'insured above the expense cap' => [true, '100000.00', '48000.00', '52000.00', '10400.00'];
        yield 'insured into the higher tax band' => [true, '150000.00', '48000.00', '102000.00', '24900.00'];
        yield 'not insured in the second expense band' => [false, '20000.00', '13000.00', '7000.00', '1400.00'];
        yield 'not insured above both expense bands' => [false, '60000.00', '17000.00', '43000.00', '10100.00'];
        yield 'cents round half up' => [true, '1234.57', '987.66', '246.91', '49.38'];
        yield 'no revenue' => [true, '0.00', '0.00', '0.00', '0.00'];
    }

    #[DataProvider('returns2026')]
    public function testConfiguredBandsDecideExpensesBaseAndTax(bool $insured, string $revenue, string $expenses, string $base, string $tax): void
    {
        $return = new FlatRateReturn($this->rules(2026, $insured), FlatRateReturn::cents($revenue));

        self::assertSame($revenue, $return->amount('e130'));
        self::assertSame($expenses, $return->amount('e500'));
        self::assertSame($base, $return->amount('e630'));
        self::assertSame($tax, $return->amount('e780'));
        self::assertSame($tax, $return->amount('e810'));
    }

    public function testAdvancesAlreadyChargedReduceWhatIsStillOwed(): void
    {
        $return = new FlatRateReturn($this->rules(2026, true), 5000000, 150000);

        self::assertSame('2000.00', $return->amount('e810'));
        self::assertSame('500.00', $return->amount('e840'));
        self::assertSame('0.00', $return->amount('e850'));
    }

    public function testAdvancesAboveTheLiabilityShowAsOverpaid(): void
    {
        $return = new FlatRateReturn($this->rules(2026, true), 5000000, 250000);

        self::assertSame('0.00', $return->amount('e840'));
        self::assertSame('500.00', $return->amount('e850'));
    }

    public function testNextYearsAdvanceIsPaidMonthlyAboveFourHundredEuros(): void
    {
        $return = new FlatRateReturn($this->rules(2026, true), 5000000);

        self::assertSame('2000.00', $return->amount('e870'));
        self::assertSame('166.67', $return->amount('e880'));
        self::assertSame('0.00', $return->amount('e890'));
    }

    public function testNextYearsAdvanceIsPaidQuarterlyUpToFourHundredEuros(): void
    {
        // Revenue 10,000 leaves a base of 2,000 and an advance of exactly 400.
        $return = new FlatRateReturn($this->rules(2026, true), 1000000);

        self::assertSame('400.00', $return->amount('e870'));
        self::assertSame('0.00', $return->amount('e880'));
        self::assertSame('100.00', $return->amount('e890'));
    }

    public function testNegativeRevenueEarnsNoExpensesAndNoTax(): void
    {
        $return = new FlatRateReturn($this->rules(2026, true), -10000);

        self::assertSame('0.00', $return->amount('e500'));
        self::assertSame('-100.00', $return->amount('e630'));
        self::assertSame('0.00', $return->amount('e780'));
    }

    public function testAYearWithoutConfiguredRulesHasNone(): void
    {
        self::assertNull($this->rulebook()->for(2019, true));
        self::assertNull($this->rulebook()->for(2019, false));
    }

    public function testBandsThatDoNotRiseAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FlatRateRules::fromConfig(2026, [
            'expense_bands' => [['up_to' => 60000, 'percent' => 80], ['up_to' => 50000, 'percent' => 40]],
            'tax_bands' => [['up_to' => null, 'percent' => 20]],
        ]);
    }

    private function rules(int $year, bool $insured): FlatRateRules
    {
        $rules = $this->rulebook()->for($year, $insured);
        self::assertInstanceOf(FlatRateRules::class, $rules, 'config/packages/tax_rules.yaml must hold rules for '.$year);

        return $rules;
    }

    private function rulebook(): FlatRateRulebook
    {
        $config = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/tax_rules.yaml');

        return new FlatRateRulebook($config['parameters']['app.flat_rate_tax_rules']);
    }
}
