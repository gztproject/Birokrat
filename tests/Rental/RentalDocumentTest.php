<?php

namespace App\Tests\Rental;

use App\Entity\Geography\Address;
use App\Entity\Geography\Post;
use App\Entity\Organization\Organization;
use App\Entity\Organization\Partner;
use App\Entity\Rental\CreateRentalCommand;
use App\Entity\Rental\CreateRentalLineCommand;
use App\Entity\Rental\CreateRentalProductCommand;
use App\Entity\Rental\Enumerators\Documents;
use App\Entity\Rental\Rental;
use App\Entity\Rental\RentalProduct;
use App\Entity\User\User;
use App\Service\Invoice\EslogInvoiceWriter;
use App\Service\Rental\RentalDocument;
use App\Service\Rental\RentalDocumentBuilder;
use App\Service\Rental\RentalPdfWriter;
use PHPUnit\Framework\TestCase;
use Qipsius\TCPDFBundle\Controller\TCPDFController;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What stands on the quote, the reverz and the return sheet of a rental, and
 * that each of them comes out as a PDF.
 */
class RentalDocumentTest extends TestCase
{
    private User $user;
    private Organization $organization;
    private Partner $client;
    private RentalDocumentBuilder $builder;

    protected function setUp(): void
    {
        $this->user = $this->createMock(User::class);
        $this->user->method('getFullname')->willReturn('Test Clerk');

        $this->organization = $this->createMock(Organization::class);
        $this->organization->method('getName')->willReturn('Acme Sound');
        $this->organization->method('getAddress')->willReturn($this->address(['Trg 1', '1000 Ljubljana', 'Slovenija']));
        $this->organization->method('getFullTaxNumber')->willReturn('11111111');
        $this->organization->method('getEmail')->willReturn('sound@acme.test');
        $this->organization->method('getAccountNumber')->willReturn('SI56 0000 0000 0000 000');
        $this->organization->method('getBic')->willReturn('ACMESI2X');

        $this->client = $this->createMock(Partner::class);
        $this->client->method('getName')->willReturn('Wedding Planners');
        $this->client->method('getAddress')->willReturn($this->address(['Cesta 2', 'Hiša B', '2000 Maribor', 'Slovenija']));
        $this->client->method('getFullTaxNumber')->willReturn('SI 87654321');

        // Says the key and what was put into it, so that a test reads what was asked for, in any language.
        $this->builder = new RentalDocumentBuilder(new class implements TranslatorInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $parameters === [] ? $id : $id.'['.implode(',', $parameters).']';
            }

            public function getLocale(): string
            {
                return 'en';
            }
        });
    }

    public function testAQuoteOfSeveralDaysShowsHowThePriceComesAbout(): void
    {
        $document = $this->builder->build($this->wedding(10), Documents::quote);

        $this->assertSame('RENTAL.DOCUMENT.QUOTE label.no. 2031-0007', $document->heading);
        $this->assertSame('rental-document-file-quote-2031-0007.pdf', $document->fileName);
        $this->assertSame('Test Clerk', $document->author);
        $this->assertSame(
            ['#', 'rental.document.item', 'label.quantity', 'label.unit', 'label.priceFirstDay', 'label.priceExtraDay', 'rental.unit_price[rental.days[3]]', 'label.discount', 'label.value'],
            array_column($document->columns, 'label'),
        );
        $this->assertSame(180.0, (float) array_sum(array_column($document->columns, 'width')));

        $this->assertSame(['1', 'Speaker', '2', 'kos', '80,00 €', '16,00 €', '112,00 €', '', '224,00 €'], $this->plain($document->rows[0]));
        // Not charged by the day: one price, however long the rental.
        $this->assertSame(['2', 'Transport', '100', 'km', '0,50 €', '–', '0,50 €', '', '50,00 €'], $this->plain($document->rows[1]));
        $this->assertSame(['3', 'Truss', '4', 'kos', '15,00 €', '3,00 €', '21,00 €', '50 %', '42,00 €'], $this->plain($document->rows[2]));
        $this->assertCount(4, $document->rows);

        $this->assertSame(
            [['label.subtotal', '336,00 €', false], ['label.discount 10 %', '−33,60 €', false], ['label.total', '302,40 €', true]],
            array_map(fn (array $sum) => [$sum['label'], $this->plain([$sum['value']])[0], $sum['strong']], $document->sums),
        );

        $this->assertSame(['label.recepient', 'Wedding Planners', ['Cesta 2', 'Hiša B', '2000 Maribor', 'label.taxNumber: SI 87654321']], array_values($document->party));
        $this->assertSame('Acme Sound', $document->issuer['name']);
        $this->assertSame(['Trg 1', '1000 Ljubljana'], $document->issuer['lines']);
        // What is not filled in for the organization leaves no empty row.
        $this->assertSame(['E-mail', 'label.taxNumber', 'TRR', 'BIC'], array_column($document->issuer['contact'], 0));
        $this->assertContains(['label.rentalPeriod', '8. 5. 2031 – 10. 5. 2031 (rental.days[3])'], $document->details);
        $this->assertContains(['rental.document.event', 'Garden wedding'], $document->details);

        $this->assertSame([EslogInvoiceWriter::VAT_EXEMPTION_CLAUSE], $document->paragraphs);
        $this->assertSame('label.preparedBy: Test Clerk', $document->preparedBy);
        $this->assertSame([], $document->signatures);
        $this->assertFalse($document->grid);
    }

    public function testAQuoteOfOneDayHasOnePrice(): void
    {
        $rental = $this->rental('2031-05-08', '2031-05-08', [
            $this->line(['product' => $this->product(['name' => 'Speaker', 'quantity' => 2, 'priceFirstDay' => 80]), 'quantity' => 1.5]),
        ]);
        $document = $this->builder->build($rental, Documents::quote);

        $this->assertSame(['#', 'rental.document.item', 'label.quantity', 'label.unit', 'label.price', 'label.value'], array_column($document->columns, 'label'));
        $this->assertSame(180.0, (float) array_sum(array_column($document->columns, 'width')));
        $this->assertSame(['1', 'Speaker', '1,50', 'kos', '80,00 €', '120,00 €'], $this->plain($document->rows[0]));
        $this->assertSame([['label.total', '120,00 €', true]], array_map(fn (array $sum) => [$sum['label'], $this->plain([$sum['value']])[0], $sum['strong']], $document->sums));
        $this->assertContains(['label.rentalPeriod', '8. 5. 2031 (rental.days[1])'], $document->details);
    }

    public function testWhoChargesVatQuotesWithoutTheExemptionClause(): void
    {
        $this->organization->method('getTaxable')->willReturn(true);

        $this->assertSame([], $this->builder->build($this->wedding(), Documents::quote)->paragraphs);
    }

    public function testTheReverzListsWhatIsTakenAwayAndNoPrices(): void
    {
        $rental = $this->wedding(10);
        $rental->confirm($this->user);
        $document = $this->builder->build($rental, Documents::handover);

        $this->assertSame('RENTAL.DOCUMENT.HANDOVER label.no. 2031-0007', $document->heading);
        $this->assertSame(['#', 'label.equipment', 'label.quantity', 'label.unit', 'rental.document.remarks'], array_column($document->columns, 'label'));
        $this->assertSame(180.0, (float) array_sum(array_column($document->columns, 'width')));
        // Transport is not handed over; what is, is counted anew.
        $this->assertSame([
            ['1', 'Speaker', '2', 'kos', ''],
            ['2', 'Truss', '4', 'kos', ''],
            ['3', 'Fog machine', '1', 'kos', ''],
        ], $document->rows);
        $this->assertStringNotContainsString('€', json_encode($document, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], $document->sums);

        $this->assertSame('rental.document.hirer', $document->party['label']);
        $this->assertContains(['rental.document.due_back', '10. 5. 2031'], $document->details);
        $this->assertSame(['rental.document.handover_statement'], $document->paragraphs);
        $this->assertSame([
            ['label' => 'rental.document.handed_over_by', 'name' => 'Test Clerk'],
            ['label' => 'rental.document.received_by', 'name' => 'Wedding Planners'],
        ], $document->signatures);
        $this->assertSame('rental.document.place_and_date', $document->placeAndDate);
        $this->assertNull($document->preparedBy);
        $this->assertTrue($document->grid);
        // The account is for the paper that asks for money.
        $this->assertSame(['E-mail', 'label.taxNumber'], array_column($document->issuer['contact'], 0));
    }

    public function testTheReturnSheetSaysWhatWentOutAndWhenItCameBack(): void
    {
        $rental = $this->wedding();
        $rental->confirm($this->user);

        $open = $this->builder->build($rental, Documents::return);
        $this->assertSame(['#', 'label.equipment', 'rental.document.issued', 'rental.document.returned', 'rental.document.remarks'], array_column($open->columns, 'label'));
        $this->assertSame(180.0, (float) array_sum(array_column($open->columns, 'width')));
        $this->assertSame(['1', 'Speaker', '2 kos', '', ''], $open->rows[0]);
        $this->assertCount(3, $open->rows);
        $this->assertNotContains('label.returnedOn', array_column($open->details, 0));
        $this->assertSame([
            ['label' => 'rental.document.returned_by', 'name' => 'Wedding Planners'],
            ['label' => 'rental.document.received_by', 'name' => 'Test Clerk'],
        ], $open->signatures);
        $this->assertSame(['rental.document.return_statement'], $open->paragraphs);

        $rental->markReturned(new \DateTime('2031-05-11'), $this->user);
        $this->assertContains(['label.returnedOn', '11. 5. 2031'], $this->builder->build($rental, Documents::return)->details);
    }

    public function testThereIsNoOtherDocument(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->builder->build($this->wedding(), 'invoice');
    }

    public function testEachDocumentComesOutAsAPdfWithItsTexts(): void
    {
        $rental = $this->wedding(10);
        $rental->confirm($this->user);

        foreach (Documents::all as $kind) {
            $pdf = $this->pdf($this->builder->build($rental, $kind));

            $this->assertStringStartsWith('%PDF', $pdf, $kind);
            $this->assertSame(1, $this->pages($pdf), $kind);
            foreach (['Acme Sound', 'Wedding Planners', '2031-0007', 'Speaker', 'Truss', 'Garden wedding'] as $text) {
                $this->assertTrue($this->printed($pdf, $text), "$kind: $text");
            }
            // Prices and the account stand on the quote only.
            $this->assertSame($kind === Documents::quote, $this->printed($pdf, '224,00'), $kind);
            $this->assertSame($kind === Documents::quote, $this->printed($pdf, 'ACMESI2X'), $kind);
            $this->assertSame($kind === Documents::quote, $this->printed($pdf, 'Transport'), $kind);
        }
    }

    public function testALongListRunsOntoFurtherPagesAndKeepsTheSignaturesTogether(): void
    {
        $lines = [];
        for ($i = 1; $i <= 70; ++$i) {
            $lines[] = $this->line(['name' => 'Cable no. '.$i, 'priceFirstDay' => 1, 'priceExtraDay' => 0.2]);
        }
        $rental = $this->rental('2031-05-08', '2031-05-10', $lines);
        $rental->confirm($this->user);

        foreach (Documents::all as $kind) {
            $pdf = $this->pdf($this->builder->build($rental, $kind));

            $this->assertGreaterThan(1, $this->pages($pdf), $kind);
            $this->assertTrue($this->printed($pdf, 'Cable no. 70'), $kind);
        }
    }

    /**
     * The rental most tests look at: three days, own and hired equipment, transport and a line written by hand.
     */
    private function wedding(float $discount = 0): Rental
    {
        $speaker = $this->product(['name' => 'Speaker', 'quantity' => 2, 'priceFirstDay' => 80]);
        $transport = $this->product(['name' => 'Transport', 'unit' => 'km', 'perDay' => false, 'priceFirstDay' => 0.5]);
        $truss = $this->product(['name' => 'Truss', 'supplier' => $this->createMock(Partner::class), 'priceFirstDay' => 15, 'priceExtraDay' => 3]);

        return $this->rental('2031-05-08', '2031-05-10', [
            $this->line(['product' => $speaker, 'quantity' => 2]),
            $this->line(['product' => $transport, 'quantity' => 100]),
            $this->line(['product' => $truss, 'quantity' => 4, 'discount' => 50]),
            $this->line(['name' => 'Fog machine', 'priceFirstDay' => 20]),
        ], $discount, 'Garden wedding');
    }

    private function product(array $values): RentalProduct
    {
        $command = new CreateRentalProductCommand();
        $command->organization = $this->organization;
        foreach ($values as $name => $value) {
            $command->$name = $value;
        }

        return new RentalProduct($command, $this->user);
    }

    private function line(array $values): CreateRentalLineCommand
    {
        $command = new CreateRentalLineCommand();
        foreach ($values as $name => $value) {
            $command->$name = $value;
        }

        return $command;
    }

    private function rental(string $from, string $to, array $lines, float $discount = 0, ?string $title = null): Rental
    {
        $command = new CreateRentalCommand();
        $command->organization = $this->organization;
        $command->client = $this->client;
        $command->title = $title;
        $command->dateFrom = new \DateTime($from);
        $command->dateTo = new \DateTime($to);
        $command->discount = $discount;
        $command->lineCommands = $lines;

        return (new Rental($command, $this->user))->assignNumber('2031-0007');
    }

    private function address(array $lines): Address
    {
        $address = $this->createMock(Address::class);
        $address->method('getPost')->willReturn($this->createMock(Post::class));
        $address->method('getFullFormattedAddress')->willReturn($lines);

        return $address;
    }

    /**
     * The texts with ordinary spaces: money is printed with spaces that do not break.
     *
     * @param string[] $texts
     *
     * @return string[]
     */
    private function plain(array $texts): array
    {
        return array_map(fn (string $text) => (string) preg_replace('/[\x{00A0}\x{202F}\x{2009}]/u', ' ', $text), $texts);
    }

    /**
     * Written without compression, so that the texts can be found in the bytes.
     */
    private function pdf(RentalDocument $document): string
    {
        $tcpdf = new class('TCPDF') extends TCPDFController {
            public function create(): \TCPDF
            {
                $pdf = parent::create(...func_get_args());
                $pdf->setCompression(false);

                return $pdf;
            }
        };

        return (new RentalPdfWriter($tcpdf))->write($document);
    }

    /**
     * Whether the PDF prints the text on one line. The library writes text as UTF-16.
     */
    private function printed(string $pdf, string $text): bool
    {
        return str_contains($pdf, mb_convert_encoding($text, 'UTF-16BE', 'UTF-8'));
    }

    private function pages(string $pdf): int
    {
        return (int) preg_match_all('#/Type\s*/Page\b#', $pdf);
    }
}
