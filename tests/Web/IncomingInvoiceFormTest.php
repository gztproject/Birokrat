<?php

namespace App\Tests\Web;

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
