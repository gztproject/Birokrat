<?php

namespace App\Tests\Web;

use App\Tests\Support\SmokeFixtures;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The organization and partner pages share templates that build their translation keys from
 * the entity name ('delete_' ~ entity ~ '_modal.title'). Such keys are invisible to a search
 * for literal keys, so a missing one shows up only as raw text on the page.
 */
class OrganizationPageTranslationTest extends WebTestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function builtKeys(): iterable
    {
        foreach (['organization', 'partner'] as $entity) {
            $keys = [
                'delete_'.$entity.'_modal.title',
                'delete_'.$entity.'_modal.body',
                'label.delete_'.$entity,
                'action.delete_'.$entity,
                'action.create_'.$entity,
                'title.'.$entity.'_new',
                'label.save_'.$entity,
                'label.'.$entity.'Data',
                $entity.'.no_'.$entity.'s_found',
            ];
            foreach ($keys as $key) {
                foreach (['sl', 'en'] as $locale) {
                    yield $key.' ('.$locale.')' => [$key, $locale];
                }
            }
        }
    }

    #[DataProvider('builtKeys')]
    public function testKeyBuiltFromTheEntityNameIsTranslated(string $key, string $locale): void
    {
        self::bootKernel();
        $translator = static::getContainer()->get(TranslatorInterface::class);

        $this->assertNotSame($key, $translator->trans($key, [], null, $locale));
    }

    public function testOrganizationPageShowsNoRawKeys(): void
    {
        $client = static::createClient();
        try {
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $em->getConnection()->executeQuery('SELECT 1');
        } catch (DbalException|\PDOException $e) {
            $this->markTestSkipped('Database is not available for application tests: '.$e->getMessage());
        }
        $fixtures = (new SmokeFixtures($em, static::getContainer()->get(UserPasswordHasherInterface::class)))->load();
        $client->loginUser($fixtures['user']);

        $client->request('GET', '/dashboard/organization/'.$fixtures['organization']->getId());

        $this->assertResponseIsSuccessful();
        $body = (string) $client->getResponse()->getContent();
        $this->assertStringNotContainsString('delete_organization_modal.', $body);
        $this->assertStringNotContainsString('label.delete_organization', $body);
        $this->assertStringNotContainsString('label.organizationData', $body);
    }
}
