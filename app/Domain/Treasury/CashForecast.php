<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Previsione del saldo per il mese in corso e i tre successivi: ogni mese parte da come finisce il precedente.
 *
 * Le fatture già scadute senza una nuova data prevista non entrano nel saldo: non si sa se e quando arriveranno.
 */
final readonly class CashForecast
{
    public const MONTHS = 4;

    /** @var array<string, ForecastMonth>  per mese Y-m */
    public array $months;

    /** @var list<ForecastEntry> fatture scadute, fuori dal saldo */
    public array $overdue;

    /** @var list<ForecastEntry> fatture senza scadenza, fuori dal saldo */
    public array $undated;

    /**
     * @param  list<ForecastEntry>  $dues  fatture da incassare, alla data prevista o alla scadenza
     * @param  list<ForecastEntry>  $expenses  spese ricorrenti, spese presunte e bonifici in attesa
     */
    public function __construct(int $balanceCents, array $dues, array $expenses, CarbonImmutable $today)
    {
        $this->undated = array_values(array_filter($dues, fn (ForecastEntry $due) => $due->on === null));
        $this->overdue = array_values(array_filter($dues, fn (ForecastEntry $due) => $due->on !== null && $due->on->lt($today)));

        // Una spesa con il giorno già passato non è ancora uscita: conta come se uscisse oggi
        $entries = [
            ...array_filter($dues, fn (ForecastEntry $due) => $due->on !== null && $due->on->gte($today)),
            ...array_map(fn (ForecastEntry $expense) => $expense->onOrAfter($today), $expenses),
        ];

        // Nello stesso giorno prima le uscite: il saldo più basso della giornata è quello che conta
        usort($entries, fn (ForecastEntry $a, ForecastEntry $b) => [$a->on, $a->cents, $a->label] <=> [$b->on, $b->cents, $b->label]);

        $balance = $balanceCents;
        $result = [];

        foreach (self::monthsFrom($today) as $month) {
            $opening = $balance;
            $rows = [];
            $income = $expense = 0;

            foreach ($entries as $entry) {
                if ($entry->on->isSameMonth($month)) {
                    $entry->cents > 0 ? $income += $entry->cents : $expense -= $entry->cents;
                    $balance += $entry->cents;
                    $rows[] = ['entry' => $entry, 'balance' => $balance];
                }
            }

            $result[$month->format('Y-m')] = new ForecastMonth($month, $opening, $balance, $income, $expense, $rows);
        }

        $this->months = $result;
    }

    /** @return list<CarbonImmutable>  primo giorno di ogni mese previsto */
    public static function monthsFrom(CarbonImmutable $today): array
    {
        return array_map(fn (int $offset) => $today->startOfMonth()->addMonths($offset), range(0, self::MONTHS - 1));
    }

    /** @param  list<ForecastEntry>  $entries */
    public static function total(array $entries): int
    {
        return array_sum(array_map(fn (ForecastEntry $entry) => $entry->cents, $entries));
    }
}
