<?php

namespace App\Tests\Unit;

use App\Entity\Geography\Address;
use App\Entity\Geography\Post;
use App\Entity\Organization\Organization;
use App\Entity\Report\FlatRateReturn;
use App\Service\Report\DddDddXmlWriter;
use App\Service\Report\FlatRateRules;
use PHPUnit\Framework\TestCase;

/**
 * eDavki rejects a file that does not match its schema, so the export is
 * checked against the schema FURS publishes.
 */
class DddDddXmlWriterTest extends TestCase
{
    private const NS = 'http://edavki.durs.si/Documents/Schemas/DDD_DDD_11.xsd';
    private const EDP = 'http://edavki.durs.si/Documents/Schemas/EDP-Common-1.xsd';

    public function testExportIsValidAgainstThePublishedSchema(): void
    {
        $document = $this->export(true, 10000000, 120000);

        $errors = $this->schemaErrors($document);
        self::assertSame([], $errors, "The export must match DDD_DDD_11.xsd:\n".implode("\n", $errors));
    }

    public function testExportWithoutAddressOrContactDetailsIsStillValid(): void
    {
        $taxpayer = $this->createStub(Organization::class);
        $taxpayer->method('getTaxNumber')->willReturn(12345678);
        $taxpayer->method('getName')->willReturn('Bare s.p.');

        $document = new \DOMDocument();
        $document->loadXML((new DddDddXmlWriter())->write(
            $taxpayer,
            new \DateTimeImmutable('2026-01-01'),
            new \DateTimeImmutable('2026-12-31'),
            false,
            new FlatRateReturn($this->rules(), 2000000),
        ));

        $errors = $this->schemaErrors($document);
        self::assertSame([], $errors, implode("\n", $errors));
    }

    public function testExportCarriesTheTaxpayerPeriodAndAmounts(): void
    {
        $xpath = $this->xpath($this->export(true, 10000000, 120000));

        self::assertSame('12345678', $xpath->evaluate('string(/d:Envelope/edp:Header/edp:taxpayer/edp:taxNumber)'));
        self::assertSame('Test & Sin s.p.', $xpath->evaluate('string(/d:Envelope/edp:Header/edp:taxpayer/edp:name)'));
        self::assertSame('1000', $xpath->evaluate('string(/d:Envelope/edp:Header/edp:taxpayer/edp:postNumber)'));
        self::assertSame('2026-01-01T00:00:00', $xpath->evaluate('string(//d:DDD_DDD/d:PeriodStart)'));
        self::assertSame('2026-12-31T00:00:00', $xpath->evaluate('string(//d:DDD_DDD/d:PeriodEnd)'));
        self::assertSame('Normirani', $xpath->evaluate('string(//d:DDD_DDD/d:VrstaOdhodkov)'));
        self::assertSame('true', $xpath->evaluate('string(//d:DDD_DDD/d:AssessmentOfTaxStatus/d:IsAssessmentOfTaxRegular)'));
        self::assertSame('true', $xpath->evaluate('string(//d:DDD_DDD/d:EnclosedAtt01n)'));
        self::assertSame('false', $xpath->evaluate('string(//d:DDD_DDD/d:EnclosedAtt01d)'));

        $expected = [
            'E10' => '100000.00', 'E130' => '100000.00', 'E500' => '48000.00', 'E510' => '52000.00',
            'E630' => '52000.00', 'E763' => '52000.00', 'E780' => '10400.00', 'E810' => '10400.00',
            'E830' => '1200.00', 'E840' => '9200.00', 'E850' => '0.00',
            'E860' => '52000.00', 'E870' => '10400.00', 'E880' => '866.67', 'E890' => '0.00',
        ];
        foreach ($expected as $element => $amount) {
            self::assertSame($amount, $xpath->evaluate('string(//d:Att01n/d:'.$element.')'), $element);
        }
    }

    public function testInsuranceStatusSetsTheInsuranceFlags(): void
    {
        $insured = $this->xpath($this->export(true, 2000000, 0));
        self::assertSame('true', $insured->evaluate('string(//d:DDD_DDD/d:SocialSecurityType1)'));
        self::assertSame('false', $insured->evaluate('string(//d:DDD_DDD/d:SocialSecurityType2)'));
        self::assertSame('true', $insured->evaluate('string(//d:DDD_DDD/d:InsuranceA)'));

        $other = $this->xpath($this->export(false, 2000000, 0));
        self::assertSame('false', $other->evaluate('string(//d:DDD_DDD/d:SocialSecurityType1)'));
        self::assertSame('true', $other->evaluate('string(//d:DDD_DDD/d:SocialSecurityType2)'));
        self::assertSame('true', $other->evaluate('string(//d:DDD_DDD/d:InsuranceB)'));
    }

    public function testATaxpayerWithoutAnEightDigitTaxNumberIsRefused(): void
    {
        $taxpayer = $this->createStub(Organization::class);
        $taxpayer->method('getTaxNumber')->willReturn(1234);

        $this->expectException(\InvalidArgumentException::class);
        (new DddDddXmlWriter())->write(
            $taxpayer,
            new \DateTimeImmutable('2026-01-01'),
            new \DateTimeImmutable('2026-12-31'),
            true,
            new FlatRateReturn($this->rules(), 0),
        );
    }

    private function export(bool $insured, int $revenue, int $advances): \DOMDocument
    {
        $post = $this->createStub(Post::class);
        $post->method('getName')->willReturn('Ljubljana');
        $post->method('getCode')->willReturn('1000');
        $address = $this->createStub(Address::class);
        $address->method('getStreetAddress')->willReturn('Testna ulica 1');
        $address->method('getPost')->willReturn($post);

        $taxpayer = $this->createStub(Organization::class);
        $taxpayer->method('getTaxNumber')->willReturn(12345678);
        $taxpayer->method('getName')->willReturn('Test & Sin s.p.');
        $taxpayer->method('getAddress')->willReturn($address);
        $taxpayer->method('getPhone')->willReturn('041 000 000');
        $taxpayer->method('getEmail')->willReturn('info@example.com');

        $xml = (new DddDddXmlWriter())->write(
            $taxpayer,
            new \DateTimeImmutable('2026-01-01'),
            new \DateTimeImmutable('2026-12-31'),
            $insured,
            new FlatRateReturn($this->rules(), $revenue, $advances),
        );

        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml), 'The export must be well-formed XML.');

        return $document;
    }

    private function rules(): FlatRateRules
    {
        return FlatRateRules::fromConfig(2026, [
            'expense_bands' => [['up_to' => 60000, 'percent' => 80]],
            'tax_bands' => [['up_to' => 72000, 'percent' => 20], ['up_to' => null, 'percent' => 35]],
        ]);
    }

    /**
     * @return string[]
     */
    private function schemaErrors(\DOMDocument $document): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $valid = $document->schemaValidate(dirname(__DIR__).'/fixtures/edavki/DDD_DDD_11.xsd');
        $errors = array_map(static fn (\LibXMLError $e): string => trim($e->message).' (line '.$e->line.')', libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $valid ? [] : ($errors ?: ['schema validation failed']);
    }

    private function xpath(\DOMDocument $document): \DOMXPath
    {
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('d', self::NS);
        $xpath->registerNamespace('edp', self::EDP);

        return $xpath;
    }
}
