<?php

namespace App\Domain\Treasury;

/**
 * Legge importi e date così come li scrivono le banche: numeri di Excel, formato italiano o inglese.
 */
final class StatementValue
{
    public static function cents(mixed $value): ?int
    {
        if (is_int($value) || is_float($value)) {
            return (int) round(round($value * 100, 4));
        }

        if (! is_string($value)) {
            return null;
        }

        $text = (string) preg_replace('/€|EUR|\s|\x{00A0}|\'/iu', '', $value);
        $text = str_replace("\u{2212}", '-', $text);

        if (preg_match('/^[+-]?[\d.,]+[+-]?$/', $text) !== 1 || preg_match('/\d/', $text) !== 1) {
            return null;
        }

        $sign = str_contains($text, '-') ? -1 : 1;
        $text = str_replace(['+', '-'], '', $text);
        $comma = strrpos($text, ',');
        $dot = strrpos($text, '.');

        $text = match (true) {
            // Il separatore più a destra è quello dei decimali
            $comma !== false && $dot !== false && $comma > $dot => str_replace(',', '.', str_replace('.', '', $text)),
            $comma !== false && $dot !== false => str_replace(',', '', $text),
            $comma !== false => str_replace(',', '.', $text),
            preg_match('/^\d{1,3}(\.\d{3})+$/', $text) === 1 => str_replace('.', '', $text),
            default => $text,
        };

        return is_numeric($text) ? $sign * (int) round(round((float) $text * 100, 4)) : null;
    }

    /** @return string|null  Y-m-d */
    public static function day(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            // Giorni contati da Excel: fuori da questo intervallo è un importo, non una data
            return $value > 20000 && $value < 80000 ? gmdate('Y-m-d', ((int) floor($value) - 25569) * 86400) : null;
        }

        $text = trim((string) (is_scalar($value) ? $value : ''));

        if (preg_match('/^(20\d\d)-(\d\d)-(\d\d)/', $text, $iso) === 1) {
            return checkdate((int) $iso[2], (int) $iso[3], (int) $iso[1]) ? "{$iso[1]}-{$iso[2]}-{$iso[3]}" : null;
        }

        if (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4}|\d{2})\b/', $text, $parts) !== 1) {
            return null;
        }

        $year = (int) (strlen($parts[3]) === 2 ? '20'.$parts[3] : $parts[3]);

        return checkdate((int) $parts[2], (int) $parts[1], $year)
            ? sprintf('%04d-%02d-%02d', $year, $parts[2], $parts[1])
            : null;
    }
}
