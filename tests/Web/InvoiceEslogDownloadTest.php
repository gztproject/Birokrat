<?php

namespace App\Tests\Web;

use App\Service\Invoice\EslogInvoiceWriter;
use App\Tests\Support\InvoiceAuthorizationWorld;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An issued invoice can be downloaded as an e-SLOG 2.0 e-invoice by a member of
 * the company that issued it, and by nobody else.
 */
class InvoiceEslogDownloadTest extends WebTestCase
{
    private KernelBrowser $client;
    private InvoiceAuthorizationWorld $world;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->client = static::createClient();
            static::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeQuery('SELECT 1');
            $this->world = $this->world(false);
        } catch (DbalException|\PDOException $e) {
            $this->markTestSkipped('Database is not available for application tests: '.$e->getMessage());
        }
    }

    public function testMemberDownloadsAnIssuedInvoiceAsEslog(): void
    {
        $this->client->loginUser($this->world->owner);
        $this->client->request('GET', $this->url($this->world->victimIssuedId));

        $this->assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        $this->assertStringContainsString('xml', (string) $response->headers->get('content-type'));
        $this->assertSame(
            'attachment; filename=eslog-'.$this->world->victimIssuedNumber.'.xml',
            (string) $response->headers->get('content-disposition'),
        );

        $document = new \DOMDocument();
        $this->assertTrue($document->loadXML((string) $response->getContent()));
        $this->assertSame([], $this->schemaErrors($document));

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('e', EslogInvoiceWriter::NS);
        $seller = '/e:Invoice/e:M_INVOIC/e:G_SG2[e:S_NAD/e:D_3035="SE"]';
        $this->assertSame($this->world->victimIssuedNumber, $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:S_BGM/e:C_C106/e:D_1004)'));
        $this->assertSame($this->world->victimOrgName, $xpath->evaluate('string('.$seller.'/e:S_NAD/e:C_C080/e:D_3036)'));
        $this->assertSame('SI', $xpath->evaluate('string('.$seller.'/e:S_NAD/e:D_3207)'));
        $this->assertSame($this->world->victimTaxNumber, $xpath->evaluate('string('.$seller.'/e:G_SG3/e:S_RFF/e:C_C506[e:D_1153="AHP"]/e:D_1154)'));
        $this->assertSame($this->world->victimRegistrationNumber, $xpath->evaluate('string('.$seller.'/e:G_SG3/e:S_RFF/e:C_C506[e:D_1153="0199"]/e:D_1154)'));
        $this->assertSame($this->world->victimAccount, $xpath->evaluate('string('.$seller.'/e:S_FII/e:C_C078/e:D_3194)'));
        $this->assertSame($this->world->victimCustomer, $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:G_SG2[e:S_NAD/e:D_3035="BY"]/e:S_NAD/e:C_C080/e:D_3036)'));
        $this->assertSame($this->world->victimPrice, $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:G_SG50/e:S_MOA/e:C_C516[e:D_5025="9"]/e:D_5004)'));
        $this->assertSame('O', $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:G_SG52/e:S_TAX/e:D_5305)'));
    }

    public function testMemberDownloadsAPaidInvoiceAsEslog(): void
    {
        $this->client->loginUser($this->world->owner);
        $this->client->request('POST', '/dashboard/invoice/pay', [
            'id' => $this->world->victimIssuedId,
            'date' => '2999-12-31',
            'bankCost' => '0',
        ]);
        $this->assertResponseRedirects();

        $this->client->request('GET', $this->url($this->world->victimIssuedId));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('<Invoice xmlns="urn:eslog:2.00">', (string) $this->client->getResponse()->getContent());
    }

    public function testInvoicePageOffersTheDownloadOnlyOnceTheInvoiceIsIssued(): void
    {
        $this->client->loginUser($this->world->owner);

        $this->client->request('GET', '/dashboard/invoice/'.$this->world->victimIssuedId.'/show');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($this->url($this->world->victimIssuedId), (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/dashboard/invoice/'.$this->world->victimDraftId.'/show');
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('/eslog', (string) $this->client->getResponse()->getContent());
    }

    public function testAnInvoiceThatIsNotIssuedHasNoEslog(): void
    {
        $this->client->loginUser($this->world->owner);
        $this->client->request('GET', $this->url($this->world->victimDraftId));

        $this->assertResponseStatusCodeSame(404);
    }

    public function testStrangerCannotDownloadEslog(): void
    {
        $this->client->loginUser($this->world->attacker);
        $this->client->request('GET', $this->url($this->world->victimIssuedId));

        $status = $this->client->getResponse()->getStatusCode();
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertTrue(
            in_array($status, [403, 404], true),
            'The e-SLOG download must be rejected for a user who is not a member of the issuer. HTTP '.$status.'.'
        );
        $this->assertStringNotContainsString($this->world->victimAccount, $body);
        $this->assertStringNotContainsString($this->world->victimCustomer, $body);
    }

    public function testStrangerCannotLearnWhetherAnotherCompanysInvoiceIsIssued(): void
    {
        $this->client->loginUser($this->world->attacker);

        $this->client->request('GET', $this->url($this->world->victimDraftId));
        $draft = $this->client->getResponse()->getStatusCode();
        $this->client->request('GET', $this->url($this->world->victimIssuedId));
        $issued = $this->client->getResponse()->getStatusCode();

        $this->assertSame($issued, $draft);
        $this->assertSame(403, $draft);
    }

    public function testAnonymousEslogDownloadRedirectsToLogin(): void
    {
        $this->client->request('GET', $this->url($this->world->victimIssuedId));

        $this->assertResponseRedirects();
        $this->assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * Birokrat charges no VAT on invoices, so a company registered for VAT gets
     * an explanation on the invoice page instead of a file.
     */
    public function testAnIssuerRegisteredForVatIsToldWhyThereIsNoFile(): void
    {
        $world = $this->world(true);
        $this->client->loginUser($world->owner);
        $this->client->request('GET', $this->url($world->victimIssuedId));

        $this->assertResponseRedirects();
        $this->assertStringContainsString('/dashboard/invoice/'.$world->victimIssuedId.'/show', (string) $this->client->getResponse()->headers->get('Location'));

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        $translator = static::getContainer()->get(TranslatorInterface::class);
        $this->assertStringContainsString(
            $translator->trans('invoice.eslog.vat_registered_issuer', [], null, $this->client->getRequest()->getLocale()),
            html_entity_decode((string) $this->client->getResponse()->getContent()),
        );
    }

    private function world(bool $vatRegistered): InvoiceAuthorizationWorld
    {
        $container = static::getContainer();
        $world = new InvoiceAuthorizationWorld(
            $container->get(EntityManagerInterface::class),
            $container->get(UserPasswordHasherInterface::class),
        );
        $world->issuersVatRegistered = $vatRegistered;

        return $world->load();
    }

    private function url(string $invoiceId): string
    {
        return '/dashboard/invoice/'.$invoiceId.'/eslog';
    }

    /**
     * @return string[]
     */
    private function schemaErrors(\DOMDocument $document): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $valid = $document->schemaValidate(dirname(__DIR__).'/fixtures/eslog/eSLOG20_INVOIC_v200.xsd');
        $errors = array_map(static fn (\LibXMLError $e): string => trim($e->message).' (line '.$e->line.')', libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $valid ? [] : ($errors ?: ['schema validation failed']);
    }
}
