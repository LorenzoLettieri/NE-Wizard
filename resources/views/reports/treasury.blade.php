<x-layout>
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center mx-3">Costi e autonomia <x-billing.help topic="autonomia" /></h1>
                <livewire:treasury-stats></livewire:treasury-stats>
            </div>
        </div>
    </div>
    @include('billing.chart-script')
    @include('billing.print')
</x-layout>
