<?php

namespace App\Domain\Billing;

/**
 * Aliquote IVA e codici natura proposti nella registrazione manuale.
 * Le fatture importate possono avere altri codici: si mostrano come sono scritti nell'XML.
 */
final class VatCode
{
    private const LABELS = [
        '22' => '22%',
        '10' => '10%',
        '4' => '4%',
        'N6.3' => '0% N6.3 rev. charge subappalto',
        'N6.7' => '0% N6.7 rev. charge comparto edile',
        'N2.2' => '0% N2.2 non soggetta',
        'N4' => '0% N4 esente',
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
