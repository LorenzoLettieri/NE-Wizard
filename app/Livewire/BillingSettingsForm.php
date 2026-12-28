<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\BillingSetting;
use App\Models\User;
use App\Rules\ItalianVatNumber;
use App\Support\Billing\TaxIds;
use Livewire\Component;

/**
 * Dati della nostra azienda: l'importazione li usa per distinguere fatture emesse e ricevute.
 */
class BillingSettingsForm extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation;

    public $company_name;

    public $vat_number;

    public $tax_code;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditInvoices();
    }

    public function mount(): void
    {
        $this->fill(BillingSetting::current()->only(['company_name', 'vat_number', 'tax_code']));
    }

    public function save(): void
    {
        $this->vat_number = TaxIds::vat($this->vat_number);
        $this->tax_code = TaxIds::taxCode($this->tax_code);

        BillingSetting::current()->update($this->validate([
            'company_name' => ['required', 'string', 'max:255'],
            'vat_number' => ['required', 'string', new ItalianVatNumber],
            'tax_code' => ['nullable', 'regex:/^(\d{11}|[A-Z0-9]{16})$/'],
        ], attributes: [
            'company_name' => 'denominazione',
            'vat_number' => 'partita IVA',
            'tax_code' => 'codice fiscale',
        ]));

        $this->dispatch('notify', message: 'Dati azienda salvati.', type: 'success');
    }

    public function render()
    {
        return view('livewire.billing-settings-form');
    }
}
