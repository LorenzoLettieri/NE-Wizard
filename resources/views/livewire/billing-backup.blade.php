@php
    $number = fn (int $value) => number_format($value, 0, ',', '.');
@endphp
<div class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <h2 class="h5">Copia dei dati</h2>
        <p class="text-body-secondary small">
            Un file ZIP con tutta la Fatturazione: fatture, rubrica, banca, previsione e allegati.
            Contiene IBAN e stipendi leggibili da chiunque lo apra: conservalo in un posto sicuro.
        </p>
        @error('backup') <div class="alert alert-danger">{{ $message }}</div> @enderror
        @if ($resultMessage)
            <div class="alert alert-success" role="status">{{ $resultMessage }}</div>
        @endif

        @if ($comparison === null)
            <a class="btn btn-primary" href="{{ route('fatture.copia') }}"><i class="bi bi-download" aria-hidden="true"></i> Salva una copia</a>

            <div class="mt-4">
                <label class="form-label" for="backup-file">Ricarica una copia</label>
                <input type="file" id="backup-file" class="form-control @error('file') is-invalid @enderror" accept=".zip" wire:model="file" aria-describedby="backup-help">
                <div class="form-text" id="backup-help">Prima di sostituire i dati vedi che cosa contiene. Una copia oltre i 60 MB va ricaricata dal server, con <code>php artisan fatturazione:ripristina</code>.</div>
                <div class="small mt-2" wire:loading wire:target="file" role="status"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Controllo il file…</div>
                @error('file') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
            </div>
        @else
            <h3 class="h6">Copia del {{ $comparison['savedAt'] }}</h3>
            <div class="overflow-auto">
                <table class="table table-sm">
                    <thead><tr><th scope="col">Dati</th><th scope="col" class="text-end">Ora</th><th scope="col" class="text-end">Nella copia</th></tr></thead>
                    <tbody>
                        @foreach ($comparison['rows'] as $label => $row)
                            <tr>
                                <th scope="row" class="fw-normal">{{ $label }}</th>
                                <td class="text-end">{{ $number($row['now']) }}</td>
                                <td class="text-end {{ $row['copy'] < $row['now'] ? 'fw-bold' : '' }}">{{ $number($row['copy']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="alert alert-danger">
                Tutti i dati attuali della Fatturazione vengono <strong>cancellati e sostituiti</strong> con quelli della copia, per tutti gli utenti.
                Se non sei sicuro, annulla e salva prima una copia di quelli attuali.
            </div>
            <form wire:submit="restore">
                <x-billing.field name="confirmation" :label="'Per confermare scrivi '.\App\Livewire\BillingBackup::CONFIRMATION" class="col-md-6 mb-3" autocomplete="off" />
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary" wire:click="cancel">Annulla</button>
                    <button type="submit" class="btn btn-danger" wire:loading.attr="disabled" wire:target="restore">
                        <span wire:loading.remove wire:target="restore">Sostituisci i dati</span>
                        <span wire:loading wire:target="restore"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Sostituzione in corso…</span>
                    </button>
                </div>
            </form>
        @endif
    </div>
</div>
