<?php

namespace App\Domain\Billing;

/**
 * Aliquote IVA e codici natura proposti nella registrazione manuale.
 * Le fatture importate possono avere altri codici: si mostrano come sono scritti nell'XML.
 */
final class VatCode
{
    private const LABELS = [
        '22' => 'IVA 22%',
        '10' => 'IVA 10%',
        '4' => 'IVA 4%',
        'N6.3' => 'IVA 0% - N6.3 subappalto edile (reverse charge)',
        'N6.7' => 'IVA 0% - N6.7 comparto edile (reverse charge)',
        'N2.2' => 'IVA 0% - N2.2 non soggetta',
        'N4' => 'IVA 0% - N4 esente',
    ];

    /** @return array<string, string> */
    public static function options(): array
    {
        return self::LABELS;
    }

    public static function isKnown(string $code): bool
    {
        return array_key_exists($code, self::LABELS);
    }

    public static function label(?string $code): string
    {
        if ($code === null || $code === '') {
            return 'Più aliquote';
        }

        return self::LABELS[$code] ?? (self::rate($code) > 0 ? "IVA {$code}%" : "IVA 0% - {$code}");
    }

    /** Aliquota percentuale; i codici natura non hanno imposta */
    public static function rate(string $code): int
    {
        return ctype_digit($code) ? (int) $code : 0;
    }

    public static function taxCents(int $taxableCents, string $code): int
    {
        return intdiv($taxableCents * self::rate($code) + 50, 100);
    }
}
