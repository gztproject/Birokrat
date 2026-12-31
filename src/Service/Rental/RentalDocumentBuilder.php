<?php

namespace App\Service\Rental;

use App\Entity\Organization\LegalEntityBase;
use App\Entity\Organization\Organization;
use App\Entity\Rental\Enumerators\Documents;
use App\Entity\Rental\Rental;
use App\Entity\Rental\RentalLine;
use App\Formatting\SlovenianFormat;
use App\Money\MoneyFormatter;
use App\Service\Invoice\EslogInvoiceWriter;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Puts together what a rental prints as: a quote with prices for the client
 * to accept, a reverz the client signs when taking the equipment away, and a
 * return sheet for when it comes back. The last two carry no prices.
 */
final class RentalDocumentBuilder
{
    /** Width of the printed area of an A4 page, in millimetres. */
    private const WIDTH = 180.0;

    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function build(Rental $rental, string $kind): RentalDocument
    {
        return match ($kind) {
            Documents::quote => $this->quote($rental),
            Documents::handover => $this->handover($rental),
            Documents::return => $this->returnSheet($rental),
            default => throw new \InvalidArgumentException("A rental has no document called $kind."),
        };
    }

    private function quote(Rental $rental): RentalDocument
    {
        $days = $rental->getDays();
        $discounted = false;
        foreach ($rental->getLines() as $line) {
            $discounted = $discounted || $line->getDiscount() > 0;
        }

        // A rental of one day has one price; a longer one shows how the price comes about.
        $columns = [$this->column('#', 7, 'R'), $this->column($this->t('rental.document.item'), 0), $this->column($this->t('label.quantity'), 16, 'R'), $this->column($this->t('label.unit'), 10)];
        if ($days > 1) {
            $columns[] = $this->column($this->t('label.priceFirstDay'), 21, 'R');
            $columns[] = $this->column($this->t('label.priceExtraDay'), 17, 'R');
            $columns[] = $this->column($this->t('rental.unit_price', ['%days%' => $this->days($days)]), 21, 'R');
        } else {
            $columns[] = $this->column($this->t('label.price'), 21, 'R');
        }
        if ($discounted) {
            $columns[] = $this->column($this->t('label.discount'), 15, 'R');
        }
        $columns[] = $this->column($this->t('label.value'), 21, 'R');

        $rows = [];
        foreach ($rental->getLines() as $line) {
            $row = [(string) $line->getPosition(), $line->getName(), self::quantity($line->getQuantity()), $line->getUnit()];
            if ($days > 1) {
                $row[] = MoneyFormatter::format($line->getPriceFirstDay());
                $row[] = $line->isPerDay() && $line->getPriceExtraDay() !== null ? MoneyFormatter::format($line->getPriceExtraDay()) : '–';
            }
            $row[] = MoneyFormatter::format($line->getUnitPrice());
            if ($discounted) {
                $row[] = $line->getDiscount() > 0 ? self::percent($line->getDiscount()) : '';
            }
            $row[] = MoneyFormatter::format($line->getTotal());
            $rows[] = $row;
        }

        $sums = [];
        if ($rental->getDiscount() > 0) {
            $sums[] = ['label' => $this->t('label.subtotal'), 'value' => MoneyFormatter::format($rental->getSubtotal()), 'strong' => false];
            $sums[] = ['label' => $this->t('label.discount').' '.self::percent($rental->getDiscount()), 'value' => '−'.MoneyFormatter::format(round($rental->getSubtotal() - $rental->getTotal(), 2)), 'strong' => false];
        }
        $sums[] = ['label' => $this->t('label.total'), 'value' => MoneyFormatter::format($rental->getTotal()), 'strong' => true];

        $details = [
            [$this->t('label.date'), SlovenianFormat::date($rental->getCreatedOn())],
            [$this->t('label.rentalPeriod'), $this->period($rental)],
        ];
        if ($rental->getTitle() !== null) {
            $details[] = [$this->t('rental.document.event'), $rental->getTitle()];
        }

        $organization = $rental->getOrganization();
        $author = trim((string) $rental->getCreatedBy()->getFullname());

        return $this->document(
            $rental,
            Documents::quote,
            $this->issuer($organization, true),
            $this->party($this->t('label.recepient'), $rental->getClient()),
            $details,
            $this->fit($columns),
            $rows,
            $sums,
            // Who charges no VAT says so, as on the invoice that follows.
            $organization->getTaxable() ? [] : [EslogInvoiceWriter::VAT_EXEMPTION_CLAUSE],
            [],
            null,
            $author === '' ? null : $this->t('label.preparedBy').': '.$author,
            false,
        );
    }

    private function handover(Rental $rental): RentalDocument
    {
        $rows = [];
        foreach ($rental->getHandoverLines() as $index => $line) {
            $rows[] = [(string) ($index + 1), $line->getName(), self::quantity($line->getQuantity()), $line->getUnit(), ''];
        }

        $details = [
            [$this->t('label.rentalPeriod'), $this->period($rental)],
            [$this->t('rental.document.due_back'), $rental->getDateToString()],
        ];
        if ($rental->getTitle() !== null) {
            $details[] = [$this->t('rental.document.event'), $rental->getTitle()];
        }

        return $this->document(
            $rental,
            Documents::handover,
            $this->issuer($rental->getOrganization(), false),
            $this->party($this->t('rental.document.hirer'), $rental->getClient()),
            $details,
            $this->fit([
                $this->column('#', 8, 'R'),
                $this->column($this->t('label.equipment'), 0),
                $this->column($this->t('label.quantity'), 20, 'R'),
                $this->column($this->t('label.unit'), 15),
                $this->column($this->t('rental.document.remarks'), 50),
            ]),
            $rows,
            [],
            [$this->t('rental.document.handover_statement')],
            [
                ['label' => $this->t('rental.document.handed_over_by'), 'name' => $this->signer($rental)],
                ['label' => $this->t('rental.document.received_by'), 'name' => (string) $rental->getClient()->getName()],
            ],
            $this->t('rental.document.place_and_date'),
            null,
            true,
        );
    }

    private function returnSheet(Rental $rental): RentalDocument
    {
        $rows = [];
        foreach ($rental->getHandoverLines() as $index => $line) {
            $rows[] = [(string) ($index + 1), $line->getName(), self::quantity($line->getQuantity()).' '.$line->getUnit(), '', ''];
        }

        $details = [
            [$this->t('label.rentalPeriod'), $this->period($rental)],
            [$this->t('rental.document.due_back'), $rental->getDateToString()],
        ];
        if ($rental->getReturnedOn() !== null) {
            $details[] = [$this->t('label.returnedOn'), (string) $rental->getReturnedOnString()];
        }
        if ($rental->getTitle() !== null) {
            $details[] = [$this->t('rental.document.event'), $rental->getTitle()];
        }

        return $this->document(
            $rental,
            Documents::return,
            $this->issuer($rental->getOrganization(), false),
            $this->party($this->t('rental.document.hirer'), $rental->getClient()),
            $details,
            $this->fit([
                $this->column('#', 8, 'R'),
                $this->column($this->t('label.equipment'), 0),
                $this->column($this->t('rental.document.issued'), 24, 'R'),
                $this->column($this->t('rental.document.returned'), 24),
                $this->column($this->t('rental.document.remarks'), 50),
            ]),
            $rows,
            [],
            [$this->t('rental.document.return_statement')],
            [
                ['label' => $this->t('rental.document.returned_by'), 'name' => (string) $rental->getClient()->getName()],
                ['label' => $this->t('rental.document.received_by'), 'name' => $this->signer($rental)],
            ],
            $this->t('rental.document.place_and_date'),
            null,
            true,
        );
    }

    private function document(Rental $rental, string $kind, array $issuer, array $party, array $details, array $columns, array $rows, array $sums, array $paragraphs, array $signatures, ?string $placeAndDate, ?string $preparedBy, bool $grid): RentalDocument
    {
        $title = $this->t('rental.document.'.$kind);
        $number = (string) $rental->getNumber();

        return new RentalDocument(
            $kind,
            $title,
            trim(mb_strtoupper($title).' '.$this->t('label.no.').' '.$number),
            self::slug($this->t('rental.document.file.'.$kind), $kind).($number === '' ? '' : '-'.self::slug($number, '')).'.pdf',
            trim((string) $rental->getCreatedBy()->getFullname()),
            $issuer,
            $party,
            $details,
            $columns,
            $rows,
            $sums,
            $paragraphs,
            $signatures,
            $placeAndDate,
            $preparedBy,
            $grid,
        );
    }

    /**
     * @return array{name: string, lines: string[], contact: array<int, array{0: string, 1: string}>}
     */
    private function issuer(Organization $organization, bool $withAccount): array
    {
        $contact = [
            ['WWW', (string) $organization->getWww()],
            ['E-mail', (string) $organization->getEmail()],
            ['GSM', (string) $organization->getMobile()],
            [$this->t('label.taxNumber'), self::taxNumber($organization)],
        ];
        // The account belongs on the paper that asks for money, not on the ones about equipment.
        if ($withAccount) {
            $contact[] = ['TRR', (string) $organization->getAccountNumber()];
            $contact[] = ['BIC', (string) $organization->getBic()];
        }

        return [
            'name' => (string) $organization->getName(),
            'lines' => self::addressLines($organization),
            'contact' => array_values(array_filter($contact, fn (array $row) => trim($row[1]) !== '')),
        ];
    }

    /**
     * @return array{label: string, name: string, lines: string[]}
     */
    private function party(string $label, LegalEntityBase $client): array
    {
        $lines = self::addressLines($client);
        if (self::taxNumber($client) !== '') {
            $lines[] = $this->t('label.taxNumber').': '.self::taxNumber($client);
        }

        return ['label' => $label, 'name' => (string) $client->getName(), 'lines' => $lines];
    }

    /**
     * The tax number as the invoice prints it, with the country prefix of who charges VAT; empty when there is none.
     */
    private static function taxNumber(LegalEntityBase $entity): string
    {
        $number = trim($entity->getFullTaxNumber());

        return $number === 'SI' ? '' : $number;
    }

    /**
     * Street and post, without the country, as on the invoice.
     *
     * @return string[]
     */
    private static function addressLines(LegalEntityBase $entity): array
    {
        $address = $entity->getAddress();
        if ($address === null || $address->getPost() === null) {
            return [];
        }
        $lines = $address->getFullFormattedAddress();

        return array_values(array_filter(array_slice($lines, 0, max(0, count($lines) - 1)), fn ($line) => trim((string) $line) !== ''));
    }

    /**
     * Whoever hands the equipment over or takes it back for the organization.
     */
    private function signer(Rental $rental): string
    {
        $name = trim((string) $rental->getCreatedBy()->getFullname());

        return $name !== '' ? $name : (string) $rental->getOrganization()->getName();
    }

    private function period(Rental $rental): string
    {
        $days = $rental->getDays();
        $dates = $days > 1 ? $rental->getDateFromString().' – '.$rental->getDateToString() : $rental->getDateFromString();

        return $dates.' ('.$this->days($days).')';
    }

    private function days(int $days): string
    {
        return $this->t('rental.days', ['%count%' => $days]);
    }

    /**
     * @return array{label: string, width: float, align: string}
     */
    private function column(string $label, float $width, string $align = 'L'): array
    {
        return ['label' => $label, 'width' => $width, 'align' => $align];
    }

    /**
     * Gives the one column without a width what the others leave of the page.
     */
    private function fit(array $columns): array
    {
        $taken = array_sum(array_column($columns, 'width'));
        foreach ($columns as $i => $column) {
            if ($column['width'] == 0) {
                $columns[$i]['width'] = self::WIDTH - $taken;
            }
        }

        return $columns;
    }

    private static function quantity(float $quantity): string
    {
        return SlovenianFormat::number($quantity, $quantity == round($quantity) ? 0 : 2);
    }

    private static function percent(float $percent): string
    {
        return SlovenianFormat::number($percent, $percent == round($percent) ? 0 : 2).' %';
    }

    /**
     * A file name part of letters, digits and hyphens only.
     */
    private static function slug(string $text, string $fallback): string
    {
        $text = strtr($text, ['č' => 'c', 'š' => 's', 'ž' => 'z', 'ć' => 'c', 'đ' => 'd', 'Č' => 'C', 'Š' => 'S', 'Ž' => 'Z', 'Ć' => 'C', 'Đ' => 'D']);
        $text = trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-');

        return $text !== '' ? strtolower($text) : $fallback;
    }

    private function t(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters);
    }
}
