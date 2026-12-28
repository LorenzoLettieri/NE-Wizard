<?php

namespace App\Support\Billing;

/**
 * Forma unica di partite IVA e codici fiscali, così "IT 123..." e "123..." sono lo stesso contatto.
 */
final class TaxIds
{
    public static function vat(?string $value): ?string
    {
        $value = self::compact($value);

        if ($value !== null && preg_match('/^IT(\d{11})$/', $value, $match) === 1) {
            return $match[1];
        }

        return $value;
    }

    public static function taxCode(?string $value): ?string
    {
        return self::compact($value);
    }

    /** Cifra di controllo di una partita IVA italiana */
    public static function isValidItalianVat(string $value): bool
    {
        if (preg_match('/^\d{11}$/', $value) !== 1 || $value === '00000000000') {
            return false;
        }

        $sum = 0;

        foreach (str_split($value) as $index => $digit) {
            $digit = (int) $digit * ($index % 2 === 1 ? 2 : 1);
            $sum += $digit > 9 ? $digit - 9 : $digit;
        }

        return $sum % 10 === 0;
    }

    private static function compact(?string $value): ?string
    {
        $value = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $value));

        return $value === '' ? null : $value;
    }
}
