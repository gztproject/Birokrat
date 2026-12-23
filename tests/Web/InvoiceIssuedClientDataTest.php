<?php

namespace App\Tests\Web;

use App\Entity\Geography\CreateAddressCommand;
use App\Entity\Geography\CreateCountryCommand;
use App\Entity\Geography\CreatePostCommand;
use App\Entity\Invoice\Enumerators\States;
use App\Entity\Invoice\Invoice;
use App\Entity\Organization\Organization;
use App\Entity\Organization\Partner;
use App\Entity\Organization\UpdateOrganizationCommand;
use App\Entity\Organization\UpdatePartnerCommand;
use App\Entity\User\User;
use App\Service\Invoice\EslogInvoiceWriter;
use App\Tests\Support\InvoiceAuthorizationWorld;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * An issued invoice keeps its own copy of the client: name, address, country,
 * tax number and registration number as they were on the day of issue. Later
 * changes to the partner do not reach it, and its page shows the copy.
 */
class InvoiceIssuedClientDataTest extends WebTestCase
{
    private KernelBrowser $client;
    private InvoiceAuthorizationWorld $world;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->client = static::createClient();
            $container = static::getContainer();
            $em = $container->get(EntityManagerInterface::class);
            $em->getConnection()->executeQuery('SELECT 1');
            $world = new InvoiceAuthorizationWorld($em, $container->get(UserPasswordHasherInterface::class));
            $world->issuersVatRegistered = false;
            $this->world = $world->load();
        } catch (DbalException|\PDOException $e) {
            $this->markTestSkipped('Database is not available for application tests: '.$e->getMessage());
        }
    }

    public function testIssuingCopiesTheClientAsItIsThatDay(): void
    {
        // The draft was written before the client had a registration number.
        $this->assertNull($this->invoice($this->world->victimDraftId)->getRecepientRegistrationNumber());
        $this->changeClient(static function (UpdatePartnerCommand $c): void {
            $c->registrationNumber = '5555555000';
        });

        $this->issueTheDraft();

        $invoice = $this->invoice($this->world->victimDraftId);
        $partner = $invoice->getRecepient();
        $this->assertSame($this->world->victimCustomer, $invoice->getRecepientName());
        $this->assertSame($partner->getAddress()->getFullAddress(), $invoice->getRecepientAddress());
        $this->assertStringStartsWith('Trg 1, ', $invoice->getRecepientAddress());
        $this->assertSame('SI', $invoice->getRecepientCountryCode());
        $this->assertSame($partner->getFullTaxNumber(), $invoice->getRecepientTaxNumber());
        $this->assertSame('5555555000', $invoice->getRecepientRegistrationNumber());
    }

    public function testLaterChangesToTheClientDoNotReachAnIssuedInvoice(): void
    {
        $this->changeClient(static function (UpdatePartnerCommand $c): void {
            $c->registrationNumber = '5555555000';
        });
        $this->issueTheDraft();
        $issued = $this->invoice($this->world->victimDraftId);
        $copy = $this->clientCopy($issued);

        $this->changeClient(function (UpdatePartnerCommand $c, User $admin, EntityManagerInterface $em): void {
            $c->name = 'Renamed Customer GmbH';
            $c->taxNumber = 'U7654321';
            $c->registrationNumber = '9999999000';
            $c->address = $this->addressInAustria($admin, $em);
        });

        $invoice = $this->invoice($this->world->victimDraftId);
        $partner = $invoice->getRecepient();
        $this->assertSame('Renamed Customer GmbH', $partner->getName(), 'The partner itself did change.');
        $this->assertSame('AT', $partner->getAddress()->getPost()->getCountry()->getA2());
        $this->assertSame('9999999000', $partner->getRegistrationNumber());

        $this->assertSame($copy, $this->clientCopy($invoice));
        $this->assertSame($this->world->victimCustomer, $invoice->getRecepientName());
        $this->assertSame('SI', $invoice->getRecepientCountryCode());
        $this->assertSame('5555555000', $invoice->getRecepientRegistrationNumber());

        // The e-invoice is written from the copy, so it still names the client of that day.
        $this->client->loginUser($this->world->owner);
        $this->client->request('GET', '/dashboard/invoice/'.$this->world->victimDraftId.'/eslog');
        $this->assertResponseIsSuccessful();
        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML((string) $this->client->getResponse()->getContent()));
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('e', EslogInvoiceWriter::NS);
        $buyer = '/e:Invoice/e:M_INVOIC/e:G_SG2[e:S_NAD/e:D_3035="BY"]';
        $this->assertSame($this->world->victimCustomer, $xpath->evaluate('string('.$buyer.'/e:S_NAD/e:C_C080/e:D_3036)'));
        $this->assertSame('SI', $xpath->evaluate('string('.$buyer.'/e:S_NAD/e:D_3207)'));
        $this->assertSame('5555555000', $xpath->evaluate('string('.$buyer.'/e:G_SG3/e:S_RFF/e:C_C506[e:D_1153="0199"]/e:D_1154)'));
    }

    public function testPayingAnInvoiceLeavesItsCopyOfTheClientAlone(): void
    {
        $this->issueTheDraft();
        $copy = $this->clientCopy($this->invoice($this->world->victimDraftId));
        $this->changeClient(static function (UpdatePartnerCommand $c): void {
            $c->name = 'Renamed Customer d.o.o.';
            $c->registrationNumber = '9999999000';
        });

        $this->client->loginUser($this->world->owner);
        $this->client->request('POST', '/dashboard/invoice/pay', [
            'id' => $this->world->victimDraftId,
            'date' => '2999-12-31',
            'bankCost' => '0',
        ]);
        $this->assertResponseRedirects();

        $invoice = $this->invoice($this->world->victimDraftId);
        $this->assertSame(States::paid, $invoice->getState());
        $this->assertSame($copy, $this->clientCopy($invoice));
    }

    public function testThePageOfAnIssuedInvoiceShowsTheClientAndTheIssuerOfThatDay(): void
    {
        $this->issueTheDraft();
        $this->changeClient(function (UpdatePartnerCommand $c, User $admin, EntityManagerInterface $em): void {
            $c->name = 'Renamed Customer GmbH';
            $c->shortName = 'RenamedShort';
            $c->taxNumber = 'U7654321';
            $c->address = $this->addressInAustria($admin, $em);
        });
        $this->changeIssuer('Renamed Issuer d.o.o.', 'SI56999999999999999');

        $this->client->loginUser($this->world->owner);
        $crawler = $this->client->request('GET', '/dashboard/invoice/'.$this->world->victimDraftId.'/show');
        $this->assertResponseIsSuccessful();

        $client = $crawler->filter('#invoiceData')->text();
        $this->assertStringContainsString($this->world->victimCustomer, $client);
        $this->assertStringContainsString('Trg 1', $client);
        $this->assertStringContainsString('Slovenija', $client);
        $this->assertStringNotContainsString('Renamed', $client);
        $this->assertStringNotContainsString('Graben 1', $client);
        $this->assertStringNotContainsString('U7654321', $client);

        $issuer = $crawler->filter('#head')->text();
        $this->assertStringContainsString($this->world->victimOrgName, $issuer);
        $this->assertStringContainsString($this->world->victimAccount, $issuer);
        $this->assertStringNotContainsString('Renamed Issuer', $issuer);
        $this->assertStringNotContainsString('SI56999999999999999', $issuer);
    }

    public function testThePageOfADraftFollowsTheClientAndTheIssuerAsTheyAreNow(): void
    {
        $this->changeClient(function (UpdatePartnerCommand $c, User $admin, EntityManagerInterface $em): void {
            $c->shortName = 'RenamedShort';
            $c->taxNumber = 'U7654321';
            $c->address = $this->addressInAustria($admin, $em);
        });
        $this->changeIssuer('Renamed Issuer d.o.o.', 'SI56999999999999999');

        $this->client->loginUser($this->world->owner);
        $crawler = $this->client->request('GET', '/dashboard/invoice/'.$this->world->victimDraftId.'/show');
        $this->assertResponseIsSuccessful();

        $client = $crawler->filter('#invoiceData')->text();
        $this->assertStringContainsString('RenamedShort', $client);
        $this->assertStringContainsString('Graben 1', $client);
        $this->assertStringContainsString('U7654321', $client);
        $this->assertStringNotContainsString('Trg 1', $client);

        $issuer = $crawler->filter('#head')->text();
        $this->assertStringContainsString('Renamed Issuer d.o.o.', $issuer);
        $this->assertStringContainsString('SI56999999999999999', $issuer);
    }

    private function issueTheDraft(): void
    {
        $this->client->loginUser($this->world->owner);
        $this->client->request('POST', '/dashboard/invoice/issue', [
            'id' => $this->world->victimDraftId,
            'date' => '2999-12-31',
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(States::issued, $this->invoice($this->world->victimDraftId)->getState());
    }

    /**
     * @return array<string, string|null>
     */
    private function clientCopy(Invoice $invoice): array
    {
        return [
            'name' => $invoice->getRecepientName(),
            'address' => $invoice->getRecepientAddress(),
            'countryCode' => $invoice->getRecepientCountryCode(),
            'taxNumber' => $invoice->getRecepientTaxNumber(),
            'registrationNumber' => $invoice->getRecepientRegistrationNumber(),
        ];
    }

    /**
     * @param callable(UpdatePartnerCommand, User, EntityManagerInterface): void $change
     */
    private function changeClient(callable $change): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $partner = $em->find(Partner::class, $this->world->victimPartnerId);
        $admin = $em->find(User::class, $this->world->admin->getId());
        $this->assertInstanceOf(Partner::class, $partner);
        $this->assertInstanceOf(User::class, $admin);

        $command = new UpdatePartnerCommand();
        $change($command, $admin, $em);
        $partner->update($command, $admin);
        $em->flush();
    }

    private function changeIssuer(string $name, string $accountNumber): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $issuer = $em->find(Organization::class, $this->world->victimOrg->getId());
        $admin = $em->find(User::class, $this->world->admin->getId());
        $this->assertInstanceOf(Organization::class, $issuer);
        $this->assertInstanceOf(User::class, $admin);

        $command = new UpdateOrganizationCommand();
        $command->name = $name;
        $command->accountNumber = $accountNumber;
        $issuer->update($command, $admin);
        $em->flush();
    }

    private function addressInAustria(User $admin, EntityManagerInterface $em): object
    {
        $countryCommand = new CreateCountryCommand();
        $countryCommand->name = 'Avstrija';
        $countryCommand->nameInt = 'Austria';
        $countryCommand->A2 = 'AT';
        $countryCommand->A3 = 'AUT';
        $countryCommand->N3 = 40;
        $country = $admin->createCountry($countryCommand);

        $postCommand = new CreatePostCommand();
        $postCommand->code = '1010';
        $postCommand->codeInternational = 'AT-1010';
        $postCommand->name = 'Wien';
        $post = $country->createPost($postCommand, $admin);

        $addressCommand = new CreateAddressCommand();
        $addressCommand->line1 = 'Graben 1';
        $addressCommand->line2 = '';
        $address = $post->createAddress($addressCommand, $admin);

        $em->persist($country);
        $em->persist($post);
        $em->persist($address);

        return $address;
    }

    private function invoice(string $id): Invoice
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $invoice = $em->find(Invoice::class, $id);
        $this->assertInstanceOf(Invoice::class, $invoice);

        return $invoice;
    }
}
