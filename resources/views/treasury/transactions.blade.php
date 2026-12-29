<x-layout>
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-12 mt-3 d-flex justify-content-center align-items-center">
                <h1 class="text-center mx-3">Movimenti bancari <x-billing.help topic="movimenti" /></h1>
                @if (auth()->user()->canEditTreasury())
                    <a class="btn btn-outline-primary mx-2" href="{{ route('tesoreria.import') }}"><i class="bi bi-upload"></i> Import</a>
                @endif
            </div>
            <div class="col-12 mt-3">
                @include('partials.page-alerts')
                <livewire:bank-accounts-overview></livewire:bank-accounts-overview>
                @if (auth()->user()->canEditTreasury())
                    <livewire:match-proposals></livewire:match-proposals>
                @endif
                <livewire:bank-transactions-table></livewire:bank-transactions-table>
            </div>
        </div>
    </div>

    @if (auth()->user()->canEditTreasury())
        <div class="modal fade" id="bankTransactionModal" tabindex="-1" aria-label="Movimento bancario" aria-hidden="true" data-livewire-modal>
            <div class="modal-dialog modal-xl">
                <livewire:bank-transaction-form></livewire:bank-transaction-form>
            </div>
        </div>
    @endif
</x-layout>
