<x-layout>
    <div class="container-fluid">
        <div class="row">
            <div class="col-12 mt-3">
                <a class="btn btn-primary mx-3" href="{{ route('tesoreria.bonifici') }}"><i class="bi bi-arrow-left"></i> Torna Indietro</a>
            </div>
        </div>
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center mx-3">{{ $transfer ? 'Modifica bonifico' : 'Registra bonifico' }} <x-billing.help topic="bonifici" /></h1>
                <p class="text-center text-body-secondary mb-0">Per tenere traccia dei bonifici già disposti dal sito della banca: NEwizard non li esegue.</p>
            </div>
            <livewire:bank-transfer-form :transfer="$transfer"></livewire:bank-transfer-form>
        </div>
    </div>
</x-layout>
