@php
    use App\Domain\Billing\Cents;
    use App\Livewire\BankStatementImportForm;

    $step = $resultMessage ? 'done' : ($preview ? 'review' : 'upload');
    $steps = ['upload' => 'Carica il file', 'review' => 'Controlla', 'done' => 'Salvato'];
    $stepIndex = array_search($step, array_keys($steps), true);
    $day = fn (?string $date) => $date === null ? '-' : \Carbon\CarbonImmutable::parse($date)->format('d/m/Y');
@endphp

<div class="col-12 col-xl-10 mx-auto my-4 deco-import">
    @if ($accounts->isEmpty())
        <div class="alert alert-warning" role="alert">
            Prima di importare aggiungi il conto nelle <a href="{{ route('fatture.impostazioni') }}" class="alert-link">impostazioni</a>.
        </div>
    @else
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-transparent px-4 py-3">
            <ol class="deco-import-steps list-unstyled d-flex flex-wrap gap-2 gap-md-4 mb-0" aria-label="Avanzamento import">
                @foreach ($steps as $key => $label)
                    <li class="deco-import-step {{ $loop->index < $stepIndex || $step === 'done' ? 'is-done' : '' }} {{ $loop->index === $stepIndex ? 'is-current' : '' }}"
                        @if ($loop->index === $stepIndex) aria-current="step" @endif>
                        <span class="deco-import-step-dot">
                            @if ($loop->index < $stepIndex || $step === 'done') <i class="bi bi-check-lg"></i> @else {{ $loop->iteration }} @endif
                        </span>
                        {{ $label }}
                    </li>
                @endforeach
            </ol>
        </div>

        @if ($step === 'upload')
            <div class="card-body p-4">
                <div class="row g-4">
                    <div class="col-12 col-lg-7" x-data="{
                        dragging: false,
                        uploading: false,
                        reading: false,
                        progress: 0,
                        error: '',
                        async choose(input) {
                            let file = input.files[0];
                            if (! file) return;
                            this.error = '';
                            this.progress = 0;
                            this.uploading = true;
                            {{-- Di un PDF si manda al server solo il testo, con lo stesso nome del file --}}
                            if (/\.pdf$/i.test(file.name)) {
                                this.reading = true;
                                try {
                                    file = new File([await window.billingReadPdf(file)], file.name, { type: 'application/json' });
                                } catch (error) {
                                    this.error = error.message;
                                    this.uploading = false;
                                    return;
                                } finally {
                                    this.reading = false;
                                    input.value = '';
                                }
                            }
                            $wire.upload('file', file, () => this.uploading = false, () => {
                                this.uploading = false;
                                this.error = 'Caricamento non riuscito: riprova.';
                            }, (event) => this.progress = event.detail.progress);
                        },
                    }">
                        <x-billing.field name="bank_account_id" label="Conto" class="mb-3">
                            <select class="form-select" wire:model="bank_account_id" aria-label="Conto">
                                <option value="">-- Seleziona --</option>
                                @foreach ($accounts as $id => $name)
                                    <option value="{{ $id }}">{{ $name }}</option>
                                @endforeach
                            </select>
                        </x-billing.field>
                        <label class="deco-import-drop {{ $errors->has('file') ? 'is-invalid' : '' }}" :class="{ 'is-dragging': dragging }"
                            x-on:dragenter="dragging = true" x-on:dragleave="dragging = false" x-on:drop="dragging = false">
                            <input type="file" x-on:change="choose($el)" accept=".csv,.txt,.xls,.xlsx,.pdf" aria-describedby="import-file-help">
                            @if ($file && ! $errors->has('file'))
                                <i class="bi bi-file-earmark-spreadsheet deco-import-drop-icon text-success" aria-hidden="true"></i>
                                <span class="fw-semibold text-break">{{ $file->getClientOriginalName() }}</span>
                                <span class="small text-body-secondary" id="import-file-help">Clicca o trascina per sostituirlo</span>
                            @else
                                <i class="bi bi-cloud-arrow-up deco-import-drop-icon" aria-hidden="true"></i>
                                <span class="fw-semibold">Trascina qui il file o <span class="text-primary text-decoration-underline">sceglilo dal computer</span></span>
                                <span class="small text-body-secondary" id="import-file-help">.csv, .xls, .xlsx o .pdf, massimo 10 MB</span>
                            @endif
                            <span class="small" x-show="reading" x-cloak role="status">Leggo il PDF…</span>
                            <div class="progress deco-import-progress" role="progressbar" aria-label="Caricamento file" x-show="uploading" x-cloak :aria-valuenow="progress" aria-valuemin="0" aria-valuemax="100">
                                <div class="progress-bar" :style="`width: ${progress}%`"></div>
                            </div>
                        </label>
                        <div class="text-danger small mt-2" x-show="error" x-cloak role="alert"><i class="bi bi-exclamation-circle"></i> <span x-text="error"></span></div>
                        @error('file') <div class="text-danger small mt-2"><i class="bi bi-exclamation-circle"></i> {{ $message }}</div> @enderror
                        <div class="d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-2 mt-3">
                            <span class="small text-body-secondary"><i class="bi bi-shield-check"></i> Nulla viene salvato prima della tua conferma.</span>
                            <button type="button" class="btn btn-primary" wire:click="analyze" wire:loading.attr="disabled" wire:target="file,analyze" x-bind:disabled="uploading">
                                <span wire:loading.remove wire:target="analyze"><i class="bi bi-search"></i> Analizza il file</span>
                                <span wire:loading wire:target="analyze"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Analisi in corso…</span>
                            </button>
                        </div>
                    </div>
                    <div class="col-12 col-lg-5">
                        <div class="deco-import-guide rounded-3 p-3 h-100">
                            <h2 class="h6 mb-3">Come funziona</h2>
                            <dl class="mb-0 small">
                                <dt>Colonne</dt>
                                <dd>NEwizard riconosce data, descrizione e importi. Se il file è diverso dal solito, te le chiede.</dd>
                                <dt>Movimenti già presenti</dt>
                                <dd>Vengono riconosciuti da data e importo: puoi caricare periodi che si sovrappongono.</dd>
                                <dt>Saldi</dt>
                                <dd>Se il file li contiene, NEwizard verifica che i movimenti ci siano tutti.</dd>
                                <dt>PDF</dt>
                                <dd class="mb-0">Va bene quello scaricato da Mybox Credem, anche con più estratti conto e contabili nello stesso file. Le scansioni non si leggono. Se puoi scegliere, il CSV o l'Excel sono più precisi.</dd>
                            </dl>
                        </div>
                    </div>
                </div>
            </div>
        @elseif ($step === 'review')
            <div class="card-body p-4">
                @if ($notice)
                    <div class="alert alert-warning" role="alert">{{ $notice }}</div>
                @endif
                @if ($preview['fatal'])
                    <div class="alert alert-danger" role="alert">{{ $preview['fatal'] }}</div>
                @endif

                @if ($preview['needsColumns'])
                    <h2 class="h5">Indica le colonne del file</h2>
                    <p class="text-body-secondary small">Servono la data e l'importo, oppure la data con dare e avere. Le altre sono facoltative.</p>
                    <div class="row g-3 mb-3">
                        @foreach (BankStatementImportForm::COLUMN_FIELDS as $field => $label)
                            <div class="col-6 col-md-3">
                                <label class="form-label" for="column-{{ $field }}">{{ $label }}</label>
                                <select id="column-{{ $field }}" class="form-select form-select-sm" wire:model="columns.{{ $field }}">
                                    <option value="">-- Non presente --</option>
                                    @for ($i = 0; $i < $columnCount; $i++)
                                        <option value="{{ $i }}">Colonna {{ $i + 1 }}</option>
                                    @endfor
                                </select>
                            </div>
                        @endforeach
                    </div>
                    @error('columns') <div class="text-danger mb-3">{{ $message }}</div> @enderror
                    <div class="overflow-auto">
                        <table class="table table-sm small">
                            <thead><tr>@for ($i = 0; $i < $columnCount; $i++)<th class="text-nowrap">Colonna {{ $i + 1 }}</th>@endfor</tr></thead>
                            <tbody>
                                @foreach ($preview['sample'] as $row)
                                    <tr>@for ($i = 0; $i < $columnCount; $i++)<td>{{ $row[$i] ?? '' }}</td>@endfor</tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="btn btn-outline-secondary" wire:click="cancel">Annulla</button>
                        <button type="button" class="btn btn-primary" wire:click="useColumns" wire:loading.attr="disabled">Usa queste colonne</button>
                    </div>
                @elseif ($preview['fatal'])
                    <button type="button" class="btn btn-primary" wire:click="cancel">Scegli un altro file</button>
                @else
                    <p class="mb-2">
                        <strong>{{ $accounts[$bank_account_id] ?? '' }}</strong>, movimenti dal {{ $day($preview['from']) }} al {{ $day($preview['to']) }}.
                        @unless ($preview['isPdf'])
                            <button type="button" class="btn btn-link btn-sm p-0 align-baseline" wire:click="chooseColumnsAgain">Colonne sbagliate?</button>
                        @endunless
                    </p>

                    @if ($preview['partialMonths'] !== [])
                        <div class="alert alert-warning">
                            Per {{ collect($preview['partialMonths'])->map(fn (string $month) => \Carbon\CarbonImmutable::parse($month.'-01')->translatedFormat('F Y'))->join(', ', ' e ') }}
                            il PDF contiene solo i singoli bonifici, non l'estratto conto: stipendi, F24 e altre spese mancano finché non carichi l'estratto conto o il CSV.
                        </div>
                    @endif

                    @if ($preview['needsDirection'] || $allAmounts !== '')
                        <div class="alert alert-warning">
                            <p class="mb-2">Gli importi sono tutti positivi e il file non dice se sono entrate o uscite. Che cosa contiene?</p>
                            <select class="form-select w-auto" wire:model.live="allAmounts" aria-label="Tipo di movimenti">
                                <option value="">-- Seleziona --</option>
                                <option value="out">Solo uscite</option>
                                <option value="in">Solo entrate</option>
                            </select>
                        </div>
                    @endif
                    @if ($preview['needsDirection'])
                        {{-- Senza sapere il segno i saldi non dicono nulla --}}
                    @elseif ($preview['sections'] > 0)
                        @if ($preview['unbalanced'] !== [])
                            <div class="alert alert-danger" role="alert">
                                I conti non tornano {{ count($preview['unbalanced']) === 1 ? 'nell\'estratto conto' : 'negli estratti conto' }} al {{ collect($preview['unbalanced'])->map($day)->join(', ', ' e ') }}:
                                controlla quei movimenti prima di importare.
                            </div>
                        @else
                            <div class="alert alert-success">
                                I conti tornano{{ $preview['sections'] > 1 ? ' in tutti e '.$preview['sections'].' gli estratti conto' : '' }}:
                                da {{ Cents::format($preview['opening']) }} a {{ Cents::format($preview['closing']) }} al {{ $day($preview['closingOn']) }}.
                            </div>
                        @endif
                        @if ($preview['gaps'] !== [])
                            <div class="alert alert-warning">Manca qualche estratto conto prima di quello al {{ collect($preview['gaps'])->map($day)->join(', ', ' e ') }}.</div>
                        @endif
                    @elseif ($preview['difference'] === null)
                        <div class="alert alert-warning mb-3">
                            Nel file manca {{ $preview['closing'] === null ? ($preview['opening'] === null ? 'il saldo' : 'il saldo finale') : 'il saldo iniziale' }}: non posso verificare che i movimenti ci siano tutti.
                            @if ($preview['closing'] === null)
                                <x-billing.field name="closing_balance" label="Saldo del conto al {{ $day($preview['to']) }} (facoltativo)" type="number" step="0.01" class="mt-2 col-md-5" />
                            @endif
                        </div>
                    @elseif ($preview['difference'] !== 0)
                        <div class="alert alert-danger" role="alert">
                            I conti non tornano: {{ Cents::format($preview['opening']) }} più i movimenti non dà {{ Cents::format($preview['closing']) }}.
                            Differenza {{ Cents::format($preview['difference']) }}: può mancare qualche movimento nel file.
                        </div>
                    @else
                        <div class="alert alert-success">
                            I conti tornano: da {{ Cents::format($preview['opening']) }} a {{ Cents::format($preview['closing']) }} al {{ $day($preview['closingOn']) }}.
                        </div>
                    @endif

                    @if ($preview['newContacts'] !== [])
                        <div class="form-check mb-3">
                            <input type="checkbox" class="form-check-input" id="add-contacts" wire:model="add_contacts">
                            <label class="form-check-label" for="add-contacts">Aggiungi in rubrica i contatti nuovi: {{ count($preview['newContacts']) }}</label>
                            <div class="form-text">{{ collect($preview['newContacts'])->take(8)->join(', ') }}{{ count($preview['newContacts']) > 8 ? '…' : '' }}</div>
                        </div>
                    @endif

                    <div x-data="{ tab: '{{ $preview['counts']['new'] ? 'new' : 'duplicates' }}' }">
                        <ul class="nav nav-pills deco-import-tabs mb-3" role="tablist">
                            @foreach (['new' => 'Da importare', 'duplicates' => 'Già presenti'] as $key => $label)
                                <li class="nav-item" role="presentation">
                                    <button type="button" class="nav-link" role="tab" :class="{ active: tab === '{{ $key }}' }" :aria-selected="tab === '{{ $key }}'" x-on:click="tab = '{{ $key }}'">
                                        {{ $label }} <span class="badge rounded-pill text-bg-secondary ms-1">{{ $preview['counts'][$key] }}</span>
                                    </button>
                                </li>
                            @endforeach
                        </ul>
                        @if (max($preview['counts']) > $previewRows)
                            <p class="small text-body-secondary">Ogni elenco mostra le prime {{ $previewRows }} righe. L'importazione riguarda tutti i movimenti.</p>
                        @endif
                        <p class="small text-body-secondary" x-show="tab === 'duplicates'" x-cloak>
                            Hanno la stessa data e lo stesso importo di movimenti già salvati. Spunta quelli che vuoi importare comunque.
                        </p>
                        <p class="small text-body-secondary" x-show="tab === 'new'">Spunta «Salta» sulle righe da non importare.</p>
                        @foreach (['new', 'duplicates'] as $key)
                            <div x-show="tab === '{{ $key }}'" @if (! $loop->first) x-cloak @endif class="overflow-auto" role="tabpanel" style="max-height: 60vh">
                                <table class="table table-sm align-middle">
                                    <thead><tr><th>{{ $key === 'duplicates' ? 'Importa' : 'Salta' }}</th><th>Data</th><th>Descrizione</th><th>Categoria</th><th class="text-end">Importo</th></tr></thead>
                                    <tbody>
                                        @forelse ($preview[$key] as $index => $row)
                                            <tr wire:key="line-{{ $index }}">
                                                <td><input type="checkbox" class="form-check-input" wire:model="{{ $key === 'duplicates' ? 'forced' : 'skipped' }}" value="{{ $index }}"
                                                    aria-label="{{ $key === 'duplicates' ? 'Importa comunque' : 'Non importare' }}: {{ $row['description'] }}"></td>
                                                <td class="text-nowrap">{{ $day($row['bookedOn']) }}</td>
                                                <td class="text-break">{{ $row['description'] }}</td>
                                                <td>{{ $categories[$row['categoryId']] ?? '-' }}</td>
                                                <td class="text-end text-nowrap {{ $row['cents'] < 0 ? '' : 'text-success-emphasis' }}">
                                                    {{ Cents::format($row['cents']) }}
                                                    @if ($preview['isPdf'])
                                                        <button type="button" class="btn btn-link btn-sm p-0 ms-1" wire:click="flip({{ $index }})" title="Cambia tra entrata e uscita" aria-label="Cambia tra entrata e uscita: {{ $row['description'] }}"><i class="bi bi-arrow-left-right" aria-hidden="true"></i></button>
                                                    @endif
                                                </td>
                                            </tr>
                                        @empty
                                            <tr><td colspan="5" class="text-body-secondary">Nessun movimento.</td></tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        @endforeach
                    </div>

                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="btn btn-outline-secondary" wire:click="cancel">Annulla</button>
                        @if ($planHash)
                            <button type="button" class="btn btn-success" wire:click="apply" wire:loading.attr="disabled" wire:target="apply">
                                <span wire:loading.remove wire:target="apply">Importa i movimenti</span>
                                <span wire:loading wire:target="apply"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Salvataggio…</span>
                            </button>
                        @endif
                    </div>
                @endif
            </div>
        @else
            <div class="card-body text-center p-5" role="status">
                <i class="bi bi-check-circle fs-1 text-success" aria-hidden="true"></i>
                <p class="fw-semibold fs-5 mt-2">{{ $resultMessage }}</p>
                <a class="btn btn-primary" href="{{ route('tesoreria.movimenti') }}">Vai agli abbinamenti</a>
                <button type="button" class="btn btn-outline-secondary" wire:click="cancel">Importa un altro file</button>
            </div>
        @endif
    </div>
    @endif
</div>
