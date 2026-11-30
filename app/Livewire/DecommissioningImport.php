<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\User;
use App\Services\DecommissioningMassUpdate;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use RuntimeException;

/**
 * Modifica massiva dei decommissioning da Excel: caricamento, anteprima di ogni modifica, conferma.
 *
 * Il piano non resta nello stato Livewire (finirebbe nel browser con gli importi): alla conferma il file
 * viene rianalizzato e si applica solo se il risultato è identico all'anteprima mostrata.
 *
 * I CLLI che non esistono diventano nuovi decommissioning solo se l'utente lo sceglie esplicitamente:
 * un CLLI scritto male non deve creare un doppione senza che nessuno se ne accorga.
 */
class DecommissioningImport extends Component
{
    use AuthorizesComponentAccess;
    use WithFileUploads;

    public const CREATE_NEW = 'create';

    public const SKIP_NEW = 'skip';

    /** @var TemporaryUploadedFile|null */
    public $file;

    /** Anteprima mostrata, senza payload né valori nascosti all'utente */
    public ?array $preview = null;

    public ?string $planHash = null;

    /** Cosa fare dei CLLI nuovi: nessuna scelta di default */
    public ?string $newRecords = null;

    public ?string $notice = null;

    public ?string $resultMessage = null;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canImportDecommissionings();
    }

    protected function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:10240', 'extensions:xlsx,xls'],
        ];
    }

    protected function messages(): array
    {
        return [
            'file.required' => 'Seleziona un file Excel.',
            'file.extensions' => 'Il file deve essere un Excel (.xlsx o .xls).',
            'file.max' => 'Il file non può superare 10 MB.',
        ];
    }

    public function updatedFile(): void
    {
        $this->resetPreview();
        $this->resultMessage = null;
        $this->validateOnly('file');
    }

    public function analyze(): void
    {
        $this->validate();
        $this->resultMessage = null;

        $this->showPlan($this->service()->analyze($this->file->getRealPath()));
    }

    public function apply(): void
    {
        $this->validate();

        if ($this->planHash === null) {
            return;
        }

        $service = $this->service();
        $plan = $service->analyze($this->file->getRealPath());

        if ($plan['fatal'] !== null || $plan['hash'] !== $this->planHash) {
            $this->showPlan($plan);
            $this->notice = 'I dati sono cambiati dopo l\'anteprima: controlla di nuovo le modifiche prima di confermare.';

            return;
        }

        $createNew = $this->newRecords === self::CREATE_NEW;

        if ($plan['creates'] !== [] && ! in_array($this->newRecords, [self::CREATE_NEW, self::SKIP_NEW], true)) {
            $this->notice = 'Prima di confermare scegli se creare o no i nuovi CLLI.';

            return;
        }

        if ($plan['updates'] === [] && ! $createNew) {
            $this->notice = 'Non c\'è nulla da salvare: hai scelto di non creare i nuovi CLLI e non ci sono altre modifiche.';

            return;
        }

        try {
            $result = $service->apply($plan, $createNew);
        } catch (RuntimeException $exception) {
            $this->showPlan($service->analyze($this->file->getRealPath()));
            $this->notice = $exception->getMessage().' Non è stato salvato nulla.';

            return;
        }

        Log::info('Import Excel decommissioning applicato', [
            'user_id' => auth()->id(),
            'file' => $this->file->getClientOriginalName(),
            'updated' => $result['updated'],
            'ids' => array_column($plan['updates'], 'id'),
            'created_ids' => $result['created'],
        ]);

        $this->resultMessage = self::resultMessage($result['updated'], count($result['created']));

        $this->resetPreview();
        $this->file = null;
    }

    public static function resultMessage(int $updated, int $created): string
    {
        $parts = [];

        if ($updated > 0) {
            $parts[] = $updated === 1 ? '1 decommissioning aggiornato' : "{$updated} decommissioning aggiornati";
        }

        if ($created > 0) {
            $parts[] = $created === 1 ? '1 nuovo decommissioning creato' : "{$created} nuovi decommissioning creati";
        }

        return ucfirst(implode(' e ', $parts)).'.';
    }

    public function cancel(): void
    {
        $this->resetPreview();
        $this->file = null;
        $this->resultMessage = null;
        $this->resetValidation();
    }

    public function render()
    {
        return view('livewire.decommissioning-import');
    }

    public function updatedNewRecords(): void
    {
        if (! in_array($this->newRecords, [self::CREATE_NEW, self::SKIP_NEW], true)) {
            $this->newRecords = null;
        }

        $this->notice = null;
    }

    private function showPlan(array $plan): void
    {
        $this->notice = null;
        // Un piano nuovo chiede di nuovo la scelta: potrebbe contenere CLLI nuovi diversi
        $this->newRecords = null;
        $this->planHash = $plan['fatal'] === null && ($plan['updates'] !== [] || $plan['creates'] !== []) ? $plan['hash'] : null;

        $plan['updates'] = array_map(
            fn (array $update) => array_diff_key($update, array_flip(['payload', 'before'])),
            $plan['updates'],
        );
        $plan['creates'] = array_map(
            fn (array $create) => array_diff_key($create, array_flip(['payload'])),
            $plan['creates'],
        );
        unset($plan['hash']);

        $this->preview = $plan;
    }

    private function resetPreview(): void
    {
        $this->preview = null;
        $this->planHash = null;
        $this->newRecords = null;
        $this->notice = null;
    }

    private function service(): DecommissioningMassUpdate
    {
        return new DecommissioningMassUpdate(auth()->user());
    }
}
