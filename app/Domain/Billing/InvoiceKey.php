<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Chiave che riconosce la stessa fattura, registrata a mano o importata.
 *
 * Fattura e nota di credito possono avere lo stesso numero, quindi la natura fa parte della chiave.
 */
final class InvoiceKey
{
    /** Le nostre fatture: il numero non si ripete nello stesso anno */
    public static function issued(CarbonImmutable $issuedOn, bool $isCreditNote, string $number): string
    {
        return implode('|', ['emessa', $issuedOn->year, self::kind($isCreditNote), self::normalizeNumber($number)]);
    }

    /** Fatture dei fornitori: fornitori diversi usano gli stessi numeri */
    public static function received(int $contactId, CarbonImmutable $issuedOn, bool $isCreditNote, string $number): string
    {
        return implode('|', ['ricevuta', $contactId, $issuedOn->toDateString(), self::kind($isCreditNote), self::normalizeNumber($number)]);
    }

    /** Fatture aggiunte a mano allo scadenzario: non impediscono di registrare quella vera con lo stesso numero */
    public static function scheduled(int $contactId, CarbonImmutable $issuedOn, string $number): string
    {
        return implode('|', ['scadenzario', $contactId, $issuedOn->toDateString(), self::normalizeNumber($number)]);
    }

    public static function normalizeNumber(string $number): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $number));
    }

    private static function kind(bool $isCreditNote): string
    {
        return $isCreditNote ? 'nc' : 'fattura';
    }
}
