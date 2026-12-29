<x-layout>
    <div class="container-fluid">
        <div class="row">
            <div class="col-12 mt-3">
                <a class="btn btn-primary mx-3" href="{{ route('tesoreria.movimenti') }}"><i class="bi bi-arrow-left"></i> Torna Indietro</a>
            </div>
        </div>
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center mx-3">Importa estratto conto <x-billing.help topic="estratto-conto" /></h1>
            </div>
            <livewire:bank-statement-import-form></livewire:bank-statement-import-form>
        </div>
    </div>
    @include('billing.pdf-reader')
</x-layout>
