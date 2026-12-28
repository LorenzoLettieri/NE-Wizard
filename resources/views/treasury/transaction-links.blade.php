@php
    use App\Domain\Billing\Cents;
@endphp
@if ($row->is_internal_transfer)
    <span class="badge rounded-pill text-bg-secondary">Giro tra conti propri</span>
@endif
@foreach ($row->payments as $payment)
    <div class="small">Fattura {{ $payment->due->invoice->number }} · {{ $payment->due->invoice->counterparty_name }}</div>
@endforeach
@if ($row->payments->isNotEmpty() && $row->unmatchedCents() > 0)
    <div class="small text-warning-emphasis">Non abbinati {{ Cents::format($row->unmatchedCents()) }}</div>
@endif
@if ($row->transfer)
    <div class="small">Bonifico a {{ $row->transfer->beneficiary_name }}</div>
@endif
@if (! $row->is_internal_transfer && $row->payments->isEmpty() && ! $row->transfer)
    <span class="text-body-secondary">-</span>
@endif
