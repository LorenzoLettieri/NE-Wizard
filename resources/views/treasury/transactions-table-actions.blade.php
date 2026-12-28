<button type="button" class="btn btn-primary btn-sm text-nowrap" data-bs-toggle="modal" data-bs-target="#bankTransactionModal"
    onclick="Livewire.dispatch('manage-bank-transaction', {id: {{ $row->id }}})">
    <i class="bi bi-link-45deg"></i> Abbina
</button>
