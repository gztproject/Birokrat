<?php

namespace App\Tests\Web;

use App\Entity\Invoice\CreateInvoiceCommand;
use App\Entity\Invoice\CreateInvoiceItemCommand;
use App\Entity\Invoice\Invoice;
use App\Tests\Support\SmokeFixtures;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Lines moved in the invoice form keep their field names and get new codes: the code is
 * the place of a line on the invoice. Saving has to store that order, and a form that
 * comes back with an error has to list the lines in it. The form's script numbers the
 * lines as they are listed, so a form listing them as before would undo the move.
 */
class InvoiceFormLineOrderTest extends WebTestCase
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
        $this->client->loginUser($this->fixtures['admin']);
    }

    public function testMovedLinesAreSavedInTheirNewOrder(): void
    {
        $invoice = $this->draftWithLines('First', 'Second', 'Third');

        $form = $this->editForm($invoice);
        // "Third" moved to the top.
        $form['invoice[invoiceItemCommands][0][code]'] = '2';
        $form['invoice[invoiceItemCommands][1][code]'] = '3';
        $form['invoice[invoiceItemCommands][2][code]'] = '1';
        $this->client->submit($form);

        $this->assertResponseRedirects();
        $this->em()->clear();
        $saved = $this->em()->getRepository(Invoice::class)->find($invoice->getId());
        $this->assertSame(['Third', 'First', 'Second'], $this->names($saved));
    }

    public function testFormShownAgainListsMovedLinesInTheirNewOrder(): void
    {
        // Twelve lines: line 10 must come after line 9, not after line 1.
        $names = array_map(static fn (int $i): string => 'Line '.$i, range(1, 12));
        $invoice = $this->draftWithLines(...$names);

        $form = $this->editForm($invoice);
        // The last line moved to the top, the others one place down.
        for ($key = 0; $key < 11; $key++) {
            $form['invoice[invoiceItemCommands]['.$key.'][code]'] = (string) ($key + 2);
        }
        $form['invoice[invoiceItemCommands][11][code]'] = '1';
        $form['invoice[invoiceItemCommands][0][price]'] = 'not a number';
        $crawler = $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $shown = $crawler->filter('tr.invoice-item input[name$="[name]"]')->each(
            static fn (Crawler $field): string => (string) $field->attr('value'),
        );
        $this->assertSame(['Line 12', ...array_slice($names, 0, 11)], $shown);
    }

    private function draftWithLines(string ...$names): Invoice
    {
        $command = new CreateInvoiceCommand();
        $command->dateOfIssue = new \DateTime('today');
        $command->dateServiceRenderedFrom = new \DateTime('-7 days');
        $command->dateServiceRenderedTo = new \DateTime('-1 days');
        $command->dueDate = new \DateTime('+10 days');
        $command->discount = 0;
        // The same shape as the fixtures' numbers: the payment reference is calculated from it.
        $command->number = 'ORD-'.random_int(100000, 999999).'-0001';
        $command->issuer = $this->fixtures['organization'];
        $command->recepient = $this->fixtures['partner'];
        $invoice = $this->fixtures['admin']->createInvoice($command);
        $this->em()->persist($invoice);

        foreach ($names as $index => $name) {
            $line = new CreateInvoiceItemCommand();
            $line->code = (string) ($index + 1);
            $line->name = $name;
            $line->price = 10;
            $this->em()->persist($invoice->createInvoiceItem($line));
        }
        $this->em()->flush();

        return $invoice;
    }

    private function editForm(Invoice $invoice): \Symfony\Component\DomCrawler\Form
    {
        $crawler = $this->client->request('GET', '/dashboard/invoice/'.$invoice->getId().'/edit');
        $this->assertResponseIsSuccessful();

        return $crawler->filter('form[name="invoice"]')->form();
    }

    /** @return list<string> */
    private function names(Invoice $invoice): array
    {
        return array_values(array_map(
            static fn ($line): string => $line->getName(),
            $invoice->getInvoiceItems()->toArray(),
        ));
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
