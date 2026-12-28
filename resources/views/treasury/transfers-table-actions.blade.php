<div data-bs-boundary="window" class="dropdown">
    @can('update', $row)
    <a class="btn btn-primary dropdown-toggle" href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Azioni">
        <i class="bi bi-pencil"></i>
    </a>

    <ul class="dropdown-menu">
        <li><a class="dropdown-item text-warning" href="{{ route('tesoreria.bonifici.edit', $row->id) }}"><i class="bi bi-pencil me-2"></i> Modifica</a></li>
        <li><button type="button" class="dropdown-item text-danger" data-bs-toggle="modal" data-bs-target="#deleteTransferModal{{ $row->id }}">
                <i class="bi bi-trash me-2"></i> Elimina
            </button></li>
    </ul>

    <div class="modal fade" id="deleteTransferModal{{ $row->id }}" tabindex="-1" aria-labelledby="deleteTransferLabel{{ $row->id }}" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h1 class="modal-title fs-5 text-wrap" id="deleteTransferLabel{{ $row->id }}">Eliminare il bonifico a {{ $row->beneficiary_name }}?</h1>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi"></button>
                </div>
                <div class="modal-body text-wrap">Verranno eliminati anche gli allegati. In banca non cambia nulla: qui se ne perde solo la traccia.</div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Chiudi</button>
                    <form method="POST" action="{{ route('tesoreria.bonifici.delete', $row->id) }}">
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
