{{-- "Elenco e ricevute" --}}
@php
    use App\Domain\Billing\Cents;
    use App\Livewire\Billing\TransfersTab;
    use App\Models\BankTransfer;
    use App\Support\Billing\Iban;
    use App\Support\Billing\Wording;

    $sum = fn ($transfers): string => Cents::format($transfers->sum(fn (BankTransfer $transfer) => $transfer->cents()));
@endphp
<div x-data="{ search: '' }" wire:key="transfers-list">
    @if ($canEdit)
        <div class="drop">
            <h2>Archivia un bonifico</h2>
            <p>Carica la ricevuta in PDF scaricata dalla banca, anche più di una. Prima di salvare controlli i dati letti.</p>
            <input type="file" multiple accept=".pdf" aria-label="Ricevute dei bonifici in PDF" x-on:change="read([...$el.files]); $el.value = ''">
        </div>
    @endif

    @if ($transfers->isEmpty())
        <p>Nessun bonifico archiviato.</p>
    @else
        <label style="max-width: 420px; margin-bottom: 12px">Cerca beneficiario o causale<input type="search" x-model="search"></label>
        <p style="font-weight: 600">Bonifici archiviati: {{ $transfers->count() }}, totale {{ $sum($transfers) }}</p>
        @if ($pending->isNotEmpty())
            <p class="warning">Non ancora usciti dal conto: {{ $pending->count() }}. Contati nelle uscite previste: {{ $sum($pending->where('count_in_forecast', true)) }}.</p>
        @endif
        <table class="stack">
            <thead>
                <tr><th>Data</th><th>Beneficiario</th><th>Causale</th><th class="num">Importo</th><th>In banca</th><th>Azioni</th></tr>
            </thead>
            <tbody>
                @foreach ($transfers as $transfer)
                    @php
                        $bookedOn = Wording::date($transfer->transaction?->booked_on);
                    @endphp
                    <tr wire:key="transfer-{{ $transfer->id }}" data-search="{{ mb_strtolower($transfer->beneficiary_name.' '.$transfer->description) }}" x-show="$el.dataset.search.includes(search.toLowerCase())">
                        <td data-label="Data">{{ Wording::date($transfer->ordered_on) }}</td>
                        <td data-label="Beneficiario">
                            {{ $transfer->beneficiary_name }}
                            <div class="muted">{{ Iban::format($transfer->iban) }}</div>
                            @if ($contacts->isOwnIban($transfer->iban))<div class="negative">È l'IBAN del tuo conto</div>@endif
                            @if ($transfer->payee_mismatch)<div class="negative">Nome e IBAN non corrispondono</div>@endif
                        </td>
                        <td data-label="Causale" style="overflow-wrap: anywhere">{{ $transfer->description }}</td>
                        <td data-label="Importo" class="num">{{ Cents::format($transfer->cents()) }}</td>
                        <td data-label="In banca">
                            @if ($transfer->transaction?->is_internal_transfer)
                                <span class="negative">Tornato sul tuo conto il {{ $bookedOn }}</span>
                            @elseif ($transfer->transaction)
                                {{ $bookedOn }}
                            @elseif ($tracking->isPending($transfer))
                                <label class="inline" style="gap: 6px"><input type="checkbox" @checked($transfer->count_in_forecast) x-on:change="$wire.setCounted({{ $transfer->id }}, $event.target.checked)" @disabled(! $canEdit)><span>In attesa, conta</span></label>
                            @else
                                <span class="muted">{{ $coverage && $tracking->isBeforeCoverage($transfer) ? 'Prima del '.Wording::date($coverage[0]) : 'Non trovato' }}</span>
                            @endif
                            @if ($transfer->bank_status)<div class="muted">{{ $transfer->bank_status }}</div>@endif
                        </td>
                        <td data-label="Azioni">
                            <div class="inline">
                                @if ($transfer->media->isNotEmpty())<a class="button" href="{{ route('media.download', $transfer->media->last()) }}">Scarica PDF</a>@endif
                                @if ($canEdit)<button type="button" class="danger" wire:click="askDelete({{ $transfer->id }})">Elimina</button>@endif
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($draft)
        <x-billing.dialog close="skip()" wire:key="draft-{{ count($queue) }}">
            <h2>{{ $draftFile }}</h2>
            @if ($draft['problem'])
                <p class="warning">{{ $draft['problem'] }} Compila i dati a mano: il PDF viene archiviato lo stesso.</p>
            @elseif ($missing)
                <p class="warning">Non trovati, da completare: {{ implode(', ', $missing) }}.</p>
            @else
                <p class="muted">Controlla i dati letti prima di salvare.</p>
            @endif
            <form wire:submit="archive">
                <div class="fields">
                    <label class="span-2">Beneficiario<input wire:model.live.debounce.400ms="form.beneficiary_name" required maxlength="80"></label>
                    <label class="span-2">IBAN beneficiario<input wire:model.live.debounce.400ms="form.iban" maxlength="42"></label>
                    <label>Importo €<input inputmode="decimal" wire:model.live.debounce.400ms="form.amount" required></label>
                    <label>Data<input type="date" wire:model.live="form.ordered_on" required></label>
                    <label class="span-2">CRO, TRN o n. distinta<input wire:model="form.reference" maxlength="40"></label>
                    <label class="span-all">Causale<input wire:model="form.description" maxlength="140"></label>
                    @if ($canAddContacts)
                        <label class="span-2">In rubrica<select wire:model="form.role">
                            @foreach (TransfersTab::ROLES as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select></label>
                    @endif
                </div>
                <p class="warning" role="status" style="white-space: pre-line">{{ implode("\n", $draftWarnings) }}</p>
                @if ($hasOtherIban && $canAddContacts)
                    <label class="inline" style="margin-bottom: 10px"><input type="checkbox" wire:model="form.update_iban"> <span>Sostituisci l'IBAN in rubrica con quello nuovo</span></label>
                @endif
                <p class="negative" role="alert">{{ $formError }}</p>
                <div class="inline">
                    <button class="primary" wire:loading.attr="disabled" wire:target="archive, skip">Archivia</button>
                    <button type="button" wire:click="skip" wire:loading.attr="disabled" wire:target="archive, skip">{{ count($queue) > 1 ? 'Salta questo' : 'Annulla' }}</button>
                </div>
            </form>
        </x-billing.dialog>
    @endif

    @if ($deletingId)
        <x-billing.dialog close="cancelDelete()" wire:key="transfer-delete">
            <h2>Eliminare questo bonifico dall'archivio?</h2>
            <p>Si cancella anche il PDF. Il contatto resta in rubrica.</p>
            <div class="inline">
                <button type="button" class="danger" wire:click="delete">Elimina</button>
                <button type="button" wire:click="cancelDelete">Annulla</button>
            </div>
        </x-billing.dialog>
    @endif
</div>
