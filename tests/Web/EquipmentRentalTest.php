<?php

namespace App\Tests\Web;

use App\Entity\Equipment\CreateEquipmentItemCommand;
use App\Entity\Equipment\EquipmentItem;
use App\Entity\Invoice\Invoice;
use App\Entity\Organization\CreatePartnerCommand;
use App\Entity\Organization\Organization;
use App\Entity\Organization\Partner;
use App\Entity\Rental\CreateRentalCommand;
use App\Entity\Rental\CreateRentalLineCommand;
use App\Entity\Rental\CreateRentalProductCommand;
use App\Entity\Rental\Enumerators\States;
use App\Entity\Rental\Rental;
use App\Entity\Rental\RentalProduct;
use App\Entity\User\User;
use App\Tests\Support\InvoiceAuthorizationWorld;
use App\Tests\Support\SpreadsheetFile;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The equipment register, the rental price list and rentals, as a member of
 * the organization uses them, and closed to a user of another organization.
 */
class EquipmentRentalTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private InvoiceAuthorizationWorld $world;
    /** @var string[] */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->client = static::createClient();
            $this->em = static::getContainer()->get(EntityManagerInterface::class);
            $this->em->getConnection()->executeQuery('SELECT 1');
        } catch (DbalException|\PDOException $e) {
            $this->markTestSkipped('Database is not available for application tests: '.$e->getMessage());
        }

        $this->world = (new InvoiceAuthorizationWorld(
            $this->em,
            static::getContainer()->get(UserPasswordHasherInterface::class),
        ))->load();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testRegisterIsImportedFromASpreadsheetOnce(): void
    {
        $this->client->loginUser($this->world->owner);
        $organizationId = $this->world->victimOrg->getId()->toString();
        $suffix = $this->world->suffix;

        $path = $this->files[] = SpreadsheetFile::write([
            ['Številka', 'Proizvajalec', 'Model', 'S/N', 'Kategorija', 'Datum nabave', 'Nabavna cena', 'Komentar', 'Odpis'],
            [null, 'Shure', 'SM58 '.$suffix, '/', 'Mikrofoni', new \DateTime('2017-04-06'), 105.5, null, null],
            [null, 'Cordial', 'XLR 10M '.$suffix.' 12kos', '/', 'Kabli', new \DateTime('2017-04-06'), 96, null, null],
            [null, 'Bose', 'L1 Pro '.$suffix, 'B123', 'Zvočniki', new \DateTime('today'), 1899, null, null],
            [null, 'Zoom', 'H4n '.$suffix, 'Z9', 'Snemalnik', new \DateTime('2015-01-10'), 250, 'crknil', new \DateTime('2023-02-01')],
            [null, null, null, null, null, null, 2350.5, null, null],
        ], 'ods');

        $this->import('/dashboard/equipment/import', $organizationId, $path);
        $this->assertResponseIsSuccessful();
        $this->assertSame(4, $this->rows(EquipmentItem::class, 'organization'));

        // The same file again adds nothing.
        $this->import('/dashboard/equipment/import', $organizationId, $path);
        $this->assertResponseIsSuccessful();
        $this->assertSame(4, $this->rows(EquipmentItem::class, 'organization'));

        $cables = $this->em->getRepository(EquipmentItem::class)->findOneBy(['model' => 'XLR 10M '.$suffix]);
        $this->assertInstanceOf(EquipmentItem::class, $cables);
        $this->assertSame(12, $cables->getQuantity());
        $this->assertNull($cables->getSerialNumber());
        $this->assertNull($cables->getDepreciationRate());
        $speaker = $this->em->getRepository(EquipmentItem::class)->findOneBy(['model' => 'L1 Pro '.$suffix]);
        $this->assertSame(50.0, $speaker->getDepreciationRate());
        $this->assertSame(949.5, $speaker->getBookValue());

        // What is in use is listed; what is written off only when asked for.
        $this->client->request('GET', '/dashboard/equipment');
        $this->assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('SM58 '.$suffix, $body);
        $this->assertStringContainsString('L1 Pro '.$suffix, $body);
        $this->assertStringNotContainsString('H4n '.$suffix, $body);
        // 1 + 12 + 1 pieces bought for 105,50 + 96 + 1899; only the speaker is still worth something.
        $this->assertMatchesRegularExpression('/2\X100,50/u', $body);
        $this->assertStringContainsString('949,50', $body);

        $this->client->request('GET', '/dashboard/equipment?status=writtenOff');
        $this->assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('H4n '.$suffix, $body);
        $this->assertStringNotContainsString('SM58 '.$suffix, $body);

        $this->client->request('GET', '/dashboard/equipment?q='.rawurlencode('B123').'&category='.rawurlencode('Zvočniki'));
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('L1 Pro '.$suffix, $body);
        $this->assertStringNotContainsString('SM58 '.$suffix, $body);

        $this->client->request('GET', '/dashboard/equipment?partial=1');
        $this->assertResponseIsSuccessful();
        $partial = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertArrayHasKey('rows', $partial);
        $this->assertArrayHasKey('cards', $partial);
    }

    public function testEquipmentIsEnteredWrittenOffAndRestored(): void
    {
        $this->client->loginUser($this->world->owner);
        $organizationId = $this->world->victimOrg->getId()->toString();
        $number = 'INV-'.$this->world->suffix;

        $item = $this->submitEquipment($organizationId, $number, 'Mixer '.$this->world->suffix, '1200,00');
        $this->assertInstanceOf(EquipmentItem::class, $item, 'The equipment was not saved.');
        $this->assertSame($number, $item->getInventoryNumber());
        $this->assertSame(1200.0, $item->getPurchasePrice());
        $this->assertSame(50.0, $item->getDepreciationRate());
        $id = $item->getId()->toString();

        // An inventory number is given out once per organization.
        $this->assertNull($this->submitEquipment($organizationId, $number, 'Second mixer '.$this->world->suffix, '10'));
        $this->assertSame(1, $this->rows(EquipmentItem::class, 'organization'));

        $crawler = $this->client->request('GET', '/dashboard/equipment/'.$id);
        $this->assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="token"]')->first()->attr('value');

        $this->client->request('POST', '/dashboard/equipment/'.$id.'/writeOff', ['token' => $token, 'date' => '', 'reason' => 'x']);
        $this->assertResponseRedirects('/dashboard/equipment/'.$id);
        $this->assertFalse($this->reload(EquipmentItem::class, $id)->isWrittenOff(), 'A write-off needs its date.');

        $this->client->request('POST', '/dashboard/equipment/'.$id.'/writeOff', ['token' => $token, 'date' => '2026-11-30', 'reason' => 'ukradeno']);
        $this->assertResponseRedirects('/dashboard/equipment/'.$id);
        $item = $this->reload(EquipmentItem::class, $id);
        $this->assertTrue($item->isWrittenOff());
        $this->assertSame('2026-11-30', $item->getWrittenOffOn()->format('Y-m-d'));
        $this->assertSame('ukradeno', $item->getWriteOffReason());

        $this->client->request('GET', '/dashboard/equipment/'.$id);
        $this->assertResponseIsSuccessful();

        $this->client->request('POST', '/dashboard/equipment/'.$id.'/restore', ['token' => $token]);
        $this->assertResponseRedirects('/dashboard/equipment/'.$id);
        $this->assertFalse($this->reload(EquipmentItem::class, $id)->isWrittenOff());

        $this->client->request('POST', '/dashboard/equipment/'.$id.'/delete', ['token' => 'wrong']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNotNull($this->reload(EquipmentItem::class, $id));

        $this->client->request('POST', '/dashboard/equipment/'.$id.'/delete', ['token' => $token]);
        $this->assertResponseRedirects('/dashboard/equipment');
        $this->assertNull($this->reload(EquipmentItem::class, $id));
    }

    public function testPriceListIsImportedWithWhatIsHiredFromAPartner(): void
    {
        $this->client->loginUser($this->world->owner);
        $organization = $this->world->victimOrg;
        $supplier = $this->supplier('Hire '.$this->world->suffix, 'HIRE'.$this->world->suffix);

        $path = $this->files[] = SpreadsheetFile::write([
            [null, 'Oprema', 'Vrednost', 'kos', '%', 'Najemnina 1. dan', 'Dodatni dan'],
            [$organization->getShortName(), 'Speaker', 1899, 2, 0.05, 95, 19],
            [null, 'Stand', 150, 4, null, null, null],
            ['HIRE'.$this->world->suffix, 'Truss 2m', 300, 10, null, 15, 3],
            ['Nobody '.$this->world->suffix, 'Ghost', 10, 1, null, 5, 1],
        ], 'xlsx');

        $this->import('/dashboard/rental/priceList/import', $organization->getId()->toString(), $path);
        $this->assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Nobody '.$this->world->suffix, $body, 'An owner that is not a partner is named.');

        $products = $this->em->getRepository(RentalProduct::class)->findBy(['organization' => $organization], ['name' => 'ASC']);
        $this->assertSame(['Speaker', 'Truss 2m'], array_map(static fn (RentalProduct $p) => $p->getName(), $products));
        [$speaker, $truss] = $products;
        $this->assertFalse($speaker->isCrossRent());
        $this->assertSame(2, $speaker->getQuantity());
        $this->assertSame(95.0, $speaker->getPriceFirstDay());
        $this->assertSame(19.0, $speaker->getPriceExtraDay());
        $this->assertTrue($truss->isCrossRent());
        $this->assertSame($supplier->getId()->toString(), $truss->getSupplier()->getId()->toString());
        $this->assertSame(15.0, $truss->getPriceFirstDay());

        $this->import('/dashboard/rental/priceList/import', $organization->getId()->toString(), $path);
        $this->assertSame(2, $this->rows(RentalProduct::class, 'organization'));

        $this->client->request('GET', '/dashboard/rental/priceList');
        $this->assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertStringContainsString('Speaker', $body);
        $this->assertStringContainsString('Hire '.$this->world->suffix, $body);
    }

    public function testRentalFromQuoteToInvoice(): void
    {
        $this->client->loginUser($this->world->owner);
        $organization = $this->world->victimOrg;
        $organizationId = $organization->getId()->toString();
        $supplier = $this->supplier('Hire '.$this->world->suffix, 'HIRE'.$this->world->suffix);

        // The price list, through its form: two speakers of our own and truss hired from a partner.
        $speakerId = $this->submitProduct($organizationId, ['name' => 'Speaker', 'quantity' => '2', 'priceFirstDay' => '80', 'perDay' => '1', 'active' => '1']);
        $trussId = $this->submitProduct($organizationId, [
            'name' => 'Truss 2m', 'supplier' => $supplier->getId()->toString(), 'quantity' => '', 'priceFirstDay' => '15', 'priceExtraDay' => '3',
            'supplierPriceFirstDay' => '10', 'supplierPriceExtraDay' => '2', 'perDay' => '1', 'active' => '1',
        ]);
        $speaker = $this->reload(RentalProduct::class, $speakerId);
        $this->assertSame(16.0, $speaker->getPriceExtraDay(), 'A further day defaults to a fifth of the first.');
        $this->assertTrue($this->reload(RentalProduct::class, $trussId)->isCrossRent());

        $this->assertSame(2, $this->free($organizationId, $speakerId, '2031-05-08', '2031-05-10'));

        $rentalId = $this->submitRental($organizationId, '2031-05-08', '2031-05-10', [
            ['product' => $speakerId, 'name' => '', 'quantity' => '2', 'unit' => '', 'priceFirstDay' => '', 'priceExtraDay' => '', 'discount' => '0'],
            ['product' => '', 'name' => 'Prevoz', 'quantity' => '100', 'unit' => 'km', 'priceFirstDay' => '0,5', 'priceExtraDay' => '', 'discount' => '0'],
            ['product' => $trussId, 'name' => '', 'quantity' => '4', 'unit' => '', 'priceFirstDay' => '', 'priceExtraDay' => '', 'discount' => '0'],
        ]);
        $rental = $this->reload(Rental::class, $rentalId);
        $this->assertSame(States::quote, $rental->getState());
        $this->assertSame(3, $rental->getDays());
        // Numbered within the organization and the year it was written in.
        $year = (new \DateTime())->format('Y');
        $this->assertSame($year.'-0001', $rental->getNumber());
        // 2 x (80 + 2 x 16) + 100 x 0,50 + 4 x (15 + 2 x 3)
        $this->assertSame(358.0, $rental->getTotal());
        $this->assertSame(56.0, $rental->getCrossRent()[0]['cost']);

        $crawler = $this->client->request('GET', '/dashboard/rental/'.$rentalId);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('358,00', $crawler->filter('[data-rental-total]')->text());
        $this->assertSelectorExists('[data-rental-cross-rent]');
        $this->assertSelectorNotExists('[data-rental-shortages]');
        $token = (string) $crawler->filter('input[name="token"]')->first()->attr('value');

        // A quote prints as a quote; nothing has been handed over yet, so there is no reverz to sign.
        $this->assertSame($year.'-0001', $crawler->filter('[data-rental-number]')->text());
        $this->assertSame(['quote'], $crawler->filter('[data-rental-document]')->extract(['data-rental-document']));
        $this->assertPdf('/dashboard/rental/'.$rentalId.'/document/quote', $year.'-0001.pdf');
        foreach (['handover', 'return'] as $kind) {
            $this->client->request('GET', '/dashboard/rental/'.$rentalId.'/document/'.$kind);
            $this->assertResponseStatusCodeSame(404, $kind);
        }
        $this->client->request('GET', '/dashboard/rental/'.$rentalId.'/document/invoice');
        $this->assertResponseStatusCodeSame(404);

        // A quote holds nothing; a confirmed rental does, on its own days only.
        $this->assertSame(2, $this->free($organizationId, $speakerId, '2031-05-08', '2031-05-10'));
        $this->client->request('POST', '/dashboard/rental/'.$rentalId.'/invoice', ['token' => $token]);
        $this->assertResponseRedirects('/dashboard/rental/'.$rentalId);
        $this->assertNull($this->reload(Rental::class, $rentalId)->getInvoice(), 'A quote is not invoiced.');

        $this->client->request('POST', '/dashboard/rental/'.$rentalId.'/confirm', ['token' => $token]);
        $this->assertResponseRedirects('/dashboard/rental/'.$rentalId);
        $this->assertSame(States::confirmed, $this->reload(Rental::class, $rentalId)->getState());
        $crawler = $this->client->request('GET', '/dashboard/rental/'.$rentalId);
        $this->assertSame(['quote', 'handover', 'return'], $crawler->filter('[data-rental-document]')->extract(['data-rental-document']));
        foreach (['quote', 'handover', 'return'] as $kind) {
            $this->assertPdf('/dashboard/rental/'.$rentalId.'/document/'.$kind, $year.'-0001.pdf');
        }
        $this->assertSame(0, $this->free($organizationId, $speakerId, '2031-05-10', '2031-05-12'));
        $this->assertSame(2, $this->free($organizationId, $speakerId, '2031-05-11', '2031-05-12'));
        $this->assertSame(2, $this->free($organizationId, $speakerId, '2031-05-08', '2031-05-10', $rentalId));

        // A second rental on the same days is warned about, not refused.
        $secondId = $this->submitRental($organizationId, '2031-05-10', '2031-05-10', [
            ['product' => $speakerId, 'name' => '', 'quantity' => '1', 'unit' => '', 'priceFirstDay' => '', 'priceExtraDay' => '', 'discount' => '0'],
        ]);
        $this->assertSame($year.'-0002', $this->reload(Rental::class, $secondId)->getNumber());
        $crawler = $this->client->request('GET', '/dashboard/rental/'.$secondId);
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-rental-shortages]');
        $secondToken = (string) $crawler->filter('input[name="token"]')->first()->attr('value');
        $this->client->request('GET', '/dashboard/rental/'.$rentalId);
        $this->assertSelectorNotExists('[data-rental-shortages]');

        // Confirmed all the same, the two hold more than there is: nothing is free, and never less than nothing.
        $this->client->request('POST', '/dashboard/rental/'.$secondId.'/confirm', ['token' => $secondToken]);
        $this->assertResponseRedirects('/dashboard/rental/'.$secondId);
        $this->assertSame(0, $this->free($organizationId, $speakerId, '2031-05-10', '2031-05-10'));
        $this->client->request('GET', '/dashboard/rental/'.$rentalId);
        $this->assertSelectorExists('[data-rental-shortages]');
        // Cancelling gives the equipment back.
        $this->client->request('POST', '/dashboard/rental/'.$secondId.'/cancel', ['token' => $secondToken]);
        $this->assertResponseRedirects('/dashboard/rental/'.$secondId);
        $this->assertSame(States::cancelled, $this->reload(Rental::class, $secondId)->getState());
        $this->assertSame(2, $this->free($organizationId, $speakerId, '2031-05-10', '2031-05-10', $rentalId));
        $this->client->request('GET', '/dashboard/rental/'.$rentalId);
        $this->assertSelectorNotExists('[data-rental-shortages]');

        // The edit form shows the rental as it is and saves a change.
        $crawler = $this->client->request('GET', '/dashboard/rental/'.$rentalId.'/edit');
        $this->assertResponseIsSuccessful();
        $this->assertCount(3, $crawler->filter('tr.rental-line'));
        $form = $crawler->filter('form[name="rental"]')->form();
        $values = $form->getPhpValues();
        $values['rental']['discount'] = '10';
        $this->client->request('POST', $form->getUri(), $values);
        $this->assertResponseRedirects('/dashboard/rental/'.$rentalId);
        $rental = $this->reload(Rental::class, $rentalId);
        $this->assertCount(3, $rental->getLines());
        $this->assertSame(322.2, $rental->getTotal());

        $this->client->request('POST', '/dashboard/rental/'.$rentalId.'/invoice', ['token' => $token]);
        $this->assertResponseRedirects();
        $rental = $this->reload(Rental::class, $rentalId);
        $invoice = $rental->getInvoice();
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertStringContainsString('/dashboard/invoice/'.$invoice->getId()->toString(), (string) $this->client->getResponse()->headers->get('Location'));
        $this->assertSame($organizationId, $invoice->getIssuer()->getId()->toString());
        $this->assertSame($this->world->victimPartnerId, $invoice->getRecepient()->getId()->toString());
        $items = $invoice->getInvoiceItems()->toArray();
        $this->assertCount(3, $items);
        $this->assertStringStartsWith('Speaker', $items[0]->getName());
        $this->assertEquals(2, $items[0]->getQuantity());
        $this->assertEquals(112, $items[0]->getPrice());
        $this->assertSame('Prevoz', $items[1]->getName());
        $this->assertEquals(0.5, $items[1]->getPrice());
        $this->assertEquals(21, $items[2]->getPrice());
        // The rental's 10 % discount; an invoice keeps it as a fraction.
        $this->assertEquals(0.1, $invoice->getDiscount());
        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();

        // With an invoice the rental is locked: no second invoice, no edit, no cancelling.
        $this->client->request('POST', '/dashboard/rental/'.$rentalId.'/invoice', ['token' => $token]);
        $this->assertResponseRedirects('/dashboard/rental/'.$rentalId);
        $this->assertSame($invoice->getId()->toString(), $this->reload(Rental::class, $rentalId)->getInvoice()->getId()->toString());
        $this->client->request('GET', '/dashboard/rental/'.$rentalId.'/edit');
        $this->assertResponseRedirects('/dashboard/rental/'.$rentalId);
        $this->client->request('POST', '/dashboard/rental/'.$rentalId.'/cancel', ['token' => $token]);
        $this->assertResponseRedirects('/dashboard/rental/'.$rentalId);
        $this->assertSame(States::confirmed, $this->reload(Rental::class, $rentalId)->getState());

        // Brought back a day early: the last day is free again.
        $this->client->request('POST', '/dashboard/rental/'.$rentalId.'/return', ['token' => $token, 'date' => '2031-05-09']);
        $this->assertResponseRedirects('/dashboard/rental/'.$rentalId);
        $rental = $this->reload(Rental::class, $rentalId);
        $this->assertSame(States::returned, $rental->getState());
        $this->assertSame('2031-05-09', $rental->getReturnedOn()->format('Y-m-d'));
        $this->assertSame(2, $this->free($organizationId, $speakerId, '2031-05-10', '2031-05-10'));
        $this->assertSame(0, $this->free($organizationId, $speakerId, '2031-05-09', '2031-05-10'));

        $this->client->request('GET', '/dashboard/rental/'.$rentalId);
        $this->assertResponseIsSuccessful();
        $this->client->request('GET', '/dashboard/rental');
        $this->assertResponseIsSuccessful();
        $this->client->request('GET', '/dashboard/rental?show=all&partial=1');
        $this->assertResponseIsSuccessful();
        $this->assertArrayHasKey('rows', json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testRentalFormRefusesWhatCannotBePriced(): void
    {
        $this->client->loginUser($this->world->owner);
        $organizationId = $this->world->victimOrg->getId()->toString();
        $line = ['product' => '', 'name' => 'Lamp', 'quantity' => '1', 'unit' => '', 'priceFirstDay' => '10', 'priceExtraDay' => '', 'discount' => '0'];

        $this->assertNull($this->submitRental($organizationId, '2031-06-10', '2031-06-08', [$line]), 'A rental that ends before it starts was saved.');
        $this->assertNull($this->submitRental($organizationId, '2031-06-08', '2031-06-10', [['name' => ''] + $line]), 'A line without a name was saved.');
        $this->assertNull($this->submitRental($organizationId, '2031-06-08', '2031-06-10', [['priceFirstDay' => ''] + $line]), 'A line without a price was saved.');
        $this->assertNull($this->submitRental($organizationId, '2031-06-08', '2031-06-10', []), 'A rental without lines was saved.');
        $this->assertSame(0, $this->rows(Rental::class, 'organization'));

        $this->assertNotNull($this->submitRental($organizationId, '2031-06-08', '2031-06-10', [$line]));
    }

    public function testAnotherOrganizationsUserIsLockedOut(): void
    {
        $owner = $this->world->owner;
        $organization = $this->world->victimOrg;
        $organizationId = $organization->getId()->toString();
        $marker = 'Secret rig '.$this->world->suffix;

        $productCommand = new CreateRentalProductCommand();
        $productCommand->organization = $organization;
        $productCommand->name = $marker;
        $productCommand->quantity = 1;
        $productCommand->priceFirstDay = 80;
        $product = $owner->createRentalProduct($productCommand);

        $itemCommand = new CreateEquipmentItemCommand();
        $itemCommand->organization = $organization;
        $itemCommand->model = $marker;
        $itemCommand->purchasePrice = 900;
        $itemCommand->purchaseDate = new \DateTime('today');
        $itemCommand->rentalProduct = $product;
        $item = $owner->createEquipmentItem($itemCommand);

        $lineCommand = new CreateRentalLineCommand();
        $lineCommand->product = $product;
        $rentalCommand = new CreateRentalCommand();
        $rentalCommand->organization = $organization;
        $rentalCommand->client = $this->em->find(Partner::class, $this->world->victimPartnerId);
        $rentalCommand->title = $marker;
        $rentalCommand->dateFrom = new \DateTime('2031-07-01');
        $rentalCommand->dateTo = new \DateTime('2031-07-02');
        $rentalCommand->lineCommands = [$lineCommand];
        $rental = $owner->createRental($rentalCommand);
        $rental->assignNumber('2031-0001');
        $rental->confirm($owner);

        $this->em->persist($product);
        $this->em->persist($item);
        $this->em->persist($rental);
        $this->em->flush();
        [$productId, $itemId, $rentalId] = [$product->getId()->toString(), $item->getId()->toString(), $rental->getId()->toString()];

        $this->client->loginUser($this->world->attacker);
        $attackerOrganizationId = $this->world->attackerOrg->getId()->toString();

        foreach ([
            '/dashboard/equipment/'.$itemId,
            '/dashboard/equipment/'.$itemId.'/edit',
            '/dashboard/rental/priceList/'.$productId.'/edit',
            '/dashboard/rental/'.$rentalId,
            '/dashboard/rental/'.$rentalId.'/edit',
            '/dashboard/rental/'.$rentalId.'/document/quote',
            '/dashboard/rental/'.$rentalId.'/document/handover',
            '/dashboard/rental/'.$rentalId.'/document/return',
        ] as $url) {
            $this->client->request('GET', $url);
            $this->assertResponseStatusCodeSame(403, $url);
            $this->assertStringNotContainsString($marker, (string) $this->client->getResponse()->getContent(), $url);
        }

        foreach (['/dashboard/equipment', '/dashboard/equipment?status=all&partial=1', '/dashboard/rental/priceList?inactive=1', '/dashboard/rental?show=all', '/dashboard/rental/new', '/dashboard/equipment/new'] as $url) {
            $this->client->request('GET', $url);
            $this->assertResponseIsSuccessful($url);
            $this->assertStringNotContainsString($marker, (string) $this->client->getResponse()->getContent(), $url);
        }

        foreach ([
            '/dashboard/equipment/'.$itemId.'/writeOff' => ['date' => '2031-01-01'],
            '/dashboard/equipment/'.$itemId.'/delete' => [],
            '/dashboard/rental/'.$rentalId.'/cancel' => [],
            '/dashboard/rental/'.$rentalId.'/return' => ['date' => '2031-07-02'],
            '/dashboard/rental/'.$rentalId.'/invoice' => [],
        ] as $url => $fields) {
            $this->client->request('POST', $url, $fields + ['token' => 'x']);
            $this->assertResponseStatusCodeSame(403, $url);
        }

        $this->client->request('GET', '/dashboard/rental/availability?organization='.$organizationId.'&from=2031-07-01&to=2031-07-02');
        $this->assertResponseStatusCodeSame(403);

        // Neither can the other organization's price-list item be put on a rental or on equipment of one's own.
        $this->assertNull($this->submitRental($attackerOrganizationId, '2031-07-01', '2031-07-02', [
            ['product' => $productId, 'name' => '', 'quantity' => '1', 'unit' => '', 'priceFirstDay' => '', 'priceExtraDay' => '', 'discount' => '0'],
        ]));
        $this->assertNull($this->submitRental($organizationId, '2031-07-01', '2031-07-02', [
            ['product' => '', 'name' => 'Lamp', 'quantity' => '1', 'unit' => '', 'priceFirstDay' => '10', 'priceExtraDay' => '', 'discount' => '0'],
        ]));
        $this->assertNull($this->submitEquipment($attackerOrganizationId, null, 'Borrowed', '10', $productId));
        $this->assertNull($this->submitEquipment($organizationId, null, 'Planted', '10'));

        $this->em->clear();
        $item = $this->em->find(EquipmentItem::class, $itemId);
        $this->assertNotNull($item);
        $this->assertFalse($item->isWrittenOff());
        $rental = $this->em->find(Rental::class, $rentalId);
        $this->assertSame(States::confirmed, $rental->getState());
        $this->assertNull($rental->getInvoice());
        $this->assertSame(1, $this->rows(Rental::class, 'organization'));
        $this->assertSame(1, $this->rows(EquipmentItem::class, 'organization'));
        $this->assertSame(0, $this->rows(Rental::class, 'organization', $this->world->attackerOrg));
        $this->assertSame(0, $this->rows(EquipmentItem::class, 'organization', $this->world->attackerOrg));
    }

    public function testAnonymousVisitorsAreSentToTheLogin(): void
    {
        foreach (['/dashboard/equipment', '/dashboard/equipment/import', '/dashboard/rental', '/dashboard/rental/priceList', '/dashboard/rental/availability', '/dashboard/rental/00000000-0000-0000-0000-000000000000/document/quote'] as $url) {
            $this->client->request('GET', $url);
            $this->assertResponseRedirects(null, null, $url);
        }
    }

    private function import(string $url, string $organizationId, string $path): void
    {
        $crawler = $this->client->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="spreadsheet_import"]')->form();
        $form['spreadsheet_import[organization]']->setValue($organizationId);
        $form['spreadsheet_import[file]']->upload($path);
        $this->client->submit($form);
    }

    /**
     * @return EquipmentItem|null the saved equipment, or null when the form refused it
     */
    private function submitEquipment(string $organizationId, ?string $inventoryNumber, string $model, string $price, string $productId = ''): ?EquipmentItem
    {
        $crawler = $this->client->request('GET', '/dashboard/equipment/new');
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="equipment_item"]')->form();
        $values = $form->getPhpValues();
        $values['equipment_item'] = [
            'organization' => $organizationId,
            'inventoryNumber' => (string) $inventoryNumber,
            'manufacturer' => 'Maker',
            'model' => $model,
            'serialNumber' => '',
            'category' => 'Mešalna miza',
            'quantity' => '1',
            'purchaseDate' => (new \DateTime('today'))->format('Y-m-d'),
            'purchasePrice' => $price,
            'depreciationRate' => '',
            'rentalProduct' => $productId,
            'note' => '',
        ] + $values['equipment_item'];
        $this->client->request('POST', $form->getUri(), $values);

        if (!$this->client->getResponse()->isRedirect()) {
            return null;
        }
        $this->em->clear();

        return $this->em->getRepository(EquipmentItem::class)->findOneBy(['model' => $model], ['createdOn' => 'DESC']);
    }

    /**
     * @return string the id of the new price-list item
     */
    private function submitProduct(string $organizationId, array $fields): string
    {
        $crawler = $this->client->request('GET', '/dashboard/rental/priceList/new');
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="rental_product"]')->form();
        $values = $form->getPhpValues();
        $token = $values['rental_product']['_token'];
        $values['rental_product'] = $fields + [
            'organization' => $organizationId, 'supplier' => '', 'unit' => 'kos', 'quantity' => '', 'replacementValue' => '',
            'priceExtraDay' => '', 'supplierPriceFirstDay' => '', 'supplierPriceExtraDay' => '', 'note' => '', '_token' => $token,
        ];
        $this->client->request('POST', $form->getUri(), $values);
        $this->assertResponseRedirects('/dashboard/rental/priceList', null, 'The price-list item was not saved.');
        $this->em->clear();
        $product = $this->em->getRepository(RentalProduct::class)->findOneBy(['organization' => $organizationId, 'name' => $fields['name']]);
        $this->assertInstanceOf(RentalProduct::class, $product);

        return $product->getId()->toString();
    }

    /**
     * @return string|null the id of the new rental, or null when the form refused it
     */
    private function submitRental(string $organizationId, string $from, string $to, array $lines): ?string
    {
        $crawler = $this->client->request('GET', '/dashboard/rental/new');
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="rental"]')->form();
        $values = $form->getPhpValues();
        $values['rental'] = [
            'organization' => $organizationId,
            'client' => $this->world->victimPartnerId,
            'title' => 'Event '.$this->world->suffix,
            'dateFrom' => $from,
            'dateTo' => $to,
            'discount' => '0',
            'note' => '',
            'lineCommands' => $lines,
            '_token' => $values['rental']['_token'],
        ];
        $this->client->request('POST', $form->getUri(), $values);

        $location = (string) $this->client->getResponse()->headers->get('Location');
        if (!$this->client->getResponse()->isRedirect() || !preg_match('#/dashboard/rental/([0-9a-f-]{36})$#', $location, $m)) {
            return null;
        }

        return $m[1];
    }

    private function assertPdf(string $url, string $fileNameEnd): void
    {
        $this->client->request('GET', $url);
        $response = $this->client->getResponse();
        $this->assertSame(200, $response->getStatusCode(), $url);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'), $url);
        $this->assertStringStartsWith('%PDF', (string) $response->getContent(), $url);
        $this->assertMatchesRegularExpression('/^inline; filename="?[a-z-]+-'.preg_quote($fileNameEnd, '/').'"?$/', (string) $response->headers->get('Content-Disposition'), $url);
    }

    private function free(string $organizationId, string $productId, string $from, string $to, ?string $except = null): ?int
    {
        $this->client->request('GET', '/dashboard/rental/availability', array_filter([
            'organization' => $organizationId, 'from' => $from, 'to' => $to, 'except' => $except,
        ]));
        $this->assertResponseIsSuccessful();
        $free = json_decode((string) $this->client->getResponse()->getContent(), true)['free'];

        return isset($free[$productId]) ? (int) $free[$productId] : null;
    }

    private function supplier(string $name, string $shortName): Partner
    {
        $client = $this->em->find(Partner::class, $this->world->victimPartnerId);
        $command = new CreatePartnerCommand();
        $command->code = 'H'.substr($this->world->suffix, 0, 6);
        $command->name = $name;
        $command->shortName = $shortName;
        $command->taxNumber = (string) random_int(10000000, 99999999);
        $command->taxable = true;
        $command->address = $client->getAddress();
        $command->isClient = false;
        $command->isSupplier = true;
        $supplier = $this->world->admin->createPartner($command);
        $this->em->persist($supplier);
        $this->em->flush();

        return $supplier;
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T|null
     */
    private function reload(string $class, string $id): ?object
    {
        $this->em->clear();

        return $this->em->find($class, $id);
    }

    private function rows(string $class, string $field, ?Organization $organization = null): int
    {
        return $this->em->getRepository($class)->count([$field => $organization ?? $this->world->victimOrg]);
    }
}
