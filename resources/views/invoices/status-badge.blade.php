@php
    use App\Domain\Billing\InvoiceBalance;

    $balance = $invoice->balance();
    $status = $balance->status();
@endphp
@if ($invoice->isCreditNote())
    <span class="badge rounded-pill text-bg-info">Nota di credito</span>
    @if ($invoice->unappliedCreditCents() > 0)
        <span class="badge rounded-pill text-bg-warning" title="Parte non ancora usata per ridurre una fattura">Da collegare</span>
    @endif
@else
    <span class="badge rounded-pill {{ ['incassata' => 'text-bg-success', 'parziale' => 'text-bg-primary'][$status] ?? 'text-bg-secondary' }}">{{ InvoiceBalance::label($status, $invoice->isReceived()) }}</span>
    @if ($balance->isOverdue())
        <span class="badge rounded-pill text-bg-danger">Scaduta da {{ $balance->daysLate() }} {{ $balance->daysLate() === 1 ? 'giorno' : 'giorni' }}</span>
    @endif
@endif
