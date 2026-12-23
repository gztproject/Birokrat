<?php

namespace App\Tests\Web;

use App\Tests\Support\SmokeFixtures;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Every form that asks for a post renders its select so that the browser can turn it into a search field:
 * with the select-typeahead controller, and with options that carry the code and the name to search in.
 */
class PostTypeaheadTest extends WebTestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function addressForms(): iterable
    {
        yield 'new partner' => ['/dashboard/partner/new', 'select[name$="[address][post]"]'];
        yield 'new organization' => ['/dashboard/organization/new', 'select[name$="[address][post]"]'];
    }

    #[DataProvider('addressForms')]
    public function testAddressFormOffersThePostAsSearchField(string $url, string $selector): void
    {
        [$client, $fixtures] = $this->signedIn('admin');

        $crawler = $client->request('GET', $url);

        $this->assertResponseIsSuccessful();
        $select = $crawler->filter($selector);
        $this->assertCount(1, $select);
        $this->assertStringContainsString('select-typeahead', (string) $select->attr('data-controller'));
        $this->assertNotSame('', (string) $select->attr('data-select-typeahead-no-results-value'));
        $this->assertNotSame('label.no_matches', $select->attr('data-select-typeahead-no-results-value'));
        $post = $fixtures['partner']->getAddress()->getPost();
        $option = $select->filter('option[value="'.$post->getId().'"]');
        $this->assertSame($post->getCode().' '.$post->getName(), trim($option->text()));
    }

    public function testTravelStopsOfferThePostAsSearchFieldAndKeepThePlaceNameForTheDistanceLookup(): void
    {
        [$client, $fixtures] = $this->signedIn('user');

        $crawler = $client->request('GET', '/dashboard/travelExpense/new');

        $this->assertResponseIsSuccessful();
        // A new claim has no stops yet: every row is built in the browser from the prototype.
        $prototype = new Crawler((string) $crawler->filter('[data-prototype]')->attr('data-prototype'));
        $select = $prototype->filter('select[name$="[post]"]');
        $this->assertCount(1, $select);
        $this->assertStringContainsString('select-typeahead', (string) $select->attr('data-controller'));
        // The template's own attributes are kept next to the controller.
        $this->assertStringContainsString('travel-form#fillDistance', (string) $select->attr('data-action'));

        $post = $fixtures['partner']->getAddress()->getPost();
        $option = $select->filter('option[value="'.$post->getId().'"]');
        $this->assertSame($post->getCode().' '.$post->getName(), trim($option->text()));
        $this->assertSame($post->getName(), $option->attr('data-name'));
    }

    /**
     * @return array{0: KernelBrowser, 1: array<string, mixed>}
     */
    private function signedIn(string $who): array
    {
        $client = static::createClient();
        try {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->getConnection()->executeQuery('SELECT 1');
        } catch (DbalException|\PDOException $e) {
            $this->markTestSkipped('Database is not available for application tests: '.$e->getMessage());
        }
        $fixtures = (new SmokeFixtures($em, static::getContainer()->get(UserPasswordHasherInterface::class)))->load();
        $client->loginUser($fixtures[$who]);

        return [$client, $fixtures];
    }
}
