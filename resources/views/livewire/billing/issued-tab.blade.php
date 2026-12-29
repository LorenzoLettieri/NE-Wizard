@php
    use App\Domain\Billing\Cents;
    use App\Domain\Billing\VatCode;
    use App\Support\Billing\BillingClock;
    use App\Support\Billing\Wording;
@endphp
<div x-data="billingSearch()">
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />

    @if ($canEdit)
        <div class="inline" style="margin-bottom: 14px">
            <button type="button" class="primary" wire:click="add">Inserisci fattura già emessa</button>
            <span class="muted">Per quelle fatte con il gestionale.</span>
        </div>
    @endif

    @if ($invoices->isEmpty())
        <p>Nessuna fattura emessa.</p>
    @else
        <x-billing.search label="Cerca cliente o numero" />
        <table class="stack">
            <thead>
                <tr><th>Numero</th><th>Data</th><th>Cliente</th><th class="num">Totale</th><th>Stato</th><th>Azioni</th></tr>
            </thead>
            <tbody>
                @foreach ($invoices as $invoice)
                    @php
                        $due = $invoice->dues->first();
                        $isCollected = $due?->isCollected() === true;
                    @endphp
                    <tr wire:key="invoice-{{ $invoice->id }}" data-search="{{ mb_strtolower($invoice->number.' '.$invoice->counterparty_name) }}" x-show="found($el)">
                        <td data-label="Numero">{{ $invoice->number }}</td>
                        <td data-label="Data">{{ Wording::date($invoice->issued_on) }}</td>
                        <td data-label="Cliente">{{ $invoice->counterparty_name }}{{ $invoice->isCreditNote() ? ' (nota di credito)' : '' }}</td>
                        <td data-label="Totale" class="num">{{ Cents::format($invoice->signedCents('total_amount')) }}</td>
                        <td data-label="Stato">
                            <span class="status">{{ $invoice->hasLockedAmounts() ? 'Importata' : 'Dal gestionale' }}</span>
                            @unless ($invoice->isCreditNote())
                                <div class="{{ ! $isCollected && $due?->due_on?->lt(BillingClock::today()) ? 'negative' : 'muted' }}">{{ $isCollected ? 'Incassata' : ($due?->due_on ? Wording::dueState($due->due_on) : 'Da incassare') }}</div>
                            @endunless
                        </td>
                        <td data-label="Azioni">
                            <div class="inline">
                                @if ($invoice->media->isNotEmpty())
                                    <a class="button" href="{{ route('media.download', $invoice->media->last()) }}">PDF</a>
                                @endif
                                @if ($canEdit && ! $invoice->hasLockedAmounts())
                                    <button type="button" wire:click="edit({{ $invoice->id }})">Modifica</button>
                                    @if ($canDelete)
                                        <button type="button" class="danger" wire:click="askDelete({{ $invoice->id }})">Elimina</button>
                                    @endif
                                @endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($form !== null)
        <x-billing.dialog close="closeForm()" wire:key="invoice-form-{{ $editing?->id ?? 'new' }}">
            <h2>{{ $editing ? "Modifica fattura {$editing->number}" : 'Fattura già emessa sul gestionale' }}</h2>
            <form wire:submit="save">
                <datalist id="invoice-clients">
                    @foreach ($clients as $client)
                        <option value="{{ $client }}"></option>
                    @endforeach
                </datalist>
                <div class="fields">
                    <label class="span-2">Documento<select wire:model.live="form.type">
                        <option value="TD01">Fattura</option>
                        <option value="TD04">Nota di credito</option>
                    </select></label>
                    <label>Numero<input wire:model="form.number" required maxlength="20" placeholder="135/A"></label>
                    <label>Data<input type="date" wire:model.live="form.issued_on" required max="{{ BillingClock::today()->toDateString() }}"></label>
                    <label class="span-all">Cliente<input wire:model="form.client" list="invoice-clients" autocomplete="off" required maxlength="80"></label>
                    <label>Imponibile €<input wire:model.live.debounce.250ms="form.taxable" inputmode="decimal" required></label>
                    <label class="span-2">IVA<select wire:model.live="form.vat_code">
                        @foreach (VatCode::options() as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select></label>
                    <label class="inline" style="align-self: end; padding-bottom: 10px"><input type="checkbox" wire:model.live="form.split_payment"> <span>Split payment</span></label>
                    @if ($isCreditNote)
                        <label class="span-2" wire:key="credited">Fattura collegata<input wire:model="form.credited_number" maxlength="20"></label>
                    @else
                        <label class="span-2" wire:key="term">Pagamento a<select wire:model.live="form.term">
                            @foreach (Wording::terms() as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select></label>
                        @if ($form['term'] === Wording::OTHER_DATE)
                            <label class="span-2" wire:key="due">Data di scadenza<input type="date" wire:model.live="form.due_on"></label>
                        @endif
                    @endif
                    <label class="span-all">Causale<input wire:model="form.description" maxlength="200"></label>
                    <label class="span-all">PDF della fattura (facoltativo)<input type="file" wire:model="pdf" accept=".pdf"></label>
                </div>
                @unless ($isCreditNote)
                    <label class="inline"><input type="checkbox" wire:model="form.is_collected"> <span>Già incassata</span></label>
                @endunless
                <p style="font-size: 18px; font-weight: 600" role="status">Totale {{ Cents::format($totals['total']) }}, IVA {{ Cents::format($totals['vat']) }}{{ $totals['payable'] !== $totals['total'] ? '. Da incassare '.Cents::format($totals['payable']) : '' }}{{ $totals['dueOn'] ? '. Scade il '.Wording::date($totals['dueOn']).', '.lcfirst(Wording::dueState($totals['dueOn'])) : '' }}.</p>
                <p class="negative" role="alert">{{ $formError ?? $errors->first('pdf') }}</p>
                <div class="inline">
                    <button class="primary" wire:loading.attr="disabled" wire:target="save, pdf">Salva</button>
                    <button type="button" wire:click="closeForm">Annulla</button>
                </div>
            </form>
        </x-billing.dialog>
    @endif

    @if ($deleting)
        <x-billing.dialog close="cancelDelete()" wire:key="invoice-delete">
            <h2>Eliminare la fattura {{ $deleting->number }}?</h2>
            <div class="inline">
                <button type="button" class="danger" wire:click="delete">Elimina</button>
                <button type="button" wire:click="cancelDelete">Annulla</button>
            </div>
        </x-billing.dialog>
    @endif
</div>
