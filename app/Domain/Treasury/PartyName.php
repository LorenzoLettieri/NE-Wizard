<?php

namespace App\Domain\Treasury;

use Illuminate\Support\Str;

/**
 * Confronta i nomi della rubrica con quelli scritti dalla banca: senza accenti, punteggiatura e forma societaria.
 */
final class PartyName
{
    private const LEGAL_FORMS = '/\b(s\.?\s?r\.?\s?l\.?\s?s?|s\.?\s?p\.?\s?a|s\.?\s?n\.?\s?c|s\.?\s?a\.?\s?s)\b\.?/i';

    /** Le banche troncano i nomi lunghi: bastano i primi caratteri */
    private const TRUNCATED_LENGTH = 24;

    public static function normalize(string $name): string
    {
        $name = str_replace(['\'', '’', '`'], '', Str::ascii($name));
        $name = (string) preg_replace(self::LEGAL_FORMS, ' ', $name);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($name)));
    }

    public static function same(string $first, string $second): bool
    {
        $words = function (string $name): array {
            $words = explode(' ', self::normalize($name));
            sort($words);

            return $words;
        };

        return self::normalize($first) !== '' && $words($first) === $words($second);
    }

    public static function appearsIn(string $text, string $name): bool
    {
        $name = self::normalize($name);

        return $name !== '' && self::normalizedAppearsIn(self::normalize($text), $name);
    }

    /** Come appearsIn(), per chi confronta un testo con molti nomi e li ha già normalizzati */
    public static function normalizedAppearsIn(string $text, string $name): bool
    {
        if ($name === '') {
            return false;
        }

        if (array_diff(explode(' ', $name), explode(' ', $text)) === []) {
            return true;
        }

        return strlen($name) > self::TRUNCATED_LENGTH && str_contains($text, substr($name, 0, self::TRUNCATED_LENGTH));
    }
}
