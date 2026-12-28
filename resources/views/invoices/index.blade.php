<x-layout>
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-12 mt-3 d-flex justify-content-center align-items-center">
                <h1 class="text-center mx-3">Fatture</h1>

                @can('create', \App\Models\Invoice::class)
                <div>
                    <a class="btn btn-success mx-2" href="{{ route('fatture.create') }}" title="Registra fattura">
                        <i class="bi bi-plus"></i>
                    </a>
                </div>
                @endcan

                @if (auth()->user()->canImportInvoices())
                <div>
                    <a class="btn btn-outline-primary mx-2" href="{{ route('fatture.import') }}">
                        <i class="bi bi-upload"></i> Import
                    </a>
                </div>
                @endif
            </div>

            <div class="col-12">
                @include('partials.page-alerts')
                <livewire:invoices-table></livewire:invoices-table>
            </div>
        </div>
    </div>

    <div class="modal fade" id="viewInvoiceModal" tabindex="-1" aria-label="Dettaglio fattura" aria-hidden="true" data-livewire-modal>
        <div class="modal-dialog modal-xl">
            <livewire:view-invoice></livewire:view-invoice>
        </div>
    </div>
</x-layout>
