<?php

namespace App\Domain\Billing;

use InvalidArgumentException;

/**
 * Conversione tra gli importi decimali del database e i centesimi interi usati nei calcoli.
 */
final class Cents
{
    public static function from(string|int|float|null $amount): int
    {
        if ($amount === null || $amount === '') {
            return 0;
        }

        if (is_int($amount)) {
            return $amount * 100;
        }

        $value = is_float($amount) ? number_format($amount, 4, '.', '') : trim($amount);

        if (preg_match('/^([+-]?)(\d*)(?:\.(\d*))?$/', $value, $parts) !== 1 || $parts[2].($parts[3] ?? '') === '') {
            throw new InvalidArgumentException("Importo non valido: {$value}");
        }

        $decimals = str_pad($parts[3] ?? '', 3, '0');
        $cents = (int) $parts[2] * 100 + (int) substr($decimals, 0, 2) + ((int) $decimals[2] >= 5 ? 1 : 0);

        return $parts[1] === '-' ? -$cents : $cents;
    }

    /** Come from(), ma null per ciò che non è un importo: serve ai form durante la compilazione */
    public static function tryFrom(mixed $amount): ?int
    {
        if ($amount === null || $amount === '' || ! is_scalar($amount) || is_bool($amount)) {
            return null;
        }

        try {
            return self::from($amount);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function toDecimal(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Formato italiano per le pagine: 1.234,50 €, con uno spazio che non va a capo */
    public static function format(int $cents): string
    {
        return ($cents < 0 ? '-' : '').number_format(intdiv(abs($cents), 100), 0, ',', '.')
            .','.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT)."\u{00A0}€";
    }
}
