<?php

namespace App\Tests\Unit;

use App\Entity\Organization\Organization;
use App\Entity\Report\Bilanca;
use App\Entity\Report\Turnout;
use App\Service\Report\AjpesAnnualReportWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The AJPES portal checks an imported annual report against its schema, so
 * the export is validated against the schema AJPES publishes.
 */
class AjpesAnnualReportWriterTest extends TestCase
{
    public function testExportIsValidAgainstThePublishedSchema(): void
    {
        $errors = $this->schemaErrors($this->export());

        self::assertSame([], $errors, "The export must match LP_V1_3.xsd:\n".implode("\n", $errors));
    }

    public function testSchemaCheckStillCatchesADocumentThatBreaksTheSchema(): void
    {
        $document = $this->export();
        $document->getElementsByTagName('OSN_Racunovodimo')->item(0)->nodeValue = '7';

        self::assertNotSame([], $this->schemaErrors($document));
    }

    public function testExportIdentifiesTheSoleTraderAndTheBusinessYear(): void
    {
        $xpath = new \DOMXPath($this->export());

        self::assertSame('LP', $xpath->evaluate('string(/AjpesDokument/Ident/@Vrsta)'));
        self::assertSame('2027-02-10', $xpath->evaluate('string(/AjpesDokument/Ident/Datum)'));
        self::assertSame('09:30:00', $xpath->evaluate('string(/AjpesDokument/Ident/Ura)'));
        self::assertSame('SP', $xpath->evaluate('string(/AjpesDokument/Osnovni_podatki/@vrstaPoslovnegaSubjekta)'));
        self::assertSame('1234567000', $xpath->evaluate('string(//OSN_Maticna_stevilka)'));
        self::assertSame('12345678', $xpath->evaluate('string(//OSN_Davcna_stevilka)'));
        self::assertSame('Test & Sin s.p.', $xpath->evaluate('string(//OSN_Ime)'));
        self::assertSame('2026-01-01', $xpath->evaluate('string(//OSN_Datum_posl_zacetek)'));
        self::assertSame('2026-12-31', $xpath->evaluate('string(//OSN_Datum_posl_konec)'));
        self::assertSame('2', $xpath->evaluate('string(//OSN_Racunovodimo)'));
    }

    public function testEveryLineCarriesTheCurrentAndThePreviousYear(): void
    {
        $xpath = new \DOMXPath($this->export());

        $ids = [];
        foreach ($xpath->query('/AjpesDokument/Podatki/AOP') as $line) {
            $ids[] = $line->getAttribute('ID');
            self::assertSame(1, $xpath->query('PODATEK[@TIP="T"]', $line)->length, $line->getAttribute('ID'));
            self::assertSame(1, $xpath->query('PODATEK[@TIP="P"]', $line)->length, $line->getAttribute('ID'));
            self::assertSame(2, $xpath->query('PODATEK', $line)->length, $line->getAttribute('ID'));
        }
        self::assertSame(array_merge(AjpesAnnualReportWriter::BALANCE_SHEET, AjpesAnnualReportWriter::INCOME_STATEMENT), $ids);
        self::assertCount(93, $ids);
    }

    public function testAmountsAreWrittenWithADecimalPointAndNoSeparators(): void
    {
        $xpath = new \DOMXPath($this->export());
        $amount = static fn (string $aop, string $column): string => $xpath->evaluate('string(//AOP[@ID="'.$aop.'"]/PODATEK[@TIP="'.$column.'"])');

        self::assertSame('12345.67', $amount('052', 'T'));
        self::assertSame('2000.00', $amount('052', 'P'));
        self::assertSame('-100.50', $amount('060b', 'T'));
        self::assertSame('12345.67', $amount('001', 'T'));
        self::assertSame('10000.10', $amount('111', 'T'));
        self::assertSame('12.00', $amount('189', 'T'));
        self::assertSame('0.00', $amount('004', 'T'), 'A line with nothing on it is written as zero.');
        self::assertSame('0.00', $amount('118', 'P'));
        self::assertSame('0.00', $amount('071', 'T'), 'A rounding remainder must not turn into minus zero.');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unusableRegistrationNumbers(): iterable
    {
        yield 'missing' => [''];
        yield 'too short' => ['123456'];
        yield 'too long' => ['12345678901'];
        yield 'not a number' => ['SI1234567'];
    }

    #[DataProvider('unusableRegistrationNumbers')]
    public function testRegistrationNumberThatCannotIdentifyTheSubjectIsRefused(string $registrationNumber): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->write($registrationNumber);
    }

    public function testSpacesInTheRegistrationNumberAreDropped(): void
    {
        $document = new \DOMDocument();
        $document->loadXML($this->write('1234567 000'));

        self::assertSame('1234567000', (new \DOMXPath($document))->evaluate('string(//OSN_Maticna_stevilka)'));
        self::assertSame([], $this->schemaErrors($document));
    }

    private function export(): \DOMDocument
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($this->write('1234567000')));

        return $document;
    }

    private function write(string $registrationNumber): string
    {
        $subject = $this->createStub(Organization::class);
        $subject->method('getTaxNumber')->willReturn(12345678);
        $subject->method('getName')->willReturn('Test & Sin s.p.');

        $balance = new Bilanca();
        $balance->p052 = 12345.67;
        $balance->p060b = -100.5;
        $balance->p070 = 12446.17;
        $balance->p071 = -0.001;
        $balance->calculate();
        $previousBalance = new Bilanca();
        $previousBalance->p052 = 2000;
        $previousBalance->p070 = 2000;
        $previousBalance->calculate();

        $income = new Turnout();
        $income->p111 = 10000.1;
        $income->calculate();
        $previousIncome = new Turnout();
        $previousIncome->p111 = 2000;
        $previousIncome->calculate();

        return (new AjpesAnnualReportWriter())->write(
            $registrationNumber,
            $subject,
            new \DateTimeImmutable('2026-01-01'),
            new \DateTimeImmutable('2026-12-31 23:59:59'),
            $balance,
            $previousBalance,
            $income,
            $previousIncome,
            new \DateTimeImmutable('2027-02-10 09:30:00'),
        );
    }

    /**
     * libxml does not implement the schema's fixed value on the Ident/@Vrsta attribute
     * and says so with an "Unimplemented block" notice, for AJPES's own sample file
     * too. That notice is not a finding about the document; the attribute's value is
     * asserted separately.
     *
     * @return string[]
     */
    private function schemaErrors(\DOMDocument $document): array
    {
        $previous = libxml_use_internal_errors(true);
        $valid = $document->schemaValidate(dirname(__DIR__).'/fixtures/ajpes/LP_V1_3.xsd');
        $errors = array_values(array_filter(
            array_map(static fn (\LibXMLError $e): string => trim($e->message), libxml_get_errors()),
            static fn (string $message): bool => !str_starts_with($message, 'Unimplemented block'),
        ));
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$valid && $errors === []) {
            $errors[] = 'The document was rejected without a message.';
        }

        return $errors;
    }
}
