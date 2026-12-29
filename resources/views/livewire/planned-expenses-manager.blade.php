@php
    use App\Domain\Billing\Cents;
@endphp
<div class="card border-0 shadow-sm h-100">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h2 class="h5 mb-0">Spese presunte</h2>
            @unless ($isEditing)
                <button type="button" class="btn btn-sm btn-outline-primary" wire:click="create"><i class="bi bi-plus"></i> Aggiungi spesa</button>
            @endunless
        </div>
        @if ($isEditing)
            <form wire:submit="save" class="border rounded-3 p-3 mb-3">
                <div class="row g-3">
                    <x-billing.field name="description" label="Descrizione" class="col-12" maxlength="255" />
                    <x-billing.field name="amount" label="Importo (€)" type="number" step="0.01" min="0.01" class="col-6" />
                    <x-billing.field name="planned_on" label="Data prevista" type="date" class="col-6" />
                </div>
                <div class="text-end mt-3">
                    <button type="button" class="btn btn-outline-secondary" wire:click="resetForm">Annulla</button>
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Salva spesa</button>
                </div>
            </form>
        @endif
        <ul class="list-group">
            @forelse ($expenses as $expense)
                <li class="list-group-item d-flex justify-content-between align-items-center" wire:key="planned-{{ $expense->id }}">
                    <span class="form-check">
                        <input type="checkbox" class="form-check-input" id="planned-{{ $expense->id }}" @checked($expense->is_counted) wire:click="toggle({{ $expense->id }})">
                        <label class="form-check-label" for="planned-{{ $expense->id }}">
                            <span class="fw-semibold">{{ $expense->description }}</span>
                            <span class="d-block small text-body-secondary">{{ Cents::format($expense->cents()) }}, {{ $expense->planned_on->format('d/m/Y') }}{{ $expense->is_counted ? '' : ' · non contata' }}</span>
                            @isset ($doubles[$expense->id])
                                <span class="d-block small text-warning-emphasis"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> {{ $doubles[$expense->id] }}</span>
                            @endisset
                        </label>
                    </span>
                    <span class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-primary" wire:click="edit({{ $expense->id }})" aria-label="Modifica {{ $expense->description }}"><i class="bi bi-pencil"></i></button>
                        <button type="button" class="btn btn-sm btn-outline-danger" wire:click="delete({{ $expense->id }})" wire:confirm="Eliminare «{{ $expense->description }}»?" aria-label="Elimina {{ $expense->description }}"><i class="bi bi-trash"></i></button>
                    </span>
                </li>
            @empty
                <li class="list-group-item text-body-secondary">Nessuna spesa in attesa.</li>
            @endforelse
        </ul>
    </div>
</div>
