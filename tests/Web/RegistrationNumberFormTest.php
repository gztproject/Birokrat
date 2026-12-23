<?php

namespace App\Tests\Web;

use App\Entity\Organization\Organization;
use App\Entity\Organization\Partner;
use App\Tests\Support\InvoiceAuthorizationWorld;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * The registration number (matična številka) an e-invoice needs is entered on
 * the organization and on the partner.
 */
class RegistrationNumberFormTest extends WebTestCase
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
            $this->world = (new InvoiceAuthorizationWorld($em, $container->get(UserPasswordHasherInterface::class)))->load();
        } catch (DbalException|\PDOException $e) {
            $this->markTestSkipped('Database is not available for application tests: '.$e->getMessage());
        }
    }

    public function testMemberEntersTheRegistrationNumberOfTheirOrganization(): void
    {
        $this->client->loginUser($this->world->owner);
        $id = $this->world->victimOrg->getId()->toString();

        $this->submit('/dashboard/organization/'.$id.'/edit', 'organization', '1234567000');

        $this->assertResponseRedirects();
        $this->assertSame('1234567000', $this->find(Organization::class, $id)->getRegistrationNumber());

        $crawler = $this->client->request('GET', '/dashboard/organization/'.$id.'/edit');
        $this->assertSame('1234567000', $crawler->filter('input[name="organization[registrationNumber]"]')->attr('value'));
    }

    public function testRegistrationNumberOfAPartnerIsEnteredOnThePartner(): void
    {
        $this->client->loginUser($this->world->admin);

        $this->submit('/dashboard/partner/'.$this->world->victimPartnerId.'/edit', 'partner', '7654321000');

        $this->assertResponseRedirects();
        $this->assertSame('7654321000', $this->find(Partner::class, $this->world->victimPartnerId)->getRegistrationNumber());
    }

    public function testPartnerIsSavedWhenAnotherPostHasAnAddressOnTheSameStreet(): void
    {
        // A second world brings its own post with an address on the same street.
        $container = static::getContainer();
        (new InvoiceAuthorizationWorld($container->get(EntityManagerInterface::class), $container->get(UserPasswordHasherInterface::class)))->load();
        $this->client->loginUser($this->world->admin);
        $before = $this->find(Partner::class, $this->world->victimPartnerId)->getAddress()->getId()->toString();

        $this->submit('/dashboard/partner/'.$this->world->victimPartnerId.'/edit', 'partner', '7654321000');

        $this->assertResponseRedirects();
        $partner = $this->find(Partner::class, $this->world->victimPartnerId);
        $this->assertSame('7654321000', $partner->getRegistrationNumber());
        $this->assertSame($before, $partner->getAddress()->getId()->toString(), 'The partner keeps its own address.');
    }

    public function testARegistrationNumberLongerThanTheColumnIsRefused(): void
    {
        $this->client->loginUser($this->world->owner);
        $id = $this->world->victimOrg->getId()->toString();

        $this->submit('/dashboard/organization/'.$id.'/edit', 'organization', str_repeat('1', 21));

        $this->assertFalse($this->client->getResponse()->isRedirection());
        $this->assertNull($this->find(Organization::class, $id)->getRegistrationNumber());
    }

    private function submit(string $url, string $formName, string $registrationNumber): void
    {
        $crawler = $this->client->request('GET', $url);
        $this->assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="'.$formName.'"]')->form();
        $values = $form->getPhpValues();
        $values[$formName]['registrationNumber'] = $registrationNumber;
        $this->client->request($form->getMethod(), $form->getUri(), $values);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function find(string $class, string $id): object
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $entity = $em->getRepository($class)->find($id);
        $this->assertNotNull($entity);

        return $entity;
    }
}
