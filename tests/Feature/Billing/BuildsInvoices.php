<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\DueLine;
use App\Models\BillingContact;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Services\Billing\InvoiceData;
use App\Services\Billing\InvoiceWriter;
use Carbon\CarbonImmutable;

/**
 * Fatture inventate per i test, scritte con lo stesso servizio dell'applicazione.
 */
trait BuildsInvoices
{
    protected function contact(string $name = 'Cliente Prova Srl', array $attributes = []): BillingContact
    {
        return BillingContact::firstOrCreate(['name' => $name], $attributes)->refresh();
    }

    protected function line(int $cents, ?string $dueOn = null, ?int $id = null): DueLine
    {
        return new DueLine($cents, $dueOn === null ? null : CarbonImmutable::parse($dueOn), id: $id);
    }

    protected function invoiceData(array $overrides = []): InvoiceData
    {
        $total = $overrides['totalCents'] ?? 100000;
        $isNote = ($overrides['documentType'] ?? 'TD01') === Invoice::CREDIT_NOTE_TYPE;

        return new InvoiceData(...array_merge([
            'direction' => Invoice::ISSUED,
            'documentType' => 'TD01',
            'number' => '1',
            'issuedOn' => CarbonImmutable::parse('2026-11-01'),
            'contactId' => $overrides['contactId'] ?? $this->contact()->id,
            'totalCents' => $total,
            'payableCents' => $total,
            'taxableCents' => $total,
            'vatCents' => 0,
            'vatCode' => 'N6.3',
            'dues' => $isNote ? [] : [$this->line($overrides['payableCents'] ?? $total, '2026-12-01')],
        ], $overrides));
    }

    /** Quanto resta da incassare o da pagare, in centesimi */
    protected function residual(Invoice $invoice): int
    {
        return $invoice->dues->sum(fn (InvoiceDue $due) => $due->residualCents());
    }

    protected function invoice(array $overrides = []): Invoice
    {
        return app(InvoiceWriter::class)->create($this->invoiceData($overrides));
    }
}
