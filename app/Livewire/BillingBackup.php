<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\User;
use App\Services\Billing\Backup\BackupFile;
use App\Services\Billing\Backup\BackupRestorer;
use App\Services\Billing\BillingException;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Copia di tutti i dati della Fatturazione: si scarica con un link normale, qui si ricarica dopo un confronto.
 */
class BillingBackup extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation {
        messages as private italianMessages;
    }
    use WithFileUploads;

    /** Da scrivere per intero: ricaricare una copia cancella i dati attuali per tutti */
    public const CONFIRMATION = 'SOSTITUISCI';

    public $file;

    public $confirmation = '';

    /** @var array{savedAt: string, rows: array<string, array{copy: int, now: int}>}|null */
    #[Locked]
    public ?array $comparison = null;

    public ?string $resultMessage = null;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canBackupBilling();
    }

    public function updatedFile(BackupRestorer $restorer): void
    {
        $this->reset(['comparison', 'confirmation', 'resultMessage']);
        $this->validate(['file' => ['required', 'file', 'extensions:zip']]);

        try {
            $backup = BackupFile::open($this->file->getRealPath());
        } catch (BillingException $exception) {
            $this->addError('file', $exception->getMessage());

            return;
        }

        $this->comparison = ['savedAt' => $backup->savedAt->timezone('Europe/Rome')->format('d/m/Y H:i'), 'rows' => $restorer->compare($backup)];
    }

    public function restore(BackupRestorer $restorer): void
    {
        if ($this->comparison === null) {
            return;
        }

        $this->validate(['confirmation' => ['required', 'in:'.self::CONFIRMATION]]);
        set_time_limit(300);

        try {
            $restorer->restore(BackupFile::open($this->file->getRealPath()));
        } catch (BillingException $exception) {
            $this->addError('confirmation', $exception->getMessage());

            return;
        }

        Log::warning('Copia della Fatturazione ricaricata', ['user_id' => auth()->id(), 'saved_at' => $this->comparison['savedAt']]);
        $savedAt = $this->comparison['savedAt'];
        $this->file->delete();
        $this->reset(['file', 'comparison', 'confirmation']);
        $this->resultMessage = "Copia del {$savedAt} ricaricata.";
    }

    public function cancel(): void
    {
        $this->file?->delete();
        $this->reset(['file', 'comparison', 'confirmation', 'resultMessage']);
        $this->resetValidation();
    }

    protected function messages(): array
    {
        return [
            'file.extensions' => 'Scegli il file .zip scaricato con «Salva una copia».',
            'confirmation.required' => 'Scrivi '.self::CONFIRMATION.' per confermare.',
            'confirmation.in' => 'Scrivi '.self::CONFIRMATION.' per confermare.',
        ] + $this->italianMessages();
    }

    public function render()
    {
        return view('livewire.billing-backup');
    }
}
