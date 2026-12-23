<?php

declare(strict_types=1);

namespace App\Service\Invoice;

/**
 * Turns the unit a user typed on an invoice line into the code an e-invoice
 * needs: e-SLOG 2.0 takes the unit of measure (BT-130) from UN/ECE
 * Recommendation 20.
 */
final class EslogUnitCode
{
    /** "One": the unit for a line that is counted but has no unit of its own. */
    public const ONE = 'C62';

    /** Units as they are typed in Birokrat, by the code they stand for. */
    private const UNITS = [
        'C62' => ['x', 'enota'],
        'H87' => ['kos', 'kom', 'pc', 'pcs'],
        'HUR' => ['h', 'ura', 'ure', 'uri', 'ur', 'hr'],
        'MIN' => ['min'],
        'DAY' => ['dan', 'dni', 'dn', 'd'],
        'WEE' => ['teden', 'ted'],
        'MON' => ['mes', 'mesec'],
        'ANN' => ['leto', 'let'],
        'KMT' => ['km'],
        'MTR' => ['m'],
        'MTK' => ['m2', 'm²'],
        'MTQ' => ['m3', 'm³'],
        'KGM' => ['kg'],
        'GRM' => ['g'],
        'TNE' => ['t'],
        'LTR' => ['l', 'lit'],
        'KWH' => ['kwh'],
        'SET' => ['kpl', 'kompl', 'set'],
        'LS' => ['pav', 'pavš', 'pavs'],
        'E48' => ['stor'],
        'P1' => ['%'],
    ];

    /**
     * A unit that is itself one of the codes above is kept. A unit this list
     * does not know becomes "one", so that an issued invoice can still be exported.
     */
    public static function for(?string $unit): string
    {
        $unit = rtrim(trim((string) $unit), '.');
        if ($unit === '') {
            return self::ONE;
        }

        $code = mb_strtoupper($unit);
        if (isset(self::UNITS[$code])) {
            return $code;
        }

        $typed = mb_strtolower($unit);
        foreach (self::UNITS as $code => $names) {
            if (in_array($typed, $names, true)) {
                return $code;
            }
        }

        return self::ONE;
    }
}
