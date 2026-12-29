@props(['invoice', 'transfer', 'transfers', 'contacts'])

{{-- Bonifico che paga una fattura ricevuta --}}
@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\Wording;

    $difference = $transfer ? $transfer->cents() - Cents::from($invoice->payable_amount) : 0;
@endphp
@if (! $transfer)
    <span class="warning">Nessun bonifico trovato</span>
@else
    @if ($transfer->transaction)
        Pagata il {{ Wording::date($transfer->transaction->booked_on) }}
    @elseif ($transfers->isPending($transfer))
        <span class="warning">Bonifico in attesa</span>
    @else
        Bonifico del {{ Wording::date($transfer->ordered_on) }}
    @endif
    @if (abs($difference) >= 50)
        <div class="warning" style="margin: 0">Bonifico {{ Cents::format($transfer->cents()) }}: {{ Cents::format(abs($difference)) }} in {{ $difference > 0 ? 'più' : 'meno' }}</div>
    @endif
    @if ($contacts->isOwnIban($transfer->iban))
        <div class="negative">Verso l'IBAN del tuo conto</div>
    @endif
@endif
