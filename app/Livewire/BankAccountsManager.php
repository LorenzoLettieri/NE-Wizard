<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\BankAccount;
use App\Models\User;
use App\Rules\ValidIban;
use App\Support\Billing\Iban;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Conti correnti dell'azienda, nelle impostazioni.
 */
class BankAccountsManager extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation;

    #[Locked]
    public ?int $accountId = null;

    public bool $isEditing = false;

    public $name;

    public $iban;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditTreasury();
    }

    public function create(): void
    {
        $this->resetForm();
        $this->isEditing = true;
    }

    public function edit(int $id): void
    {
        $account = BankAccount::findOrFail($id);
        $this->resetForm();
        $this->accountId = $account->id;
        $this->name = $account->name;
        $this->iban = Iban::format($account->iban) ?: null;
        $this->isEditing = true;
    }

    public function save(): void
    {
        $this->iban = Iban::normalize($this->iban);

        $data = $this->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('bank_accounts', 'name')->ignore($this->accountId)],
            'iban' => ['nullable', new ValidIban, function (string $attribute, mixed $value, \Closure $fail): void {
                if (BankAccount::query()->whereIban($value)->when($this->accountId, fn ($query) => $query->whereKeyNot($this->accountId))->exists()) {
                    $fail('Questo IBAN è già di un altro conto.');
                }
            }],
        ], attributes: ['name' => 'nome']);

        BankAccount::query()->findOrNew($this->accountId)->fill($data)->save();
        $this->resetForm();
        $this->dispatch('notify', message: 'Conto salvato.', type: 'success');
    }

    public function delete(int $id): void
    {
        $account = BankAccount::findOrFail($id);
        $this->authorize('delete', $account);

        // Eliminarlo toglierebbe in cascata movimenti e incassi: prima si eliminano gli estratti conto, uno per uno
        if ($account->statements()->exists()) {
            $this->addError('delete', "{$account->name} ha estratti conto importati: eliminali prima da «Importa».");

            return;
        }

        $account->delete();
        $this->dispatch('notify', message: 'Conto eliminato.', type: 'success');
    }

    public function resetForm(): void
    {
        $this->resetValidation();
        $this->reset(['accountId', 'isEditing', 'name', 'iban']);
    }

    public function render()
    {
        return view('livewire.bank-accounts-manager', [
            'accounts' => BankAccount::query()->withCount('statements')->orderBy('name')->get(),
        ]);
    }
}
