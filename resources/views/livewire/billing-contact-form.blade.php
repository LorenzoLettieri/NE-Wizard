<div class="modal-content" x-data x-on:billing-contact-saved.window="$refs.close.click()">
    <div class="modal-header">
        <h5 class="modal-title">{{ $contactId ? 'Modifica contatto' : 'Nuovo contatto' }}</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Chiudi" x-ref="close"></button>
    </div>
    <div class="modal-body">
        <form wire:submit="save" id="billing-contact-form">
            <div class="row g-3">
                <x-billing.field name="name" label="Nome o ragione sociale" class="col-md-8" required maxlength="255" />
                <x-billing.field name="role" label="Ruolo" class="col-md-4">
                    <select class="form-select" wire:model="role">
                        @foreach (\App\Models\BillingContact::ROLES as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </x-billing.field>
                <x-billing.field name="vat_number" label="Partita IVA" class="col-md-4" maxlength="30" />
                <x-billing.field name="tax_code" label="Codice fiscale" class="col-md-4" maxlength="30" />
                <x-billing.field name="sdi_code" label="Codice destinatario" class="col-md-4" maxlength="7" />
                <x-billing.field name="address" label="Indirizzo" class="col-md-8" />
                <x-billing.field name="postal_code" label="CAP" class="col-md-4" maxlength="10" />
                <x-billing.field name="city" label="Città" class="col-md-6" />
                <x-billing.field name="province" label="Provincia" class="col-md-3" maxlength="2" />
                <x-billing.field name="country" label="Nazione" class="col-md-3" maxlength="2" />
                <x-billing.field name="pec" label="PEC" type="email" class="col-md-6" />
                <x-billing.field name="phone" label="Telefono" class="col-md-6" maxlength="50" />
                @if (auth()->user()->canEditTreasury())
                    <x-billing.field name="iban" label="IBAN" class="col-12" maxlength="42" autocomplete="off" />
                @elseif (auth()->user()->canViewTreasury() && $iban)
                    <div class="col-12"><div class="form-label">IBAN</div><div class="fw-semibold">{{ $iban }}</div></div>
                @endif
                <x-billing.field name="company_id" label="Impresa di NEwizard" class="col-12">
                    <x-tom-select model="company_id" :options="$companies" placeholder="-- Nessuna --" />
                    <div class="form-text">Collega il contatto all'impresa usata nelle lavorazioni, se è la stessa.</div>
                </x-billing.field>
                <x-billing.field name="notes" label="Note" class="col-12">
                    <textarea class="form-control" rows="2" wire:model="notes"></textarea>
                </x-billing.field>
            </div>
        </form>
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Chiudi</button>
        <button type="submit" form="billing-contact-form" class="btn btn-primary" wire:loading.attr="disabled" wire:target="save">Salva</button>
    </div>
</div>
