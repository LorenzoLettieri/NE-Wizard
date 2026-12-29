<?php

namespace App\Livewire\Billing;

use App\Livewire\Concerns\EditsIdentity;
use App\Models\BillingContact;
use App\Models\Company;
use App\Support\Billing\BillingTab;
use App\Support\Billing\Iban;
use App\Support\Billing\TaxIds;
use Livewire\Attributes\Locked;

/**
 * Scheda "Rubrica": clienti, fornitori e altre persone o enti. L'IBAN lo vede solo chi ha la tesoreria.
 */
class ContactsTab extends Tab
{
    use EditsIdentity;

    /** Null con la finestra chiusa, 0 per un contatto nuovo */
    #[Locked]
    public ?int $editingId = null;

    public ?string $formError = null;

    protected function tab(): BillingTab
    {
        return BillingTab::Contacts;
    }

    public function edit(int $id = 0): void
    {
        $contact = $id === 0 ? new BillingContact(['role' => 'cliente']) : BillingContact::findOrFail($id);
        $this->authorize($id === 0 ? 'create' : 'update', $id === 0 ? BillingContact::class : $contact);

        $this->form = array_map(strval(...), $contact->only([...array_keys(self::IDENTITY), 'phone', 'sdi_code', 'pec', 'company_id', 'notes', 'role']));
        $this->form['iban'] = $this->user()->canViewTreasury() ? Iban::format($contact->iban) : '';
        $this->editingId = $id;
        $this->formError = null;
    }

    public function close(): void
    {
        $this->reset(['editingId', 'form', 'formError']);
    }

    public function save(): void
    {
        if ($this->editingId === null) {
            return;
        }

        $contact = $this->editingId === 0 ? new BillingContact : BillingContact::findOrFail($this->editingId);
        $this->authorize($contact->exists ? 'update' : 'create', $contact->exists ? $contact : BillingContact::class);

        $company = $this->typed('company_id');
        $role = $this->typed('role');
        $values = $this->typedIdentity() + [
            'phone' => $this->typed('phone', 50),
            'sdi_code' => TaxIds::taxCode($this->typed('sdi_code')),
            'pec' => $this->typed('pec'),
            'company_id' => $company !== null && Company::query()->whereKey($company)->exists() ? (int) $company : null,
            'notes' => $this->typed('notes', 5000),
            'role' => isset(BillingContact::ROLES[$role]) ? $role : 'cliente',
        ];

        // Cambiare un IBAN sposta denaro: serve la modifica della tesoreria
        if ($this->user()->canEditTreasury()) {
            $values['iban'] = Iban::normalize($this->typed('iban'));
        }

        $this->formError = $this->problem($values, $contact);

        if ($this->formError !== null) {
            return;
        }

        $contact->fill($values)->save();
        $this->close();
        $this->say('Contatto salvato.');
    }

    /** @param  array<string, mixed>  $values */
    private function problem(array $values, BillingContact $contact): ?string
    {
        // Le partite IVA estere arrivano dalle fatture elettroniche e non hanno la cifra di controllo italiana
        $hasNewVat = $values['vat_number'] !== null && $values['vat_number'] !== $contact->vat_number;

        return match (true) {
            $values['name'] === null => 'Scrivi la denominazione.',
            $hasNewVat && ! TaxIds::isValidItalianVat($values['vat_number']) => 'La partita IVA non è valida: controlla le 11 cifre.',
            $hasNewVat && $this->isVatTaken($values, $contact) => 'Questa partita IVA è già in rubrica.',
            // La Pubblica Amministrazione ne ha uno di 6
            $values['sdi_code'] !== null && ! in_array(strlen($values['sdi_code']), [6, 7], true) => 'Il codice destinatario ha 7 caratteri.',
            $values['pec'] !== null && filter_var($values['pec'], FILTER_VALIDATE_EMAIL) === false => 'La PEC non è valida.',
            isset($values['iban']) && ! Iban::isValid($values['iban']) => "L'IBAN non è valido: controlla le cifre.",
            default => null,
        };
    }

    /** Le società di un gruppo IVA hanno la stessa partita IVA e codici fiscali diversi: sono contatti distinti */
    private function isVatTaken(array $values, BillingContact $contact): bool
    {
        return BillingContact::query()->where('vat_number', $values['vat_number'])->when($contact->exists, fn ($query) => $query->whereKeyNot($contact->id))->get()
            ->contains(fn (BillingContact $other) => blank($other->tax_code) || $values['tax_code'] === null || $other->tax_code === $values['tax_code']);
    }

    public function render()
    {
        $contacts = BillingContact::query()->with('company:id,name')->get()->sortBy(fn (BillingContact $contact) => mb_strtolower($contact->name))->values();

        return view('livewire.billing.contacts-tab', [
            'contacts' => $contacts,
            'clientCount' => $contacts->whereIn('role', ['cliente', 'entrambi'])->count(),
            'supplierCount' => $contacts->whereIn('role', ['fornitore', 'entrambi'])->count(),
            'canEdit' => $this->user()->can('create', BillingContact::class),
            'canSeeIban' => $this->user()->canViewTreasury(),
            'canEditIban' => $this->user()->canEditTreasury(),
            'companies' => $this->editingId === null ? [] : Company::query()->orderBy('name')->pluck('name', 'id'),
        ]);
    }
}
