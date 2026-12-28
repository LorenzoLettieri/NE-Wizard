@php
    use App\Domain\Billing\Cents;
    use App\Models\Invoice;

    $step = $resultMessage ? 'done' : ($preview ? 'review' : 'upload');
    $steps = ['upload' => 'Carica i file', 'review' => 'Controlla', 'done' => 'Salvato'];
    $stepIndex = array_search($step, array_keys($steps), true);
    $day = fn (string $date) => \Carbon\CarbonImmutable::parse($date)->format('d/m/Y');
    $counts = $preview['counts'] ?? [];
    $defaultTab = ($counts['invoices'] ?? 0) ? 'invoices' : (($counts['existing'] ?? 0) ? 'existing' : 'skipped');
@endphp

<div class="col-12 col-xl-10 mx-auto my-4 deco-import">
    @if (! $companyReady)
        <div class="alert alert-warning" role="alert">
            Prima di importare compila i <a href="{{ route('fatture.impostazioni') }}" class="alert-link">dati azienda</a>:
            dalla partita IVA NEwizard capisce quali fatture sono emesse e quali ricevute.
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
                    <div class="col-12 col-lg-7" x-data="{ dragging: false, uploading: false, progress: 0 }"
                        x-on:livewire-upload-start="uploading = true; progress = 0"
                        x-on:livewire-upload-progress="progress = $event.detail.progress"
                        x-on:livewire-upload-finish="uploading = false"
                        x-on:livewire-upload-error="uploading = false"
                        x-on:livewire-upload-cancel="uploading = false">
                        <label class="deco-import-drop {{ $errors->has('files') || $errors->has('files.*') ? 'is-invalid' : '' }}" :class="{ 'is-dragging': dragging }"
                            x-on:dragenter="dragging = true" x-on:dragleave="dragging = false" x-on:drop="dragging = false">
                            <input type="file" wire:model="files" multiple accept=".xml,.p7m,.zip" aria-describedby="import-files-help">
                            @if ($files && ! $errors->any())
                                <i class="bi bi-file-earmark-zip deco-import-drop-icon text-success" aria-hidden="true"></i>
                                <span class="fw-semibold text-break">{{ count($files) === 1 ? $files[0]->getClientOriginalName() : count($files).' file selezionati' }}</span>
                                <span class="small text-body-secondary" id="import-files-help">Clicca o trascina per sostituirli</span>
                            @else
                                <i class="bi bi-cloud-arrow-up deco-import-drop-icon" aria-hidden="true"></i>
                                <span class="fw-semibold">Trascina qui i file o <span class="text-primary text-decoration-underline">sceglili dal computer</span></span>
                                <span class="small text-body-secondary" id="import-files-help">.xml, .p7m o .zip, massimo 50 MB per file</span>
                            @endif
                            <div class="progress deco-import-progress" role="progressbar" aria-label="Caricamento file" x-show="uploading" x-cloak :aria-valuenow="progress" aria-valuemin="0" aria-valuemax="100">
                                <div class="progress-bar" :style="`width: ${progress}%`"></div>
                            </div>
                        </label>
                        @foreach (collect($errors->get('files'))->merge(collect($errors->get('files.*'))->flatten())->unique() as $message)
                            <div class="text-danger small mt-2"><i class="bi bi-exclamation-circle"></i> {{ $message }}</div>
                        @endforeach
                        <div class="d-flex flex-column flex-sm-row align-items-sm-center justify-content-between gap-2 mt-3">
                            <span class="small text-body-secondary"><i class="bi bi-shield-check"></i> Nulla viene salvato prima della tua conferma.</span>
                            <button type="button" class="btn btn-primary" wire:click="analyze" wire:loading.attr="disabled" wire:target="files,analyze" x-bind:disabled="uploading">
                                <span wire:loading.remove wire:target="analyze"><i class="bi bi-search"></i> Analizza i file</span>
                                <span wire:loading wire:target="analyze"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Analisi in corso…</span>
                            </button>
                        </div>
                    </div>
                    <div class="col-12 col-lg-5">
                        <div class="deco-import-guide rounded-3 p-3 h-100">
                            <h2 class="h6 mb-3">Cosa puoi caricare</h2>
                            <dl class="mb-0 small">
                                <dt>File dell'Agenzia delle Entrate</dt>
                                <dd>Lo ZIP scaricato da Fatture e Corrispettivi va bene così com'è, con fatture emesse e ricevute insieme.</dd>
                                <dt>Fatture già presenti</dt>
                                <dd>Vengono riconosciute, anche se le avevi registrate a mano: non si creano doppioni.</dd>
                                <dt>Contatti</dt>
                                <dd>Clienti e fornitori nuovi si aggiungono alla rubrica.</dd>
                                <dt>Integrazioni e autofatture</dt>
                                <dd class="mb-0">I documenti da TD16 a TD20 non si importano, per non contare due volte lo stesso costo.</dd>
                            </dl>
                        </div>
                    </div>
                </div>
            </div>
        @elseif ($step === 'review')
            <div class="card-body p-4" x-data="{ tab: '{{ $defaultTab }}' }">
                @if ($notice)
                    <div class="alert alert-warning" role="alert">{{ $notice }}</div>
                @endif
                @if ($preview['fatal'])
                    <div class="deco-import-empty text-center p-4">
                        <i class="bi bi-file-earmark-x fs-1 text-danger" aria-hidden="true"></i>
                        <p class="fw-semibold mt-2 mb-1">I file non si possono importare</p>
                        <p class="text-body-secondary mb-3">{{ $preview['fatal'] }}</p>
                        <button type="button" class="btn btn-primary" wire:click="cancel">Scegli altri file</button>
                    </div>
                @else
                    <ul class="nav nav-pills deco-import-tabs mb-3" role="tablist">
                        @foreach (['invoices' => 'Da importare', 'contacts' => 'Contatti nuovi', 'existing' => 'Già presenti', 'skipped' => 'Non importati'] as $key => $label)
                            <li class="nav-item" role="presentation">
                                <button type="button" class="nav-link" role="tab" :class="{ active: tab === '{{ $key }}' }" :aria-selected="tab === '{{ $key }}'" x-on:click="tab = '{{ $key }}'">
                                    {{ $label }} <span class="badge rounded-pill text-bg-secondary ms-1">{{ $counts[$key] }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                    @if (max($counts) > $previewRows)
                        <p class="small text-body-secondary">Ogni elenco mostra le prime {{ $previewRows }} righe, con gli avvisi in cima. L'importazione riguarda tutti i documenti.</p>
                    @endif
                    @if ($preview['ignored'] > 0)
                        <p class="small text-body-secondary">File che non sono fatture (metadati, notifiche, PDF): {{ $preview['ignored'] }}.</p>
                    @endif

                    <div x-show="tab === 'invoices'" class="table-responsive" role="tabpanel">
                        <table class="table table-sm align-middle">
                            <thead><tr><th>Documento</th><th>Direzione</th><th>Contatto</th><th class="text-end">Totale</th><th class="text-end">Da saldare</th><th class="text-end">Rate</th></tr></thead>
                            <tbody>
                                @forelse ($preview['invoices'] as $row)
                                    <tr>
                                        <td>{{ $row['isCreditNote'] ? 'Nota di credito ' : '' }}{{ $row['number'] }} <span class="text-body-secondary">del {{ $day($row['issuedOn']) }}</span>
                                            @foreach ($row['warnings'] as $warning)
                                                <div class="small text-warning-emphasis"><i class="bi bi-exclamation-triangle"></i> {{ $warning }}</div>
                                            @endforeach
                                        </td>
                                        <td>{{ Invoice::DIRECTIONS[$row['direction']] }}</td>
                                        <td>{{ $row['counterparty'] }} @if ($row['isNewContact']) <span class="badge rounded-pill text-bg-success">nuovo</span> @endif</td>
                                        <td class="text-end text-nowrap">{{ Cents::format($row['totalCents']) }}</td>
                                        <td class="text-end text-nowrap">{{ Cents::format($row['payableCents']) }}</td>
                                        <td class="text-end">{{ $row['dues'] ?: '-' }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="6" class="text-body-secondary">Nessuna fattura nuova.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div x-show="tab === 'contacts'" x-cloak class="table-responsive" role="tabpanel">
                        <table class="table table-sm">
                            <thead><tr><th>Nome</th><th>Partita IVA o codice fiscale</th></tr></thead>
                            <tbody>
                                @forelse ($preview['contacts'] as $row)
                                    <tr><td>{{ $row['name'] }}</td><td>{{ $row['vat'] ?? '-' }}</td></tr>
                                @empty
                                    <tr><td colspan="2" class="text-body-secondary">Nessun contatto nuovo.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div x-show="tab === 'existing'" x-cloak class="table-responsive" role="tabpanel">
                        <table class="table table-sm">
                            <thead><tr><th>Documento</th><th>Direzione</th><th>Contatto</th><th>Importo</th></tr></thead>
                            <tbody>
                                @forelse ($preview['existing'] as $row)
                                    <tr>
                                        <td>{{ $row['number'] }} <span class="text-body-secondary">del {{ $day($row['issuedOn']) }}</span></td>
                                        <td>{{ Invoice::DIRECTIONS[$row['direction']] }}</td>
                                        <td>{{ $row['counterparty'] }}</td>
                                        <td>
                                            @if ($row['difference'])
                                                <span class="text-danger-emphasis"><i class="bi bi-exclamation-triangle"></i> Registrata per {{ Cents::format($row['difference'][0]) }}, nel file {{ Cents::format($row['difference'][1]) }}</span>
                                            @else
                                                Uguale
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="text-body-secondary">Nessuna.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div x-show="tab === 'skipped'" x-cloak class="table-responsive" role="tabpanel">
                        <table class="table table-sm">
                            <thead><tr><th>File</th><th>Motivo</th></tr></thead>
                            <tbody>
                                @forelse ($preview['skipped'] as $row)
                                    <tr><td class="text-break">{{ $row['file'] }}</td><td>{{ $row['reason'] }}</td></tr>
                                @empty
                                    <tr><td colspan="2" class="text-body-secondary">Nessuno.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    <div class="d-flex justify-content-end gap-2 mt-3">
                        <button type="button" class="btn btn-outline-secondary" wire:click="cancel">{{ $planHash ? 'Annulla' : 'Scegli altri file' }}</button>
                        @if ($planHash)
                            <button type="button" class="btn btn-success" wire:click="apply" wire:loading.attr="disabled" wire:target="apply">
                                <span wire:loading.remove wire:target="apply">Importa {{ $counts['invoices'] === 1 ? '1 documento' : $counts['invoices'].' documenti' }}</span>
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
                <a class="btn btn-primary" href="{{ route('fatture.table') }}">Vai alle fatture</a>
                <button type="button" class="btn btn-outline-secondary" wire:click="cancel">Importa altri file</button>
            </div>
        @endif
    </div>
    @endif
</div>
