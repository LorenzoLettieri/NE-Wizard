<div data-bs-boundary="window" class="dropdown">
    @canany(['update', 'delete'], $row)
    <a class="btn btn-primary dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Azioni">
        <i class="bi bi-pencil"></i>
    </a>

    <ul class="dropdown-menu">
        @can('update', $row)
        <li><button type="button" class="dropdown-item text-warning" data-bs-toggle="modal" data-bs-target="#billingContactModal"
                onclick="Livewire.dispatch('edit-billing-contact', {id: {{ $row->id }}})">
                <i class="bi bi-pencil me-2"></i> Modifica
            </button></li>
        @endcan
        @can('delete', $row)
        <li><button type="button" class="dropdown-item text-danger" data-bs-toggle="modal" data-bs-target="#deleteContactModal{{ $row->id }}">
                <i class="bi bi-trash me-2"></i> Elimina
            </button></li>
        @endcan
    </ul>
    @endcanany

    @can('delete', $row)
    <div class="modal fade" id="deleteContactModal{{ $row->id }}" tabindex="-1" aria-labelledby="deleteContactLabel{{ $row->id }}" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h1 class="modal-title fs-5 text-wrap" id="deleteContactLabel{{ $row->id }}">Eliminare {{ $row->name }}?</h1>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                @if ($row->invoices_count > 0)
                    <div class="modal-body text-wrap">Il contatto ha {{ $row->invoices_count }} fatture registrate: non si può eliminare finché esistono.</div>
                @endif
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Chiudi</button>
                    @if ($row->invoices_count === 0)
                    <form method="POST" action="{{ route('fatture.contatti.delete', $row) }}">
                        @method('DELETE')
                        @csrf
                        <button type="submit" class="btn btn-danger">Sì, elimina</button>
                    </form>
                    @endif
                </div>
            </div>
        </div>
    </div>
    @endcan
</div>
