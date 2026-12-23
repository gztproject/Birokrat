<?php

declare(strict_types=1);

namespace App\Service\Invoice;

use App\Entity\Invoice\Enumerators\States;
use App\Entity\Invoice\Invoice;
use App\Entity\Invoice\InvoiceItem;

/**
 * Writes an issued invoice as an e-SLOG 2.0 e-invoice (schema
 * eSLOG20_INVOIC_v200.xsd, documentation of August 2020 from epos.si). The
 * element names are those of UN/EDIFACT INVOIC; the BT numbers in the comments
 * are the business terms of EN 16931 that the e-SLOG documentation maps to them.
 *
 * Everything comes from the copy of issuer and recipient data that the invoice
 * took when it was issued, never from the organization or partner as they are today.
 *
 * Birokrat charges no VAT on invoices, so the only issuer it can write a correct
 * document for is one that is not registered for VAT: tax category O with the
 * clause of Article 94 of ZDDV-1, as the national e-invoice forum and FURS
 * prescribe for small taxable persons ("Pojasnilo o uporabi davčnih kod v
 * e-računih e-SLOG 2.0", December 2024). The file is unsigned and nothing is sent.
 */
final class EslogInvoiceWriter
{
    public const NS = 'urn:eslog:2.00';

    /** BT-24: the specification the document follows. */
    public const SPECIFICATION = 'urn:cen.eu:en16931:2017';

    /** The clause Birokrat prints on the invoice; BT-120 repeats it. */
    public const VAT_EXEMPTION_CLAUSE = 'V skladu s prvim odstavkom 94. člena ZDDV-1 DDV ni obračunan.';

    /** UNTDID 5305: not subject to VAT. */
    private const VAT_CATEGORY = 'O';

    /** UNTDID 5189: discount. */
    private const DISCOUNT_REASON_CODE = '95';
    private const DISCOUNT_REASON = 'Popust';

    /** UNTDID 4461: credit transfer. */
    private const PAYMENT_MEANS = '30';

    private const CURRENCY = 'EUR';

    private \DOMDocument $doc;

    /**
     * @throws EslogExportException when the invoice lacks something the document must carry
     */
    public function write(Invoice $invoice): string
    {
        if (!in_array($invoice->getState(), [States::issued, States::paid], true)) {
            throw EslogExportException::notIssued();
        }

        $seller = $this->seller($invoice);
        $buyer = $this->buyer($invoice);
        $lines = $this->lines($invoice);
        $totals = $this->totals($invoice, $lines);
        $number = self::text($invoice->getNumber(), 70);

        $this->doc = new \DOMDocument('1.0', 'UTF-8');
        $this->doc->formatOutput = true;

        $root = $this->doc->createElementNS(self::NS, 'Invoice');
        $this->doc->appendChild($root);
        $message = $this->add($root, 'M_INVOIC');
        $message->setAttribute('Id', 'data');

        $header = $this->add($message, 'S_UNH');
        // The message reference is 14 characters at most; the invoice number itself is BT-1.
        $this->add($header, 'D_0062', mb_substr($number, -14));
        $type = $this->add($header, 'C_S009');
        $this->add($type, 'D_0065', 'INVOIC');
        $this->add($type, 'D_0052', 'D');
        $this->add($type, 'D_0054', '01B');
        $this->add($type, 'D_0051', 'UN');

        $beginning = $this->add($message, 'S_BGM');
        $this->add($this->add($beginning, 'C_C002'), 'D_1001', '380'); // BT-3: invoice
        $this->add($this->add($beginning, 'C_C106'), 'D_1004', $number); // BT-1

        $this->date($message, '137', $invoice->getDateOfIssue()); // BT-2
        $from = $invoice->getDateServiceRenderedFrom();
        $to = $invoice->getDateServiceRenderedTo();
        if ($to !== null && $to->format('Y-m-d') > $from->format('Y-m-d')) {
            $this->date($message, '35', $to); // BT-72
            $this->date($message, '167', $from); // BT-73
            $this->date($message, '168', $to); // BT-74
        } else {
            $this->date($message, '35', $from); // BT-72
        }

        $this->freeText($message, 'DOC', self::SPECIFICATION); // BT-24
        $this->freeText($message, 'PMD', self::text('Plačilo računa '.$number, 512)); // BT-83 as text
        $this->freeText($message, 'AGM', self::VAT_EXEMPTION_CLAUSE); // BT-120

        $reference = self::compact($invoice->getReferenceNumber());
        if ($reference !== '' && $reference !== '-') {
            $this->reference($this->add($message, 'G_SG1'), 'PQ', $reference); // BT-83 as payment reference
        }

        $this->party($message, 'SE', $seller);
        $this->party($message, 'BY', $buyer);

        $currency = $this->add($this->add($this->add($message, 'G_SG7'), 'S_CUX'), 'C_C504');
        $this->add($currency, 'D_6347', '2');
        $this->add($currency, 'D_6345', self::CURRENCY); // BT-5

        $terms = $this->add($message, 'G_SG8');
        $this->add($this->add($terms, 'S_PAT'), 'D_4279', '1');
        $this->date($terms, '13', $invoice->getDueDate()); // BT-9
        $this->add($this->add($this->add($terms, 'S_PAI'), 'C_C534'), 'D_4461', self::PAYMENT_MEANS); // BT-81

        if ($totals['allowance'] > 0) {
            $allowance = $this->add($message, 'G_SG16');
            $this->allowanceHeader($allowance);
            $this->percentage($this->add($allowance, 'G_SG19'), (float) $invoice->getDiscount() * 100); // BT-94
            $this->amount($this->add($allowance, 'G_SG20'), '204', $totals['allowance']); // BT-92
            $this->amount($this->add($allowance, 'G_SG20'), '25', $totals['lines']); // BT-93
            $this->vatCategory($this->add($allowance, 'G_SG22')); // BT-95
        }

        foreach ($lines as $index => $line) {
            $this->line($message, $index + 1, $line);
        }

        $this->amount($this->add($message, 'G_SG50'), '79', $totals['lines']); // BT-106
        if ($totals['allowance'] > 0) {
            $this->amount($this->add($message, 'G_SG50'), '260', $totals['allowance']); // BT-107
        }
        $this->amount($this->add($message, 'G_SG50'), '389', $totals['net']); // BT-109
        $this->amount($this->add($message, 'G_SG50'), '176', 0.0); // BT-110
        $this->amount($this->add($message, 'G_SG50'), '388', $totals['net']); // BT-112
        if ($totals['rounding'] !== 0.0) {
            $this->amount($this->add($message, 'G_SG50'), '366', $totals['rounding']); // BT-114
        }
        $this->amount($this->add($message, 'G_SG50'), '9', $totals['due']); // BT-115

        $vat = $this->add($message, 'G_SG52');
        $this->vatCategory($vat); // BT-118
        $this->amount($vat, '125', $totals['net']); // BT-116
        $this->amount($vat, '124', 0.0); // BT-117

        return (string) $this->doc->saveXML();
    }

    /**
     * The name a download of this invoice gets.
     */
    public static function fileName(Invoice $invoice): string
    {
        $number = preg_replace('/[^A-Za-z0-9._-]+/', '-', $invoice->getNumber()) ?? '';

        return 'eslog-'.trim($number, '-').'.xml';
    }

    /**
     * @return array{name: string, street: list<string>, city: string, postCode: string, country: string, registrationNumber: string, taxNumber: string, iban: string, bic: string}
     */
    private function seller(Invoice $invoice): array
    {
        $taxNumber = strtoupper(self::compact($invoice->getIssuerTaxNumber()));
        // The copy on the invoice carries the SI prefix exactly when the issuer was registered for VAT.
        if (str_starts_with($taxNumber, 'SI')) {
            throw EslogExportException::vatRegisteredIssuer();
        }
        if (preg_match('/^[0-9]{8}$/', $taxNumber) !== 1) {
            throw EslogExportException::missingTaxNumber();
        }

        // Without a VAT number the seller has to be identified by the registration number (BT-30).
        $registrationNumber = self::compact($invoice->getIssuerRegistrationNumber());
        if ($registrationNumber === '') {
            throw EslogExportException::missingRegistrationNumber();
        }

        $country = strtoupper(self::compact($invoice->getIssuerCountryCode()));
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw EslogExportException::missingCountry();
        }

        $iban = strtoupper(self::compact($invoice->getIssuerAccountNumber()));
        if (preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/', $iban) !== 1) {
            throw EslogExportException::missingAccount();
        }
        $bic = strtoupper(self::compact($invoice->getIssuerBic()));
        if (preg_match('/^[A-Z0-9]{8}([A-Z0-9]{3})?$/', $bic) !== 1) {
            $bic = '';
        }

        [$street, $post] = self::splitStoredAddress($invoice->getIssuerAddress());
        // The issuer's post name is copied on its own; what precedes it is the post code.
        $city = self::text($invoice->getIssuerPostName(), 35);
        $postCode = '';
        if ($city !== '' && str_ends_with($post, $city)) {
            $postCode = trim(substr($post, 0, -strlen($city)));
        } else {
            [$postCode, $city] = self::splitPost($post);
        }

        return [
            'name' => self::text($invoice->getIssuerName(), 70),
            'street' => $street,
            'city' => $city,
            'postCode' => self::text($postCode, 17),
            'country' => $country,
            'registrationNumber' => self::text($registrationNumber, 70),
            'taxNumber' => $taxNumber,
            'iban' => $iban,
            'bic' => $bic,
        ];
    }

    /**
     * @return array{name: string, street: list<string>, city: string, postCode: string, country: string, registrationNumber: string, taxNumber: string}
     */
    private function buyer(Invoice $invoice): array
    {
        $country = strtoupper(self::compact($invoice->getRecepientCountryCode()));
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            throw EslogExportException::missingCountry();
        }

        [$street, $post] = self::splitStoredAddress($invoice->getRecepientAddress());
        [$postCode, $city] = self::splitPost($post);

        // With tax category O a VAT number is written as the tax number only, prefix included.
        $taxNumber = strtoupper(self::compact($invoice->getRecepientTaxNumber()));
        if (preg_match('/[1-9]/', $taxNumber) !== 1) {
            $taxNumber = '';
        }

        return [
            'name' => self::text($invoice->getRecepientName(), 70),
            'street' => $street,
            'city' => $city,
            'postCode' => $postCode,
            'country' => $country,
            'registrationNumber' => self::text(self::compact($invoice->getRecepientRegistrationNumber()), 70),
            'taxNumber' => self::text($taxNumber, 70),
        ];
    }

    /**
     * Each line with its amounts in cents-exact euros: the list price times the
     * quantity, the line discount, and what is left (BT-131).
     *
     * @return list<array{item: InvoiceItem, gross: float, allowance: float, net: float}>
     */
    private function lines(Invoice $invoice): array
    {
        $lines = [];
        foreach ($invoice->getInvoiceItems() as $item) {
            $gross = round((float) $item->getPrice() * (float) $item->getQuantity(), 2);
            $net = round((float) $item->getPrice() * (float) $item->getQuantity() * (1 - (float) $item->getDiscount()), 2);
            $lines[] = ['item' => $item, 'gross' => $gross, 'allowance' => round($gross - $net, 2), 'net' => $net];
        }
        if ($lines === []) {
            throw EslogExportException::noLines();
        }

        return $lines;
    }

    /**
     * The amount due is the one stored on the invoice: it is what was printed and
     * booked. A cent that rounding line by line leaves over is shown as the
     * rounding amount (BT-114), so the totals still add up.
     *
     * @param list<array{net: float}> $lines
     *
     * @return array{lines: float, allowance: float, net: float, rounding: float, due: float}
     */
    private function totals(Invoice $invoice, array $lines): array
    {
        $sum = round(array_sum(array_column($lines, 'net')), 2);
        $discount = (float) $invoice->getDiscount();
        $allowance = $discount > 0 ? round($sum * $discount, 2) : 0.0;
        $net = round($sum - $allowance, 2);
        $due = round((float) $invoice->getTotalPrice(), 2);

        return ['lines' => $sum, 'allowance' => $allowance, 'net' => $net, 'rounding' => round($due - $net, 2) + 0.0, 'due' => $due];
    }

    /**
     * @param array{name: string, street: list<string>, city: string, postCode: string, country: string, registrationNumber: string, taxNumber: string, iban?: string, bic?: string} $data
     */
    private function party(\DOMElement $message, string $role, array $data): void
    {
        $party = $this->add($message, 'G_SG2');
        $address = $this->add($party, 'S_NAD');
        $this->add($address, 'D_3035', $role);
        $this->add($this->add($address, 'C_C080'), 'D_3036', $data['name'] !== '' ? $data['name'] : '-'); // BT-27, BT-44
        if ($data['street'] !== []) {
            $street = $this->add($address, 'C_C059');
            foreach ($data['street'] as $index => $line) {
                $this->add($street, $index === 0 ? 'D_3042' : 'D_3042_'.($index + 1), $line); // BT-35, BT-36, BT-162; BT-50, BT-51, BT-163
            }
        }
        if ($data['city'] !== '') {
            $this->add($address, 'D_3164', $data['city']); // BT-37, BT-52
        }
        if ($data['postCode'] !== '') {
            $this->add($address, 'D_3251', $data['postCode']); // BT-38, BT-53
        }
        $this->add($address, 'D_3207', $data['country']); // BT-40, BT-55

        if (isset($data['iban'])) {
            $account = $this->add($party, 'S_FII');
            $this->add($account, 'D_3035', 'RB');
            $this->add($this->add($account, 'C_C078'), 'D_3194', $data['iban']); // BT-84
            if ($data['bic'] !== '') {
                $this->add($this->add($account, 'C_C088'), 'D_3433', $data['bic']); // BT-86
            }
        }

        if ($data['registrationNumber'] !== '') {
            $this->reference($this->add($party, 'G_SG3'), '0199', $data['registrationNumber']); // BT-30, BT-47
        }
        if ($data['taxNumber'] !== '') {
            $this->reference($this->add($party, 'G_SG3'), 'AHP', $data['taxNumber']); // BT-32, NBT-013
        }
    }

    /**
     * @param array{item: InvoiceItem, gross: float, allowance: float, net: float} $line
     */
    private function line(\DOMElement $message, int $position, array $line): void
    {
        $item = $line['item'];
        $group = $this->add($message, 'G_SG26');
        $this->add($this->add($group, 'S_LIN'), 'D_1082', (string) $position); // BT-126

        $code = self::text($item->getCode(), 35);
        if ($code !== '') {
            $product = $this->add($group, 'S_PIA');
            $this->add($product, 'D_4347', '5');
            $identifier = $this->add($product, 'C_C212');
            $this->add($identifier, 'D_7140', $code); // BT-155
            $this->add($identifier, 'D_7143', 'SA');
        }

        $name = self::text($item->getName(), 256);
        $description = $this->add($group, 'S_IMD');
        $this->add($description, 'D_7077', 'F');
        $this->add($this->add($description, 'C_C273'), 'D_7008', $name !== '' ? $name : ($code !== '' ? $code : '-')); // BT-153

        $quantity = $this->add($this->add($group, 'S_QTY'), 'C_C186');
        $this->add($quantity, 'D_6063', '47');
        $this->add($quantity, 'D_6060', self::decimal((float) $item->getQuantity())); // BT-129
        $this->add($quantity, 'D_6411', EslogUnitCode::for($item->getUnit())); // BT-130

        $this->amount($this->add($group, 'G_SG27'), '203', $line['net']); // BT-131

        $price = $this->add($this->add($this->add($group, 'G_SG29'), 'S_PRI'), 'C_C509');
        $this->add($price, 'D_5125', 'AAA');
        $this->add($price, 'D_5118', self::money((float) $item->getPrice())); // BT-146

        $this->vatCategory($this->add($group, 'G_SG34')); // BT-151

        if ($line['allowance'] !== 0.0) {
            $allowance = $this->add($group, 'G_SG39');
            $this->allowanceHeader($allowance);
            $this->percentage($this->add($allowance, 'G_SG41'), (float) $item->getDiscount() * 100); // BT-138
            $this->amount($this->add($allowance, 'G_SG42'), '204', $line['allowance']); // BT-136
            $this->amount($this->add($allowance, 'G_SG42'), '25', $line['gross']); // BT-137
        }
    }

    private function allowanceHeader(\DOMElement $group): void
    {
        $allowance = $this->add($group, 'S_ALC');
        $this->add($allowance, 'D_5463', 'A');
        $reason = $this->add($allowance, 'C_C552');
        $this->add($reason, 'D_1230', self::DISCOUNT_REASON); // BT-97, BT-139
        $this->add($reason, 'D_5189', self::DISCOUNT_REASON_CODE); // BT-98, BT-140
    }

    private function percentage(\DOMElement $group, float $percent): void
    {
        $details = $this->add($this->add($group, 'S_PCD'), 'C_C501');
        $this->add($details, 'D_5245', '1');
        $this->add($details, 'D_5482', self::decimal($percent));
    }

    private function vatCategory(\DOMElement $group): void
    {
        $tax = $this->add($group, 'S_TAX');
        $this->add($tax, 'D_5283', '7');
        $this->add($this->add($tax, 'C_C241'), 'D_5153', 'VAT');
        $this->add($tax, 'D_5305', self::VAT_CATEGORY);
    }

    private function amount(\DOMElement $parent, string $qualifier, float $amount): void
    {
        $composite = $this->add($this->add($parent, 'S_MOA'), 'C_C516');
        $this->add($composite, 'D_5025', $qualifier);
        $this->add($composite, 'D_5004', self::money($amount));
    }

    private function date(\DOMElement $parent, string $qualifier, \DateTimeInterface $date): void
    {
        $composite = $this->add($this->add($parent, 'S_DTM'), 'C_C507');
        $this->add($composite, 'D_2005', $qualifier);
        $this->add($composite, 'D_2380', $date->format('Y-m-d'));
    }

    private function freeText(\DOMElement $parent, string $subject, string $text): void
    {
        $segment = $this->add($parent, 'S_FTX');
        $this->add($segment, 'D_4451', $subject);
        $this->add($this->add($segment, 'C_C108'), 'D_4440', $text);
    }

    private function reference(\DOMElement $group, string $qualifier, string $value): void
    {
        $composite = $this->add($this->add($group, 'S_RFF'), 'C_C506');
        $this->add($composite, 'D_1153', $qualifier);
        $this->add($composite, 'D_1154', self::text($value, 70));
    }

    private function add(\DOMElement $parent, string $name, ?string $value = null): \DOMElement
    {
        $element = $this->doc->createElementNS(self::NS, $name);
        if ($value !== null) {
            $element->appendChild($this->doc->createTextNode($value));
        }
        $parent->appendChild($element);

        return $element;
    }

    /**
     * Splits an address stored as "street[, line2], ZIP post, country" into
     * at most three street lines of 35 characters and the "ZIP post" part.
     *
     * @return array{0: list<string>, 1: string}
     */
    private static function splitStoredAddress(?string $address): array
    {
        $parts = array_values(array_filter(array_map(
            static fn (string $part): string => self::text($part, 255),
            explode(', ', (string) $address),
        ), static fn (string $part): bool => $part !== ''));

        if (count($parts) < 3) {
            $street = array_slice($parts, 0, 1);
            $post = $parts[1] ?? '';
        } else {
            $street = array_slice($parts, 0, -2);
            $post = $parts[count($parts) - 2];
        }

        $lines = [];
        foreach ($street as $part) {
            foreach (explode("\n", wordwrap($part, 35, "\n", false)) as $line) {
                $lines[] = mb_substr($line, 0, 35);
            }
        }

        return [array_slice($lines, 0, 3), $post];
    }

    /**
     * Splits "1000 Ljubljana" into post code and city. A part with no leading
     * code is taken as the city alone.
     *
     * @return array{0: string, 1: string}
     */
    private static function splitPost(string $post): array
    {
        if (preg_match('/^(\S*[0-9]\S*)\s+(.+)$/u', $post, $match) === 1) {
            return [self::text($match[1], 17), self::text($match[2], 35)];
        }

        return ['', self::text($post, 35)];
    }

    /**
     * One line of text without control characters, cut to what the schema allows.
     */
    private static function text(?string $value, int $maxLength): string
    {
        $value = mb_scrub((string) $value, 'UTF-8');
        $value = preg_replace('/[\p{C}\p{Z}]+/u', ' ', $value) ?? '';

        return trim(mb_substr(trim($value), 0, $maxLength));
    }

    private static function compact(?string $value): string
    {
        return preg_replace('/[\p{C}\p{Z}]+/u', '', mb_scrub((string) $value, 'UTF-8')) ?? '';
    }

    private static function money(float $amount): string
    {
        return number_format(round($amount, 2) + 0.0, 2, '.', '');
    }

    /**
     * A quantity or percentage without trailing zeros: "1", "1.5", "0.25".
     */
    private static function decimal(float $value): string
    {
        $formatted = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');

        return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
    }
}
