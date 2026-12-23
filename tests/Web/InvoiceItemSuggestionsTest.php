<?php

namespace App\Tests\Web;

use App\Entity\Invoice\CreateInvoiceCommand;
use App\Entity\Invoice\CreateInvoiceItemCommand;
use App\Entity\Invoice\Enumerators\States;
use App\Entity\Invoice\Invoice;
use App\Tests\Support\SmokeFixtures;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The invoice form offers the lines an issuer has invoiced before. Each name is offered
 * once, with the unit and price of the last invoice it was on, and an invoice that was
 * cancelled does not count.
 */
class InvoiceItemSuggestionsTest extends WebTestCase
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

    public function testEachNameIsOfferedOnceAsItWasLastInvoiced(): void
    {
        // Other tests invoice from the same organization; these names are this test's own.
        $suffix = (string) random_int(100000, 999999);
        $hosting = 'Hosting '.$suffix;
        $setup = 'Setup '.$suffix;
        $cancelledOnly = 'Cancelled '.$suffix;

        $this->invoice('2031-01-10', [[$hosting, 'x', 100], [$setup, 'h', 50]]);
        $this->invoice('2031-02-10', [[strtoupper($hosting).' ', 'mes', 120.5]]);
        $cancelled = $this->invoice('2031-03-10', [[$hosting, 'x', 999], [$cancelledOnly, 'x', 1]]);
        (new \ReflectionProperty(Invoice::class, 'state'))->setValue($cancelled, States::cancelled);
        $this->em()->flush();

        $this->client->request('POST', '/dashboard/invoice/getItemSuggestions', [
            'issuerId' => $this->fixtures['organization']->getId()->toString(),
        ]);

        $this->assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true);
        $this->assertSame('ok', $payload[0]['status']);
        $mine = array_values(array_filter(
            $payload[0]['data'],
            static fn (array $line): bool => str_contains($line['name'], $suffix),
        ));

        // The later invoice comes first and gives the name its spelling, unit and price.
        $this->assertSame([strtoupper($hosting), $setup], array_column($mine, 'name'));
        $this->assertSame(['mes', 'h'], array_column($mine, 'unit'));
        // Written as the form's price field writes it: a decimal comma in Slovenian.
        $this->assertSame(120.5, (float) str_replace(',', '.', $mine[0]['price']));
        $this->assertSame(50.0, (float) str_replace(',', '.', $mine[1]['price']));
    }

    /**
     * @param list<array{0: string, 1: string, 2: int|float}> $lines name, unit, price
     */
    private function invoice(string $dateOfIssue, array $lines): Invoice
    {
        $command = new CreateInvoiceCommand();
        $command->dateOfIssue = new \DateTime($dateOfIssue);
        $command->dateServiceRenderedFrom = new \DateTime($dateOfIssue);
        $command->dateServiceRenderedTo = new \DateTime($dateOfIssue);
        $command->dueDate = new \DateTime($dateOfIssue);
        $command->discount = 0;
        // The same shape as the fixtures' numbers: the payment reference is calculated from it.
        $command->number = 'SUG-'.random_int(100000, 999999).'-0001';
        $command->issuer = $this->fixtures['organization'];
        $command->recepient = $this->fixtures['partner'];
        $invoice = $this->fixtures['admin']->createInvoice($command);
        $this->em()->persist($invoice);

        foreach ($lines as $index => [$name, $unit, $price]) {
            $line = new CreateInvoiceItemCommand();
            $line->code = (string) ($index + 1);
            $line->name = $name;
            $line->unit = $unit;
            $line->price = $price;
            $this->em()->persist($invoice->createInvoiceItem($line));
        }
        $this->em()->flush();

        return $invoice;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
