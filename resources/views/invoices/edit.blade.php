<x-layout>
    <div class="container-fluid">
        <div class="row">
            <div class="col-12 mt-3">
                <a class="btn btn-primary mx-3" href="{{ route('fatture.table') }}"><i class="bi bi-arrow-left"></i> Torna Indietro</a>
            </div>
        </div>
        <div class="row justify-content-center">
            <div class="col-12 mt-3">
                <h1 class="text-center mx-3">Modifica {{ mb_strtolower($invoice->documentLabel()) }} {{ $invoice->number }}</h1>
            </div>
            <livewire:invoice-form :invoice="$invoice"></livewire:invoice-form>
        </div>
    </div>
    @include('billing.contact-modal')
</x-layout>
