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

    /** Sotto questa lunghezza un inizio in comune può essere un caso */
    private const MIN_PREFIX = 8;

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

    /** Lo stesso nome scritto due volte, una delle quali troncata dalla banca */
    public static function similar(string $first, string $second): bool
    {
        // Una lettera isolata, come l'iniziale rimasta da un nome troncato, non aiuta a distinguere
        $trim = fn (string $name) => implode(' ', array_filter(explode(' ', self::normalize($name)), fn (string $word) => strlen($word) > 1));
        [$a, $b] = [$trim($first), $trim($second)];

        return self::same($first, $second) || (min(strlen($a), strlen($b)) >= self::MIN_PREFIX && (str_starts_with($a, $b) || str_starts_with($b, $a)));
    }

    /** Due descrizioni della stessa spesa: hanno in comune due parole, o l'unica che conta */
    public static function shareWords(string $first, string $second): bool
    {
        $words = fn (string $text) => array_unique(array_filter(explode(' ', self::normalize($text)), fn (string $word) => strlen($word) > 3));
        $a = $words($first);

        return $a !== [] && count(array_intersect($a, $words($second))) >= min(2, count($a));
    }

    /** Tutte le parole che contano di un nome, anche dentro altre parole del testo */
    public static function longWordsAppearIn(string $text, string $name): bool
    {
        $text = self::normalize($text);
        $words = array_filter(explode(' ', self::normalize($name)), fn (string $word) => strlen($word) > 3);

        return $words !== [] && array_filter($words, fn (string $word) => ! str_contains($text, $word)) === [];
    }

    /** Un nome scritto tutto maiuscolo dalla banca, come lo si scrive in rubrica */
    public static function display(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        if ($name !== mb_strtoupper($name)) {
            return $name;
        }

        $name = (string) preg_replace_callback('/(^|[\s.\'’])(\p{L})/u', fn (array $match) => $match[1].mb_strtoupper($match[2]), mb_strtolower($name));

        return (string) preg_replace(['/\bS\.? ?P\.? ?A\.?$/i', '/\bS\.? ?R\.? ?(L\.?)?$/i', '/\bS\.? ?R\.? ?L\.? ?S\.?$/i', '/\bS\.? ?N\.? ?C\.?$/i', '/\bS\.? ?A\.? ?S\.?$/i'], ['S.p.A.', 'S.r.l.', 'S.r.l.s.', 'S.n.c.', 'S.a.s.'], $name);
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
