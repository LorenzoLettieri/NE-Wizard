@php
    use App\Domain\Billing\Cents;
    use App\Livewire\Billing\DuesTab;
    use App\Support\Billing\Wording;
@endphp
<div>
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />

    <div class="segmented" role="group" aria-label="Vista" style="margin-bottom: 16px">
        <button type="button" wire:click="$set('view', 'elenco')" aria-pressed="{{ $view === 'mesi' ? 'false' : 'true' }}">Elenco scadenze</button>
        <button type="button" wire:click="$set('view', 'mesi')" aria-pressed="{{ $view === 'mesi' ? 'true' : 'false' }}">Mese per mese</button>
    </div>

    @if ($view === 'mesi')
        @include('livewire.billing.dues-calendar')
    @else
        <div class="tiles" style="margin-top: 0">
            <div>
                <span class="muted">Scadute</span>
                <b @class(['negative' => $overdue->isNotEmpty()])>{{ Cents::format(DuesTab::total($overdue)) }}</b>
                <span class="muted">{{ Wording::invoices($overdue->count()) }}{{ $overdue->isNotEmpty() ? ', la più vecchia da '.Wording::days(-Wording::daysTo($overdue->min('due_on'))) : '' }}</span>
            </div>
            <div><span class="muted">In scadenza entro 30 giorni</span><b>{{ Cents::format(DuesTab::total($soon)) }}</b><span class="muted">{{ Wording::invoices($soon->count()) }}</span></div>
            <div><span class="muted">In scadenza più avanti</span><b>{{ Cents::format(DuesTab::total($later)) }}</b><span class="muted">{{ Wording::invoices($later->count()) }}</span></div>
            <div><span class="muted">Totale da incassare</span><b>{{ Cents::format(DuesTab::total($open)) }}</b><span class="muted">{{ Wording::invoices($open->count()) }}{{ $undated->isNotEmpty() ? ', senza scadenza: '.$undated->count() : '' }}</span></div>
        </div>

        <div class="inline" style="margin: 16px 0 12px; align-items: end">
            <label style="width: 190px">Mostra<select wire:model.live="filter">
                @foreach (DuesTab::FILTERS as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select></label>
            @if ($canEdit)
                <button type="button" class="primary" wire:click="add">Aggiungi fattura a mano</button>
            @endif
            <span class="muted">Quelle in «Emesse» compaiono da sole.</span>
        </div>

        @if ($rows->isEmpty())
            <p>{{ $filter === 's' ? 'Nessuna fattura scaduta.' : 'Non ci sono ancora fatture da incassare. Aggiungile con «Aggiungi fattura a mano» o da «Emesse»: qui vedrai i giorni che mancano o da quanto sono scadute.' }}</p>
        @else
            <table class="stack">
                <thead>
                    <tr><th>Fattura</th><th>Cliente</th><th>Scadenza</th><th>Giorni mancanti</th><th>Scaduta da</th><th class="num">Importo</th><th>Incasso previsto</th><th>Incassata</th><th></th></tr>
                </thead>
                <tbody>
                    @foreach ($rows as $due)
                        @include('livewire.billing.dues-row')
                    @endforeach
                </tbody>
            </table>
            <p class="muted">«Incasso previsto» è la data usata in «Entrate e uscite»: parte dalla scadenza, ma puoi spostarla se sai che il cliente paga dopo.</p>
        @endif

        @include('livewire.billing.dues-late')
    @endif

    @if ($form !== null)
        <x-billing.dialog close="closeForm()" wire:key="due-form-{{ $editingId ?? 'new' }}">
            <h2>{{ $editingId ? "Modifica fattura {$form['number']}" : 'Fattura da incassare' }}</h2>
            <form wire:submit="save">
                <datalist id="due-clients">
                    @foreach ($clients as $client)
                        <option value="{{ $client }}"></option>
                    @endforeach
                </datalist>
                <div class="fields">
                    <label class="span-all">Cliente<input wire:model="form.client" list="due-clients" autocomplete="off" required maxlength="80" @disabled($changesTermOnly)></label>
                    <label class="span-2">Numero fattura<input wire:model="form.number" required maxlength="20" @disabled($changesTermOnly)></label>
                    <label class="span-2">Importo da incassare €<input wire:model="form.amount" inputmode="decimal" required @disabled($changesTermOnly)></label>
                    <label class="span-2">Data fattura<input type="date" wire:model.live="form.issued_on" required @disabled($changesTermOnly)></label>
                    <label class="span-2">Pagamento a<select wire:model.live="form.term">
                        @foreach (Wording::terms() as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select></label>
                    @if ($form['term'] === Wording::OTHER_DATE)
                        <label class="span-2" wire:key="due">Data di scadenza<input type="date" wire:model.live="form.due_on"></label>
                    @endif
                </div>
                <p style="font-weight: 600" role="status">@if ($formDueOn)Scade il {{ Wording::date($formDueOn) }}, {{ Wording::month($formDueOn) }}. {{ Wording::dueState($formDueOn) }}.@endif</p>
                <p role="alert" class="negative">{{ $formError }}</p>
                <div class="inline">
                    <button class="primary" wire:loading.attr="disabled" wire:target="save">Salva</button>
                    <button type="button" wire:click="closeForm">Annulla</button>
                </div>
            </form>
        </x-billing.dialog>
    @endif

    @if ($deletingId)
        <x-billing.dialog close="cancelDelete()" wire:key="due-delete">
            <h2>Eliminare la scadenza?</h2>
            <div class="inline">
                <button type="button" class="danger" wire:click="delete">Elimina</button>
                <button type="button" wire:click="cancelDelete">Annulla</button>
            </div>
        </x-billing.dialog>
    @endif

    {{-- In fondo alla finestra, così si vede dovunque sia la riga appena spuntata --}}
    <div class="undo" role="status">
        @if ($undo)
            <div class="inline">
                <span>{{ $undo['text'] }}</span>
                <button type="button" wire:click="undoCollected" wire:loading.attr="disabled">Annulla</button>
                <button type="button" wire:click="closeUndo" aria-label="Chiudi il messaggio">✕</button>
            </div>
        @endif
    </div>
</div>
