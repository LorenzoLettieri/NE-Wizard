<?php

namespace App\Domain\Treasury;

/**
 * Cerca il numero di una fattura nella causale di un bonifico.
 *
 * Non dipende da un formato: "135/A", "2026/135" e "FPR 135/26" si riconoscono anche se chi paga scrive solo "135".
 */
final class InvoiceCitation
{
    public static function isCitedIn(string $text, string $number, int $year): bool
    {
        $text = self::prepare($text);
        $parts = preg_split('/[^A-Z0-9]+/', self::separate(mb_strtoupper($number)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($parts === []) {
            return false;
        }

        $full = implode('[\s\/\-._]*', array_map(fn (string $part) => ctype_digit($part) ? '0*'.(ltrim($part, '0') ?: '0') : $part, $parts));

        if (count($parts) > 1 && preg_match("/(?<![A-Z0-9]){$full}(?![A-Z0-9])/", $text) === 1) {
            return true;
        }

        $core = self::coreNumber($parts, $year);

        if ($core === null) {
            return false;
        }

        $series = array_values(array_filter($parts, fn (string $part) => strlen($part) === 1 && ctype_alpha($part)));
        preg_match_all("/(?<![A-Z0-9])0*{$core}(?!\d)(?:[\/\-]?([A-Z])(?![A-Z0-9]))?/", $text, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            // "135/B" non cita la 135/A
            if (! isset($match[1]) || in_array($match[1], $series, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Le fatture citate come le scrivono di solito i clienti: "135/A", "FT 136 A".
     *
     * @return list<int>
     */
    public static function numbersIn(string $text): array
    {
        preg_match_all('/(?<!\d)(\d{1,4})\s?[\/\-]?\s?A\b/', $text, $matches);

        return array_values(array_unique(array_map(intval(...), $matches[1])));
    }

    /** Il progressivo di una fattura: 135 per "135/A", "2026/135" e "FPR 135/26" */
    public static function progressive(string $number, int $year): ?int
    {
        $parts = preg_split('/[^A-Z0-9]+/', self::separate(mb_strtoupper($number)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $core = self::coreNumber($parts, $year);

        return $core === null || strlen($core) > 9 ? null : (int) $core;
    }

    /**
     * Il numero vero e proprio, senza l'anno: la parte numerica più lunga che non è l'anno della fattura.
     *
     * @param  list<string>  $parts
     */
    private static function coreNumber(array $parts, int $year): ?string
    {
        $numbers = array_values(array_filter($parts, ctype_digit(...)));
        $withoutYear = array_values(array_filter($numbers, fn (string $part) => ! in_array($part, [(string) $year, substr((string) $year, 2)], true)));
        $numbers = $withoutYear === [] ? $numbers : $withoutYear;
        usort($numbers, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $numbers === [] ? null : (ltrim($numbers[0], '0') ?: null);
    }

    /** Date e importi contengono numeri che sembrerebbero fatture */
    private static function prepare(string $text): string
    {
        $text = (string) preg_replace([
            '/\b\d{1,2}[\/.\-]\d{1,2}[\/.\-](\d{4}|\d{2})\b/',
            '/\b\d{1,3}(\.\d{3})*,\d{2}\b/',
        ], ' ', mb_strtoupper($text));

        return self::separate($text);
    }

    /** "FT135" e "N135" si leggono come "FT 135" e "N 135" */
    private static function separate(string $text): string
    {
        return (string) preg_replace('/\b(FATTURE|FATTURA|FATT|FAT|FATTN|FT|NR|N)(?=\d)/', '$1 ', $text);
    }
}
