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
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * An organization taxed on flat-rate expenses gets the flat-rate DDD-DDD
 * return from its ledger revenue, and can download it as an eDavki file.
 * Organizations on actual expenses, and users outside the organization, get neither.
 */
class FlatRateReturnReportTest extends WebTestCase
{
    private const NS = 'http://edavki.durs.si/Documents/Schemas/DDD_DDD_11.xsd';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;
    private User $outsider;
    private mixed $address;
    private Konto $bankKonto;
    private Konto $incomeKonto;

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
        $this->outsider = $fixtures['user'];
        self::assertNotContains('ROLE_ADMIN', $this->outsider->getRoles());
        $this->address = $fixtures['organization']->getAddress();
        [$this->bankKonto, $this->incomeKonto] = $this->incomeAndBankKontos();
    }

    public function testFlatRateOrganizationGetsTheFlatRateReturn(): void
    {
        $organization = $this->newOrganization(2026);
        $this->bookRevenue($organization, '2026-06-15', '1000.00');

        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/dashboard/report/dddddd?'.$this->year($organization, 2026));
        self::assertResponseIsSuccessful($this->failureBody());

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('(NORMIRANI)', $html);
        self::assertStringNotContainsString('(DEJANSKI)', $html);
        self::assertSame('1000,00', $this->amountOnLine($crawler, '4.'));
        self::assertSame('800,00', $this->amountOnLine($crawler, '8.'));
        self::assertSame('200,00', $this->amountOnLine($crawler, '13.'));
        self::assertSame('40,00', $this->amountOnLine($crawler, '20.'));
        self::assertGreaterThan(0, $crawler->filter('a[href*="/dashboard/report/dddddd/xml"]')->count(), 'A full-year flat-rate return offers the eDavki export.');
    }

    public function testFlatRateReturnDownloadsAsASchemaValidEdavkiFile(): void
    {
        $organization = $this->newOrganization(2026);
        $this->bookRevenue($organization, '2026-03-01', '1500.00');
        // Revenue of another year must stay out of the 2026 return.
        $this->bookRevenue($organization, '2025-12-31', '700.00');

        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/dashboard/report/dddddd/xml?'.$this->year($organization, 2026));
        self::assertResponseIsSuccessful($this->failureBody());

        $response = $this->client->getResponse();
        self::assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('DDD-DDD-2026-'.$organization->getTaxNumber().'.xml', (string) $response->headers->get('Content-Disposition'));

        $document = new \DOMDocument();
        self::assertTrue($document->loadXML((string) $response->getContent()));
        $previous = libxml_use_internal_errors(true);
        $valid = $document->schemaValidate(dirname(__DIR__).'/fixtures/edavki/DDD_DDD_11.xsd');
        $errors = array_map(static fn (\LibXMLError $e): string => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        self::assertTrue($valid, implode("\n", $errors));

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('d', self::NS);
        $xpath->registerNamespace('edp', 'http://edavki.durs.si/Documents/Schemas/EDP-Common-1.xsd');
        self::assertSame((string) $organization->getTaxNumber(), $xpath->evaluate('string(//edp:taxpayer/edp:taxNumber)'));
        self::assertSame('1500.00', $xpath->evaluate('string(//d:Att01n/d:E10)'));
        self::assertSame('1200.00', $xpath->evaluate('string(//d:Att01n/d:E500)'));
        self::assertSame('60.00', $xpath->evaluate('string(//d:Att01n/d:E780)'));
    }

    public function testPartYearPeriodShowsTheReturnWithoutTheExport(): void
    {
        $organization = $this->newOrganization(2026);
        $this->bookRevenue($organization, '2026-02-01', '500.00');
        $query = $this->period($organization, '2026-01-01 00:00:00', '2026-06-30 23:59:59');

        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/dashboard/report/dddddd?'.$query);
        self::assertResponseIsSuccessful($this->failureBody());
        self::assertStringContainsString('(NORMIRANI)', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $crawler->filter('a[href*="/dashboard/report/dddddd/xml"]')->count());

        $this->client->request('GET', '/dashboard/report/dddddd/xml?'.$query);
        self::assertResponseRedirects();
        self::assertStringContainsString('/dashboard/report/dddddd', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testOrganizationOnActualExpensesKeepsTheActualReturnAndHasNoExport(): void
    {
        $organization = $this->newOrganization(null);
        $this->bookRevenue($organization, '2026-06-15', '1000.00');

        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/dashboard/report/dddddd?'.$this->year($organization, 2026));
        self::assertResponseIsSuccessful($this->failureBody());
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('(DEJANSKI)', $html);
        self::assertStringNotContainsString('(NORMIRANI)', $html);

        $this->client->request('GET', '/dashboard/report/dddddd/xml?'.$this->year($organization, 2026));
        self::assertResponseRedirects();
    }

    public function testYearBeforeTheSwitchKeepsTheActualReturn(): void
    {
        $organization = $this->newOrganization(2026);
        $this->bookRevenue($organization, '2025-06-15', '1000.00');

        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/dashboard/report/dddddd?'.$this->year($organization, 2025));
        self::assertResponseIsSuccessful($this->failureBody());
        self::assertStringContainsString('(DEJANSKI)', (string) $this->client->getResponse()->getContent());
    }

    public function testUserOutsideTheOrganizationCannotDownloadItsReturn(): void
    {
        $organization = $this->newOrganization(2026);
        $this->bookRevenue($organization, '2026-06-15', '1000.00');

        $this->client->loginUser($this->outsider);
        $this->client->request('GET', '/dashboard/report/dddddd/xml?'.$this->year($organization, 2026));

        self::assertResponseRedirects();
        self::assertStringNotContainsString((string) $organization->getTaxNumber(), (string) $this->client->getResponse()->getContent());
    }

    public function testTaxRegimeIsSavedFromTheOrganizationSettingsForm(): void
    {
        $organization = $this->newOrganization(null);
        $id = $organization->getId()->toString();

        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', '/dashboard/organization/'.$id.'/settings');
        self::assertResponseIsSuccessful($this->failureBody());

        $form = $crawler->filter('form[name="organization_settings"]')->form();
        $form['organization_settings[flatRateFromYear]'] = '2026';
        $form['organization_settings[insuredFromActivity]']->untick();
        $this->client->submit($form);
        self::assertResponseRedirects();

        $this->em->clear();
        $settings = $this->em->getRepository(Organization::class)->find($id)->getOrganizationSettings();
        self::assertSame(2026, $settings->getFlatRateFromYear());
        self::assertTrue($settings->isFlatRateIn(2027));
        self::assertFalse($settings->isFlatRateIn(2025));
        self::assertFalse($settings->getInsuredFromActivity());
    }

    private function year(Organization $organization, int $year): string
    {
        return $this->period($organization, $year.'-01-01 00:00:00', $year.'-12-31 23:59:59');
    }

    private function period(Organization $organization, string $from, string $to): string
    {
        return http_build_query([
            'organization' => $organization->getId()->toString(),
            'dateFrom' => (new \DateTimeImmutable($from))->getTimestamp(),
            'dateTo' => (new \DateTimeImmutable($to))->getTimestamp(),
        ]);
    }

    private function amountOnLine(\Symfony\Component\DomCrawler\Crawler $crawler, string $line): string
    {
        $cell = $crawler->filterXPath('//td[normalize-space()="'.$line.'"]/following-sibling::td[contains(@class,"number")][1]');
        self::assertGreaterThan(0, $cell->count(), 'Missing return line '.$line);
        // Keep digits, sign and the decimal comma; the thousands separator is the formatter's business.
        $text = preg_replace('/[^0-9,\-]/', '', $cell->text()) ?? '';
        self::assertSame(1, preg_match('/^-?\d+,\d{2}$/', $text), 'No amount on line '.$line.': '.$cell->text());

        return $text;
    }

    private function bookRevenue(Organization $organization, string $date, string $sum): void
    {
        $this->client->loginUser($this->admin);
        $this->client->request('GET', '/dashboard/transaction/new');
        self::assertResponseIsSuccessful($this->failureBody());
        self::assertSame(1, preg_match('/name="transaction\[_token\]"[^>]*value="([^"]+)"/', (string) $this->client->getResponse()->getContent(), $token));

        $this->client->request('POST', '/dashboard/transaction/new', ['transaction' => [
            'organization' => $organization->getId()->toString(),
            'date' => $date,
            'debitKonto' => $this->bankKonto->getId()->toString(),
            'creditKonto' => $this->incomeKonto->getId()->toString(),
            'sum' => $sum,
            'description' => 'flat-rate-'.bin2hex(random_bytes(4)),
            'bankCost' => '',
            '_token' => $token[1],
        ]]);
        self::assertTrue($this->client->getResponse()->isRedirect(), 'Booking revenue failed: '.$this->failureBody());
    }

    private function newOrganization(?int $flatRateFromYear): Organization
    {
        $command = new CreateOrganizationCommand();
        $command->code = substr(bin2hex(random_bytes(4)), 0, 8);
        $command->name = 'Flat Rate Org '.$command->code;
        $command->shortName = 'F'.$command->code;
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

    /**
     * @return array{0: Konto, 1: Konto}
     */
    private function incomeAndBankKontos(): array
    {
        $bank = $this->findKonto(110, 11);
        $income = $this->findKonto(760, 76);
        if ($bank instanceof Konto && $income instanceof Konto) {
            return [$bank, $income];
        }

        $class1 = $this->kontoClass(1, 'Financna sredstva');
        $category11 = $class1->createCategory($this->categoryCommand(11, 'Denarna sredstva'), $this->admin);
        $bank = $category11->createKonto($this->kontoCommand(110, 'Transakcijski racun', KontoTypes::active), $this->admin);

        $class7 = $this->kontoClass(7, 'Prihodki');
        $category76 = $class7->createCategory($this->categoryCommand(76, 'Poslovni prihodki'), $this->admin);
        $income = $category76->createKonto($this->kontoCommand(760, 'Prihodki od prodaje', KontoTypes::passive), $this->admin);

        foreach ([$class1, $category11, $bank, $class7, $category76, $income] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return [$bank, $income];
    }

    private function findKonto(int $number, int $categoryNumber): ?Konto
    {
        $found = $this->em->createQuery(
            'SELECT k FROM App\Entity\Konto\Konto k JOIN k.category c WHERE k.number = :number AND c.number = :category'
        )->setParameter('number', $number)->setParameter('category', $categoryNumber)->setMaxResults(1)->getOneOrNullResult();

        return $found instanceof Konto ? $found : null;
    }

    private function kontoClass(int $number, string $name): KontoClass
    {
        $command = new class extends CreateKontoClassCommand {};
        $command->number = $number;
        $command->name = $name;
        $command->description = $name;

        return new KontoClass($command, $this->admin);
    }

    private function categoryCommand(int $number, string $name): CreateKontoCategoryCommand
    {
        $command = new class extends CreateKontoCategoryCommand {};
        $command->number = $number;
        $command->name = $name;
        $command->description = $name;

        return $command;
    }

    private function kontoCommand(int $number, string $name, int $type): CreateKontoCommand
    {
        $command = new class extends CreateKontoCommand {
            public int $type;
        };
        $command->number = $number;
        $command->name = $name;
        $command->description = $name;
        $command->isActive = true;
        $command->type = $type;

        return $command;
    }

    private function failureBody(): string
    {
        return substr(preg_replace('/\s+/', ' ', (string) $this->client->getResponse()->getContent()) ?? '', 0, 600);
    }
}
