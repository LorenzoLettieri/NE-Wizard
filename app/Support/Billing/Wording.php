<?php

namespace App\Support\Billing;

use Carbon\CarbonImmutable;

/**
 * Date, giorni e quantità scritti come nelle schermate della Fatturazione.
 */
final class Wording
{
    /** Termini di pagamento proposti, in giorni dalla data della fattura */
    private const TERMS = [30, 60, 90, 120, 150, 180];

    public const NO_TERM = '';

    /** Il termine di pagamento non è tra quelli proposti: la scadenza si scrive a mano */
    public const OTHER_DATE = 'x';

    public static function date(?CarbonImmutable $date): string
    {
        return $date?->format('d/m/Y') ?? '';
    }

    /** "dicembre 2026", da una data o da un mese Y-m */
    public static function month(CarbonImmutable|string $month): string
    {
        return self::parse($month)->locale('it')->translatedFormat('F Y');
    }

    /** "dic 26" */
    public static function shortMonth(CarbonImmutable|string $month): string
    {
        return self::parse($month)->locale('it')->translatedFormat('M y');
    }

    /** "dicembre" */
    public static function monthName(CarbonImmutable|string $month): string
    {
        return self::parse($month)->locale('it')->translatedFormat('F');
    }

    public static function days(int $days): string
    {
        return $days === 1 ? '1 giorno' : "{$days} giorni";
    }

    public static function invoices(int $count): string
    {
        return $count === 1 ? '1 fattura' : "{$count} fatture";
    }

    /** Giorni che mancano a una data, negativi se è passata */
    public static function daysTo(CarbonImmutable $date): int
    {
        return (int) BillingClock::today()->diffInDays($date);
    }

    public static function dueState(?CarbonImmutable $dueOn): string
    {
        if ($dueOn === null) {
            return 'Senza scadenza';
        }

        $days = self::daysTo($dueOn);

        return match (true) {
            $days === 0 => 'Scade oggi',
            $days === 1 => 'Manca 1 giorno',
            $days > 0 => "Mancano {$days} giorni",
            default => 'Scaduta da '.self::days(-$days),
        };
    }

    /** @return array<string, string>  scelte di "Pagamento a" */
    public static function terms(): array
    {
        return [self::NO_TERM => 'Non indicato']
            + array_combine(self::TERMS, array_map(self::days(...), self::TERMS))
            + [self::OTHER_DATE => 'Altra data'];
    }

    /** Il termine che porta dalla data della fattura alla scadenza */
    public static function termBetween(CarbonImmutable $issuedOn, ?CarbonImmutable $dueOn): string
    {
        if ($dueOn === null) {
            return self::NO_TERM;
        }

        $days = (int) $issuedOn->diffInDays($dueOn);

        return in_array($days, self::TERMS, true) ? (string) $days : self::OTHER_DATE;
    }

    /** Scadenza scelta in un modulo: un numero di giorni dalla data della fattura, oppure una data scritta a mano */
    public static function dueDate(mixed $issuedOn, mixed $term, mixed $otherDate): ?CarbonImmutable
    {
        if ($term === self::OTHER_DATE) {
            return self::typedDate($otherDate);
        }

        return in_array((int) $term, self::TERMS, true) ? self::typedDate($issuedOn)?->addDays((int) $term) : null;
    }

    /** Data di una casella, null se manca o non è valida */
    public static function typedDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/', $value, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::parse($value);
    }

    /** "1, 2, 3 e altri 4" */
    public static function some(array $items, int $limit = 12): string
    {
        $extra = count($items) - $limit;

        return implode(', ', array_slice($items, 0, $limit)).($extra > 0 ? " e altri {$extra}" : '');
    }

    /** Peso di una parte sul totale: "3,5%", "42%" */
    public static function share(int $part, int $total): string
    {
        if ($total === 0) {
            return '';
        }

        $share = $part / $total * 100;

        return $part !== 0 && $share < 0.1
            ? 'meno dello 0,1%'
            : (str_contains($text = number_format($share, $share < 10 ? 1 : 0, ',', '.'), ',') ? rtrim(rtrim($text, '0'), ',') : $text).'%';
    }

    private static function parse(CarbonImmutable|string $month): CarbonImmutable
    {
        return is_string($month) ? CarbonImmutable::parse(substr($month, 0, 7).'-01') : $month;
    }
}
