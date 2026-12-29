@php
    $isReceived = $direction === \App\Models\Invoice::RECEIVED;
@endphp
<x-layout>
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center">Scadenzario <x-billing.help topic="scadenzario" /></h1>
                <ul class="nav nav-pills justify-content-center my-3">
                    <li class="nav-item"><a class="nav-link {{ $isReceived ? '' : 'active' }}" @unless ($isReceived) aria-current="page" @endunless href="{{ route('fatture.scadenze') }}">Da incassare</a></li>
                    <li class="nav-item"><a class="nav-link {{ $isReceived ? 'active' : '' }}" @if ($isReceived) aria-current="page" @endif href="{{ route('fatture.scadenze', ['direzione' => 'ricevute']) }}">Da pagare</a></li>
                </ul>
            </div>
            <div class="col-12 col-xl-10">
                <livewire:invoice-dues-summary :direction="$direction"></livewire:invoice-dues-summary>
            </div>
            <div class="col-12">
                <livewire:invoice-dues-table :direction="$direction"></livewire:invoice-dues-table>
            </div>
            @unless ($isReceived)
                <div class="col-12 col-xl-10 mb-4">
                    <livewire:late-cost-summary></livewire:late-cost-summary>
                </div>
            @endunless
        </div>
    </div>

    @if (auth()->user()->canEditInvoices())
        <div class="modal fade" id="invoicePaymentModal" tabindex="-1" aria-label="Pagamenti della rata" aria-hidden="true" data-livewire-modal>
            <div class="modal-dialog modal-lg">
                <livewire:invoice-payment-form></livewire:invoice-payment-form>
            </div>
        </div>
    @endif
    @include('billing.print')
</x-layout>
