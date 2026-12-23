<?php

declare(strict_types=1);

namespace App\Service\Report;

use App\Entity\Organization\Organization;
use App\Entity\Report\FlatRateReturn;

/**
 * Writes the annual DDD-DDD return of a flat-rate taxpayer as an eDavki
 * document (schema DDD_DDD_11.xsd). The file is unsigned: it is meant to be
 * imported into eDavki, checked there and signed by the taxpayer.
 */
final class DddDddXmlWriter
{
    public const SCHEMA_VERSION = 11;

    private const NS = 'http://edavki.durs.si/Documents/Schemas/DDD_DDD_11.xsd';
    private const EDP = 'http://edavki.durs.si/Documents/Schemas/EDP-Common-1.xsd';
    private const XSI = 'http://www.w3.org/2001/XMLSchema-instance';

    /**
     * Attachment lines in schema order. A string names the line of the return
     * that fills it; 0 is a line this export always leaves at zero; null is a
     * line the flat-rate form does not use.
     */
    private const LINES = [
        'E10' => 'e10', 'E20' => 'e20',
        'E30' => 0, 'E40' => 0, 'E50' => 0, 'E60' => 0, 'E70' => 0, 'E75' => 0, 'E80' => 0, 'E83' => 0,
        'E90' => 0, 'E100' => 0, 'E110' => 0, 'E115' => 0, 'E125' => 0, 'E127' => 0, 'E128' => 0,
        'E130' => 'e130',
        'E140' => null, 'E150' => null, 'E430' => null,
        'E500' => 'e500', 'E510' => 'e510',
        'E520' => null,
        'E530' => 0, 'E560' => 0,
        'E570' => null,
        'E580' => 0,
        'E583' => null,
        'E590' => 0, 'E600' => 0, 'E610' => 0, 'E626' => 0,
        'E630' => 'e630',
        'E640' => null, 'E650' => null,
        'E763' => 'e763',
        'E765' => null, 'E767' => null, 'E770' => null,
        'E780' => 'e780',
        'E790' => 0, 'E800' => 0,
        'E810' => 'e810', 'E820' => 'e820', 'E830' => 'e830', 'E840' => 'e840', 'E850' => 'e850',
        'E860' => 'e860', 'E870' => 'e870', 'E880' => 'e880', 'E890' => 'e890',
    ];

    /** Attachments this export never encloses; the schema still wants each flag. */
    private const OTHER_ATTACHMENTS = [
        'Att03', 'Att04', 'Att05', 'Att06', 'Att07a', 'Att08a', 'Att08a1', 'Att08b', 'Att09', 'Att10',
        'Att11', 'Att12', 'Att13', 'Att13a', 'Att14a', 'Att14b', 'Att15', 'AttZSRR1', 'AttZSRR2', 'AttZDavP4',
    ];

    private \DOMDocument $doc;

    public function write(Organization $taxpayer, \DateTimeInterface $from, \DateTimeInterface $to, bool $insuredFromActivity, FlatRateReturn $return): string
    {
        $taxNumber = (string) $taxpayer->getTaxNumber();
        if (preg_match('/^[0-9]{8}$/', $taxNumber) !== 1) {
            throw new \InvalidArgumentException('The taxpayer needs an eight-digit tax number.');
        }

        $this->doc = new \DOMDocument('1.0', 'utf-8');
        $this->doc->formatOutput = true;

        $envelope = $this->doc->createElementNS(self::NS, 'Envelope');
        $envelope->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:edp', self::EDP);
        $envelope->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', self::XSI);
        $this->doc->appendChild($envelope);

        $header = $this->edp($envelope, 'Header');
        $party = $this->edp($header, 'taxpayer');
        $this->edp($party, 'taxNumber', $taxNumber);
        $this->edp($party, 'taxpayerType', 'SP');
        $this->edp($party, 'name', (string) $taxpayer->getName());
        $address = $taxpayer->getAddress();
        if ($address !== null) {
            $this->edp($party, 'address1', (string) $address->getStreetAddress());
            $post = $address->getPost();
            if ($post !== null) {
                $this->edp($party, 'city', (string) $post->getName());
                $this->edp($party, 'postNumber', (string) $post->getCode());
                $this->edp($party, 'postName', (string) $post->getName());
            }
        }
        $this->edp($envelope, 'Signatures');

        $body = $this->add($envelope, 'body');
        $this->edp($body, 'bodyContent');
        $ddd = $this->add($body, 'DDD_DDD');

        $this->add($ddd, 'PeriodStart', $from->format('Y-m-d').'T00:00:00');
        $this->add($ddd, 'PeriodEnd', $to->format('Y-m-d').'T00:00:00');
        $this->add($ddd, 'VrstaOdhodkov', 'Normirani');

        $subject = $this->add($ddd, 'TaxSubjectExt');
        if ((string) $taxpayer->getPhone() !== '' || (string) $taxpayer->getMobile() !== '') {
            $this->add($subject, 'Telephone', (string) ($taxpayer->getPhone() ?: $taxpayer->getMobile()));
        }
        if ((string) $taxpayer->getEmail() !== '') {
            $this->add($subject, 'Mail', (string) $taxpayer->getEmail());
        }
        $this->flag($subject, 'NosilecKmtDej', false);
        $this->flag($subject, 'Resident', true);

        // A flat-rate taxpayer keeps records, not single- or double-entry books, for tax purposes.
        $this->add($ddd, 'AccountingType', 'Records');

        $this->flag($ddd, 'SocialSecurityType1', $insuredFromActivity);
        $this->nil($ddd, 'SocialSecurityType1Amount');
        $this->flag($ddd, 'SocialSecurityType2', !$insuredFromActivity);
        $this->flag($ddd, 'SocialSecurityType3', false);
        $this->nil($ddd, 'SocialSecurityType3Amount');
        $this->flag($ddd, 'SocialSecurityType4', false);
        $this->flag($ddd, 'InsuranceA', $insuredFromActivity);
        $this->flag($ddd, 'InsuranceB', !$insuredFromActivity);
        foreach (['BenefitType1', 'BenefitType2', 'BenefitType4', 'BenefitType3'] as $benefit) {
            $this->flag($ddd, $benefit, false);
        }

        $kind = $this->add($ddd, 'AssessmentOfTaxStatus');
        $this->flag($kind, 'IsAssessmentOfTaxRegular', true);
        foreach (['IsRegularTermination', 'IsExtraordinaryTermination', 'IsStatusChange', 'IsCompanyTransfer', 'IsDebtEnforcement', 'IsAfterTermination'] as $other) {
            $this->flag($kind, $other, false);
        }

        $this->add($ddd, 'NormRate', $return->rules->nominalExpensePercent().'.00');

        $change = $this->add($ddd, 'MannerChange');
        foreach (['IsNormNextYear', 'IsNotNormNextYear', 'IsPavsalKD'] as $option) {
            $this->flag($change, $option, false);
        }

        $this->flag($ddd, 'EnclosedAttAjpes', false);
        $this->flag($ddd, 'StatementSendToAjpes', false);
        $this->flag($ddd, 'EnclosedAtt01d', false);
        $this->flag($ddd, 'EnclosedAtt01n', true);

        $attachment = $this->add($ddd, 'Att01n');
        foreach (self::LINES as $element => $source) {
            if ($source === null) {
                $this->nil($attachment, $element);
            } else {
                $this->add($attachment, $element, $source === 0 ? '0.00' : $return->amount($source));
            }
        }

        foreach (self::OTHER_ATTACHMENTS as $other) {
            $this->flag($ddd, 'Enclosed'.$other, false);
        }
        $this->add($ddd, 'ProgramSignature', 'Birokrat');

        return (string) $this->doc->saveXML();
    }

    private function add(\DOMElement $parent, string $name, ?string $value = null): \DOMElement
    {
        return $this->append($parent, $this->doc->createElementNS(self::NS, $name), $value);
    }

    private function edp(\DOMElement $parent, string $name, ?string $value = null): \DOMElement
    {
        return $this->append($parent, $this->doc->createElementNS(self::EDP, 'edp:'.$name), $value);
    }

    private function flag(\DOMElement $parent, string $name, bool $value): void
    {
        $this->add($parent, $name, $value ? 'true' : 'false');
    }

    private function nil(\DOMElement $parent, string $name): void
    {
        $this->add($parent, $name)->setAttributeNS(self::XSI, 'xsi:nil', 'true');
    }

    private function append(\DOMElement $parent, \DOMElement $element, ?string $value): \DOMElement
    {
        if ($value !== null) {
            $element->appendChild($this->doc->createTextNode($value));
        }
        $parent->appendChild($element);

        return $element;
    }
}
