<div class="card border-0 shadow-sm">
    <div class="card-body p-4">
        <h2 class="h5">Dati azienda</h2>
        <p class="text-body-secondary small">
            Servono all'importazione: dalla partita IVA NEwizard capisce se una fattura è emessa o ricevuta.
        </p>
        <form wire:submit="save">
            <div class="row g-3">
                <x-billing.field name="company_name" label="Denominazione" class="col-12" />
                <x-billing.field name="vat_number" label="Partita IVA" class="col-md-6" maxlength="13" />
                <x-billing.field name="tax_code" label="Codice fiscale" class="col-md-6" maxlength="16" />
            </div>
            <div class="text-end mt-4">
                <button type="submit" class="btn btn-primary" wire:loading.attr="disabled">Salva</button>
            </div>
        </form>
    </div>
</div>
