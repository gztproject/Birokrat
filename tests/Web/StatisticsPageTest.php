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
use App\Tests\Support\InvoiceAuthorizationWorld;
use App\Tests\Support\SmokeFixtures;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The statistics page hands its charts the ledger's revenue and expenses month
 * by month for every year, the invoiced amount per client, and, for a
 * flat-rate organization, how much of the flat-rate limit the year has used.
 * A user sees only the organizations they belong to.
 */
class StatisticsPageTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private UserPasswordHasherInterface $hasher;
    private User $admin;
    private User $outsider;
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
            $this->hasher = $container->get(UserPasswordHasherInterface::class);
            $this->em->getConnection()->executeQuery('SELECT 1');
            $fixtures = (new SmokeFixtures($this->em, $this->hasher))->load();
        } catch (DbalException|\PDOException|\Throwable $e) {
            $this->markTestSkipped('Database is not available for application tests: '.$e->getMessage());
        }

        $this->admin = $fixtures['admin'];
        $this->outsider = $fixtures['user'];
        self::assertNotContains('ROLE_ADMIN', $this->outsider->getRoles());
        $this->address = $fixtures['organization']->getAddress();
        foreach ([110, 760, 410, 489, 972] as $number) {
            $this->kontos[$number] = $this->konto($number);
        }
        $this->client->loginUser($this->admin);
    }

    public function testChartsGetRevenueAndExpensesMonthByMonthForEveryYear(): void
    {
        $organization = $this->newOrganization(null);
        $this->book($organization, '2025-03-10', 110, 760, '500.00');
        $this->book($organization, '2026-01-15', 110, 760, '1000.00');
        $this->book($organization, '2026-01-20', 410, 110, '200.00');
        $this->book($organization, '2026-06-01', 110, 760, '300.50');
        $this->book($organization, '2026-06-02', 489, 110, '40.00');
        // A loan is neither revenue nor an expense.
        $this->book($organization, '2026-06-03', 110, 972, '5000.00');

        $data = $this->statistics($this->page($organization));

        self::assertSame([2025, 2026], $data['years']);
        self::assertEqualsWithDelta(500.0, $data['revenue']['2025'][2], 0.001);
        self::assertEqualsWithDelta(500.0, array_sum($data['revenue']['2025']), 0.001);
        self::assertEqualsWithDelta(0.0, array_sum($data['expenses']['2025']), 0.001);
        self::assertCount(12, $data['revenue']['2026']);
        self::assertEqualsWithDelta(1000.0, $data['revenue']['2026'][0], 0.001);
        self::assertEqualsWithDelta(300.5, $data['revenue']['2026'][5], 0.001);
        self::assertEqualsWithDelta(1300.5, array_sum($data['revenue']['2026']), 0.001);
        self::assertEqualsWithDelta(200.0, $data['expenses']['2026'][0], 0.001);
        self::assertEqualsWithDelta(40.0, $data['expenses']['2026'][5], 0.001);
        self::assertEqualsWithDelta(240.0, array_sum($data['expenses']['2026']), 0.001);
        self::assertSame((int) date('Y'), $data['currentYear']);
    }

    public function testYearsResultMatchesTheIncomeStatement(): void
    {
        $organization = $this->newOrganization(null);
        $this->book($organization, '2026-02-01', 110, 760, '1000.00');
        $this->book($organization, '2026-03-01', 410, 110, '250.00');
        $this->book($organization, '2026-04-01', 489, 110, '30.00');

        $data = $this->statistics($this->page($organization));
        $result = array_sum($data['revenue']['2026']) - array_sum($data['expenses']['2026']);

        $crawler = $this->client->request('GET', '/dashboard/report/turnout?'.http_build_query([
            'organization' => $organization->getId()->toString(),
            'dateFrom' => (new \DateTimeImmutable('2026-01-01 00:00:00'))->getTimestamp(),
            'dateTo' => (new \DateTimeImmutable('2026-12-31 23:59:59'))->getTimestamp(),
        ]));
        self::assertResponseIsSuccessful();
        $cell = $crawler->filterXPath('//td[span[normalize-space()="182"]]/following-sibling::td[contains(@class,"oddcolor")][1]');
        $statement = (float) str_replace(',', '.', preg_replace('/[^0-9,\-]/', '', $cell->text()) ?? '');

        self::assertEqualsWithDelta(720.0, $result, 0.001);
        self::assertEqualsWithDelta($statement, $result, 0.001);
    }

    public function testFlatRateOrganizationSeesHowMuchOfTheLimitTheYearHasUsed(): void
    {
        $organization = $this->newOrganization(2026);
        $this->book($organization, '2026-02-01', 110, 760, '15000.00');
        $this->book($organization, '2025-02-01', 110, 760, '900.00');

        $crawler = $this->page($organization, ['year' => 2026]);
        $limit = $crawler->filter('[data-flat-rate-limit]');

        self::assertSame(1, $limit->count());
        self::assertStringContainsString('2026', $limit->filter('h2')->text());
        $used = preg_replace('/[^0-9,]/', '', $limit->filter('.stat-limit-head span')->text());
        self::assertSame('15000,0060000,00', $used);
        self::assertSame('60000', $limit->filter('[role="meter"]')->attr('aria-valuemax'));
        self::assertSame('15000', $limit->filter('[role="meter"]')->attr('aria-valuenow'));
        self::assertStringContainsString('width: 25.00%', (string) $limit->filter('.stat-meter-fill')->attr('style'));
        self::assertSame(0, $limit->filter('.stat-limit-over')->count());
    }

    public function testOrganizationOnActualExpensesHasNoFlatRateLimit(): void
    {
        $organization = $this->newOrganization(null);
        $this->book($organization, '2026-02-01', 110, 760, '15000.00');

        $crawler = $this->page($organization, ['year' => 2026]);

        self::assertSame(0, $crawler->filter('[data-flat-rate-limit]')->count());
    }

    public function testOrganizationWithoutEntriesGetsNoFigures(): void
    {
        $organization = $this->newOrganization(null);

        $data = $this->statistics($this->page($organization));

        self::assertSame([], $data['years']);
    }

    public function testPageIsLinkedFromTheOtherReports(): void
    {
        $crawler = $this->client->request('GET', '/dashboard/report/blianca');
        self::assertResponseIsSuccessful();

        self::assertGreaterThan(0, $crawler->filter('nav.report-nav a[href*="/dashboard/report/statistics"]')->count());
    }

    public function testClientsCarryIssuedInvoicesOnlyAndStayWithinTheOrganization(): void
    {
        $world = (new InvoiceAuthorizationWorld($this->em, $this->hasher))->load();

        $this->client->loginUser($world->owner);
        $data = $this->statistics($this->page($world->victimOrg));
        $clients = array_merge(...array_values($data['clients']));
        self::assertCount(1, $clients, 'The draft invoice is not counted.');
        self::assertSame($world->victimCustomer, $clients[0]['name']);
        self::assertEqualsWithDelta((float) $world->victimPrice, $clients[0]['total'], 0.001);

        $this->client->loginUser($world->attacker);
        $crawler = $this->page($world->victimOrg);
        // Asking for an organization that is not theirs gives a user their own figures, never the other's.
        self::assertStringNotContainsString($world->victimCustomer, (string) $this->client->getResponse()->getContent());
        $ownClients = array_merge(...array_values($this->statistics($crawler)['clients']));
        self::assertNotContains((float) $world->victimPrice, array_column($ownClients, 'total'));
    }

    public function testUserOutsideTheOrganizationGetsNoneOfItsFigures(): void
    {
        $organization = $this->newOrganization(2026);
        $this->book($organization, '2026-02-01', 110, 760, '15000.00');

        $this->client->loginUser($this->outsider);
        $crawler = $this->page($organization, ['year' => 2026]);

        // They get their own organizations' figures instead, which hold nothing of this size.
        $own = $this->statistics($crawler);
        self::assertLessThan(15000, array_sum($own['revenue']['2026'] ?? []));
        self::assertSame(0, $crawler->filter('[data-flat-rate-limit]')->count());
    }

    /**
     * @param array<string, int|string> $query
     */
    private function page(Organization $organization, array $query = []): Crawler
    {
        $crawler = $this->client->request('GET', '/dashboard/report/statistics?'.http_build_query(['organization' => $organization->getId()->toString()] + $query));
        self::assertResponseIsSuccessful(substr(preg_replace('/\s+/', ' ', (string) $this->client->getResponse()->getContent()) ?? '', 0, 600));

        return $crawler;
    }

    /**
     * @return array<string, mixed> what the page hands to its charts
     */
    private function statistics(Crawler $crawler): array
    {
        $root = $crawler->filter('[data-controller="statistics"]');
        self::assertSame(1, $root->count());
        $data = json_decode((string) $root->attr('data-statistics-data-value'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private function book(Organization $organization, string $date, int $debit, int $credit, string $sum): void
    {
        $this->client->request('GET', '/dashboard/transaction/new');
        self::assertResponseIsSuccessful();
        self::assertSame(1, preg_match('/name="transaction\[_token\]"[^>]*value="([^"]+)"/', (string) $this->client->getResponse()->getContent(), $token));

        $this->client->request('POST', '/dashboard/transaction/new', ['transaction' => [
            'organization' => $organization->getId()->toString(),
            'date' => $date,
            'debitKonto' => $this->kontos[$debit]->getId()->toString(),
            'creditKonto' => $this->kontos[$credit]->getId()->toString(),
            'sum' => $sum,
            'description' => 'statistics-'.bin2hex(random_bytes(4)),
            'bankCost' => '',
            '_token' => $token[1],
        ]]);
        self::assertTrue($this->client->getResponse()->isRedirect(), 'Booking failed.');
    }

    private function konto(int $number): Konto
    {
        $group = intdiv($number, 10);
        $found = $this->em->createQuery(
            'SELECT k FROM App\Entity\Konto\Konto k JOIN k.category c WHERE k.number = :number AND c.number = :category'
        )->setParameter('number', $number)->setParameter('category', $group)->setMaxResults(1)->getOneOrNullResult();
        if ($found instanceof Konto) {
            return $found;
        }

        $classCommand = new class extends CreateKontoClassCommand {};
        $classCommand->number = intdiv($group, 10);
        $classCommand->name = 'Statistics class '.$classCommand->number;
        $classCommand->description = $classCommand->name;
        $class = new KontoClass($classCommand, $this->admin);

        $categoryCommand = new class extends CreateKontoCategoryCommand {};
        $categoryCommand->number = $group;
        $categoryCommand->name = 'Statistics group '.$group;
        $categoryCommand->description = $categoryCommand->name;
        $category = $class->createCategory($categoryCommand, $this->admin);

        $kontoCommand = new class extends CreateKontoCommand {
            public int $type;
        };
        $kontoCommand->number = $number;
        $kontoCommand->name = 'Statistics account '.$number;
        $kontoCommand->description = $kontoCommand->name;
        $kontoCommand->isActive = true;
        $kontoCommand->type = in_array($group, [76, 97], true) ? KontoTypes::passive : KontoTypes::active;
        $konto = $category->createKonto($kontoCommand, $this->admin);

        foreach ([$class, $category, $konto] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return $konto;
    }

    private function newOrganization(?int $flatRateFromYear): Organization
    {
        $command = new CreateOrganizationCommand();
        $command->code = substr(bin2hex(random_bytes(4)), 0, 8);
        $command->name = 'Statistics Org '.$command->code;
        $command->shortName = 'T'.$command->code;
        $command->taxNumber = (string) random_int(10000000, 99999999);
        $command->taxable = false;
        $command->address = $this->address;
        $organization = $this->admin->createOrganization($command);

        $settings = new CreateOrganizationSettingsCommand();
        $settings->flatRateFromYear = $flatRateFromYear;
        $organization->CreateOrganizationSettings($settings, $this->admin);

        $this->em->persist($organization);
        $this->em->persist($organization->getOrganizationSettings());
        $this->admin->addOrganization($organization, $this->admin);
        $this->em->flush();

        return $organization;
    }
}
