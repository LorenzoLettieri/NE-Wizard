<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Fatturato e incassato di un anno. Il fatturato segue la data della fattura, l'incassato quella del pagamento.
 */
final readonly class RevenueReport
{
    private const MAX_GAPS = 50;

    /** @var list<RevenueDocument> */
    private array $documents;

    /**
     * @param  list<RevenueDocument>  $documents
     * @param  list<array{0: CarbonImmutable, 1: int}>  $collections  data e centesimi, senza note di credito
     */
    public function __construct(
        private int $year,
        array $documents,
        private array $collections,
        private CarbonImmutable $today,
    ) {
        $this->documents = array_values(array_filter($documents, fn (RevenueDocument $document) => $document->issuedOn->year === $year));
    }

    /** @return array{taxable: int, vat: int, total: int, collected: int} */
    public function totals(): array
    {
        $totals = ['taxable' => 0, 'vat' => 0, 'total' => 0, 'collected' => 0];

        foreach ($this->months() as $month) {
            foreach ($totals as $key => $value) {
                $totals[$key] = $value + $month[$key];
            }
        }

        return $totals;
    }

    /** @return array<int, array{taxable: int, vat: int, total: int, collected: int}> */
    public function months(): array
    {
        $months = array_fill(1, 12, ['taxable' => 0, 'vat' => 0, 'total' => 0, 'collected' => 0]);

        foreach ($this->documents as $document) {
            // Senza imponibile il documento resta fuori dal fatturato: contare il totale lo gonfierebbe dell'IVA
            if ($document->taxableCents === null) {
                continue;
            }

            $month = $document->issuedOn->month;
            $months[$month]['taxable'] += $document->taxableCents;
            $months[$month]['vat'] += $document->vatCents;
            $months[$month]['total'] += $document->totalCents;
        }

        foreach ($this->collections as [$date, $cents]) {
            if ($date->year === $this->year) {
                $months[$date->month]['collected'] += $cents;
            }
        }

        return $months;
    }

    /** @return list<array{name: string, documents: int, taxable: int, total: int, share: float}> */
    public function clients(): array
    {
        $clients = [];

        foreach ($this->documents as $document) {
            if ($document->taxableCents === null) {
                continue;
            }

            $clients[$document->clientId] ??= ['name' => $document->clientName, 'documents' => 0, 'taxable' => 0, 'total' => 0];
            $clients[$document->clientId]['documents']++;
            $clients[$document->clientId]['taxable'] += $document->taxableCents;
            $clients[$document->clientId]['total'] += $document->totalCents;
        }

        usort($clients, fn (array $a, array $b) => [$b['taxable'], $a['name']] <=> [$a['taxable'], $b['name']]);
        $taxable = array_sum(array_column($clients, 'taxable'));

        return array_map(fn (array $client) => $client + ['share' => $taxable > 0 ? $client['taxable'] / $taxable * 100 : 0.0], $clients);
    }

    /** @return list<int>  mesi già conclusi senza fatture: può mancare un'importazione */
    public function emptyMonths(): array
    {
        $used = array_map(fn (RevenueDocument $document) => $document->issuedOn->month, $this->documents);

        if ($used === []) {
            return [];
        }

        return array_values(array_filter(
            range(1, 12),
            fn (int $month) => ! in_array($month, $used, true) && CarbonImmutable::create($this->year, $month)->endOfMonth()->lt($this->today),
        ));
    }

    /**
     * Numeri mancanti in ogni serie, tra il primo e l'ultimo presenti. "135/A" e "12/B" sono serie diverse.
     *
     * @return list<string>
     */
    public function missingNumbers(): array
    {
        $series = [];

        foreach ($this->documents as $document) {
            $year = (string) $this->year;
            // L'anno scritto nel numero (12/2026, 2026-12, 12/26) non è il progressivo
            $number = preg_replace(['/^'.$year.'[^\dA-Za-z]+/', '/[^\dA-Za-z]+'.$year.'$/', '/[\/\-.]'.substr($year, 2).'$/'], '', InvoiceKey::normalizeNumber($document->number));

            if (preg_match('/^(\D*)(\d{1,9})(\D*)$/', (string) $number, $parts) === 1) {
                $series[$parts[1].'|'.$parts[3]][(int) $parts[2]] = true;
            }
        }

        $missing = [];

        foreach ($series as $key => $numbers) {
            [$prefix, $suffix] = explode('|', $key, 2);
            ksort($numbers);
            $previous = null;

            foreach (array_keys($numbers) as $number) {
                for ($gap = $previous === null ? $number : $previous + 1; $gap < $number; $gap++) {
                    $missing[] = $prefix.$gap.$suffix;

                    if (count($missing) >= self::MAX_GAPS) {
                        return $missing;
                    }
                }

                $previous = $number;
            }
        }

        return $missing;
    }

    /** Documenti di cui si conosce solo il totale, esclusi dal fatturato */
    public function documentsWithoutTaxable(): int
    {
        return count(array_filter($this->documents, fn (RevenueDocument $document) => $document->taxableCents === null));
    }
}
