@php
    $paymentsCount = $row->dues->sum(fn ($due) => $due->payments->count()) + $row->creditApplications->count();
@endphp
<div data-bs-boundary="window" class="dropdown">
    <a class="btn btn-primary dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Azioni">
        <i class="bi bi-pencil"></i>
    </a>

    <ul class="dropdown-menu">
        <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#viewInvoiceModal"
                onclick="Livewire.dispatch('view-invoice', {id: {{ $row->id }}})">
                <i class="bi bi-eye me-2"></i> Dettaglio
            </button></li>
        @can('update', $row)
        <li><a class="dropdown-item text-warning" href="{{ route('fatture.edit', $row->id) }}">
                <i class="bi bi-pencil me-2"></i> Modifica
            </a></li>
        @endcan
        @can('delete', $row)
        <li><hr class="dropdown-divider"></li>
        <li><button type="button" class="dropdown-item text-danger" data-bs-toggle="modal" data-bs-target="#deleteInvoiceModal{{ $row->id }}">
                <i class="bi bi-trash me-2"></i> Elimina
            </button></li>
        @endcan
    </ul>

    @can('delete', $row)
    <div class="modal fade" id="deleteInvoiceModal{{ $row->id }}" tabindex="-1" aria-labelledby="deleteInvoiceLabel{{ $row->id }}" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h1 class="modal-title fs-5 text-wrap" id="deleteInvoiceLabel{{ $row->id }}">Eliminare {{ mb_strtolower($row->documentLabel()) }} {{ $row->number }}?</h1>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body text-wrap">
                    Verranno eliminati anche gli allegati{{ $paymentsCount > 0 ? ' e '.($paymentsCount === 1 ? '1 pagamento registrato' : "{$paymentsCount} pagamenti registrati") : '' }}.
                    L'operazione non si può annullare.
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Chiudi</button>
                    <form method="POST" action="{{ route('fatture.delete', $row->id) }}">
                        @method('DELETE')
                        @csrf
                        <button type="submit" class="btn btn-danger">Sì, elimina</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
    @endcan
</div>
