@php
    use App\Domain\Billing\Cents;
@endphp
<div class="card border-0 shadow-sm h-100">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h2 class="h5 mb-0">Voci di ogni mese</h2>
            @unless ($isEditing)
                <button type="button" class="btn btn-sm btn-outline-primary" wire:click="create"><i class="bi bi-plus"></i> Aggiungi voce</button>
            @endunless
        </div>
        @if ($isEditing)
            <form wire:submit="save" class="border rounded-3 p-3 mb-3">
                <div class="row g-3">
                    <x-billing.field name="name" label="Nome" class="col-12" maxlength="255" />
                    <x-billing.field name="amount" label="Importo (€)" type="number" step="0.01" min="0.01" class="col-6" />
                    <x-billing.field name="day_of_month" label="Giorno del mese" type="number" min="1" max="31" class="col-6" />
                    <x-billing.field name="active_from" label="Dal mese" type="month" class="col-6" />
                    <x-billing.field name="active_until" label="Fino al mese (facoltativo)" type="month" class="col-6" />
                </div>
                <div class="text-end mt-3">
                    <button type="button" class="btn btn-outline-secondary" wire:click="resetForm">Annulla</button>
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Salva voce</button>
                </div>
            </form>
        @endif
        <ul class="list-group">
            @forelse ($expenses as $expense)
                <li class="list-group-item d-flex justify-content-between align-items-center" wire:key="recurring-{{ $expense->id }}">
                    <span>
                        <span class="fw-semibold">{{ $expense->name }}</span>
                        <span class="d-block small text-body-secondary">
                            {{ Cents::format($expense->cents()) }}, il giorno {{ $expense->day_of_month }}
                            @if ($expense->active_until && $expense->active_until->lt($month)) · terminata
                            @elseif ($expense->active_until) · fino a {{ $expense->active_until->locale('it')->translatedFormat('F Y') }}
                            @elseif ($expense->active_from->gt($month)) · da {{ $expense->active_from->locale('it')->translatedFormat('F Y') }} @endif
                        </span>
                    </span>
                    <span class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-primary" wire:click="edit({{ $expense->id }})" aria-label="Modifica {{ $expense->name }}"><i class="bi bi-pencil"></i></button>
                        <button type="button" class="btn btn-sm btn-outline-danger" wire:click="delete({{ $expense->id }})" wire:confirm="Eliminare «{{ $expense->name }}» e il suo storico? Se è solo finita, usa «Termina da questo mese» nella previsione." aria-label="Elimina {{ $expense->name }}"><i class="bi bi-trash"></i></button>
                    </span>
                </li>
            @empty
                <li class="list-group-item text-body-secondary">Nessuna voce: aggiungi affitto, stipendi, canoni e F24.</li>
            @endforelse
        </ul>
    </div>
</div>
