<x-layout>
    <div class="container-fluid">
        <div class="row justify-content-center">
            <div class="col-12 mt-3 d-flex justify-content-center align-items-center">
                <h1 class="text-center mx-3">Rubrica <x-billing.help topic="rubrica" /></h1>

                @can('create', \App\Models\BillingContact::class)
                <div>
                    <button type="button" class="btn btn-success mx-2" title="Nuovo contatto" data-bs-toggle="modal"
                        data-bs-target="#billingContactModal" onclick="Livewire.dispatch('create-billing-contact')">
                        <i class="bi bi-plus"></i>
                    </button>
                </div>
                @endcan
            </div>

            <div class="col-12">
                @include('partials.page-alerts')
                <livewire:billing-contacts-table></livewire:billing-contacts-table>
            </div>
        </div>
    </div>

    @can('create', \App\Models\BillingContact::class)
        @include('billing.contact-modal')
    @endcan
</x-layout>
