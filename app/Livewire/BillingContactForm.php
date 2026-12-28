<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\BillingContact;
use App\Models\Company;
use App\Models\User;
use App\Rules\ItalianVatNumber;
use App\Rules\ValidIban;
use App\Support\Billing\Iban;
use App\Support\Billing\TaxIds;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Finestra per creare o modificare un contatto: usata dalla rubrica e dalla registrazione delle fatture.
 */
class BillingContactForm extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation;

    private const FIELDS = [
        'name', 'role', 'vat_number', 'tax_code', 'address', 'postal_code', 'city', 'province',
        'country', 'sdi_code', 'pec', 'phone', 'notes', 'company_id',
    ];

    #[Locked]
    public ?int $contactId = null;

    public $name;

    public $role = 'cliente';

    public $vat_number;

    public $tax_code;

    public $address;

    public $postal_code;

    public $city;

    public $province;

    public $country = 'IT';

    public $sdi_code;

    public $pec;

    public $phone;

    public $notes;

    public $company_id;

    /** Resta vuoto per chi non ha la tesoreria: l'IBAN non deve arrivare al browser */
    public $iban;

    protected function canAccessComponent(User $user): bool
    {
        return $user->can('create', BillingContact::class);
    }

    #[On('create-billing-contact')]
    public function create(string $role = 'cliente'): void
    {
        $this->resetValidation();
        $this->reset(['contactId', 'iban', ...self::FIELDS]);
        $this->role = isset(BillingContact::ROLES[$role]) ? $role : 'cliente';
    }

    #[On('edit-billing-contact')]
    public function edit(int $id): void
    {
        $contact = BillingContact::findOrFail($id);
        $this->authorize('update', $contact);

        $this->resetValidation();
        $this->contactId = $contact->id;
        $this->fill($contact->only(self::FIELDS));
        $this->iban = auth()->user()->canViewTreasury() ? (Iban::format($contact->iban) ?: null) : null;
    }

    public function save(): void
    {
        $contact = $this->contactId === null ? new BillingContact : BillingContact::findOrFail($this->contactId);

        $this->vat_number = TaxIds::vat($this->vat_number);
        $this->tax_code = TaxIds::taxCode($this->tax_code);
        $this->sdi_code = TaxIds::taxCode($this->sdi_code);
        $this->country = strtoupper(trim((string) $this->country)) ?: 'IT';
        $this->province = strtoupper(trim((string) $this->province)) ?: null;
        $this->company_id = $this->company_id ?: null;
        $this->iban = Iban::normalize($this->iban);
        $data = $this->validate();

        // Cambiare un IBAN sposta denaro: serve la modifica della tesoreria, non basta quella dei contatti
        if (! auth()->user()->canEditTreasury()) {
            unset($data['iban']);
        }

        $contact->fill($data)->save();

        $this->contactId = $contact->id;
        $this->dispatch('billing-contact-saved', id: $contact->id);
        $this->dispatch('notify', message: 'Contatto salvato.', type: 'success');
    }

    protected function rules(): array
    {
        $isItalian = $this->country === 'IT';

        return [
            'name' => ['required', 'string', 'max:255'],
            'role' => ['required', Rule::in(array_keys(BillingContact::ROLES))],
            'vat_number' => ['nullable', 'string', 'max:30', ...($isItalian ? [new ItalianVatNumber] : []), $this->uniqueVat()],
            'tax_code' => ['nullable', 'string', ...($isItalian ? ['regex:/^(\d{11}|[A-Z0-9]{16})$/'] : ['max:30'])],
            'address' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', ...($isItalian ? ['regex:/^\d{5}$/'] : ['max:10'])],
            'city' => ['nullable', 'string', 'max:255'],
            'province' => ['nullable', 'regex:/^[A-Z]{2}$/'],
            'country' => ['required', 'regex:/^[A-Z]{2}$/'],
            // 7 caratteri per le imprese, 6 per la Pubblica Amministrazione
            'sdi_code' => ['nullable', 'regex:/^[A-Z0-9]{6,7}$/'],
            'pec' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'company_id' => ['nullable', 'integer', 'exists:companies,id'],
            'iban' => ['nullable', new ValidIban],
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'name' => 'nome',
            'role' => 'ruolo',
            'vat_number' => 'partita IVA',
            'tax_code' => 'codice fiscale',
            'address' => 'indirizzo',
            'postal_code' => 'CAP',
            'city' => 'città',
            'province' => 'provincia',
            'country' => 'nazione',
            'sdi_code' => 'codice destinatario',
            'pec' => 'PEC',
            'phone' => 'telefono',
            'notes' => 'note',
            'company_id' => 'impresa',
        ];
    }

    /**
     * Partita IVA non ripetuta. Le società di un gruppo IVA condividono la partita IVA ma hanno
     * codici fiscali diversi: in quel caso sono contatti distinti.
     */
    private function uniqueVat(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            $other = BillingContact::query()
                ->where('vat_number', $value)
                ->when($this->contactId, fn ($query) => $query->whereKeyNot($this->contactId))
                ->get()
                ->first(fn (BillingContact $contact) => blank($contact->tax_code) || blank($this->tax_code) || $contact->tax_code === $this->tax_code);

            if ($other !== null) {
                $fail("Questa partita IVA è già in rubrica: {$other->name}.");
            }
        };
    }

    public function render()
    {
        return view('livewire.billing-contact-form', [
            'companies' => Company::orderBy('name')->pluck('name', 'id'),
        ]);
    }
}
