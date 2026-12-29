<div class="col-12 col-xl-9 mx-auto my-4 deco-import">
    @if ($sources === [])
        <div class="card border-0 shadow-sm" x-data="{
            dragging: false,
            status: '',
            error: '',
            async choose(input) {
                const files = [...input.files].filter((file) => /\.pdf$/i.test(file.name));
                input.value = '';
                this.error = '';
                if (! files.length) {
                    this.error = 'Serve la ricevuta in PDF.';
                    return;
                }
                if (files.length > {{ $maxFiles }}) {
                    this.error = 'Puoi caricare al massimo {{ $maxFiles }} PDF alla volta.';
                    return;
                }
                const texts = [];
                try {
                    {{-- Uno alla volta: la richiesta resta piccola anche con molti PDF --}}
                    for (const [index, file] of files.entries()) {
                        this.status = `Leggo ${file.name} (${index + 1} di ${files.length})…`;
                        try {
                            texts.push({ words: await window.billingReadPdf(file) });
                        } catch (error) {
                            texts.push({ error: error.message });
                        }
                        await new Promise((resolve, reject) => $wire.upload(`pdfs.${index}`, file, resolve, reject));
                    }
                    await $wire.read(texts);
                } catch (error) {
                    this.error = 'Caricamento non riuscito: ogni PDF può pesare al massimo 10 MB. Riprova.';
                    await $wire.cancel();
                } finally {
                    this.status = '';
                }
            },
        }">
            <div class="card-body p-4">
                <label class="deco-import-drop" :class="{ 'is-dragging': dragging }"
                    x-on:dragenter="dragging = true" x-on:dragleave="dragging = false" x-on:drop="dragging = false">
                    <input type="file" multiple accept=".pdf" x-on:change="choose($el)" :disabled="status !== ''" aria-describedby="receipts-help">
                    <i class="bi bi-file-earmark-pdf deco-import-drop-icon" aria-hidden="true"></i>
                    <span class="fw-semibold">Trascina qui le ricevute o <span class="text-primary text-decoration-underline">sceglile dal computer</span></span>
                    <span class="small text-body-secondary" id="receipts-help">Anche più PDF insieme, o una distinta con più bonifici. Massimo 10 MB ciascuno.</span>
                    <span class="small" role="status" x-text="status"></span>
                </label>
                <div class="text-danger small mt-2" role="alert" x-show="error" x-cloak><i class="bi bi-exclamation-circle"></i> <span x-text="error"></span></div>
                @foreach ($errors->all() as $message)
                    <div class="text-danger small mt-2"><i class="bi bi-exclamation-circle"></i> {{ $message }}</div>
                @endforeach
                <p class="small text-body-secondary mt-3 mb-0"><i class="bi bi-shield-check"></i> Prima di salvare controlli i dati letti. Il PDF resta allegato al bonifico.</p>
            </div>
        </div>
    @else
        <form wire:submit="save">
            <p class="text-body-secondary">Controlla i dati letti: {{ count($sources) === 1 ? '1 bonifico trovato' : count($sources).' bonifici trovati' }}. Togli la spunta a quelli da non salvare.</p>

            @foreach ($sources as $index => $source)
                @php $check = $checks[$index]; @endphp
                <div class="card border-0 shadow-sm mb-3" wire:key="draft-{{ $index }}">
                    <div class="card-body p-4">
                        <div class="form-check mb-3">
                            <input type="checkbox" class="form-check-input" id="draft-{{ $index }}-include" wire:model.live="drafts.{{ $index }}.include">
                            <label class="form-check-label fw-semibold text-break" for="draft-{{ $index }}-include">Archivia: {{ $source['fileName'] }}</label>
                        </div>
                        @if ($check['isArchived'])
                            <div class="alert alert-info">Questo bonifico è già archiviato: stesso CRO, TRN o numero di distinta.</div>
                        @endif
                        @if ($drafts[$index]['include'] ?? false)
                            @if ($source['problem'])
                                <div class="alert alert-warning">{{ $source['problem'] }} Compila i dati a mano: il PDF viene archiviato lo stesso.</div>
                            @elseif ($check['missing'] !== [])
                                <div class="alert alert-warning">Da completare: {{ implode(', ', $check['missing']) }}.</div>
                            @endif
                            @if ($check['isOwnIban'])
                                <div class="alert alert-danger" role="alert">Questo è l'IBAN di un tuo conto, non quello del beneficiario: controlla la distinta. In rubrica non viene salvato.</div>
                            @endif
                            @if ($source['payeeMismatch'])
                                <div class="alert alert-danger" role="alert">La banca segnala che nome e IBAN non corrispondono.</div>
                            @endif
                            @if ($check['knownIban'])
                                <div class="alert alert-warning" role="alert">
                                    In rubrica {{ $check['contact'] }} ha un IBAN diverso: <strong>{{ $check['knownIban'] }}</strong>. Verifica con il beneficiario, a voce, che il cambio sia vero.
                                    <div class="form-check mt-2">
                                        <input type="checkbox" class="form-check-input" id="draft-{{ $index }}-iban" wire:model="drafts.{{ $index }}.update_contact_iban">
                                        <label class="form-check-label" for="draft-{{ $index }}-iban">Ho verificato: aggiorna l'IBAN in rubrica</label>
                                    </div>
                                </div>
                            @endif
                            @if ($check['isSimilar'] && ! $check['isArchived'])
                                <div class="alert alert-warning" role="alert">Esiste già un bonifico uguale: stesso beneficiario, data e importo.</div>
                            @endif
                            <div class="row g-3">
                                <x-billing.field name="drafts.{{ $index }}.beneficiary_name" label="Beneficiario" class="col-md-6" live maxlength="255" />
                                <x-billing.field name="drafts.{{ $index }}.iban" label="IBAN" class="col-md-6" live maxlength="42" autocomplete="off" />
                                <x-billing.field name="drafts.{{ $index }}.amount" label="Importo (€)" type="number" step="0.01" min="0.01" class="col-sm-6 col-md-4" live />
                                <x-billing.field name="drafts.{{ $index }}.ordered_on" label="Data" type="date" class="col-sm-6 col-md-4" live />
                                <x-billing.field name="drafts.{{ $index }}.reference" label="CRO, TRN o numero distinta" class="col-md-4" live maxlength="100" />
                                <x-billing.field name="drafts.{{ $index }}.description" label="Causale" class="col-md-8" maxlength="1000" />
                                <x-billing.field name="drafts.{{ $index }}.bank_status" label="Stato indicato dalla banca" class="col-md-4" maxlength="100" />
                                <div class="col-12">
                                    @if ($check['contact'])
                                        <p class="small text-body-secondary mb-0"><i class="bi bi-person-check" aria-hidden="true"></i> Già in rubrica: {{ $check['contact'] }}.</p>
                                    @elseif ($canAddContacts)
                                        <label class="form-label" for="draft-{{ $index }}-role">In rubrica</label>
                                        <select class="form-select w-auto" id="draft-{{ $index }}-role" wire:model="drafts.{{ $index }}.role">
                                            <option value="">Non aggiungere</option>
                                            @foreach (\App\Models\BillingContact::ROLES as $role => $label)
                                                <option value="{{ $role }}">Aggiungi come {{ mb_strtolower($label) }}</option>
                                            @endforeach
                                        </select>
                                    @endif
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            @endforeach

            @error('drafts') <div class="text-danger mb-3">{{ $message }}</div> @enderror
            <div class="d-flex justify-content-end gap-2">
                <button type="button" class="btn btn-outline-secondary" wire:click="cancel">Annulla</button>
                <button type="submit" class="btn btn-success" wire:loading.attr="disabled" wire:target="save">Archivia i bonifici</button>
            </div>
        </form>
    @endif
</div>
