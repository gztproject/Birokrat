<?php

namespace App\Tests\Web;

use App\Entity\Equipment\CreateEquipmentItemCommand;
use App\Entity\Equipment\EquipmentItem;
use App\Entity\Organization\Organization;
use App\Entity\Settings\Modules;
use App\Entity\User\User;
use App\Tests\Support\InvoiceAuthorizationWorld;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * An organization switches modules on and off in its settings: the menu and
 * the home page follow, and what was entered stays where it was.
 */
class ModuleSwitchTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private InvoiceAuthorizationWorld $world;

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

    public function testTheMenuAndTheHomePageFollowTheSwitches(): void
    {
        $owner = $this->world->owner;
        $organizationId = $this->world->victimOrg->getId()->toString();

        // Entered before anything is switched, to see that switching does not touch it.
        $command = new CreateEquipmentItemCommand();
        $command->organization = $this->em->find(Organization::class, $organizationId);
        $command->model = 'Mixer '.$this->world->suffix;
        $command->quantity = 1;
        $item = $this->em->find(User::class, $owner->getId())->createEquipmentItem($command);
        $this->em->persist($item);
        $this->em->flush();
        $itemId = $item->getId()->toString();

        $this->client->loginUser($owner);

        // Until an organization chooses, it has what the application always had and no equipment.
        $home = $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertSame(
            ['incomingInvoice_index' => true, 'travelExpense_index' => true, 'lunchExpense_index' => true, 'equipment_index' => false, 'rentalProduct_index' => false, 'rental_index' => false, 'invoice_index' => true],
            $this->menu($home),
        );
        $this->assertSame([1, 1, 1], $this->homeParts($home));

        $this->switchModules($organizationId, [Modules::equipment]);

        $home = $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertSame(
            ['incomingInvoice_index' => false, 'travelExpense_index' => false, 'lunchExpense_index' => false, 'equipment_index' => true, 'rentalProduct_index' => true, 'rental_index' => true, 'invoice_index' => true],
            $this->menu($home),
        );
        $this->assertSame([0, 0, 0], $this->homeParts($home));
        // With both kinds of expenses off, their heading goes too.
        $this->assertStringNotContainsString($this->trans('menu.expenses'), $home->filter('nav.app-nav')->first()->text());

        // A switched-off module is hidden, not closed: its pages open, and show the way around while one is on them.
        $page = $this->client->request('GET', $this->url('incomingInvoice_index'));
        $this->assertResponseIsSuccessful();
        $this->assertTrue($this->menu($page)['incomingInvoice_index']);
        $this->assertFalse($this->menu($page)['travelExpense_index']);

        $this->switchModules($organizationId, [Modules::incomingInvoices]);

        $home = $this->client->request('GET', '/dashboard');
        $this->assertFalse($this->menu($home)['equipment_index']);
        $this->assertTrue($this->menu($home)['incomingInvoice_index']);
        $this->assertSame([1, 1, 0], [$this->homeParts($home)[0], $this->homeParts($home)[1], $this->homeParts($home)[2]]);

        // The equipment entered at the start is still there and still opens.
        $this->em->clear();
        $this->assertNotNull($this->em->find(EquipmentItem::class, $itemId));
        $page = $this->client->request('GET', '/dashboard/equipment/'.$itemId);
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Mixer '.$this->world->suffix, $page->filter('main')->text());
        $this->assertTrue($this->menu($page)['equipment_index']);

        // Switched back on, it is in the menu again with all it had.
        $this->switchModules($organizationId, [Modules::incomingInvoices, Modules::equipment]);
        $list = $this->client->request('GET', $this->url('equipment_index'));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Mixer '.$this->world->suffix, $list->filter('main')->text());
        $this->assertTrue($this->menu($this->client->request('GET', '/dashboard'))['equipment_index']);
    }

    public function testTheSwitchesOfOneOrganizationDoNotReachAnother(): void
    {
        $this->client->loginUser($this->world->owner);
        $this->switchModules($this->world->victimOrg->getId()->toString(), [Modules::equipment]);

        $this->client->loginUser($this->world->attacker);
        $home = $this->client->request('GET', '/dashboard');
        $this->assertResponseIsSuccessful();
        $this->assertFalse($this->menu($home)['equipment_index']);
        $this->assertTrue($this->menu($home)['incomingInvoice_index']);

        // Nor can a stranger flip them.
        $this->client->request('GET', '/dashboard/organization/'.$this->world->victimOrg->getId()->toString().'/settings');
        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * Saves the organization's settings with exactly these modules switched on.
     *
     * @param string[] $enabled
     */
    private function switchModules(string $organizationId, array $enabled): void
    {
        $crawler = $this->client->request('GET', '/dashboard/organization/'.$organizationId.'/settings');
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="organization_settings"]')->form();
        $boxes = $form['organization_settings[enabledModules]'];
        $this->assertCount(count(Modules::all()), $boxes);
        foreach (Modules::all() as $index => $module) {
            in_array($module, $enabled, true) ? $boxes[$index]->tick() : $boxes[$index]->untick();
        }
        $this->client->submit($form);
        $this->assertResponseRedirects();

        $this->em->clear();
        $settings = $this->em->find(Organization::class, $organizationId)->getOrganizationSettings();
        $this->assertEqualsCanonicalizing($enabled, $settings->getEnabledModules());
    }

    /**
     * Which of the sections the menu on the page links to.
     *
     * @return array<string, bool>
     */
    private function menu(Crawler $page): array
    {
        $links = $page->filter('nav.app-nav')->first()->filter('a')->extract(['href']);
        $shown = [];
        foreach (['incomingInvoice_index', 'travelExpense_index', 'lunchExpense_index', 'equipment_index', 'rentalProduct_index', 'rental_index', 'invoice_index'] as $route) {
            $shown[$route] = in_array($this->url($route), $links, true);
        }

        return $shown;
    }

    /**
     * How often the home page shows the unpaid bills, the received invoices and the travel expenses.
     *
     * @return int[]
     */
    private function homeParts(Crawler $home): array
    {
        return [
            $home->filter('a.kpi-card[href="'.$this->url('incomingInvoice_index').'"]')->count(),
            $home->filter('[data-widget-id="incoming"]')->count(),
            $home->filter('[data-widget-id="travel"]')->count(),
        ];
    }

    private function url(string $route): string
    {
        return static::getContainer()->get('router')->generate($route);
    }

    private function trans(string $key): string
    {
        return static::getContainer()->get('translator')->trans($key);
    }
}
