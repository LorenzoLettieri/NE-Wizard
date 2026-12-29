<?php

namespace App\Domain\Treasury\Pdf;

/**
 * Le date scritte per esteso nei documenti della banca, come "al 31 marzo 2026".
 */
final class ItalianMonth
{
    private const NAMES = ['gennaio', 'febbraio', 'marzo', 'aprile', 'maggio', 'giugno', 'luglio', 'agosto', 'settembre', 'ottobre', 'novembre', 'dicembre'];

    /** @return string|null  Y-m-d della prima data per esteso dopo la parola "al" */
    public static function closingDate(string $text): ?string
    {
        if (preg_match('/\bal (\d{1,2}) ('.implode('|', self::NAMES).') (20\d\d)/iu', $text, $match) !== 1) {
            return null;
        }

        $month = (int) array_search(mb_strtolower($match[2]), self::NAMES, true) + 1;

        return checkdate($month, (int) $match[1], (int) $match[3]) ? sprintf('%s-%02d-%02d', $match[3], $month, $match[1]) : null;
    }
}
