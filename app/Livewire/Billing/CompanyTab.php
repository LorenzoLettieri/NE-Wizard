<?php

namespace App\Livewire\Billing;

use App\Livewire\Concerns\EditsIdentity;
use App\Models\BillingSetting;
use App\Services\Billing\Backup\BackupRestorer;
use App\Services\Billing\Backup\DataCopy;
use App\Services\Billing\BillingException;
use App\Services\Billing\Prototype\PrototypeImport;
use App\Support\Billing\BillingTab;
use App\Support\Billing\Iban;
use App\Support\Billing\TaxIds;
use App\Support\Billing\Wording;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Scheda "Dati azienda": chi siamo sulle fatture, e la copia di tutti i dati da salvare o ricaricare.
 */
class CompanyTab extends Tab
{
    use EditsIdentity;
    use WithFileUploads;

    /** Copia da ricaricare */
    public $copy;

    /** @var array{savedOn: string, contents: array<string, int>}|null  copia letta e in attesa di conferma */
    #[Locked]
    public ?array $found = null;

    protected function tab(): BillingTab
    {
        return BillingTab::Company;
    }

    public function mount(): void
    {
        $this->fillForm();
    }

    public function save(): void
    {
        abort_unless($this->user()->canManageBillingSettings(), 403);

        $identity = $this->typedIdentity();
        $regime = $this->typed('tax_regime');
        $values = ['company_name' => $identity['name'], 'tax_regime' => isset(BillingSetting::TAX_REGIMES[$regime]) ? $regime : 'RF01']
            + array_diff_key($identity, ['name' => true]);

        if ($this->user()->canEditTreasury()) {
            $values['iban'] = Iban::normalize($this->typed('iban'));

            if ($values['iban'] !== null && ! Iban::isValid($values['iban'])) {
                $this->complain("L'IBAN non è valido: controlla le cifre.");

                return;
            }
        }

        BillingSetting::current()->update($values);
        $this->fillForm();
        $missing = $this->missing($identity);
        $missing === [] ? $this->say('Dati azienda salvati.') : $this->complain("Salvato, ma da completare:\n".implode("\n", $missing));
    }

    /** Il file si scarica da un link normale: qui resta solo l'avviso */
    public function copyStarted(): void
    {
        $this->say('La copia si sta scaricando. Contiene IBAN e stipendi: conservala in un posto sicuro.');
    }

    public function updatedCopy(): void
    {
        abort_unless($this->user()->canBackupBilling(), 403);
        $this->reset(['found', 'notice']);

        if (! $this->copy instanceof TemporaryUploadedFile) {
            return;
        }

        set_time_limit(300);

        try {
            $copy = DataCopy::open($this->copy->getRealPath());
            $this->found = ['savedOn' => Wording::date($copy->savedOn()), 'contents' => $copy->contents()];
        } catch (BillingException $exception) {
            $this->discardCopy();
            $this->complain($exception->getMessage());
        }
    }

    public function restore(BackupRestorer $restorer, PrototypeImport $prototype): void
    {
        abort_unless($this->user()->canBackupBilling(), 403);

        if ($this->found === null || ! $this->copy instanceof TemporaryUploadedFile) {
            return;
        }

        set_time_limit(300);

        try {
            $notes = DataCopy::open($this->copy->getRealPath())->restore($restorer, $prototype);
        } catch (BillingException $exception) {
            $this->discardCopy();
            $this->complain($exception->getMessage());

            return;
        }

        Log::warning('Copia della Fatturazione ricaricata', ['user_id' => $this->user()->id, 'saved_on' => $this->found['savedOn']]);
        $this->discardCopy();
        $this->fillForm();
        $notes === [] ? $this->say('Copia ricaricata.') : $this->complain("Copia ricaricata. Da controllare:\n".implode("\n", $notes));
    }

    /** Il file contiene IBAN e stipendi: non resta sul server oltre il necessario */
    public function discardCopy(): void
    {
        if ($this->copy instanceof TemporaryUploadedFile) {
            $this->copy->delete();
        }

        $this->reset(['copy', 'found']);
    }

    private function fillForm(): void
    {
        $settings = BillingSetting::current();
        $this->form = array_map(strval(...), ['name' => $settings->company_name] + $settings->only([...array_diff(array_keys(self::IDENTITY), ['name']), 'tax_regime']));
        $this->form['iban'] = $this->user()->canViewTreasury() ? (string) $settings->iban : '';
    }

    /**
     * @param  array<string, ?string>  $identity
     * @return list<string>
     */
    private function missing(array $identity): array
    {
        $hasTaxId = $identity['vat_number'] !== null ? TaxIds::isValidItalianVat($identity['vat_number']) : $identity['tax_code'] !== null;
        $hasAddress = $identity['address'] !== null && $identity['city'] !== null
            && preg_match('/^\d{5}$/', (string) $identity['postal_code']) === 1 && preg_match('/^[A-Z]{2}$/', (string) $identity['province']) === 1;

        return array_keys(array_filter([
            'Dati azienda: manca la denominazione' => $identity['name'] === null,
            'Dati azienda: partita IVA mancante o non valida' => ! $hasTaxId,
            'Dati azienda: indirizzo incompleto (via, CAP, comune, sigla provincia)' => ! $hasAddress,
        ]));
    }

    public function render()
    {
        return view('livewire.billing.company-tab', [
            'canEdit' => $this->user()->canManageBillingSettings(),
            'canSeeIban' => $this->user()->canViewTreasury(),
            'canEditIban' => $this->user()->canEditTreasury(),
            'canCopy' => $this->user()->canBackupBilling(),
        ]);
    }
}
