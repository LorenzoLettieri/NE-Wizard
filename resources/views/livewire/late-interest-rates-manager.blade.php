<div class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <h2 class="h5">Tassi per il costo dei ritardi</h2>
        <p class="text-body-secondary small">
            Il tasso di mora tra aziende cambia il 1° gennaio e il 1° luglio: aggiungi una riga ogni volta, senza toccare quelle vecchie.
            Se per aspettare i pagamenti usate il fido, al posto dell'inflazione scrivi il tasso della banca.
        </p>
        @if ($isOutdated)
            <div class="alert alert-warning py-2">L'ultimo tasso di mora ha più di sei mesi: controlla se è uscito quello nuovo.</div>
        @endif

        <form wire:submit="saveInflation" class="row g-3 align-items-end mb-4">
            <x-billing.field name="inflation_rate" label="Inflazione all'anno (%)" type="number" step="0.01" min="0" class="col-8 col-md-4" />
            <div class="col-4 col-md-3"><button type="submit" class="btn btn-outline-primary">Salva</button></div>
        </form>

        <ul class="list-group mb-3">
            @forelse ($rates as $item)
                <li class="list-group-item d-flex justify-content-between align-items-center" wire:key="rate-{{ $item->id }}">
                    <span>Mora {{ number_format((float) $item->rate, 2, ',', '.') }}% dal {{ $item->valid_from->format('d/m/Y') }}</span>
                    <button type="button" class="btn btn-sm btn-outline-danger" wire:click="deleteRate({{ $item->id }})" wire:confirm="Eliminare questo tasso? I ritardi di quel periodo si ricalcolano." aria-label="Elimina il tasso dal {{ $item->valid_from->format('d/m/Y') }}"><i class="bi bi-trash"></i></button>
                </li>
            @empty
                <li class="list-group-item text-body-secondary">Nessun tasso di mora: finché manca, la mora non si calcola.</li>
            @endforelse
        </ul>

        <form wire:submit="addRate" class="row g-3 align-items-end">
            <x-billing.field name="valid_from" label="Valido dal" type="date" class="col-md-4" />
            <x-billing.field name="rate" label="Mora all'anno (%)" type="number" step="0.01" min="0" class="col-md-4" />
            <div class="col-md-4"><button type="submit" class="btn btn-outline-primary">Aggiungi tasso</button></div>
        </form>
    </div>
</div>
