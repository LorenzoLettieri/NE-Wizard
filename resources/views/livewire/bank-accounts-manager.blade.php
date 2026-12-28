<div class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h2 class="h5 mb-0">Conti correnti</h2>
            @unless ($isEditing)
                <button type="button" class="btn btn-sm btn-outline-primary" wire:click="create"><i class="bi bi-plus"></i> Aggiungi conto</button>
            @endunless
        </div>
        @error('delete') <div class="alert alert-warning" role="alert">{{ $message }}</div> @enderror
        <ul class="list-group mb-3">
            @forelse ($accounts as $account)
                <li class="list-group-item d-flex justify-content-between align-items-center" wire:key="account-{{ $account->id }}">
                    <span>
                        <span class="fw-semibold">{{ $account->name }}</span>
                        <span class="d-block small text-body-secondary">{{ $account->iban ? \App\Support\Billing\Iban::format($account->iban) : 'IBAN non indicato' }}</span>
                    </span>
                    <span class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-primary" wire:click="edit({{ $account->id }})">Modifica</button>
                        <button type="button" class="btn btn-sm btn-outline-danger" wire:click="delete({{ $account->id }})" wire:confirm="Eliminare questo conto?">Elimina</button>
                    </span>
                </li>
            @empty
                <li class="list-group-item text-body-secondary">Nessun conto.</li>
            @endforelse
        </ul>
        @if ($isEditing)
            <form wire:submit="save" class="border-top pt-3">
                <div class="row g-3">
                    <x-billing.field name="name" label="Nome del conto" class="col-md-5" maxlength="100" />
                    <x-billing.field name="iban" label="IBAN" class="col-md-7" maxlength="42" autocomplete="off" />
                    <x-billing.field name="manual_balance" label="Saldo scritto a mano (€)" type="number" step="0.01" class="col-md-5" />
                    <x-billing.field name="manual_balance_on" label="Saldo al" type="date" class="col-md-7" />
                    <div class="col-12 form-text mt-1">Il saldo a mano serve solo finché nessun estratto conto importato ne contiene uno.</div>
                </div>
                <div class="text-end mt-3">
                    <button type="button" class="btn btn-outline-secondary" wire:click="resetForm">Annulla</button>
                    <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Salva conto</button>
                </div>
            </form>
        @endif
    </div>
</div>
