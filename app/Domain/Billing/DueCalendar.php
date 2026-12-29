<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Scadenzario: distribuisce i residui aperti nel tempo. Ogni rata conta nel mese della sua scadenza.
 */
final readonly class DueCalendar
{
    /** @param  list<DueLine>  $dues */
    public function __construct(private array $dues, private CarbonImmutable $today) {}

    /** @return array{overdue: int, soon: int, later: int, undated: int, total: int} */
    public function summary(): array
    {
        $summary = ['overdue' => 0, 'soon' => 0, 'later' => 0, 'undated' => 0, 'total' => 0];
        $limit = $this->today->addDays(30);

        foreach ($this->dues as $due) {
            $bucket = match (true) {
                $due->dueOn === null => 'undated',
                $due->isOverdue($this->today) => 'overdue',
                $due->dueOn->lte($limit) => 'soon',
                default => 'later',
            };
            $summary[$bucket] += $due->residualCents();
            $summary['total'] += $due->residualCents();
        }

        return $summary;
    }

    /**
     * Mesi di un anno con il progressivo. Le scadute degli anni precedenti restano fuori dal totale
     * e si indicano a parte, così l'anno non appare più ricco di quello che è.
     *
     * @return array{months: array<int, array{cents: int, running: int, count: int, overdue: int}>, total: int, before: int, count: int, top: ?int}
     */
    public function year(int $year): array
    {
        $months = $counts = $overdue = array_fill(1, 12, 0);
        $before = 0;

        foreach ($this->dues as $due) {
            if ($due->dueOn?->year === $year) {
                $month = $due->dueOn->month;
                $months[$month] += $due->residualCents();
                $counts[$month] += $due->residualCents() > 0 ? 1 : 0;
                $overdue[$month] += $due->isOverdue($this->today) ? 1 : 0;
            } elseif ($due->dueOn !== null && $due->dueOn->year < $year) {
                $before += $due->residualCents();
            }
        }

        $running = 0;
        $rows = [];

        foreach ($months as $month => $cents) {
            $running += $cents;
            $rows[$month] = ['cents' => $cents, 'running' => $running, 'count' => $counts[$month], 'overdue' => $overdue[$month]];
        }

        return [
            'months' => $rows,
            'total' => $running,
            'before' => $before,
            'count' => array_sum($counts),
            // Mese con l'importo più alto, null se nell'anno non scade nulla
            'top' => $running === 0 ? null : (int) array_search(max($months), $months, true),
        ];
    }

    /** @return list<int>  anni con almeno un residuo, più quello corrente */
    public function years(): array
    {
        $years = [$this->today->year];

        foreach ($this->dues as $due) {
            if ($due->dueOn !== null && $due->residualCents() > 0) {
                $years[] = $due->dueOn->year;
            }
        }

        $years = array_values(array_unique($years));
        sort($years);

        return $years;
    }
}
