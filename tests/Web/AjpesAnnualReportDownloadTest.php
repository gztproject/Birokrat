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
 * The statements of one business year download as an AJPES import file. The
 * export is refused, with a notice, when the subject cannot be identified,
 * the period is not one business year, or the ledger leaves something
 * unexplained; a user outside the organization gets nothing.
 */
class AjpesAnnualReportDownloadTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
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
        foreach ([110, 760, 410, 923] as $number) {
            $this->kontos[$number] = $this->konto($number);
        }
        $this->client->loginUser($this->admin);
    }

    public function testBusinessYearDownloadsAsASchemaValidAjpesFile(): void
    {
        $organization = $this->newOrganization('1234567000');
        $this->book($organization, '2025-05-01', 110, 760, '700.00');
        $this->book($organization, '2026-03-01', 110, 760, '1000.00');
        $this->book($organization, '2026-04-01', 410, 110, '300.00');

        $this->client->request('GET', '/dashboard/report/ajpes/xml?'.$this->year($organization, 2026));
        self::assertResponseIsSuccessful($this->failureBody());

        $response = $this->client->getResponse();
        self::assertStringContainsString('application/xml', (string) $response->headers->get('Content-Type'));
        self::assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('AJPES-LP-2026-1234567000.xml', (string) $response->headers->get('Content-Disposition'));

        $document = new \DOMDocument();
        self::assertTrue($document->loadXML((string) $response->getContent()));
        $previous = libxml_use_internal_errors(true);
        $valid = $document->schemaValidate(dirname(__DIR__).'/fixtures/ajpes/LP_V1_3.xsd');
        // libxml reports the schema's fixed attribute value as unimplemented, for AJPES's own sample too.
        $errors = array_filter(
            array_map(static fn (\LibXMLError $e): string => trim($e->message), libxml_get_errors()),
            static fn (string $message): bool => !str_starts_with($message, 'Unimplemented block'),
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        self::assertTrue($valid);
        self::assertSame([], $errors, implode("\n", $errors));

        $xpath = new \DOMXPath($document);
        $amount = static fn (string $aop, string $column): string => $xpath->evaluate('string(//AOP[@ID="'.$aop.'"]/PODATEK[@TIP="'.$column.'"])');
        self::assertSame('1234567000', $xpath->evaluate('string(//OSN_Maticna_stevilka)'));
        self::assertSame((string) $organization->getTaxNumber(), $xpath->evaluate('string(//OSN_Davcna_stevilka)'));
        self::assertSame('2026-01-01', $xpath->evaluate('string(//OSN_Datum_posl_zacetek)'));
        self::assertSame('2026-12-31', $xpath->evaluate('string(//OSN_Datum_posl_konec)'));
        // Balance sheet: cash, the year's result, and the earlier year's result within the capital.
        self::assertSame('1400.00', $amount('052', 'T'));
        self::assertSame('700.00', $amount('052', 'P'));
        self::assertSame('700.00', $amount('070', 'T'));
        self::assertSame('700.00', $amount('070', 'P'));
        self::assertSame('700.00', $amount('060b', 'T'));
        self::assertSame($amount('001', 'T'), $amount('055', 'T'));
        self::assertSame($amount('001', 'P'), $amount('055', 'P'));
        // Income statement: both statements carry the same result.
        self::assertSame('1000.00', $amount('111', 'T'));
        self::assertSame('700.00', $amount('111', 'P'));
        self::assertSame('300.00', $amount('134', 'T'));
        self::assertSame('700.00', $amount('182', 'T'));
        self::assertSame('12.00', $amount('189', 'T'));
    }

    public function testStatementPagesOfferTheExport(): void
    {
        $organization = $this->newOrganization('1234567000');
        $this->book($organization, '2026-03-01', 110, 760, '1000.00');

        foreach (['/dashboard/report/blianca', '/dashboard/report/turnout'] as $page) {
            $crawler = $this->client->request('GET', $page.'?'.$this->year($organization, 2026));
            self::assertResponseIsSuccessful($this->failureBody());
            $link = $crawler->filter('a[data-export="ajpes"]');
            self::assertSame(1, $link->count(), $page);
            self::assertStringContainsString('/dashboard/report/ajpes/xml', (string) $link->attr('href'));
            self::assertStringContainsString($organization->getId()->toString(), (string) $link->attr('href'));
        }
    }

    public function testOrganizationWithoutRegistrationNumberIsRefused(): void
    {
        $organization = $this->newOrganization(null);
        $this->book($organization, '2026-03-01', 110, 760, '1000.00');

        $this->client->request('GET', '/dashboard/report/ajpes/xml?'.$this->year($organization, 2026));

        $this->assertRefused('matično številko');
    }

    public function testPeriodAcrossTwoYearsIsRefused(): void
    {
        $organization = $this->newOrganization('1234567000');
        $this->book($organization, '2026-03-01', 110, 760, '1000.00');

        $this->client->request('GET', '/dashboard/report/ajpes/xml?'.$this->period($organization, '2025-07-01 00:00:00', '2026-06-30 23:59:59'));

        $this->assertRefused('v istem koledarskem letu');
    }

    public function testLedgerWithAnAccountTheFormCannotPlaceIsRefused(): void
    {
        $organization = $this->newOrganization('1234567000');
        $this->book($organization, '2026-03-01', 110, 760, '1000.00');
        $this->book($organization, '2026-03-02', 110, 923, '40.00');

        $this->client->request('GET', '/dashboard/report/ajpes/xml?'.$this->year($organization, 2026));

        $this->assertRefused('ni uravnotežena');
    }

    public function testUserOutsideTheOrganizationCannotDownloadItsReport(): void
    {
        $organization = $this->newOrganization('1234567000');
        $this->book($organization, '2026-03-01', 110, 760, '1000.00');

        $this->client->loginUser($this->outsider);
        $this->client->request('GET', '/dashboard/report/ajpes/xml?'.$this->year($organization, 2026));

        self::assertResponseRedirects();
        self::assertStringNotContainsString('1234567000', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('1000.00', (string) $this->client->getResponse()->getContent());
    }

    private function assertRefused(string $notice): void
    {
        self::assertResponseRedirects();
        self::assertStringContainsString('/dashboard/report/blianca', (string) $this->client->getResponse()->headers->get('Location'));
        $this->client->followRedirect();
        self::assertResponseIsSuccessful($this->failureBody());
        self::assertStringContainsString($notice, (string) $this->client->getResponse()->getContent());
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

    private function book(Organization $organization, string $date, int $debit, int $credit, string $sum): void
    {
        $this->client->request('GET', '/dashboard/transaction/new');
        self::assertResponseIsSuccessful($this->failureBody());
        self::assertSame(1, preg_match('/name="transaction\[_token\]"[^>]*value="([^"]+)"/', (string) $this->client->getResponse()->getContent(), $token));

        $this->client->request('POST', '/dashboard/transaction/new', ['transaction' => [
            'organization' => $organization->getId()->toString(),
            'date' => $date,
            'debitKonto' => $this->kontos[$debit]->getId()->toString(),
            'creditKonto' => $this->kontos[$credit]->getId()->toString(),
            'sum' => $sum,
            'description' => 'ajpes-'.bin2hex(random_bytes(4)),
            'bankCost' => '',
            '_token' => $token[1],
        ]]);
        self::assertTrue($this->client->getResponse()->isRedirect(), 'Booking failed: '.$this->failureBody());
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
        $classCommand->name = 'Statement class '.$classCommand->number;
        $classCommand->description = $classCommand->name;
        $class = new KontoClass($classCommand, $this->admin);

        $categoryCommand = new class extends CreateKontoCategoryCommand {};
        $categoryCommand->number = $group;
        $categoryCommand->name = 'Statement group '.$group;
        $categoryCommand->description = $categoryCommand->name;
        $category = $class->createCategory($categoryCommand, $this->admin);

        $kontoCommand = new class extends CreateKontoCommand {
            public int $type;
        };
        $kontoCommand->number = $number;
        $kontoCommand->name = 'Statement account '.$number;
        $kontoCommand->description = $kontoCommand->name;
        $kontoCommand->isActive = true;
        $kontoCommand->type = in_array($group, [76, 92], true) ? KontoTypes::passive : KontoTypes::active;
        $konto = $category->createKonto($kontoCommand, $this->admin);

        foreach ([$class, $category, $konto] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return $konto;
    }

    private function newOrganization(?string $registrationNumber): Organization
    {
        $command = new CreateOrganizationCommand();
        $command->code = substr(bin2hex(random_bytes(4)), 0, 8);
        $command->name = 'Ajpes Org '.$command->code;
        $command->shortName = 'A'.$command->code;
        $command->taxNumber = (string) random_int(10000000, 99999999);
        $command->taxable = false;
        $command->address = $this->address;
        $command->registrationNumber = $registrationNumber;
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
        return substr(preg_replace('/\s+/', ' ', (string) $this->client->getResponse()->getContent()) ?? '', 0, 600);
    }
}
