<div class="col-12 col-xl-8 mx-auto my-4">
    <form wire:submit="save" class="card border-0 shadow-sm">
        <div class="card-body p-4">
            <div class="row g-3">
                <x-billing.field name="billing_contact_id" label="Contatto in rubrica (facoltativo)" class="col-12">
                    <x-tom-select model="billing_contact_id" remote="billing-contacts" live placeholder="-- Cerca contatto --" />
                </x-billing.field>
                <x-billing.field name="beneficiary_name" label="Beneficiario" class="col-md-6" live maxlength="255" />
                <x-billing.field name="iban" label="IBAN" class="col-md-6" live maxlength="42" autocomplete="off" />
                @if ($isOwnIban)
                    <div class="col-12"><div class="alert alert-danger mb-0" role="alert">Questo è l'IBAN di un tuo conto, non quello del beneficiario: controlla la distinta.</div></div>
                @elseif ($knownIban)
                    <div class="col-12"><div class="alert alert-warning mb-0" role="alert">
                        In rubrica questo contatto ha un IBAN diverso: <strong>{{ $knownIban }}</strong>. Verifica con il beneficiario, a voce, che il cambio sia vero.
                        <div class="form-check mt-2">
                            <input type="checkbox" class="form-check-input" id="update-contact-iban" wire:model="update_contact_iban">
                            <label class="form-check-label" for="update-contact-iban">Ho verificato: aggiorna l'IBAN in rubrica</label>
                        </div>
                    </div></div>
                @endif
                <x-billing.field name="amount" label="Importo (€)" type="number" step="0.01" min="0.01" class="col-md-4" live />
                <x-billing.field name="ordered_on" label="Data" type="date" class="col-md-4" live />
                <x-billing.field name="reference" label="CRO, TRN o numero distinta" class="col-md-4" maxlength="100" />
                @if ($isSimilar)
                    <div class="col-12"><div class="alert alert-warning mb-0" role="alert">Esiste già un bonifico uguale: stesso beneficiario, data e importo.</div></div>
                @endif
                <x-billing.field name="description" label="Causale" class="col-md-8" maxlength="1000" />
                <x-billing.field name="bank_status" label="Stato indicato dalla banca" class="col-md-4" maxlength="100" />
                <div class="col-12">
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" id="count-in-forecast" wire:model="count_in_forecast">
                        <label class="form-check-label" for="count-in-forecast">Conta nella previsione di cassa finché non esce dal conto</label>
                    </div>
                    @if ($transfer?->transaction)
                        <div class="form-text">Uscito dal conto il {{ $transfer->transaction->booked_on->format('d/m/Y') }}.</div>
                    @endif
                </div>
                <div class="col-12">
                    @include('livewire.partials.chunked-media-upload', ['label' => 'Ricevuta'])
                </div>
                @if ($transfer && $transfer->media->isNotEmpty())
                    @include('livewire.partials.existing-media', ['mediaItems' => $transfer->media])
                @endif
            </div>
            <div class="mt-4 text-end">
                <button type="submit" class="btn btn-success btn-lg px-5" wire:loading.attr="disabled" wire:target="save">Salva</button>
            </div>
        </div>
    </form>
</div>
