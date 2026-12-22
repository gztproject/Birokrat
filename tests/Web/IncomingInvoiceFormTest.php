<?php

namespace App\Tests\Web;

use App\Entity\IncomingInvoice\CreateIncomingInvoiceCommand;
use App\Entity\IncomingInvoice\IncomingInvoice;
use App\Tests\Support\SmokeFixtures;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The received-invoice form opens as "paid on receipt" with the due date hidden.
 * What the user leaves out in either mode is asked for on the form; it must not
 * reach the booking or the database and fail there.
 */
class IncomingInvoiceFormTest extends WebTestCase
{
    private KernelBrowser $client;
    private array $fixtures = [];

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->client = static::createClient();
            $this->em()->getConnection()->executeQuery('SELECT 1');
        } catch (DbalException|\PDOException $e) {
            $this->markTestSkipped('Database is not available for application tests: '.$e->getMessage());
        }

        $this->fixtures = (new SmokeFixtures(
            $this->em(),
            static::getContainer()->get(UserPasswordHasherInterface::class),
        ))->load();
        $this->client->loginUser($this->fixtures['user']);
    }

    public function testPaidOnReceiptAsksForThePaymentMethod(): void
    {
        $number = 'IN-'.random_int(100000, 999999);

        $crawler = $this->submit($number, paidOnSpot: true);

        $this->assertResponseIsSuccessful();
        $this->assertFieldHasError($crawler, 'incoming_invoice_paymentMethod');
        $this->assertNull($this->em()->getRepository(IncomingInvoice::class)->findOneBy(['number' => $number]));
    }

    public function testNotPaidOnReceiptAsksForTheDueDate(): void
    {
        $number = 'IN-'.random_int(100000, 999999);

        $crawler = $this->submit($number, paidOnSpot: false);

        $this->assertResponseIsSuccessful();
        $this->assertFieldHasError($crawler, 'incoming_invoice_dueDate');
        $this->assertNull($this->em()->getRepository(IncomingInvoice::class)->findOneBy(['number' => $number]));
    }

    /**
     * A copy is always saved as received and unpaid. Its form must show the due date and must
     * not offer "paid on receipt", which would be ignored.
     */
    public function testCopyFormShowsTheDueDateAndDoesNotOfferPaidOnReceipt(): void
    {
        $command = new CreateIncomingInvoiceCommand();
        $command->issuer = $this->fixtures['partner'];
        $command->recepient = $this->fixtures['organization'];
        $command->number = 'IN-'.random_int(100000, 999999);
        $command->dateOfIssue = new \DateTime('2031-05-06');
        $command->dueDate = new \DateTime('2031-05-21');
        $command->price = 12.5;
        $original = $this->fixtures['user']->createIncomingInvoice($command);
        $this->em()->persist($original);
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/dashboard/incomingInvoice/'.$original->getId().'/clone');

        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="incoming_invoice"]');
        $this->assertSame('false', $form->attr('data-incoming-form-preset-value'));
        $this->assertCount(0, $form->filter('[name="incoming_invoice[paidOnSpot]"]'));
        $this->assertCount(0, $form->filter('[name="incoming_invoice[paymentMethod]"]'));
        $this->assertCount(0, $form->filter('[name="incoming_invoice[bankCost]"]'));
        $this->assertSame('2031-05-21', $form->filter('[name="incoming_invoice[dueDate]"]')->attr('value'));
    }

    public function testNewFormStartsAsPaidOnReceipt(): void
    {
        $crawler = $this->client->request('GET', '/dashboard/incomingInvoice/new');

        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="incoming_invoice"]');
        $this->assertSame('true', $form->attr('data-incoming-form-preset-value'));
        $this->assertCount(1, $form->filter('[name="incoming_invoice[paidOnSpot]"]'));
        $this->assertCount(1, $form->filter('[name="incoming_invoice[paymentMethod]"]'));
    }

    private function submit(string $number, bool $paidOnSpot): Crawler
    {
        $crawler = $this->client->request('GET', '/dashboard/incomingInvoice/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="incoming_invoice"]')->form();
        $form['incoming_invoice[number]'] = $number;
        $form['incoming_invoice[dateOfIssue]'] = '2031-05-06';
        $form['incoming_invoice[price]'] = '12.5';
        if ($paidOnSpot) {
            $form['incoming_invoice[paidOnSpot]']->tick();
        } else {
            $form['incoming_invoice[paidOnSpot]']->untick();
        }

        return $this->client->submit($form);
    }

    private function assertFieldHasError(Crawler $crawler, string $fieldId): void
    {
        $field = $crawler->filter('#'.$fieldId);
        $this->assertCount(1, $field);
        $this->assertStringContainsString('is-invalid', (string) $field->attr('class'), 'The field is marked as the one to fix.');
        $this->assertGreaterThan(0, $crawler->filter('.invalid-feedback')->count());
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
