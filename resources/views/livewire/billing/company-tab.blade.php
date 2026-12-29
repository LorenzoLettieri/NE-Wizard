@php
    use App\Models\BillingSetting;
@endphp
<div>
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />

    <form wire:submit="save" style="max-width: 820px">
        <p style="margin-top: 0">Sono i dati che compaiono come emittente. Controlla che siano completi: servono per riconoscere le fatture emesse e ricevute.</p>
        <x-billing.identity-fields :disabled="! $canEdit">
            <label>Regime fiscale<select wire:model="form.tax_regime" @disabled(! $canEdit)>
                @foreach (BillingSetting::TAX_REGIMES as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select></label>
            @if ($canSeeIban)
                <label class="span-2">IBAN<input wire:model="form.iban" maxlength="42" @disabled(! $canEditIban)></label>
            @endif
        </x-billing.identity-fields>
        @if ($canEdit)
            <button class="primary" wire:loading.attr="disabled" wire:target="save">Salva</button>
        @endif
    </form>

    @if ($canCopy)
        <h2 style="margin: 36px 0 4px">Copia dei dati</h2>
        <p class="muted" style="margin: 0 0 12px">Un file con tutti i dati e i PDF. Tienilo come copia di sicurezza, o usalo per riportare qui i dati salvati con il prototipo.</p>
        <div class="inline" style="align-items: end">
            <a class="button" href="{{ route('fatturazione.copia') }}" wire:click="copyStarted">Salva una copia</a>
            <label style="max-width: 360px">Ricarica una copia<input type="file" wire:model="copy" accept=".zip,.json"></label>
            <span class="muted" wire:loading wire:target="copy">Lettura della copia…</span>
        </div>
        @error('copy')
            <p class="negative" role="alert">{{ $message }}</p>
        @enderror

        @if ($found)
            <x-billing.dialog close="discardCopy()" wire:key="copy">
                <h2>Ricaricare questa copia?</h2>
                <p>Copia del {{ $found['savedOn'] }}: {{ collect($found['contents'])->map(fn (int $count, string $name) => "{$name} {$count}")->implode(', ') }}.</p>
                <p class="negative">Sostituisce tutti i dati presenti ora, per tutti gli utenti.</p>
                <div class="inline">
                    <button type="button" class="primary" wire:click="restore" wire:loading.attr="disabled" wire:target="restore">Ricarica</button>
                    <button type="button" wire:click="discardCopy">Annulla</button>
                    <span class="muted" wire:loading wire:target="restore">Ricarico i dati…</span>
                </div>
            </x-billing.dialog>
        @endif
    @endif
</div>
