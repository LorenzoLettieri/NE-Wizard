<?php

namespace App\Services\Treasury;

use App\Domain\Treasury\CashAverages;
use App\Domain\Treasury\CashMovement;
use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Carbon\CarbonImmutable;

/**
 * Raccoglie dal database ciò che serve alle medie e ai giorni di incasso.
 */
final class CashAnalysis
{
    public function averages(): CashAverages
    {
        $first = BankTransaction::query()->orderBy('booked_on')->first(['id', 'booked_on'])?->booked_on;
        $last = BankTransaction::query()->orderByDesc('booked_on')->first(['id', 'booked_on'])?->booked_on;

        if ($first === null) {
            return new CashAverages([], null);
        }

        $movements = BankTransaction::query()
            // Un mese in più dei dodici: l'ultimo può essere incompleto
            ->where('booked_on', '>=', $last->startOfMonth()->subMonths(12)->toDateString())
            ->where('is_internal_transfer', false)
            ->with('category')
            ->get()
            ->reject(fn (BankTransaction $transaction) => $transaction->category?->is_investment)
            ->map(fn (BankTransaction $transaction) => new CashMovement(
                $transaction->booked_on,
                $transaction->cents(),
                $transaction->category?->name,
                (bool) $transaction->category?->is_fixed_cost,
            ));

        return new CashAverages($movements->values()->all(), [$first, $last]);
    }

    /**
     * Giorni tra la data della fattura e l'incasso, solo dove c'è un movimento abbinato.
     *
     * @return array{average: ?int, payments: int, clients: list<array{name: string, payments: int, average: int}>}
     */
    public function collectionDays(CarbonImmutable $from): array
    {
        $days = InvoicePayment::query()
            ->where('source', InvoicePayment::SOURCE_BANK)
            ->where('paid_on', '>=', $from->toDateString())
            ->whereHas('due.invoice', fn ($invoice) => $invoice->where('direction', Invoice::ISSUED))
            ->with('due.invoice.contact:id,name')
            ->get()
            ->map(fn (InvoicePayment $payment) => [
                'client' => $payment->due->invoice->contact->name,
                // Un acconto può arrivare prima della fattura
                'days' => max((int) $payment->due->invoice->issued_on->diffInDays($payment->paid_on), 0),
            ])
            ->toBase();

        return [
            'average' => $days->isEmpty() ? null : (int) round($days->avg('days')),
            'payments' => $days->count(),
            'clients' => $days->groupBy('client')
                ->map(fn ($rows, string $name) => ['name' => $name, 'payments' => $rows->count(), 'average' => (int) round($rows->avg('days'))])
                ->sortByDesc('average')
                ->values()
                ->all(),
        ];
    }
}
