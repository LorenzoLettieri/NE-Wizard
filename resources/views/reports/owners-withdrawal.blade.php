<x-layout>
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-12 col-xl-10 mt-3">
                <h1 class="text-center mx-3">Prelievo soci <x-billing.help topic="prelievo" /></h1>
                <livewire:owners-withdrawal-simulator></livewire:owners-withdrawal-simulator>
            </div>
        </div>
    </div>
    @include('billing.print')
</x-layout>
