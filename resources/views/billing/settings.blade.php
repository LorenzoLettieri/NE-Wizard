<x-layout>
    <x-billing.navbar />
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center">Conti e tipi di spesa</h1>
                <p class="text-center text-body-secondary">Servono alla <a href="{{ route('fatturazione') }}">Fatturazione</a> per riconoscere i movimenti della banca.</p>
            </div>
            <div class="col-12 col-lg-8 my-3">
                <livewire:bank-accounts-manager></livewire:bank-accounts-manager>
            </div>
            <div class="col-12 col-lg-8 my-3">
                <livewire:expense-categories-manager></livewire:expense-categories-manager>
            </div>
        </div>
    </div>
</x-layout>
