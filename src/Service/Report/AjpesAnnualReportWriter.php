<?php

declare(strict_types=1);

namespace App\Service\Report;

use App\Entity\Organization\Organization;
use App\Entity\Report\Bilanca;
use App\Entity\Report\Turnout;

/**
 * Writes a sole trader's annual report (balance sheet and income statement,
 * current and previous year) as an AJPES import file, schema LP V1.3. The
 * file is meant to be imported on the AJPES portal, completed and submitted
 * there; nothing is sent from here.
 */
final class AjpesAnnualReportWriter
{
    public const SCHEMA = 'LP_V1_3.xsd';

    /** Balance sheet lines of a sole trader, in the order of the AJPES sample file. */
    public const BALANCE_SHEET = [
        '001', '002', '003', '004', '009', '010', '018', '019', '020', '024', '027', '032', '033', '034', '035', '036',
        '037', '038', '039', '040', '041', '045', '048', '052', '053', '054', '055', '056', '058', '060a', '060b', '067',
        '301', '070', '071', '072', '073', '074', '075', '076', '080', '085', '086', '087', '091', '095', '096',
    ];

    /** Income statement lines of a sole trader, in the order of the AJPES sample file. */
    public const INCOME_STATEMENT = [
        '110', '111', '115', '118', '121', '122', '123', '124', '125', '126', '127', '128', '129', '130', '134', '139',
        '140', '141', '142', '143', '144', '145', '146', '147', '148', '148a', '148b', '151', '152', '153', '155', '160',
        '163', '166', '167', '168', '169', '174', '178', '179', '180', '181', '182', '183', '188', '189',
    ];

    /** Books kept by the Slovenian accounting standards (1 would be the international ones). */
    private const SLOVENIAN_STANDARDS = '2';

    /**
     * @param string $registrationNumber the subject's matična številka, 7 to 10 digits
     *
     * @throws \InvalidArgumentException when the registration number cannot identify the subject to AJPES
     */
    public function write(
        string $registrationNumber,
        Organization $subject,
        \DateTimeInterface $from,
        \DateTimeInterface $to,
        Bilanca $balance,
        Bilanca $previousBalance,
        Turnout $income,
        Turnout $previousIncome,
        \DateTimeInterface $now,
    ): string {
        $registrationNumber = preg_replace('/\s+/', '', $registrationNumber) ?? '';
        if (preg_match('/^\d{7,10}$/', $registrationNumber) !== 1) {
            throw new \InvalidArgumentException('AJPES identifies the subject by a registration number of 7 to 10 digits.');
        }

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $root = $doc->createElement('AjpesDokument');
        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $root->setAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'xsi:noNamespaceSchemaLocation', 'http://www.ajpes.si/xml_sheme/'.self::SCHEMA);
        $doc->appendChild($root);

        $ident = $this->child($doc, $root, 'Ident');
        $ident->setAttribute('Vrsta', 'LP');
        $this->child($doc, $ident, 'Datum', $now->format('Y-m-d'));
        $this->child($doc, $ident, 'Ura', $now->format('H:i:s'));
        $this->child($doc, $ident, 'Nacin_predlozitve', 'XML datoteka');

        $basics = $this->child($doc, $root, 'Osnovni_podatki');
        $basics->setAttribute('vrstaPoslovnegaSubjekta', 'SP');
        $this->child($doc, $basics, 'OSN_Maticna_stevilka', $registrationNumber);
        $taxNumber = (string) $subject->getTaxNumber();
        if (preg_match('/^\d{8}$/', $taxNumber) === 1) {
            $this->child($doc, $basics, 'OSN_Davcna_stevilka', $taxNumber);
        }
        $this->child($doc, $basics, 'OSN_Ime', (string) $subject->getName());
        if ($subject->getAddress() !== null) {
            $this->child($doc, $basics, 'OSN_Sedez', $subject->getAddress()->getFullAddress());
        }
        $this->child($doc, $basics, 'OSN_Datum_sestave_bilance', $now->format('Y-m-d'));
        $this->child($doc, $basics, 'OSN_Datum_posl_zacetek', $from->format('Y-m-d'));
        $this->child($doc, $basics, 'OSN_Datum_posl_konec', $to->format('Y-m-d'));
        $this->child($doc, $basics, 'OSN_Racunovodimo', self::SLOVENIAN_STANDARDS);

        $data = $this->child($doc, $root, 'Podatki');
        foreach (self::BALANCE_SHEET as $aop) {
            $this->line($doc, $data, $aop, $balance, $previousBalance);
        }
        foreach (self::INCOME_STATEMENT as $aop) {
            $this->line($doc, $data, $aop, $income, $previousIncome);
        }

        return (string) $doc->saveXML();
    }

    private function line(\DOMDocument $doc, \DOMElement $data, string $aop, object $current, object $previous): void
    {
        $line = $this->child($doc, $data, 'AOP');
        $line->setAttribute('ID', $aop);
        foreach (['T' => $current, 'P' => $previous] as $column => $statement) {
            $this->child($doc, $line, 'PODATEK', $this->amount($statement->{'p'.$aop}))->setAttribute('TIP', $column);
        }
    }

    /**
     * No thousands separator, a decimal point, and 0.00 when there is nothing.
     */
    private function amount(mixed $value): string
    {
        $rounded = round((float) $value, 2);

        return number_format($rounded == 0 ? 0.0 : $rounded, 2, '.', '');
    }

    private function child(\DOMDocument $doc, \DOMElement $parent, string $name, ?string $text = null): \DOMElement
    {
        $element = $doc->createElement($name);
        if ($text !== null) {
            $element->appendChild($doc->createTextNode($text));
        }
        $parent->appendChild($element);

        return $element;
    }
}
