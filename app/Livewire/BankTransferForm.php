<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\PartyName;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HandlesMediaUploads;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\BankAccount;
use App\Models\BankTransfer;
use App\Models\BillingContact;
use App\Models\User;
use App\Rules\ValidIban;
use App\Support\Billing\BillingClock;
use App\Support\Billing\Iban;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Registra un bonifico già disposto in banca, con la sua ricevuta.
 */
class BankTransferForm extends Component
{
    use AuthorizesComponentAccess;
    use HandlesMediaUploads;
    use HasItalianValidation;
    use WithFileUploads;

    #[Locked]
    public ?int $transferId = null;

    public $billing_contact_id;

    public $beneficiary_name;

    public $iban;

    public $amount;

    public $ordered_on;

    public $reference;

    public $description;

    public $bank_status;

    public $count_in_forecast = true;

    /** Conferma esplicita: un IBAN cambiato è anche il segnale tipico di una truffa */
    public $update_contact_iban = false;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditTreasury();
    }

    public function mount(?BankTransfer $transfer = null): void
    {
        if ($transfer === null || ! $transfer->exists) {
            $this->ordered_on = BillingClock::today()->toDateString();
            $this->initializeChunkedMediaUploads('bank_transfer');

            return;
        }

        $this->authorize('update', $transfer);
        $this->transferId = $transfer->id;
        $this->fill($transfer->only(['billing_contact_id', 'beneficiary_name', 'amount', 'reference', 'description', 'bank_status', 'count_in_forecast']));
        $this->iban = Iban::format($transfer->iban) ?: null;
        $this->ordered_on = $transfer->ordered_on->toDateString();
        $this->initializeChunkedMediaUploads('bank_transfer', $transfer->id);
    }

    public function updatedBillingContactId(): void
    {
        $contact = $this->contact();
        $this->update_contact_iban = false;

        if ($contact === null) {
            return;
        }

        $this->beneficiary_name = $contact->name;
        $this->iban = Iban::format($contact->iban) ?: $this->iban;
    }

    public function save()
    {
        $this->iban = Iban::normalize($this->iban);
        $this->billing_contact_id = $this->billing_contact_id ?: null;
        $data = $this->validate();
        unset($data['update_contact_iban']);

        $transfer = DB::transaction(function () use ($data): BankTransfer {
            $transfer = $this->transferId === null ? new BankTransfer(['user_id' => auth()->id()]) : BankTransfer::query()->lockForUpdate()->findOrFail($this->transferId);

            // Il movimento collegato ha l'importo di prima: con un importo diverso il collegamento non vale più
            if ($transfer->bank_transaction_id !== null && $transfer->cents() !== Cents::from($data['amount'])) {
                $data['bank_transaction_id'] = null;
            }

            $transfer->fill($data)->save();
            $contact = $this->contact();

            if ($contact !== null && filled($data['iban']) && ! $this->isOwnIban() && (blank($contact->iban) || $this->update_contact_iban)) {
                $contact->update(['iban' => $data['iban']]);
            }

            return $transfer;
        });

        if ($this->transferId === null) {
            $this->claimCompletedUploadSessions($transfer);
        } else {
            $this->commitPendingMediaRemovals($transfer);
        }

        session()->flash('success', 'Bonifico a '.$transfer->beneficiary_name.' salvato con successo!');

        return $this->redirect(route('tesoreria.bonifici'));
    }

    protected function rules(): array
    {
        return [
            'billing_contact_id' => ['nullable', 'integer', 'exists:billing_contacts,id'],
            'beneficiary_name' => ['required', 'string', 'max:255'],
            'iban' => ['nullable', new ValidIban],
            'amount' => ['required', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'ordered_on' => ['required', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:1000'],
            'bank_status' => ['nullable', 'string', 'max:100'],
            'count_in_forecast' => ['boolean'],
            'update_contact_iban' => ['boolean'],
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'billing_contact_id' => 'contatto',
            'beneficiary_name' => 'beneficiario',
            'amount' => 'importo',
            'ordered_on' => 'data',
            'reference' => 'riferimento',
            'description' => 'causale',
            'bank_status' => 'stato',
        ];
    }

    private function contact(): ?BillingContact
    {
        return $this->billing_contact_id ? BillingContact::find($this->billing_contact_id) : null;
    }

    private function isOwnIban(): bool
    {
        return filled($this->iban) && BankAccount::query()->whereIban($this->iban)->exists();
    }

    /** L'IBAN scritto è diverso da quello che conosciamo per questo contatto */
    private function ibanChanged(): bool
    {
        $known = $this->contact()?->iban;

        return filled($known) && filled($this->iban) && $known !== Iban::normalize($this->iban);
    }

    private function similarExists(): bool
    {
        if (Cents::tryFrom($this->amount) === null || blank($this->ordered_on) || blank($this->beneficiary_name)) {
            return false;
        }

        return BankTransfer::query()
            ->when($this->transferId, fn ($query) => $query->whereKeyNot($this->transferId))
            ->where('ordered_on', $this->ordered_on)
            ->where('amount', Cents::toDecimal(Cents::from($this->amount)))
            ->get()
            ->contains(fn (BankTransfer $transfer) => PartyName::same($transfer->beneficiary_name, (string) $this->beneficiary_name));
    }

    public function render()
    {
        return view('livewire.bank-transfer-form', [
            'transfer' => $this->transferId === null ? null : BankTransfer::with(['media', 'transaction'])->find($this->transferId),
            'knownIban' => $this->ibanChanged() ? Iban::format($this->contact()->iban) : null,
            'isOwnIban' => $this->isOwnIban(),
            'isSimilar' => $this->similarExists(),
        ]);
    }
}
