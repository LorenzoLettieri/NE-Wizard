<?php

namespace App\Domain\Billing;

/**
 * Fatturato di un anno dalle fatture emesse. Conta la data della fattura, anche se non è ancora pagata.
 */
final readonly class RevenueReport
{
    /** Numeri più alti non sono un progressivo: contengono l'anno o un codice */
    private const MAX_NUMBER = 5000;

    /** @var array<string, int>  mese Y-m => fatturato con IVA in centesimi, solo i mesi con fatture */
    public array $months;

    public int $total;

    public int $taxable;

    public int $vat;

    public int $creditNotes;

    /** @param  list<RevenueDocument>  $documents  tutti dello stesso anno */
    public function __construct(private array $documents)
    {
        $months = [];

        foreach ($documents as $document) {
            $month = $document->issuedOn->format('Y-m');
            $months[$month] = ($months[$month] ?? 0) + $document->totalCents;
        }

        $this->months = $months;
        $this->total = array_sum($months);
        $this->taxable = array_sum(array_map(fn (RevenueDocument $document) => $document->taxableCents, $documents));
        $this->vat = array_sum(array_map(fn (RevenueDocument $document) => $document->vatCents, $documents));
        $this->creditNotes = count(array_filter($documents, fn (RevenueDocument $document) => $document->isCreditNote));
    }

    public function isEmpty(): bool
    {
        return $this->documents === [];
    }

    /** Fatture senza le note di credito */
    public function invoiceCount(): int
    {
        return count($this->documents) - $this->creditNotes;
    }

    /**
     * Numeri che mancano in ogni serie, dal primo all'ultimo presente. "135/A" e "12/B" sono serie diverse.
     *
     * @return list<list<string>> un elenco per serie
     */
    public function missingNumbers(): array
    {
        $series = [];

        foreach ($this->documents as $document) {
            if (preg_match('/^\D*?(\d{1,9})(.*)$/su', $document->number, $parts) === 1 && (int) $parts[1] < self::MAX_NUMBER) {
                $series[mb_strtoupper(trim($parts[2]))][(int) $parts[1]] = true;
            }
        }

        $missing = [];

        foreach ($series as $suffix => $numbers) {
            $gaps = array_values(array_diff(range(1, max(array_keys($numbers))), array_keys($numbers)));

            if ($gaps !== []) {
                $missing[] = array_map(fn (int $number) => $number.$suffix, $gaps);
            }
        }

        return $missing;
    }
}
