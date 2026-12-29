<x-layout>
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center mx-3">Report Fatturato <x-billing.help topic="fatturato" /></h1>
            </div>
            <div class="col-12 col-xl-10">
                <livewire:revenue-stats></livewire:revenue-stats>
            </div>
        </div>
    </div>
    @include('billing.chart-script')
    @include('billing.print')
</x-layout>
