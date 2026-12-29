<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Data di una fattura citata in un bonifico: quella scritta nella causale oppure, se manca,
 * una stima dalle fatture con il numero vicino.
 */
final class InvoiceDates
{
    private const DATE = '(\d{1,2}[.\/\-]\d{1,2}[.\/\-](?:\d{4}|\d{2}))(?!\d)';

    /** Oltre questi giorni la data letta è quasi certamente di un altro documento */
    private const MAX_DAYS = 800;

    /** @var array<int, array<int, CarbonImmutable>>  anno => numero => data */
    private array $known = [];

    /** @param  iterable<array{string, CarbonImmutable}>  $invoices  numero e data delle fatture emesse */
    public function __construct(iterable $invoices = [])
    {
        foreach ($invoices as [$number, $issuedOn]) {
            $progressive = InvoiceCitation::progressive($number, $issuedOn->year);

            if ($progressive !== null) {
                $this->known[$issuedOn->year][$progressive] = $issuedOn;
            }
        }
    }

    /** Anche le date lette nelle causali aiutano a stimare quelle mancanti */
    public function learn(string $description, CarbonImmutable $paidOn): void
    {
        foreach ($this->written($description, $paidOn) as $number => $date) {
            $this->known[$date->year][$number] ??= $date;
        }
    }

    /** @return list<int>  giorni tra le fatture con la data scritta nella causale e il pagamento */
    public function writtenDays(string $description, CarbonImmutable $paidOn): array
    {
        return array_values(array_map(fn (CarbonImmutable $date) => (int) $date->diffInDays($paidOn), $this->written($description, $paidOn)));
    }

    /** @return list<int>  giorni stimati per le fatture citate senza data */
    public function estimatedDays(string $description, CarbonImmutable $paidOn): array
    {
        $text = (string) preg_replace('/'.self::DATE.'/', ' ', mb_strtoupper($description));
        preg_match_all('/(?<![A-Z0-9])0*(\d{1,5})\s?[\/\-]\s?[A-Z](?![A-Z0-9])|\b(?:FATTURE|FATTURA|FATT|FT)\.?\s*(?:N\.?R?\.?\s*)?0*(\d{1,5})(?![\d,.])/', $text, $matches, PREG_SET_ORDER);
        $days = [];

        foreach ($matches as $match) {
            $number = (int) ($match[1] !== '' ? $match[1] : $match[2]);
            $date = $this->estimate($number, $paidOn);

            if ($date !== null) {
                $days[$number] = (int) $date->diffInDays($paidOn);
            }
        }

        return array_values($days);
    }

    /** @return array<int, CarbonImmutable>  numero => data */
    private function written(string $description, CarbonImmutable $paidOn): array
    {
        $number = '(?<![A-Z0-9])0*(\d{1,5})';
        preg_match_all('/'.$number.'(?:\s?[\/\-]?\s?[A-Z]\b[;,\s]*(?:DEL\s*)?|(?:[\/\-]\d{2,4})?\s*(?:DEL|DD)\s*)'.self::DATE.'/', mb_strtoupper($description), $matches, PREG_SET_ORDER);
        $dates = [];

        foreach ($matches as [, $found, $written]) {
            $day = StatementValue::day($written);
            $date = $day === null ? null : CarbonImmutable::parse($day);

            if ($date !== null && $date->lte($paidOn) && $date->diffInDays($paidOn) < self::MAX_DAYS) {
                $dates[(int) $found] = $date;
            }
        }

        return $dates;
    }

    private function estimate(int $number, CarbonImmutable $paidOn): ?CarbonImmutable
    {
        foreach ([$paidOn->year, $paidOn->year - 1] as $year) {
            $known = array_filter($this->known[$year] ?? [], fn (CarbonImmutable $date) => $date->lte($paidOn));

            if (isset($known[$number])) {
                return $known[$number];
            }

            $after = array_filter(array_keys($known), fn (int $other) => $other > $number);
            $before = array_filter(array_keys($known), fn (int $other) => $other < $number);

            // Senza un numero più alto già emesso la fattura potrebbe essere di qualunque giorno successivo
            if ($after === []) {
                continue;
            }

            $next = min($after);

            if ($before === []) {
                return $known[$next];
            }

            $previous = max($before);

            if ($known[$previous]->gt($known[$next])) {
                continue;
            }

            $gap = $known[$previous]->diffInDays($known[$next]);

            return $known[$previous]->addDays((int) round($gap * ($number - $previous) / ($next - $previous)));
        }

        return null;
    }
}
