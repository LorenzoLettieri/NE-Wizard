<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Previsione del saldo per il mese in corso e i tre successivi: ogni mese parte da come finisce il precedente.
 *
 * Le rate già scadute senza una nuova data prevista non entrano nel saldo: non si sa se e quando arriveranno.
 */
final readonly class CashForecast
{
    public const MONTHS = 4;

    /** @var list<ForecastMonth> */
    public array $months;

    /** @var list<ForecastEntry>  rate scadute, fuori dal saldo */
    public array $overdue;

    /** @var list<ForecastEntry>  rate senza scadenza, fuori dal saldo */
    public array $undated;

    /** Primo giorno in cui il saldo previsto va sotto zero */
    public ?CarbonImmutable $firstNegativeOn;

    /**
     * @param  list<ForecastEntry>  $dues  rate da incassare, alla data prevista o alla scadenza
     * @param  list<ForecastEntry>  $expenses  spese presunte e bonifici in attesa
     * @param  list<RecurringItem>  $recurring
     */
    public function __construct(public ?int $balanceCents, array $dues, array $expenses, array $recurring, CarbonImmutable $today)
    {
        $this->undated = array_values(array_filter($dues, fn (ForecastEntry $due) => $due->on === null));
        $this->overdue = array_values(array_filter($dues, fn (ForecastEntry $due) => $due->on !== null && $due->on->lt($today)));

        $entries = array_filter($dues, fn (ForecastEntry $due) => $due->on !== null && $due->on->gte($today));

        // Una spesa con il giorno già passato non è ancora uscita: conta come se uscisse oggi
        foreach ($expenses as $expense) {
            $entries[] = $expense->onOrAfter($today);
        }

        $months = array_map(fn (int $offset) => $today->startOfMonth()->addMonths($offset), range(0, self::MONTHS - 1));

        foreach ($recurring as $item) {
            foreach ($months as $month) {
                $entry = $item->entryFor($month);

                if ($entry !== null) {
                    $entries[] = $entry->onOrAfter($today);
                }
            }
        }

        // Nello stesso giorno prima le uscite: il saldo più basso della giornata è quello che conta
        usort($entries, fn (ForecastEntry $a, ForecastEntry $b) => [$a->on, $a->cents, $a->label] <=> [$b->on, $b->cents, $b->label]);

        $balance = $balanceCents;
        $firstNegativeOn = $balance !== null && $balance < 0 ? $today : null;
        $result = [];

        foreach ($months as $month) {
            $opening = $balance;
            $rows = [];
            $income = $expense = 0;

            foreach ($entries as $entry) {
                if (! $entry->on->isSameMonth($month)) {
                    continue;
                }

                $entry->cents > 0 ? $income += $entry->cents : $expense -= $entry->cents;

                if ($balance !== null) {
                    $balance += $entry->cents;
                    $firstNegativeOn ??= $balance < 0 ? $entry->on : null;
                }

                $rows[] = ['entry' => $entry, 'balance' => $balance];
            }

            $result[] = new ForecastMonth($month, $opening, $balance, $income, $expense, $rows);
        }

        $this->months = $result;
        $this->firstNegativeOn = $firstNegativeOn;
    }

    /** @param  list<ForecastEntry>  $entries */
    public static function total(array $entries): int
    {
        return array_sum(array_map(fn (ForecastEntry $entry) => $entry->cents, $entries));
    }
}
