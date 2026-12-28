<?php

namespace App\Support\Billing;

/**
 * Forma unica degli IBAN, controllo della cifra di verifica e impronta per la ricerca.
 */
final class Iban
{
    public static function normalize(?string $value): ?string
    {
        $value = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $value));

        return $value === '' ? null : $value;
    }

    public static function isValid(string $iban): bool
    {
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban) !== 1 || (str_starts_with($iban, 'IT') && strlen($iban) !== 27)) {
            return false;
        }

        $remainder = 0;

        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $char) {
            // Le lettere valgono da 10 a 35: il resto si calcola a pezzi perché il numero non sta in un intero
            $value = ctype_digit($char) ? $char : (string) (ord($char) - 55);
            $remainder = (int) ($remainder.$value) % 97;
        }

        return $remainder === 1;
    }

    /** Impronta con la chiave dell'applicazione: chi legge solo il database non può risalire all'IBAN per tentativi */
    public static function hash(?string $value): ?string
    {
        $iban = self::normalize($value);

        return $iban === null ? null : hash_hmac('sha256', $iban, (string) config('app.key'));
    }

    public static function format(?string $value): string
    {
        return trim(chunk_split((string) self::normalize($value), 4, ' '));
    }
}
