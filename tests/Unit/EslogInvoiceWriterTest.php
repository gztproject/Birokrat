<?php

namespace App\Tests\Unit;

use App\Entity\Geography\Address;
use App\Entity\Geography\Country;
use App\Entity\Geography\CreateAddressCommand;
use App\Entity\Geography\CreateCountryCommand;
use App\Entity\Geography\CreatePostCommand;
use App\Entity\Geography\Post;
use App\Entity\Invoice\CreateInvoiceCommand;
use App\Entity\Invoice\CreateInvoiceItemCommand;
use App\Entity\Invoice\Invoice;
use App\Entity\Konto\CreateKontoCategoryCommand;
use App\Entity\Konto\CreateKontoClassCommand;
use App\Entity\Konto\CreateKontoCommand;
use App\Entity\Konto\Enumerators\KontoTypes;
use App\Entity\Konto\Konto;
use App\Entity\Konto\KontoCategory;
use App\Entity\Konto\KontoClass;
use App\Entity\Organization\CreateOrganizationCommand;
use App\Entity\Organization\CreatePartnerCommand;
use App\Entity\Organization\Organization;
use App\Entity\Organization\Partner;
use App\Entity\Organization\UpdateOrganizationCommand;
use App\Entity\Organization\UpdatePartnerCommand;
use App\Entity\Settings\UpdateOrganizationSettingsCommand;
use App\Entity\User\User;
use App\Service\Invoice\EslogExportException;
use App\Service\Invoice\EslogInvoiceWriter;
use PHPUnit\Framework\TestCase;

/**
 * A receiver rejects an e-invoice that does not match the e-SLOG 2.0 schema,
 * so the export is checked against the schema the standard's owner publishes.
 */
class EslogInvoiceWriterTest extends TestCase
{
    private const SELLER_IBAN = 'SI56 0310 0100 1001 234';

    private User $user;
    private Country $slovenia;

    protected function setUp(): void
    {
        $this->user = $this->createStub(User::class);
        $this->slovenia = $this->country('Slovenija', 'SI');
    }

    public function testExportOfAnIssuerWithoutVatIsValidAgainstThePublishedSchema(): void
    {
        $document = $this->export($this->invoice());

        self::assertSame([], $this->schemaErrors($document));
    }

    public function testExportToABuyerWithoutVatIsValidAgainstThePublishedSchema(): void
    {
        $document = $this->export($this->invoice(buyerVatRegistered: false, buyerRegistrationNumber: null));

        self::assertSame([], $this->schemaErrors($document));
        $xpath = $this->xpath($document);
        self::assertSame('87654321', $xpath->evaluate($this->party('BY').'/e:G_SG3/e:S_RFF/e:C_C506[e:D_1153="AHP"]/e:D_1154)'));
        self::assertSame(0.0, $xpath->evaluate('count('.substr($this->party('BY'), 7).'/e:G_SG3/e:S_RFF/e:C_C506[e:D_1153="0199"])'));
    }

    public function testExportWithDiscountsIsValidAgainstThePublishedSchema(): void
    {
        $document = $this->export($this->invoice(discount: 10, lines: [
            ['A1', 'Svetovanje', 8, 'h', 50, 0],
            ['A2', 'Vzdrževanje', 1, 'mes', 200, 25],
        ]));

        self::assertSame([], $this->schemaErrors($document));
    }

    /**
     * Birokrat puts no VAT on an invoice, so it has nothing true to say about
     * the VAT of an issuer that is registered for it.
     */
    public function testAnIssuerRegisteredForVatIsRefused(): void
    {
        $invoice = $this->invoice(sellerVatRegistered: true);

        $this->expectExceptionObject(EslogExportException::vatRegisteredIssuer());
        (new EslogInvoiceWriter())->write($invoice);
    }

    public function testExportCarriesTheInvoiceHeaderAndDates(): void
    {
        $xpath = $this->xpath($this->export($this->invoice()));

        self::assertSame('INVOIC', $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:S_UNH/e:C_S009/e:D_0065)'));
        self::assertSame('380', $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:S_BGM/e:C_C002/e:D_1001)'));
        self::assertSame('2027-0042', $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:S_BGM/e:C_C106/e:D_1004)'));
        self::assertSame('2027-06-01', $xpath->evaluate($this->date('137')));
        self::assertSame('2027-05-31', $xpath->evaluate($this->date('35')));
        self::assertSame('2027-05-01', $xpath->evaluate($this->date('167')));
        self::assertSame('2027-05-31', $xpath->evaluate($this->date('168')));
        self::assertSame('2027-06-15', $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:G_SG8[e:S_PAT/e:D_4279="1"]/e:S_DTM/e:C_C507[e:D_2005="13"]/e:D_2380)'));
        self::assertSame('urn:cen.eu:en16931:2017', $xpath->evaluate($this->text('DOC')));
        self::assertSame('EUR', $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:G_SG7/e:S_CUX/e:C_C504[e:D_6347="2"]/e:D_6345)'));
    }

    public function testAServiceRenderedOnOneDayHasNoInvoicingPeriod(): void
    {
        $xpath = $this->xpath($this->export($this->invoice(serviceTo: '2027-05-01')));

        self::assertSame('2027-05-01', $xpath->evaluate($this->date('35')));
        self::assertSame('', $xpath->evaluate($this->date('167')));
        self::assertSame('', $xpath->evaluate($this->date('168')));
    }

    public function testExportIdentifiesSellerAndBuyer(): void
    {
        $xpath = $this->xpath($this->export($this->invoice()));

        $seller = $this->party('SE');
        self::assertSame('Mojster & Sin s.p.', $xpath->evaluate($seller.'/e:S_NAD/e:C_C080/e:D_3036)'));
        self::assertSame('Cesta 1', $xpath->evaluate($seller.'/e:S_NAD/e:C_C059/e:D_3042)'));
        self::assertSame('Nadstropje 2', $xpath->evaluate($seller.'/e:S_NAD/e:C_C059/e:D_3042_2)'));
        self::assertSame('Ljubljana', $xpath->evaluate($seller.'/e:S_NAD/e:D_3164)'));
        self::assertSame('1000', $xpath->evaluate($seller.'/e:S_NAD/e:D_3251)'));
        self::assertSame('SI', $xpath->evaluate($seller.'/e:S_NAD/e:D_3207)'));
        self::assertSame('1234567000', $xpath->evaluate($seller.'/e:G_SG3/e:S_RFF/e:C_C506[e:D_1153="0199"]/e:D_1154)'));
        // An issuer without VAT states its tax number only, never a VAT number.
        self::assertSame('12345678', $xpath->evaluate($seller.'/e:G_SG3/e:S_RFF/e:C_C506[e:D_1153="AHP"]/e:D_1154)'));
        self::assertSame('', $xpath->evaluate($seller.'/e:G_SG3/e:S_RFF/e:C_C506[e:D_1153="VA"]/e:D_1154)'));

        $buyer = $this->party('BY');
        self::assertSame('Kupec d.o.o.', $xpath->evaluate($buyer.'/e:S_NAD/e:C_C080/e:D_3036)'));
        self::assertSame('Kupčeva ulica 3', $xpath->evaluate($buyer.'/e:S_NAD/e:C_C059/e:D_3042)'));
        self::assertSame('Celje', $xpath->evaluate($buyer.'/e:S_NAD/e:D_3164)'));
        self::assertSame('3000', $xpath->evaluate($buyer.'/e:S_NAD/e:D_3251)'));
        self::assertSame('SI', $xpath->evaluate($buyer.'/e:S_NAD/e:D_3207)'));
        self::assertSame('7654321000', $xpath->evaluate($buyer.'/e:G_SG3/e:S_RFF/e:C_C506[e:D_1153="0199"]/e:D_1154)'));
        // With tax category O the buyer's VAT number is written as its tax number, prefix included.
        self::assertSame('SI87654321', $xpath->evaluate($buyer.'/e:G_SG3/e:S_RFF/e:C_C506[e:D_1153="AHP"]/e:D_1154)'));
        self::assertSame('', $xpath->evaluate($buyer.'/e:G_SG3/e:S_RFF/e:C_C506[e:D_1153="VA"]/e:D_1154)'));
    }

    public function testExportCarriesThePaymentDetails(): void
    {
        $invoice = $this->invoice();
        $xpath = $this->xpath($this->export($invoice));

        $account = $this->party('SE').'/e:S_FII[e:D_3035="RB"]';
        self::assertSame('SI56031001001001234', $xpath->evaluate($account.'/e:C_C078/e:D_3194)'));
        self::assertSame('LJBASI2X', $xpath->evaluate($account.'/e:C_C088/e:D_3433)'));
        self::assertSame('30', $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:G_SG8/e:S_PAI/e:C_C534/e:D_4461)'));

        $reference = str_replace(' ', '', $invoice->getReferenceNumber());
        self::assertStringStartsWith('SI01', $reference);
        self::assertSame($reference, $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:G_SG1/e:S_RFF/e:C_C506[e:D_1153="PQ"]/e:D_1154)'));
        self::assertSame('Plačilo računa 2027-0042', $xpath->evaluate($this->text('PMD')));
    }

    public function testExportStatesThatNoVatIsCharged(): void
    {
        $xpath = $this->xpath($this->export($this->invoice()));

        self::assertSame(EslogInvoiceWriter::VAT_EXEMPTION_CLAUSE, $xpath->evaluate($this->text('AGM')));
        self::assertStringContainsString('94. člena ZDDV-1', $xpath->evaluate($this->text('AGM')));

        $breakdown = '/e:Invoice/e:M_INVOIC/e:G_SG52';
        self::assertSame(1.0, $xpath->evaluate('count('.$breakdown.')'));
        self::assertSame('VAT', $xpath->evaluate('string('.$breakdown.'/e:S_TAX/e:C_C241/e:D_5153)'));
        self::assertSame('O', $xpath->evaluate('string('.$breakdown.'/e:S_TAX/e:D_5305)'));
        self::assertSame('', $xpath->evaluate('string('.$breakdown.'/e:S_TAX/e:C_C243/e:D_5278)'), 'Category O has no rate.');
        self::assertSame('100.00', $xpath->evaluate('string('.$breakdown.'/e:S_MOA/e:C_C516[e:D_5025="125"]/e:D_5004)'));
        self::assertSame('0.00', $xpath->evaluate('string('.$breakdown.'/e:S_MOA/e:C_C516[e:D_5025="124"]/e:D_5004)'));
        self::assertSame('O', $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:G_SG26/e:G_SG34/e:S_TAX/e:D_5305)'));
        self::assertSame('0.00', $xpath->evaluate($this->total('176')));
    }

    public function testExportCarriesLinesDiscountsAndTotals(): void
    {
        $xpath = $this->xpath($this->export($this->invoice(discount: 10, lines: [
            ['A1', 'Svetovanje', 8, 'h', 50, 0],
            ['A2', 'Vzdrževanje', 1.5, 'mes', 200, 25],
        ])));

        self::assertSame(2.0, $xpath->evaluate('count(/e:Invoice/e:M_INVOIC/e:G_SG26)'));

        $first = '/e:Invoice/e:M_INVOIC/e:G_SG26[1]';
        self::assertSame('1', $xpath->evaluate('string('.$first.'/e:S_LIN/e:D_1082)'));
        self::assertSame('A1', $xpath->evaluate('string('.$first.'/e:S_PIA/e:C_C212/e:D_7140)'));
        self::assertSame('Svetovanje', $xpath->evaluate('string('.$first.'/e:S_IMD/e:C_C273/e:D_7008)'));
        self::assertSame('8', $xpath->evaluate('string('.$first.'/e:S_QTY/e:C_C186[e:D_6063="47"]/e:D_6060)'));
        self::assertSame('HUR', $xpath->evaluate('string('.$first.'/e:S_QTY/e:C_C186/e:D_6411)'));
        self::assertSame('50.00', $xpath->evaluate('string('.$first.'/e:G_SG29/e:S_PRI/e:C_C509[e:D_5125="AAA"]/e:D_5118)'));
        self::assertSame('400.00', $xpath->evaluate('string('.$first.'/e:G_SG27/e:S_MOA/e:C_C516[e:D_5025="203"]/e:D_5004)'));
        self::assertSame(0.0, $xpath->evaluate('count('.$first.'/e:G_SG39)'), 'A line without a discount has no allowance.');

        $second = '/e:Invoice/e:M_INVOIC/e:G_SG26[2]';
        self::assertSame('2', $xpath->evaluate('string('.$second.'/e:S_LIN/e:D_1082)'));
        self::assertSame('1.5', $xpath->evaluate('string('.$second.'/e:S_QTY/e:C_C186/e:D_6060)'));
        self::assertSame('MON', $xpath->evaluate('string('.$second.'/e:S_QTY/e:C_C186/e:D_6411)'));
        self::assertSame('200.00', $xpath->evaluate('string('.$second.'/e:G_SG29/e:S_PRI/e:C_C509/e:D_5118)'));
        self::assertSame('225.00', $xpath->evaluate('string('.$second.'/e:G_SG27/e:S_MOA/e:C_C516[e:D_5025="203"]/e:D_5004)'));
        self::assertSame('A', $xpath->evaluate('string('.$second.'/e:G_SG39/e:S_ALC/e:D_5463)'));
        self::assertSame('95', $xpath->evaluate('string('.$second.'/e:G_SG39/e:S_ALC/e:C_C552/e:D_5189)'));
        self::assertSame('25', $xpath->evaluate('string('.$second.'/e:G_SG39/e:G_SG41/e:S_PCD/e:C_C501[e:D_5245="1"]/e:D_5482)'));
        self::assertSame('75.00', $xpath->evaluate('string('.$second.'/e:G_SG39/e:G_SG42/e:S_MOA/e:C_C516[e:D_5025="204"]/e:D_5004)'));
        self::assertSame('300.00', $xpath->evaluate('string('.$second.'/e:G_SG39/e:G_SG42/e:S_MOA/e:C_C516[e:D_5025="25"]/e:D_5004)'));

        $discount = '/e:Invoice/e:M_INVOIC/e:G_SG16';
        self::assertSame('A', $xpath->evaluate('string('.$discount.'/e:S_ALC/e:D_5463)'));
        self::assertSame('10', $xpath->evaluate('string('.$discount.'/e:G_SG19/e:S_PCD/e:C_C501/e:D_5482)'));
        self::assertSame('62.50', $xpath->evaluate('string('.$discount.'/e:G_SG20/e:S_MOA/e:C_C516[e:D_5025="204"]/e:D_5004)'));
        self::assertSame('625.00', $xpath->evaluate('string('.$discount.'/e:G_SG20/e:S_MOA/e:C_C516[e:D_5025="25"]/e:D_5004)'));
        self::assertSame('O', $xpath->evaluate('string('.$discount.'/e:G_SG22/e:S_TAX/e:D_5305)'));

        self::assertSame('625.00', $xpath->evaluate($this->total('79')));
        self::assertSame('62.50', $xpath->evaluate($this->total('260')));
        self::assertSame('562.50', $xpath->evaluate($this->total('389')));
        self::assertSame('562.50', $xpath->evaluate($this->total('388')));
        self::assertSame('562.50', $xpath->evaluate($this->total('9')));
        self::assertSame('', $xpath->evaluate($this->total('366')), 'Nothing was rounded.');
        self::assertSame('562.50', $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:G_SG52/e:S_MOA/e:C_C516[e:D_5025="125"]/e:D_5004)'));
    }

    /**
     * The invoice total is rounded once; the document rounds each line. The
     * amount due stays the one on the invoice and the difference is shown.
     */
    public function testACentLostToRoundingIsShownAsTheRoundingAmount(): void
    {
        $invoice = $this->invoice(lines: [
            ['1', 'Prva', 0.5, 'x', 0.01, 0],
            ['2', 'Druga', 0.5, 'x', 0.01, 0],
            ['3', 'Tretja', 0.5, 'x', 0.01, 0],
        ]);
        $document = $this->export($invoice);
        $xpath = $this->xpath($document);

        self::assertSame([], $this->schemaErrors($document));
        self::assertSame('0.03', $xpath->evaluate($this->total('79')));
        self::assertSame('0.03', $xpath->evaluate($this->total('389')));
        self::assertSame('-0.01', $xpath->evaluate($this->total('366')));
        self::assertSame('0.02', $xpath->evaluate($this->total('9')));
    }

    public function testExportUsesWhatTheInvoiceCopiedNotTheCompaniesAsTheyAreNow(): void
    {
        $invoice = $this->invoice();
        $before = (new EslogInvoiceWriter())->write($invoice);

        $moved = $this->address($this->country('Avstrija', 'AT'), '8010', 'Graz', 'Hauptplatz 1', null);

        $issuer = new UpdateOrganizationCommand();
        $issuer->name = 'Drugo ime d.o.o.';
        $issuer->taxNumber = '11111111';
        $issuer->taxable = true;
        $issuer->registrationNumber = '9999999000';
        $issuer->accountNumber = 'SI56 9999 8888 7777 666';
        $issuer->bic = 'OTHRSI22';
        $issuer->address = $moved;
        $invoice->getIssuer()->update($issuer, $this->user);

        $buyer = new UpdatePartnerCommand();
        $buyer->name = 'Drug kupec d.o.o.';
        $buyer->taxNumber = '22222222';
        $buyer->registrationNumber = '8888888000';
        $buyer->address = $moved;
        $invoice->getRecepient()->update($buyer, $this->user);

        self::assertSame('9999999000', $invoice->getIssuer()->getRegistrationNumber());
        self::assertSame($before, (new EslogInvoiceWriter())->write($invoice));
    }

    public function testNamesAndAddressesAreCutToWhatTheSchemaAllows(): void
    {
        $document = $this->export($this->invoice(
            sellerName: "Zelo dolgo ime\r\npodjetja ".str_repeat('žšč ', 30),
            sellerStreet: 'Ulica z zelo dolgim imenom in številnimi dodatki k naslovu 123456, vhod B, tretje nadstropje levo',
            lines: [[str_repeat('K', 60), str_repeat('Opis ', 60), 1, 'neznano', 10, 0]],
        ));
        $xpath = $this->xpath($document);

        self::assertSame([], $this->schemaErrors($document));
        $name = $xpath->evaluate($this->party('SE').'/e:S_NAD/e:C_C080/e:D_3036)');
        self::assertStringStartsWith('Zelo dolgo ime podjetja žšč', $name);
        self::assertLessThanOrEqual(70, mb_strlen($name));
        self::assertSame('C62', $xpath->evaluate('string(/e:Invoice/e:M_INVOIC/e:G_SG26/e:S_QTY/e:C_C186/e:D_6411)'));
    }

    public function testAnInvoiceThatIsNotIssuedIsRefused(): void
    {
        $invoice = $this->invoice(issue: false);

        $this->expectExceptionObject(EslogExportException::notIssued());
        (new EslogInvoiceWriter())->write($invoice);
    }

    /**
     * Without a VAT number the registration number is what identifies the seller.
     */
    public function testAnIssuerWithoutRegistrationNumberIsRefused(): void
    {
        $invoice = $this->invoice(sellerRegistrationNumber: null);

        $this->expectExceptionObject(EslogExportException::missingRegistrationNumber());
        (new EslogInvoiceWriter())->write($invoice);
    }

    public function testAnIssuerWithoutAValidAccountIsRefused(): void
    {
        $invoice = $this->invoice(sellerIban: '02010-0012345678');

        $this->expectExceptionObject(EslogExportException::missingAccount());
        (new EslogInvoiceWriter())->write($invoice);
    }

    public function testFileNameIsTheInvoiceNumberMadeSafe(): void
    {
        self::assertSame('eslog-2027-0042.xml', EslogInvoiceWriter::fileName($this->invoice()));
    }

    /**
     * @param list<array{0: string, 1: string, 2: float|int, 3: string, 4: float|int, 5: float|int}> $lines code, name, quantity, unit, price, discount in percent
     */
    private function invoice(
        bool $sellerVatRegistered = false,
        ?string $sellerRegistrationNumber = '1234567000',
        string $sellerIban = self::SELLER_IBAN,
        string $sellerName = 'Mojster & Sin s.p.',
        string $sellerStreet = 'Cesta 1',
        bool $buyerVatRegistered = true,
        ?string $buyerRegistrationNumber = '7654321000',
        string $serviceTo = '2027-05-31',
        float $discount = 0,
        array $lines = [['1', 'Programiranje', 2, 'h', 50, 0]],
        bool $issue = true,
    ): Invoice {
        $issuerCommand = new CreateOrganizationCommand();
        $issuerCommand->code = 'ORG';
        $issuerCommand->name = $sellerName;
        $issuerCommand->taxNumber = '12345678';
        $issuerCommand->taxable = $sellerVatRegistered;
        $issuerCommand->registrationNumber = $sellerRegistrationNumber;
        $issuerCommand->address = $this->address($this->slovenia, '1000', 'Ljubljana', $sellerStreet, 'Nadstropje 2');
        $issuerCommand->accountNumber = $sellerIban;
        $issuerCommand->bic = 'LJBASI2X';
        $issuer = new Organization($issuerCommand, $this->user);

        $settings = new UpdateOrganizationSettingsCommand();
        $settings->IssueInvoiceCredit = $this->konto(760, 'Revenue');
        $settings->IssueInvoiceDebit = $this->konto(120, 'Receivables');
        $issuer->updateOrganizationSettings($settings, $this->user);

        $buyerCommand = new CreatePartnerCommand();
        $buyerCommand->code = 'BUY';
        $buyerCommand->name = 'Kupec d.o.o.';
        $buyerCommand->taxNumber = '87654321';
        $buyerCommand->taxable = $buyerVatRegistered;
        $buyerCommand->registrationNumber = $buyerRegistrationNumber;
        $buyerCommand->address = $this->address($this->slovenia, '3000', 'Celje', 'Kupčeva ulica 3', null);
        $buyerCommand->isClient = true;
        $buyerCommand->isSupplier = false;
        $buyer = new Partner($buyerCommand, $this->user);

        $command = new CreateInvoiceCommand();
        $command->dateOfIssue = new \DateTime('2027-06-01');
        $command->dateServiceRenderedFrom = new \DateTime('2027-05-01');
        $command->dateServiceRenderedTo = new \DateTime($serviceTo);
        $command->dueDate = new \DateTime('2027-06-15');
        $command->discount = $discount;
        $command->number = '2027-0042';
        $command->issuer = $issuer;
        $command->recepient = $buyer;
        $invoice = new Invoice($command, $this->user);

        foreach ($lines as [$code, $name, $quantity, $unit, $price, $lineDiscount]) {
            $item = new CreateInvoiceItemCommand();
            $item->code = $code;
            $item->name = $name;
            $item->quantity = $quantity;
            $item->unit = $unit;
            $item->price = $price;
            $item->discount = $lineDiscount;
            $invoice->createInvoiceItem($item);
        }

        if ($issue) {
            $invoice->setIssued(new \DateTime('2027-06-01'), '2027-0042', $this->user);
        }

        return $invoice;
    }

    private function export(Invoice $invoice): \DOMDocument
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML((new EslogInvoiceWriter())->write($invoice)), 'The export must be well-formed XML.');

        return $document;
    }

    /** XPath of a party group, left open so that the caller closes string(...). */
    private function party(string $role): string
    {
        return 'string(/e:Invoice/e:M_INVOIC/e:G_SG2[e:S_NAD/e:D_3035="'.$role.'"]';
    }

    private function date(string $qualifier): string
    {
        return 'string(/e:Invoice/e:M_INVOIC/e:S_DTM/e:C_C507[e:D_2005="'.$qualifier.'"]/e:D_2380)';
    }

    private function text(string $subject): string
    {
        return 'string(/e:Invoice/e:M_INVOIC/e:S_FTX[e:D_4451="'.$subject.'"]/e:C_C108/e:D_4440)';
    }

    private function total(string $qualifier): string
    {
        return 'string(/e:Invoice/e:M_INVOIC/e:G_SG50/e:S_MOA/e:C_C516[e:D_5025="'.$qualifier.'"]/e:D_5004)';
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

    private function xpath(\DOMDocument $document): \DOMXPath
    {
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('e', EslogInvoiceWriter::NS);

        return $xpath;
    }

    private function country(string $name, string $code): Country
    {
        $command = new CreateCountryCommand();
        $command->name = $name;
        $command->nameInt = $name;
        $command->A2 = $code;
        $command->A3 = $code.'X';
        $command->N3 = 705;

        return new Country($command, $this->user);
    }

    private function address(Country $country, string $code, string $city, string $line1, ?string $line2): Address
    {
        $postCommand = new CreatePostCommand();
        $postCommand->code = $code;
        $postCommand->codeInternational = $country->getA2().'-'.$code;
        $postCommand->name = $city;
        $post = new Post($postCommand, $this->user, $country);

        $addressCommand = new CreateAddressCommand();
        $addressCommand->line1 = $line1;
        $addressCommand->line2 = $line2;

        return new Address($addressCommand, $this->user, $post);
    }

    private function konto(int $number, string $name): Konto
    {
        $classCommand = new class extends CreateKontoClassCommand {};
        $classCommand->number = 1;
        $classCommand->name = 'Class';
        $classCommand->description = '';
        $class = new KontoClass($classCommand, $this->user);

        $categoryCommand = new class extends CreateKontoCategoryCommand {};
        $categoryCommand->number = 12;
        $categoryCommand->name = 'Category';
        $categoryCommand->description = '';
        $category = new KontoCategory($categoryCommand, $class, $this->user);

        $kontoCommand = new class extends CreateKontoCommand {
            public $type;
        };
        $kontoCommand->number = $number;
        $kontoCommand->name = $name;
        $kontoCommand->description = '';
        $kontoCommand->isActive = true;
        $kontoCommand->type = KontoTypes::active;

        return new Konto($kontoCommand, $category, $this->user);
    }
}
