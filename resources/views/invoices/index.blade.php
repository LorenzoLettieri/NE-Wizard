<x-layout>
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-12 mt-3 d-flex justify-content-center align-items-center">
                <h1 class="text-center mx-3">Fatture <x-billing.help topic="dove" /></h1>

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

                @can('fatture.export')
                <div>
                    <button type="button" class="btn btn-outline-primary mx-2" data-bs-toggle="modal" data-bs-target="#exportInvoicesModal">
                        <i class="bi bi-file-earmark-spreadsheet"></i> Export
                    </button>
                </div>
                @endcan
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

    @can('fatture.export')
    <div class="modal fade" id="exportInvoicesModal" tabindex="-1" aria-labelledby="exportInvoicesLabel" aria-hidden="true">
        <div class="modal-dialog">
            <form method="GET" action="{{ route('exports.fatture') }}" class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="exportInvoicesLabel"><i class="bi bi-file-earmark-spreadsheet"></i> Esporta fatture</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label" for="export-direction">Direzione</label>
                        <select name="direction" id="export-direction" class="form-select">
                            <option value="">Emesse e ricevute</option>
                            @foreach (\App\Models\Invoice::DIRECTIONS as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="export-start">Dal</label>
                            <input type="date" name="start" id="export-start" class="form-control" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="export-end">Al</label>
                            <input type="date" name="end" id="export-end" class="form-control" required>
                        </div>
                    </div>
                    <div class="form-text mt-2">Conta la data della fattura.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Annulla</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-download"></i> Scarica Excel</button>
                </div>
            </form>
        </div>
    </div>
    @endcan
</x-layout>
