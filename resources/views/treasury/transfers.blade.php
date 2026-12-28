<x-layout>
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-12 mt-3 d-flex justify-content-center align-items-center">
                <h1 class="text-center mx-3">Bonifici</h1>
                @can('create', \App\Models\BankTransfer::class)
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
