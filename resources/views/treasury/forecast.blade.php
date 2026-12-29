<x-layout>
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center mx-3">Previsione di cassa <x-billing.help topic="previsione" /></h1>
                <p class="text-center text-body-secondary">È una stima: parte dal saldo del conto e aggiunge gli incassi alla scadenza e le spese che hai previsto.</p>
            </div>
            @if (auth()->user()->canEditTreasury())
                <div class="col-12 col-lg-6 mb-4"><livewire:recurring-expenses-manager></livewire:recurring-expenses-manager></div>
                <div class="col-12 col-lg-6 mb-4"><livewire:planned-expenses-manager></livewire:planned-expenses-manager></div>
            @endif
            <div class="col-12"><livewire:cash-forecast-board></livewire:cash-forecast-board></div>
        </div>
    </div>
    @include('billing.chart-script')
    @include('billing.print')
</x-layout>
