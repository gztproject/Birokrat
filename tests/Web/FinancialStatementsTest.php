<?php

namespace App\Tests\Web;

use App\Entity\Konto\CreateKontoCategoryCommand;
use App\Entity\Konto\CreateKontoClassCommand;
use App\Entity\Konto\CreateKontoCommand;
use App\Entity\Konto\Enumerators\KontoTypes;
use App\Entity\Konto\Konto;
use App\Entity\Konto\KontoClass;
use App\Entity\Organization\CreateOrganizationCommand;
use App\Entity\Organization\Organization;
use App\Entity\Settings\CreateOrganizationSettingsCommand;
use App\Entity\User\User;
use App\Tests\Support\SmokeFixtures;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The balance sheet and the income statement are built from the ledger alone:
 * the year's result is worked out, not booked, both statements agree on it,
 * each account is counted once, and what the form cannot place is shown.
 */
class FinancialStatementsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;
    private mixed $address;
    /** @var array<int, Konto> */
    private array $kontos = [];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->client = static::createClient();
            $container = static::getContainer();
            $this->em = $container->get(EntityManagerInterface::class);
            $this->em->getConnection()->executeQuery('SELECT 1');
            $fixtures = (new SmokeFixtures(
                $this->em,
                $container->get(UserPasswordHasherInterface::class),
            ))->load();
        } catch (DbalException|\PDOException|\Throwable $e) {
            $this->markTestSkipped('Database is not available for application tests: '.$e->getMessage());
        }

        $this->admin = $fixtures['admin'];
        $this->address = $fixtures['organization']->getAddress();
        $this->client->loginUser($this->admin);
    }

    public function testBothStatementsAgreeOnTheYearsResult(): void
    {
        $organization = $this->newOrganization();
        $this->book($organization, '2026-03-01', 110, 760, '1000.00');
        $this->book($organization, '2026-04-01', 410, 110, '300.00');
        $this->book($organization, '2026-05-01', 489, 110, '50.00');
        $this->book($organization, '2026-06-01', 752, 110, '20.00');

        $balance = $this->balanceSheet($organization, '2026-12-31');
        self::assertSame('630,00', $this->amount($balance, '052'));
        self::assertSame('630,00', $this->amount($balance, '070'));
        self::assertSame('0,00', $this->amount($balance, '071'));
        self::assertSame($this->amount($balance, '001'), $this->amount($balance, '055'));
        self::assertSame(0, $balance->filter('[data-check="difference"]')->count());
        self::assertSame(0, $balance->filter('[data-check="unmapped"]')->count());

        $income = $this->incomeStatement($organization, '2026-01-01', '2026-12-31');
        self::assertSame('1000,00', $this->amount($income, '111'));
        self::assertSame('300,00', $this->amount($income, '134'));
        self::assertSame('50,00', $this->amount($income, '148'));
        self::assertSame('20,00', $this->amount($income, '181'));
        self::assertSame('630,00', $this->amount($income, '182'));
        self::assertSame('12', trim($income->filterXPath('//td[span[normalize-space()="189"]]/following-sibling::td[contains(@class,"oddcolor")][1]')->text()));
        self::assertSame(0, $income->filter('[data-check="unmapped"]')->count());
    }

    public function testResultsOfEarlierYearsSitInTheOwnersCapital(): void
    {
        $organization = $this->newOrganization();
        $this->book($organization, '2025-06-01', 110, 760, '700.00');
        $this->book($organization, '2026-06-01', 110, 760, '1000.00');

        $balance = $this->balanceSheet($organization, '2026-12-31');
        self::assertSame('1000,00', $this->amount($balance, '070'), 'Only the sheet\'s own year is the year\'s result.');
        self::assertSame('700,00', $this->amount($balance, '060b'));
        self::assertSame('1700,00', $this->amount($balance, '001'));
        self::assertSame('1700,00', $this->amount($balance, '055'));
        self::assertSame('700,00', $this->amount($balance, '070', 'evencolor'), 'The previous-year column shows that year\'s own result.');
        self::assertSame('0,00', $this->amount($balance, '060b', 'evencolor'));
        self::assertSame(0, $balance->filter('[data-check="difference"]')->count());
    }

    public function testClosingEntriesGiveTheSameSheet(): void
    {
        $organization = $this->newOrganization();
        $this->book($organization, '2025-06-01', 110, 760, '700.00');
        // The owner closed 2025 by hand: revenue to the result account, the result to the owner's income.
        $this->book($organization, '2025-12-31', 760, 801, '700.00');
        $this->book($organization, '2025-12-31', 801, 935, '700.00');
        $this->book($organization, '2026-01-01', 935, 919, '700.00');
        $this->book($organization, '2026-06-01', 110, 760, '1000.00');

        $balance = $this->balanceSheet($organization, '2026-12-31');
        self::assertSame('1000,00', $this->amount($balance, '070'));
        self::assertSame('700,00', $this->amount($balance, '060b'));
        self::assertSame('700,00', $this->amount($balance, '070', 'evencolor'));
        self::assertSame($this->amount($balance, '001'), $this->amount($balance, '055'));
        self::assertSame(0, $balance->filter('[data-check="difference"]')->count());
    }

    public function testLongTermReceivablesAreCountedOnceAndNotAsIntangibles(): void
    {
        $organization = $this->newOrganization();
        $this->book($organization, '2026-02-01', 80, 760, '500.00');

        $balance = $this->balanceSheet($organization, '2026-12-31');
        self::assertSame('500,00', $this->amount($balance, '027'));
        self::assertSame('0,00', $this->amount($balance, '004'));
        self::assertSame('0,00', $this->amount($balance, '010'));
        self::assertSame('500,00', $this->amount($balance, '001'));
        self::assertSame('500,00', $this->amount($balance, '055'));
    }

    public function testDepreciationLowersTheAssetWhicheverWayItsAccountIsFlagged(): void
    {
        $organization = $this->newOrganization();
        $this->book($organization, '2026-01-10', 110, 919, '1500.00');
        $this->book($organization, '2026-01-15', 40, 110, '1000.00');
        $this->book($organization, '2026-12-31', 430, 50, '200.00');

        $balance = $this->balanceSheet($organization, '2026-12-31');
        self::assertSame('800,00', $this->amount($balance, '010'));
        self::assertSame('500,00', $this->amount($balance, '052'));
        self::assertSame('200,00', $this->amount($balance, '071'));
        self::assertSame('1500,00', $this->amount($balance, '060b'));
        self::assertSame('1300,00', $this->amount($balance, '001'));
        self::assertSame('1300,00', $this->amount($balance, '055'));
    }

    public function testIncomeTaxAdvanceLowersTheCapitalNotTheResult(): void
    {
        $organization = $this->newOrganization();
        $this->book($organization, '2026-03-01', 110, 760, '1000.00');
        $this->book($organization, '2026-04-10', 810, 110, '100.00');

        $balance = $this->balanceSheet($organization, '2026-12-31');
        self::assertSame('1000,00', $this->amount($balance, '070'));
        self::assertSame('-100,00', $this->amount($balance, '060b'));
        self::assertSame('900,00', $this->amount($balance, '001'));
        self::assertSame('900,00', $this->amount($balance, '055'));
        self::assertSame(0, $balance->filter('[data-check="unmapped"]')->count());

        $income = $this->incomeStatement($organization, '2026-01-01', '2026-12-31');
        self::assertSame('1000,00', $this->amount($income, '182'));
    }

    public function testLongTermLoanIsShownAsLongTerm(): void
    {
        $organization = $this->newOrganization();
        $this->book($organization, '2026-03-01', 110, 972, '5000.00');

        $balance = $this->balanceSheet($organization, '2026-12-31');
        self::assertSame('5000,00', $this->amount($balance, '076'));
        self::assertSame('0,00', $this->amount($balance, '087'));
        self::assertSame('5000,00', $this->amount($balance, '055'));
    }

    public function testAnAccountWithoutALineIsReportedInsteadOfHiddenInTheResult(): void
    {
        $organization = $this->newOrganization();
        $this->book($organization, '2026-03-01', 110, 760, '1000.00');
        $this->book($organization, '2026-03-02', 110, 923, '40.00');

        $balance = $this->balanceSheet($organization, '2026-12-31');
        self::assertSame('1000,00', $this->amount($balance, '070'), 'The result must not absorb what the form cannot place.');
        self::assertSame('1040,00', $this->amount($balance, '001'));
        self::assertSame('1000,00', $this->amount($balance, '055'));

        $difference = $balance->filter('[data-check="difference"]');
        self::assertSame(1, $difference->count(), 'Only the current-year column is out of balance.');
        self::assertStringContainsString('40,00', $difference->text());
        $unmapped = $balance->filter('[data-check="unmapped"]');
        self::assertSame(1, $unmapped->count());
        self::assertStringContainsString('923', $unmapped->text());
    }

    public function testPreviousYearOfALeapDayEndsOnTheLastDayOfFebruary(): void
    {
        $organization = $this->newOrganization();
        $this->book($organization, '2027-02-28', 110, 760, '300.00');
        $this->book($organization, '2027-03-01', 110, 760, '45.00');

        $balance = $this->balanceSheet($organization, '2028-02-29');
        self::assertSame('345,00', $this->amount($balance, '052'));
        self::assertSame('300,00', $this->amount($balance, '052', 'evencolor'));
    }

    public function testPartYearStatementCountsItsMonths(): void
    {
        $organization = $this->newOrganization();
        $this->book($organization, '2026-05-10', 110, 760, '10.00');

        $income = $this->incomeStatement($organization, '2026-04-01', '2026-12-31');
        self::assertSame('9', trim($income->filterXPath('//td[span[normalize-space()="189"]]/following-sibling::td[contains(@class,"oddcolor")][1]')->text()));
    }

    private function balanceSheet(Organization $organization, string $day): Crawler
    {
        $crawler = $this->client->request('GET', '/dashboard/report/blianca?'.http_build_query([
            'organization' => $organization->getId()->toString(),
            'dateTo' => (new \DateTimeImmutable($day.' 23:59:59'))->getTimestamp(),
        ]));
        self::assertResponseIsSuccessful($this->failureBody());

        return $crawler;
    }

    private function incomeStatement(Organization $organization, string $from, string $to): Crawler
    {
        $crawler = $this->client->request('GET', '/dashboard/report/turnout?'.http_build_query([
            'organization' => $organization->getId()->toString(),
            'dateFrom' => (new \DateTimeImmutable($from.' 00:00:00'))->getTimestamp(),
            'dateTo' => (new \DateTimeImmutable($to.' 23:59:59'))->getTimestamp(),
        ]));
        self::assertResponseIsSuccessful($this->failureBody());

        return $crawler;
    }

    /**
     * The amount on an AOP row; the current year is the odd column, the previous year the even one.
     */
    private function amount(Crawler $crawler, string $aop, string $column = 'oddcolor'): string
    {
        $cell = $crawler->filterXPath('//td[span[normalize-space()="'.$aop.'"]]/following-sibling::td[contains(@class,"'.$column.'")][1]');
        self::assertGreaterThan(0, $cell->count(), 'Missing AOP row '.$aop);
        // Keep digits, sign and the decimal comma; the thousands separator is the formatter's business.
        $text = preg_replace('/[^0-9,\-]/', '', $cell->text()) ?? '';
        self::assertSame(1, preg_match('/^-?\d+,\d{2}$/', $text), 'No amount on AOP row '.$aop.': '.$cell->text());

        return $text;
    }

    private function book(Organization $organization, string $date, int $debit, int $credit, string $sum): void
    {
        $this->client->request('GET', '/dashboard/transaction/new');
        self::assertResponseIsSuccessful($this->failureBody());
        self::assertSame(1, preg_match('/name="transaction\[_token\]"[^>]*value="([^"]+)"/', (string) $this->client->getResponse()->getContent(), $token));

        $this->client->request('POST', '/dashboard/transaction/new', ['transaction' => [
            'organization' => $organization->getId()->toString(),
            'date' => $date,
            'debitKonto' => $this->konto($debit)->getId()->toString(),
            'creditKonto' => $this->konto($credit)->getId()->toString(),
            'sum' => $sum,
            'description' => 'statement-'.bin2hex(random_bytes(4)),
            'bankCost' => '',
            '_token' => $token[1],
        ]]);
        self::assertTrue($this->client->getResponse()->isRedirect(), 'Booking failed: '.$this->failureBody());
    }

    /**
     * An account by its number as the chart stores it (080 is 80, in group 8).
     * Depreciation accounts are flagged passive on purpose: the flag must not decide the sign.
     */
    private function konto(int $number): Konto
    {
        if (isset($this->kontos[$number])) {
            return $this->kontos[$number];
        }
        $group = intdiv($number, 10);
        // Each request reboots the kernel, so take the live entity manager and its own copy of the user.
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $admin = $em->getRepository(User::class)->find($this->admin->getId());
        self::assertInstanceOf(User::class, $admin);
        $found = $em->createQuery(
            'SELECT k FROM App\Entity\Konto\Konto k JOIN k.category c WHERE k.number = :number AND c.number = :category'
        )->setParameter('number', $number)->setParameter('category', $group)->setMaxResults(1)->getOneOrNullResult();
        if ($found instanceof Konto) {
            return $this->kontos[$number] = $found;
        }

        $classCommand = new class extends CreateKontoClassCommand {};
        $classCommand->number = intdiv($group, 10);
        $classCommand->name = 'Statement class '.$classCommand->number;
        $classCommand->description = $classCommand->name;
        $class = new KontoClass($classCommand, $admin);

        $categoryCommand = new class extends CreateKontoCategoryCommand {};
        $categoryCommand->number = $group;
        $categoryCommand->name = 'Statement group '.$group;
        $categoryCommand->description = $categoryCommand->name;
        $category = $class->createCategory($categoryCommand, $admin);

        $kontoCommand = new class extends CreateKontoCommand {
            public int $type;
        };
        $kontoCommand->number = $number;
        $kontoCommand->name = 'Statement account '.$number;
        $kontoCommand->description = $kontoCommand->name;
        $kontoCommand->isActive = true;
        $kontoCommand->type = in_array($group, [5, 76, 81, 91, 92, 93, 97], true) ? KontoTypes::passive : KontoTypes::active;
        $konto = $category->createKonto($kontoCommand, $admin);

        foreach ([$class, $category, $konto] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        return $this->kontos[$number] = $konto;
    }

    private function newOrganization(): Organization
    {
        $command = new CreateOrganizationCommand();
        $command->code = substr(bin2hex(random_bytes(4)), 0, 8);
        $command->name = 'Statement Org '.$command->code;
        $command->shortName = 'S'.$command->code;
        $command->taxNumber = (string) random_int(10000000, 99999999);
        $command->taxable = false;
        $command->address = $this->address;
        $organization = $this->admin->createOrganization($command);
        $organization->CreateOrganizationSettings(new CreateOrganizationSettingsCommand(), $this->admin);

        $this->em->persist($organization);
        $this->em->persist($organization->getOrganizationSettings());
        $this->admin->addOrganization($organization, $this->admin);
        $this->em->flush();

        return $organization;
    }

    private function failureBody(): string
    {
        $content = (string) $this->client->getResponse()->getContent();
        if (preg_match('/<title>(.*?)<\/title>/s', $content, $title)) {
            return trim(html_entity_decode($title[1]));
        }

        return substr($content, 0, 500);
    }
}
