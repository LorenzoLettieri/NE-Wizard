<x-layout>
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center mx-3">Clienti, fornitori e spese <x-billing.help topic="analisi" /></h1>
                <livewire:party-analysis></livewire:party-analysis>
            </div>
        </div>
    </div>
    @include('billing.chart-script')
    @include('billing.print')
</x-layout>
