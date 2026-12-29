<x-layout>
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-12 mt-3 d-flex flex-wrap justify-content-center align-items-center gap-2">
                <h1 class="text-center mx-3">Bonifici <x-billing.help topic="bonifici" /></h1>
                <a class="btn btn-outline-primary mx-2" href="{{ route('reports.clienti-fornitori', ['vista' => 'fornitori']) }}"><i class="bi bi-people" aria-hidden="true"></i> Per nome</a>
                @can('create', \App\Models\BankTransfer::class)
                    <a class="btn btn-outline-primary mx-2" href="{{ route('tesoreria.bonifici.import') }}"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Carica ricevute</a>
                    <a class="btn btn-success mx-2" href="{{ route('tesoreria.bonifici.create') }}" title="Registra bonifico"><i class="bi bi-plus"></i></a>
                @endcan
            </div>
            <div class="col-12 mt-3">
                @include('partials.page-alerts')
                <livewire:bank-transfers-table></livewire:bank-transfers-table>
            </div>
        </div>
    </div>
</x-layout>
