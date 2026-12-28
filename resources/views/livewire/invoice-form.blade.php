@php
    use App\Domain\Billing\Cents;
    use App\Domain\Billing\DueSchedule;
    use App\Models\Invoice;

    $isReceived = $direction === Invoice::RECEIVED;
@endphp
<div class="col-12 my-3">
    <form wire:submit="save">
        <div class="card container shadow-sm border-0 rounded-3 p-4">
            @error('form') <div class="alert alert-danger" role="alert">{{ $message }}</div> @enderror
            @if ($errors->any() && ! $errors->has('form'))
                <div class="alert alert-danger" role="alert">Controlla i campi segnalati: la fattura non è stata salvata.</div>
            @endif

            <h4 class="mb-4 border-bottom pb-2">Documento</h4>

            @if ($amountsLocked)
                <div class="alert alert-info">
                    Fattura importata dal file elettronico: si possono cambiare solo scadenze, causale e allegati.
                </div>
                <dl class="row mb-0">
                    <dt class="col-sm-3">Contatto</dt><dd class="col-sm-9">{{ $contactName }}</dd>
                    <dt class="col-sm-3">Numero e data</dt><dd class="col-sm-9">{{ $invoice->number }} del {{ $invoice->issued_on->format('d/m/Y') }}</dd>
                </dl>
            @else
                <div class="row g-3">
                    <x-billing.field name="direction" label="Direzione" class="col-md-4">
                        <select class="form-select" wire:model.live="direction" aria-label="Direzione" @disabled($invoice)>
                            <option value="emessa">Emessa a un cliente</option>
                            <option value="ricevuta">Ricevuta da un fornitore</option>
                        </select>
                    </x-billing.field>
                    <x-billing.field name="document_type" label="Tipo di documento" class="col-md-4">
                        <select class="form-select" wire:model.live="document_type" aria-label="Tipo di documento" @disabled($invoice)>
                            @foreach (Invoice::DOCUMENT_TYPES as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </x-billing.field>
                    <x-billing.field name="billing_contact_id" :label="$isReceived ? 'Fornitore' : 'Cliente'" class="col-md-4">
                        <div class="d-flex gap-2">
                            <x-tom-select model="billing_contact_id" remote="billing-contacts" live placeholder="-- Cerca contatto --" class="flex-grow-1" style="min-width: 0; flex: 1" />
                            <button type="button" class="btn btn-outline-success" title="Nuovo contatto" data-bs-toggle="modal" data-bs-target="#billingContactModal"
                                onclick="Livewire.dispatch('create-billing-contact', {role: '{{ $isReceived ? 'fornitore' : 'cliente' }}'})">
                                <i class="bi bi-person-plus"></i>
                            </button>
                        </div>
                    </x-billing.field>
                    <x-billing.field name="number" label="Numero del documento" class="col-md-4" maxlength="50" />
                    <x-billing.field name="issued_on" label="Data del documento" type="date" live class="col-md-4" />
                    @if ($isCreditNote)
                        <x-billing.field name="credited_invoice_id" label="Fattura da ridurre" class="col-md-4">
                            <select class="form-select" wire:model.live="credited_invoice_id" aria-label="Fattura da ridurre">
                                <option value="">-- Non è in elenco --</option>
                                @foreach ($creditableInvoices as $creditable)
                                    <option value="{{ $creditable->id }}">{{ $creditable->number }} del {{ $creditable->issued_on->format('d/m/Y') }} · {{ Cents::format(Cents::from($creditable->total_amount)) }}</option>
                                @endforeach
                            </select>
                        </x-billing.field>
                        @unless ($credited_invoice_id)
                            <x-billing.field name="credited_invoice_number" label="Numero della fattura da ridurre" class="col-md-4 offset-md-8" maxlength="50" />
                        @endunless
                    @endif
                </div>

                <h4 class="mt-5 mb-4 border-bottom pb-2">Importi</h4>
                <div class="row g-3">
                    <x-billing.field name="taxable_amount" label="Imponibile (€)" type="number" step="0.01" min="0" live class="col-md-3" />
                    <x-billing.field name="vat_code" label="IVA" class="col-md-3">
                        <select class="form-select" wire:model.live="vat_code" aria-label="IVA">
                            @foreach ($vatOptions as $value => $label)
                                <option value="{{ $value }}">{{ $label }}</option>
                            @endforeach
                            <option value="">Più aliquote (importo a mano)</option>
                        </select>
                    </x-billing.field>
                    @if ($hasManualVat)
                        <x-billing.field name="vat_amount" label="Importo IVA (€)" type="number" step="0.01" min="0" live class="col-md-3" />
                    @endif
                    <x-billing.field name="withholding_amount" label="Ritenuta d'acconto (€)" type="number" step="0.01" min="0" live class="col-md-3" />
                    <x-billing.field name="split_payment" label="Split payment" class="col-md-3">
                        <div class="form-check form-switch mt-2">
                            <input class="form-check-input" type="checkbox" role="switch" id="split-payment" wire:model.live="split_payment">
                            <label class="form-check-label" for="split-payment">L'IVA la versa il cliente</label>
                        </div>
                    </x-billing.field>
                </div>
            @endif

            <dl class="row g-2 mt-3 mb-0" aria-live="polite">
                @foreach (['Imponibile' => $totals['taxable'], 'IVA' => $totals['vat'], 'Totale documento' => $totals['total'], ($isReceived ? 'Da pagare' : 'Da incassare') => $totals['payable']] as $label => $cents)
                    <div class="col-6 col-md-3">
                        <dt class="small text-body-secondary fw-normal">{{ $label }}</dt>
                        <dd class="fs-5 fw-semibold mb-0">{{ Cents::format($cents) }}</dd>
                    </div>
                @endforeach
            </dl>

            @unless ($isCreditNote)
                <h4 class="mt-5 mb-4 border-bottom pb-2">Scadenze</h4>
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="form-label" for="terms">Prima scadenza</label>
                        <select class="form-select" id="terms" wire:model.live="terms">
                            @foreach (DueSchedule::TERMS as $days)
                                <option value="{{ $days }}">A {{ $days }} giorni</option>
                            @endforeach
                            <option value="custom">Date scritte a mano</option>
                        </select>
                    </div>
                    @if ($terms !== 'custom')
                        <div class="col-md-4">
                            <label class="form-label" for="installments">Numero di rate</label>
                            <input type="number" min="1" max="36" class="form-control" id="installments" wire:model.live.debounce.400ms="installments">
                            <div class="form-text">Una ogni 30 giorni.</div>
                        </div>
                    @endif
                </div>

                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th scope="col">Rata</th>
                                <th scope="col">Scadenza</th>
                                <th scope="col">Data prevista <span class="fw-normal text-body-secondary">(facoltativa)</span></th>
                                <th scope="col">Importo (€)</th>
                                <th scope="col"><span class="visually-hidden">Azioni</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($dues as $index => $due)
                                <tr wire:key="due-{{ $index }}">
                                    <td>{{ $index + 1 }}</td>
                                    <td>
                                        <input type="date" class="form-control @error("dues.$index.due_on") is-invalid @enderror" aria-label="Scadenza rata {{ $index + 1 }}" wire:model="dues.{{ $index }}.due_on">
                                        @error("dues.$index.due_on") <div class="text-danger small">{{ $message }}</div> @enderror
                                    </td>
                                    <td>
                                        <input type="date" class="form-control @error("dues.$index.expected_on") is-invalid @enderror" aria-label="Data prevista rata {{ $index + 1 }}" wire:model="dues.{{ $index }}.expected_on">
                                    </td>
                                    <td>
                                        <input type="number" step="0.01" min="0.01" class="form-control @error("dues.$index.amount") is-invalid @enderror" aria-label="Importo rata {{ $index + 1 }}" wire:model.live.debounce.400ms="dues.{{ $index }}.amount">
                                        @error("dues.$index.amount") <div class="text-danger small">{{ $message }}</div> @enderror
                                    </td>
                                    <td class="text-end">
                                        @if (count($dues) > 1)
                                            <button type="button" class="btn btn-sm btn-outline-danger" wire:click="removeDue({{ $index }})" title="Togli la rata"><i class="bi bi-trash"></i></button>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <button type="button" class="btn btn-sm btn-outline-primary" wire:click="addDue"><i class="bi bi-plus"></i> Aggiungi rata</button>
                    @if ($duesDifference !== 0)
                        <span class="text-danger" role="status">
                            {{ $duesDifference > 0 ? 'Alle rate mancano' : 'Le rate superano il dovuto di' }} {{ Cents::format(abs($duesDifference)) }}
                        </span>
                    @endif
                </div>
            @endunless

            <h4 class="mt-5 mb-4 border-bottom pb-2">Causale e allegati</h4>
            <div class="row g-3">
                <x-billing.field name="description" label="Causale" class="col-12">
                    <textarea class="form-control" rows="2" aria-label="Causale" wire:model="description"></textarea>
                </x-billing.field>
                <div class="col-12">
                    @include('livewire.partials.chunked-media-upload', ['label' => 'PDF della fattura e altri allegati'])
                </div>
                @if ($invoice && $invoice->media->isNotEmpty())
                    <div class="col-12">
                        <label class="form-label fw-bold">Allegati esistenti</label>
                        @if (count($pendingMediaRemovalIds) > 0)
                            <div class="alert alert-warning">Gli allegati segnati verranno eliminati solo dopo il salvataggio.</div>
                        @endif
                        <ul class="list-group">
                            @foreach ($invoice->media as $media)
                                @php $isPending = in_array($media->id, $pendingMediaRemovalIds, true); @endphp
                                <li class="list-group-item d-flex justify-content-between align-items-center {{ $isPending ? 'list-group-item-warning' : '' }}" wire:key="media-{{ $media->id }}">
                                    <span class="text-break"><i class="bi bi-file-earmark text-secondary me-2"></i>{{ $media->file_name }}</span>
                                    <div class="d-flex gap-2">
                                        <a href="{{ route('media.download', $media) }}" target="_blank" class="btn btn-sm btn-outline-primary"><i class="bi bi-download"></i> Scarica</a>
                                        <button type="button" class="btn btn-sm {{ $isPending ? 'btn-outline-secondary' : 'btn-outline-danger' }}" wire:click="toggleMediaRemoval({{ $media->id }})">
                                            {{ $isPending ? 'Annulla' : 'Segna per eliminazione' }}
                                        </button>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>

            <div class="mt-5 text-end">
                <button type="submit" class="btn btn-success btn-lg px-5" wire:loading.attr="disabled" wire:target="save">Salva</button>
            </div>
        </div>
    </form>
</div>
