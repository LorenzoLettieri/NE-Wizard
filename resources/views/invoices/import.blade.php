<x-layout>
    <div class="container-fluid">
        <div class="row">
            <div class="col-12 mt-3">
                <a class="btn btn-primary mx-3" href="{{ route('fatture.table') }}"><i class="bi bi-arrow-left"></i> Torna Indietro</a>
            </div>
        </div>
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center mx-3">Importa fatture <x-billing.help topic="importa-fatture" /></h1>
            </div>
            <livewire:invoice-import-form></livewire:invoice-import-form>
        </div>
    </div>
</x-layout>
