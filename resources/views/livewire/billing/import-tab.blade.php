@php
    use App\Domain\Billing\Cents;
    use App\Support\Billing\Wording;
    use Carbon\CarbonImmutable;
@endphp
<div x-data="billingImport(@js($canEditBank), @js($canImportInvoices))" x-on:drop.window="drop($event)">
    <x-billing.notice :text="$notice" :is-error="$noticeIsError" />
    <p class="notice" role="status" x-show="reading" x-text="reading" x-cloak></p>

    @if ($reviewed)
        @include('livewire.billing.import-review')
    @else
        <div class="pair">
            @if ($canEditBank)
                <div class="drop">
                    <h2>Estratto conto della banca</h2>
                    <p>Il CSV o l'Excel dei movimenti, oppure il PDF di Mybox con gli estratti conto, anche di più anni. Prima di salvare controlli i movimenti letti.</p>
                    @if ($accounts->count() > 1)
                        <label style="margin-bottom: 12px">Conto<select wire:change="chooseAccount($event.target.value)">
                            @foreach ($accounts as $id => $name)
                                <option value="{{ $id }}" @selected($id === $accountId)>{{ $name }}</option>
                            @endforeach
                        </select></label>
                    @endif
                    <input type="file" accept=".csv,.txt,.xls,.xlsx,.pdf" aria-label="Estratto conto Excel, CSV o PDF" x-on:change="readStatement($el.files[0]); $el.value = ''">
                </div>
            @endif
            @if ($canImportInvoices)
                <div class="drop">
                    <h2>Fatture dall'Agenzia delle Entrate</h2>
                    <p>Lo ZIP o gli XML scaricati da «Fatture e Corrispettivi», emesse e ricevute insieme.</p>
                    <input type="file" multiple accept=".xml,.zip,.p7m" aria-label="ZIP o XML dell'Agenzia" x-on:change="readInvoices([...$el.files]); $el.value = ''">
                </div>
            @endif
        </div>
        <p class="muted">I PDF vengono letti nel browser; i dati importati sono salvati sul server di NEwizard.</p>

        @if ($statements->isNotEmpty())
            <h2 style="margin-top: 28px">Estratti conto importati</h2>
            <table class="stack">
                <thead>
                    <tr><th>File</th><th>Periodo</th><th>Importato il</th><th class="num">Movimenti</th><th></th></tr>
                </thead>
                <tbody>
                    @foreach ($statements as $statement)
                        <tr wire:key="statement-{{ $statement->id }}">
                            <td data-label="File">{{ $statement->file_name }}</td>
                            <td data-label="Periodo">{{ Wording::date(CarbonImmutable::parse($statement->transactions_min_booked_on)) }} - {{ Wording::date(CarbonImmutable::parse($statement->transactions_max_booked_on)) }}</td>
                            <td data-label="Il">{{ $statement->created_at->timezone('Europe/Rome')->format('d/m/Y') }}</td>
                            <td data-label="Movimenti" class="num">{{ $statement->transactions_count }}</td>
                            <td data-label="Azioni"><button type="button" class="danger" wire:click="askDelete({{ $statement->id }})">Elimina</button></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    @endif

    @if ($deletingId)
        <x-billing.dialog close="cancelDelete()" wire:key="statement-delete">
            <h2>Eliminare i movimenti di questo estratto conto?</h2>
            <p>Le fatture e le voci collegate tornano da incassare o da pagare. La giacenza resta com'è: controllala.</p>
            <div class="inline">
                <button type="button" class="danger" wire:click="deleteStatement">Elimina</button>
                <button type="button" wire:click="cancelDelete">Annulla</button>
            </div>
        </x-billing.dialog>
    @endif

    @assets
        @include('billing.pdf-reader')
        @include('billing.link-choices')
    <script>
        window.billingImport = (canReadStatements, canReadInvoices) => ({
            reading: '',

            drop(event) {
                const files = [...event.dataTransfer.files];

                if (!files.length || this.$wire.reviewHash) {
                    return;
                }

                const statement = files.find((file) => /\.(pdf|csv|txt|xlsx?)$/i.test(file.name));
                statement ? this.readStatement(statement) : this.readInvoices(files);
            },

            async readStatement(file) {
                if (!file || !canReadStatements) {
                    return;
                }

                this.reading = `Leggo ${file.name}…`;

                try {
                    // Di un PDF si manda al server solo il testo, con lo stesso nome del file
                    if (/\.pdf$/i.test(file.name)) {
                        file = new File([await window.billingReadPdf(file)], file.name, { type: 'application/json' });
                    }

                    await this.send((done, fail) => this.$wire.upload('statementFile', file, done, fail));
                    await this.$wire.review();
                } catch (error) {
                    await this.$wire.fail(error?.message || 'Caricamento non riuscito: riprova.');
                } finally {
                    this.reading = '';
                }
            },

            async readInvoices(files) {
                if (!files.length || !canReadInvoices) {
                    return;
                }

                this.reading = 'Leggo i file…';

                try {
                    await this.send((done, fail) => this.$wire.uploadMultiple('invoiceFiles', files, done, fail));
                    await this.$wire.importInvoices();
                } catch (error) {
                    await this.$wire.fail(error?.message || 'Caricamento non riuscito: riprova.');
                } finally {
                    this.reading = '';
                }
            },

            send(upload) {
                return new Promise((resolve, reject) => upload(resolve, () => reject(new Error('Caricamento non riuscito: il file è troppo grande o la connessione si è interrotta.'))));
            },
        });
    </script>
    @endassets
</div>
