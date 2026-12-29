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

    /** Importo scritto da una persona: "1.234,56", "1234.56" o "1234". Null se non è un numero */
    public static function typed(mixed $value): ?int
    {
        if (! is_scalar($value) || is_bool($value)) {
            return null;
        }

        $text = (string) preg_replace('/\s|\x{00A0}|€/u', '', (string) $value);

        // Un punto solo è il separatore delle migliaia soltanto se divide gruppi di tre cifre
        if (str_contains($text, ',') || preg_match('/^-?[1-9]\d{0,2}(\.\d{3})+$/', $text) === 1) {
            $text = str_replace(['.', ','], ['', '.'], $text);
        }

        return preg_match('/^-?\d{1,10}(\.\d+)?$/', $text) === 1 ? (int) round((float) $text * 100) : null;
    }

    /** Come si scrive in una casella: 1234,56 */
    public static function plain(?int $cents): string
    {
        return $cents === null ? '' : str_replace('.', ',', self::toDecimal($cents));
    }

    /** Per i campi scritti a mano: 9800 resta "9800", senza decimali aggiunti */
    public static function short(?int $cents): string
    {
        return (string) preg_replace('/,00$/', '', self::plain($cents));
    }

    public static function toDecimal(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Formato italiano per le pagine: 1.234,50 €, con uno spazio che non va a capo */
    public static function format(int $cents): string
    {
        return self::amount($cents)."\u{00A0}€";
    }

    /** Senza simbolo, per i fogli da stampare: 1.234,50 */
    public static function amount(int $cents): string
    {
        return ($cents < 0 ? '-' : '').number_format(intdiv(abs($cents), 100), 0, ',', '.')
            .','.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }
}
