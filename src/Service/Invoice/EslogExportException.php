<?php

declare(strict_types=1);

namespace App\Service\Invoice;

/**
 * The invoice cannot be written as an e-SLOG document. The message is a
 * translation key that says what is missing.
 */
final class EslogExportException extends \RuntimeException
{
    public static function notIssued(): self
    {
        return new self('invoice.eslog.not_issued');
    }

    public static function vatRegisteredIssuer(): self
    {
        return new self('invoice.eslog.vat_registered_issuer');
    }

    public static function missingRegistrationNumber(): self
    {
        return new self('invoice.eslog.missing_registration_number');
    }

    public static function missingTaxNumber(): self
    {
        return new self('invoice.eslog.missing_tax_number');
    }

    public static function missingCountry(): self
    {
        return new self('invoice.eslog.missing_country');
    }

    public static function missingAccount(): self
    {
        return new self('invoice.eslog.missing_account');
    }

    public static function noLines(): self
    {
        return new self('invoice.eslog.no_lines');
    }
}
