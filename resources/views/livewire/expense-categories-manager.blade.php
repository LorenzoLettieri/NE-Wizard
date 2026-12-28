<div class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <h2 class="h5">Categorie di spesa</h2>
        <p class="text-body-secondary small">
            I costi fissi si pagano anche se il lavoro cala. Gli investimenti, come i fondi comuni, non contano tra i costi.
        </p>
        <div class="overflow-auto mb-3">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Categoria</th><th class="text-center">Costo fisso</th><th class="text-center">Investimento</th><th class="text-end">Movimenti</th><th></th></tr></thead>
                <tbody>
                    @foreach ($categories as $category)
                        <tr wire:key="category-{{ $category->id }}">
                            <td>{{ $category->name }}</td>
                            @foreach (['is_fixed_cost' => 'costo fisso', 'is_investment' => 'investimento'] as $flag => $label)
                                <td class="text-center"><input type="checkbox" class="form-check-input" aria-label="{{ $category->name }}: {{ $label }}" @checked($category->{$flag}) wire:click="toggle({{ $category->id }}, '{{ $flag }}')"></td>
                            @endforeach
                            <td class="text-end">{{ $category->transactions_count }}</td>
                            <td class="text-end"><button type="button" class="btn btn-sm btn-outline-danger" wire:click="deleteCategory({{ $category->id }})"
                                wire:confirm="Eliminare la categoria {{ $category->name }} con le sue regole?{{ $category->transactions_count ? " I suoi {$category->transactions_count} movimenti restano senza categoria." : '' }}" aria-label="Elimina {{ $category->name }}"><i class="bi bi-trash"></i></button></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <form wire:submit="addCategory" class="row g-2 align-items-end mb-4">
            <x-billing.field name="new_category" label="Nuova categoria" class="col" maxlength="100" />
            <div class="col-auto"><button type="submit" class="btn btn-outline-primary">Aggiungi</button></div>
        </form>

        <h3 class="h6">Regole automatiche</h3>
        <p class="text-body-secondary small">Se la descrizione della banca contiene il testo, l'uscita prende quella categoria. Vale la prima regola che corrisponde.</p>
        <ol class="list-group mb-3">
            @foreach ($rules as $rule)
                <li class="list-group-item d-flex justify-content-between align-items-center py-1" wire:key="rule-{{ $rule->id }}">
                    <span>«{{ $rule->contains }}» → {{ $rule->category->name }}</span>
                    <span class="d-flex gap-1">
                        <button type="button" class="btn btn-sm btn-outline-secondary" wire:click="moveRuleUp({{ $rule->id }})" @disabled($loop->first) aria-label="Sposta su"><i class="bi bi-arrow-up"></i></button>
                        <button type="button" class="btn btn-sm btn-outline-danger" wire:click="deleteRule({{ $rule->id }})" aria-label="Elimina regola"><i class="bi bi-trash"></i></button>
                    </span>
                </li>
            @endforeach
        </ol>
        <form wire:submit="addRule" class="row g-2 align-items-end">
            <x-billing.field name="rule_text" label="Testo da cercare" class="col-md-5" maxlength="100" />
            <x-billing.field name="rule_category_id" label="Categoria" class="col-md-5">
                <select class="form-select" wire:model="rule_category_id" aria-label="Categoria della regola">
                    <option value="">-- Seleziona --</option>
                    @foreach ($categories as $category)
                        <option value="{{ $category->id }}">{{ $category->name }}</option>
                    @endforeach
                </select>
            </x-billing.field>
            <div class="col-md-2 d-grid"><button type="submit" class="btn btn-outline-primary">Aggiungi</button></div>
        </form>
        <div class="text-end mt-4">
            <button type="button" class="btn btn-primary" wire:click="applyRules" wire:loading.attr="disabled">Applica alle uscite senza categoria</button>
        </div>
    </div>
</div>
