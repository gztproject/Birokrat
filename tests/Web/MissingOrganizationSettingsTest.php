<?php

namespace App\Tests\Web;

use App\Entity\Invoice\CreateInvoiceCommand;
use App\Entity\Invoice\CreateInvoiceItemCommand;
use App\Entity\Invoice\Enumerators\States;
use App\Entity\Invoice\Invoice;
use App\Entity\LunchExpense\LunchExpense;
use App\Entity\Organization\CreateOrganizationCommand;
use App\Entity\Organization\Organization;
use App\Tests\Support\SmokeFixtures;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * An organization that has not chosen its booking accounts yet is an ordinary
 * state for a new organization. Booking for it must explain what is missing
 * and point to the settings; it must not end in an error page, and it must not
 * save half of the document.
 */
class MissingOrganizationSettingsTest extends WebTestCase
{
    private KernelBrowser $client;
    private array $fixtures = [];
    private Organization $bare;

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
        $this->bare = $this->organizationWithoutBookingSettings();
        // The page under test is rendered, so let a failure show as a 500 response.
        $this->client->catchExceptions(true);
    }

    public function testMealFormStaysOpenAndPointsToTheSettings(): void
    {
        $this->client->loginUser($this->fixtures['user']);
        $crawler = $this->client->request('GET', '/dashboard/lunchExpense/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="lunch_expense"]')->form();
        $form['lunch_expense[organization]']->select((string) $this->bare->getId());
        $form['lunch_expense[date]'] = '2031-05-06';
        $form['lunch_expense[sum]'] = '7.5';
        $crawler = $this->client->submit($form);

        $this->assertResponseIsSuccessful();
        $notice = $crawler->filter('[data-missing-settings]');
        $this->assertCount(1, $notice, 'The form explains what the organization lacks.');
        $this->assertStringContainsString($this->bare->getName(), $notice->text());
        $this->assertSame(
            '/dashboard/organization/'.$this->bare->getId().'/settings',
            $notice->filter('a')->attr('href'),
        );
        // What was typed is still there, and nothing was saved.
        $this->assertSame((string) $this->bare->getId(), $crawler->filter('form[name="lunch_expense"]')->form()['lunch_expense[organization]']->getValue());
        $this->assertSame(0, $this->em()->getRepository(LunchExpense::class)->count(['organization' => $this->bare]));
    }

    public function testIssuingFromTheDialogAnswersWithTheReasonAndLeavesTheInvoiceAlone(): void
    {
        $invoice = $this->draftInvoice();
        $this->client->loginUser($this->fixtures['user']);

        $this->client->request('POST', '/dashboard/invoice/issue', [
            'id' => (string) $invoice->getId(),
            'date' => '2031-05-06',
        ], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);

        $this->assertResponseStatusCodeSame(422);
        $answer = json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('organization_settings_missing', $answer['error']);
        $this->assertStringContainsString($this->bare->getName(), $answer['message']);
        $this->assertSame('/dashboard/organization/'.$this->bare->getId().'/settings', $answer['settingsUrl']);
        $this->assertNotSame('', $answer['settingsLabel']);

        $this->em()->clear();
        $this->assertSame(States::new, $this->em()->find(Invoice::class, $invoice->getId())->getState());
    }

    public function testAPlainPostIsSentToTheSettingsWithTheReason(): void
    {
        $invoice = $this->draftInvoice();
        $this->client->loginUser($this->fixtures['user']);

        $this->client->request('POST', '/dashboard/invoice/issue', [
            'id' => (string) $invoice->getId(),
            'date' => '2031-05-06',
        ]);

        $this->assertResponseRedirects('/dashboard/organization/'.$this->bare->getId().'/settings', 303);
        $crawler = $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($this->bare->getName(), $crawler->filter('.messages .alert-warning')->text());
    }

    /** A new organization as the application creates it: settings exist, no accounts or rates are chosen. */
    private function organizationWithoutBookingSettings(): Organization
    {
        $admin = $this->fixtures['admin'];
        $suffix = (string) random_int(100000, 999999);

        $command = new CreateOrganizationCommand();
        $command->code = 'B'.$suffix;
        $command->name = 'Bare '.$suffix;
        $command->shortName = 'Bare'.$suffix;
        $command->taxNumber = '11223344';
        $command->taxable = true;
        $command->address = $this->fixtures['organization']->getAddress();
        $command->accountNumber = 'SI56031001001001234';
        $command->bic = 'LJBASI2X';
        $organization = $admin->createOrganization($command);
        $this->fixtures['user']->addOrganization($organization, $admin);

        $this->em()->persist($organization);
        $this->em()->persist($organization->getOrganizationSettings());
        $this->em()->flush();

        return $organization;
    }

    private function draftInvoice(): Invoice
    {
        $admin = $this->fixtures['admin'];

        $command = new CreateInvoiceCommand();
        $command->dateOfIssue = new \DateTime('today');
        $command->dateServiceRenderedFrom = new \DateTime('-7 days');
        $command->dateServiceRenderedTo = new \DateTime('-1 days');
        $command->dueDate = new \DateTime('+10 days');
        $command->discount = 0;
        // After the prefix, digits only: the payment reference is computed from them.
        $command->number = 'BARE-'.random_int(100000, 999999).'-0001';
        $command->issuer = $this->bare;
        $command->recepient = $this->fixtures['partner'];
        $invoice = $admin->createInvoice($command);

        $item = new CreateInvoiceItemCommand();
        $item->code = '1';
        $item->name = 'Consulting';
        $item->quantity = 1;
        $item->unit = 'x';
        $item->price = 100;
        $item->discount = 0;
        $invoiceItem = $invoice->createInvoiceItem($item);

        $this->em()->persist($invoice);
        $this->em()->persist($invoiceItem);
        $this->em()->flush();

        return $invoice;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
