<?php

namespace App\Tests\Unit;

use App\Entity\Report\Bilanca;
use App\Entity\Report\Turnout;
use App\Service\Report\StatementMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every account of the default chart lands in exactly one line of the right
 * statement, and the accounts the old report misplaced land where the form puts them.
 */
class StatementMapTest extends TestCase
{
    /**
     * The sole trader's form has no line for deferred tax assets or profit reserves.
     */
    private const WITHOUT_A_LINE = [90, 91, 92, 923];

    public function testEveryAccountOfTheDefaultChartHasALineOnTheRightStatement(): void
    {
        $withoutLine = [];
        $accounts = 0;
        foreach ($this->defaultChart() as [$number, $group]) {
            ++$accounts;
            $line = StatementMap::lineFor($number, $group);
            if ($line === null) {
                $withoutLine[] = $number;
                continue;
            }
            [$side, $property] = $line;
            $label = sprintf('account %03d (%s)', $number, $property);

            if (in_array($side, [StatementMap::BOOKED_RESULT, StatementMap::INVENTORY_CHANGE], true)) {
                continue;
            }
            if (StatementMap::isResultAccount($group)) {
                self::assertContains($side, [StatementMap::REVENUE, StatementMap::EXPENSE], $label);
                self::assertTrue(property_exists(Turnout::class, $property), $label);
            } else {
                self::assertNotContains($side, [StatementMap::REVENUE, StatementMap::EXPENSE], $label);
                self::assertTrue(property_exists(Bilanca::class, $property), $label);
            }
        }

        self::assertGreaterThan(400, $accounts, 'The default chart was not read.');
        self::assertSame(self::WITHOUT_A_LINE, $withoutLine);
    }

    public function testOnlyClassesFourAndSevenMakeUpTheResult(): void
    {
        foreach ($this->defaultChart() as [$number, $group]) {
            $line = StatementMap::lineFor($number, $group);
            if ($line !== null && $line[0] === StatementMap::INVENTORY_CHANGE) {
                self::assertTrue(StatementMap::isResultAccount($group), sprintf('account %03d', $number));
            }
        }
        self::assertTrue(StatementMap::isResultAccount(41));
        self::assertTrue(StatementMap::isResultAccount(76));
        self::assertFalse(StatementMap::isResultAccount(8));
        self::assertFalse(StatementMap::isResultAccount(81));
        self::assertFalse(StatementMap::isResultAccount(93));
    }

    /**
     * @return iterable<string, array{0: int, 1: int, 2: string, 3: string}>
     */
    public static function placedAccounts(): iterable
    {
        yield 'long-term trade receivables are not intangibles' => [80, 8, StatementMap::ASSET, 'p027'];
        yield 'other long-term receivables' => [86, 8, StatementMap::ASSET, 'p027'];
        yield 'long-term deferred costs' => [7, 0, StatementMap::ASSET, 'p009'];
        yield 'capitalised investment in leased assets' => [1, 0, StatementMap::ASSET, 'p004'];
        yield 'depreciation of intangibles stays among the assets' => [8, 0, StatementMap::ASSET, 'p004'];
        yield 'depreciation of equipment stays among the assets' => [50, 5, StatementMap::ASSET, 'p010'];
        yield 'unpaid called-up capital is a long-term loan' => [76, 7, StatementMap::ASSET, 'p024'];
        yield 'other short-term advances' => [133, 13, StatementMap::ASSET, 'p048'];
        yield 'advances for inventories' => [132, 13, StatementMap::ASSET, 'p039'];
        yield 'long-term bank loan is long-term' => [972, 97, StatementMap::LIABILITY, 'p076'];
        yield 'income tax leaves the capital' => [810, 81, StatementMap::LIABILITY, 'p060b'];
        yield 'owner contributions and drawings' => [919, 91, StatementMap::LIABILITY, 'p060b'];
        yield 'booked income of the sole trader' => [935, 93, StatementMap::BOOKED_RESULT, 'result'];
        yield 'fines are other expenses' => [752, 75, StatementMap::EXPENSE, 'p181'];
        yield 'student rewards are other costs' => [482, 48, StatementMap::EXPENSE, 'p148b'];
        yield 'own social security contributions' => [484, 48, StatementMap::EXPENSE, 'p148a'];
        yield 'bank loan interest' => [741, 74, StatementMap::EXPENSE, 'p169'];
        yield 'rent income is other operating revenue' => [765, 76, StatementMap::REVENUE, 'p125'];
        yield 'a four-digit sub-account follows its parent' => [7601, 76, StatementMap::REVENUE, 'p111'];
        yield 'off-balance assets' => [990, 99, StatementMap::OFF_BALANCE_ASSET, 'p054'];
    }

    #[DataProvider('placedAccounts')]
    public function testAccountLandsOnItsLine(int $number, int $group, string $side, string $property): void
    {
        self::assertSame([$side, $property], StatementMap::lineFor($number, $group));
    }

    public function testAnAccountOutsideTheChartHasNoLine(): void
    {
        self::assertNull(StatementMap::lineFor(620, 62));
    }

    /**
     * @return list<array{0: int, 1: int}> account number and group, as the initializer stores them
     */
    private function defaultChart(): array
    {
        $accounts = [];
        foreach (file(dirname(__DIR__, 2).'/src/DataFixtures/InitData/kontos.tsv') ?: [] as $row) {
            $number = trim(explode("\t", $row)[0]);
            if (preg_match('/^\d{3}$/', $number) === 1) {
                $accounts[$number] = [(int) $number, (int) substr($number, 0, 2)];
            }
        }

        return array_values($accounts);
    }
}
