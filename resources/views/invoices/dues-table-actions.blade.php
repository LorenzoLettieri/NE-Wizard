@if (auth()->user()->canEditInvoices())
    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#invoicePaymentModal"
        onclick="Livewire.dispatch('manage-due', {id: {{ $row->id }}})">
        <i class="bi bi-cash-coin"></i> Pagamenti
    </button>
@endif
