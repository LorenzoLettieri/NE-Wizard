{{-- Allegati già salvati di un record: si segnano per l'eliminazione, che avviene al salvataggio --}}
<div class="col-12">
    <label class="form-label fw-bold">Allegati esistenti</label>
    @if (count($pendingMediaRemovalIds) > 0)
        <div class="alert alert-warning">Gli allegati segnati verranno eliminati solo dopo il salvataggio.</div>
    @endif
    <ul class="list-group">
        @foreach ($mediaItems as $media)
            @php $isPending = in_array($media->id, $pendingMediaRemovalIds, true); @endphp
            <li class="list-group-item d-flex justify-content-between align-items-center {{ $isPending ? 'list-group-item-warning' : '' }}" wire:key="media-{{ $media->id }}">
                <span class="text-break"><i class="bi bi-file-earmark text-secondary me-2"></i>{{ $media->file_name }}</span>
                <div class="d-flex gap-2">
                    <a href="{{ route('media.download', $media) }}" target="_blank" class="btn btn-sm btn-outline-primary"><i class="bi bi-download"></i> Scarica</a>
                    <button type="button" class="btn btn-sm {{ $isPending ? 'btn-outline-secondary' : 'btn-outline-danger' }}" wire:click="toggleMediaRemoval({{ $media->id }})">
                        {{ $isPending ? 'Annulla' : 'Segna per eliminazione' }}
                    </button>
                </div>
            </li>
        @endforeach
    </ul>
</div>
