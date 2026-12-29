@php
    use App\Domain\Billing\Cents;
@endphp
<div>
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />

    <div class="fields" style="margin: 0"><x-billing.month-select :options="$monthOptions" /></div>
    <p style="font-size: 20px; font-weight: 600; margin: 16px 0 4px">{{ $summary }}</p>
    <p class="muted">Togli il flag «Attiva» per escludere una spesa. Segna «Già pagata» se è già uscita dal conto, così non viene tolta due volte.</p>

    <table class="stack recurring">
        <thead>
            <tr><th>Attiva</th><th>Voce</th><th>Importo €</th><th>Giorno</th><th>Già pagata</th><th></th></tr>
        </thead>
        <tbody>
            @foreach ($expenses as $expense)
                @php
                    $isActive = $expense->isActiveIn($chosen);
                    $isPaid = $expense->isPaidIn($chosen);
                @endphp
                {{-- La chiave cambia con il mese: le spunte dell'altro mese non devono restare a schermo --}}
                <tr wire:key="expense-{{ $expense->id }}-{{ $month }}" @class(['skipped' => ! $isActive]) x-data="{ saved: false, timer: null }"
                    x-on:expense-saved.window="if ($event.detail.id === {{ $expense->id }}) { saved = true; clearTimeout(timer); timer = setTimeout(() => saved = false, 2500) }">
                    <td data-label="Attiva"><input type="checkbox" @checked($isActive) x-on:change="$wire.setActive({{ $expense->id }}, $event.target.checked)" aria-label="Attiva {{ $expense->name }}" @disabled(! $canEdit)></td>
                    <td data-label="Voce"><input value="{{ $expense->name }}" x-on:change="$wire.rename({{ $expense->id }}, $event.target.value)" maxlength="255" aria-label="Voce" @if ($expense->id === $newId) x-init="$el.focus()" @endif @disabled(! $canEdit)></td>
                    <td data-label="Importo €"><input inputmode="decimal" value="{{ $expense->amount === null ? '' : Cents::short($expense->cents()) }}" x-on:change="$wire.setAmount({{ $expense->id }}, $event.target.value)" aria-label="Importo" @disabled(! $canEdit)></td>
                    <td data-label="Giorno"><input inputmode="numeric" maxlength="2" value="{{ $expense->day_of_month }}" x-on:change="$wire.setDay({{ $expense->id }}, $event.target.value)" aria-label="Giorno del mese" @disabled(! $canEdit)></td>
                    <td data-label="Già pagata"><input type="checkbox" @checked($isPaid) x-on:change="$wire.setPaid({{ $expense->id }}, $event.target.checked)" aria-label="Già pagata {{ $expense->name }}" @disabled(! $canEdit)></td>
                    <td data-label="Azioni">@if ($canEdit)<div class="inline saves"><button type="button" class="danger" wire:click="askDelete({{ $expense->id }})">Elimina</button><span class="positive" role="status" x-text="saved ? '✓ Salvato' : ''"></span></div>@endif</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    @if ($canEdit)
        <button type="button" wire:click="add" style="margin-top: 12px">Aggiungi voce</button>
    @endif

    @if ($deleting)
        <x-billing.dialog close="cancelDelete()" wire:key="expense-delete">
            <h2>Eliminare «{{ $deleting->name ?: 'voce senza nome' }}»?</h2>
            <p>Sparisce da tutti i mesi. Per saltare solo un mese basta togliere il flag «Attiva».</p>
            <div class="inline">
                <button type="button" class="danger" wire:click="delete">Elimina</button>
                <button type="button" wire:click="cancelDelete">Annulla</button>
            </div>
        </x-billing.dialog>
    @endif
</div>
