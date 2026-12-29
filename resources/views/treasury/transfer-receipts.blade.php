<x-layout>
    <div class="container-fluid">
        <div class="row">
            <div class="col-12 mt-3">
                <a class="btn btn-primary mx-3" href="{{ route('tesoreria.bonifici') }}"><i class="bi bi-arrow-left"></i> Torna Indietro</a>
            </div>
        </div>
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center mx-3">Carica ricevute dei bonifici <x-billing.help topic="bonifici" /></h1>
            </div>
            <livewire:bank-transfer-receipts-form></livewire:bank-transfer-receipts-form>
        </div>
    </div>
    @include('billing.pdf-reader')
</x-layout>
