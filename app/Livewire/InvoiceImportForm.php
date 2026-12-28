<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\BillingSetting;
use App\Models\User;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoiceImport;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Importa le fatture elettroniche: caricamento, anteprima, conferma.
 *
 * Come per l'import dei decommissioning, il piano non resta nello stato Livewire: alla conferma i file
 * vengono rianalizzati e si salva solo se il risultato è identico all'anteprima.
 */
class InvoiceImportForm extends Component
{
    use AuthorizesComponentAccess;
    use WithFileUploads;

    /** Righe mostrate nell'anteprima: un anno di fatture renderebbe la pagina molto pesante */
    private const PREVIEW_ROWS = 300;

    /** @var list<TemporaryUploadedFile> */
    public $files = [];

    #[Locked]
    public ?array $preview = null;

    #[Locked]
    public ?string $planHash = null;

    public ?string $notice = null;

    public ?string $resultMessage = null;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canImportInvoices();
    }

    protected function rules(): array
    {
        return [
            'files' => ['required', 'array', 'max:20'],
            'files.*' => ['file', 'max:51200', 'extensions:xml,p7m,zip'],
        ];
    }

    protected function messages(): array
    {
        return [
            'files.required' => 'Seleziona almeno un file.',
            'files.max' => 'Puoi caricare al massimo 20 file per volta: se sono di più, mettili in uno ZIP.',
            'files.*.extensions' => 'Sono ammessi solo file XML, P7M e ZIP.',
            'files.*.max' => 'Ogni file può pesare al massimo 50 MB.',
        ];
    }

    public function updatedFiles(): void
    {
        $this->resetPreview();
        $this->resultMessage = null;
        $this->validate();
    }

    public function analyze(InvoiceImport $import): void
    {
        $this->validate();
        $this->resultMessage = null;
        $this->showPlan($import->analyze($this->uploads()));
    }

    public function apply(InvoiceImport $import): void
    {
        $this->validate();

        if ($this->planHash === null) {
            return;
        }

        $plan = $import->analyze($this->uploads());

        if ($plan['fatal'] !== null || $plan['hash'] !== $this->planHash) {
            $this->showPlan($plan);
            $this->notice = 'I dati sono cambiati dopo l\'anteprima: controlla di nuovo prima di confermare.';

            return;
        }

        try {
            $result = $import->apply($plan);
        } catch (BillingException $exception) {
            $this->showPlan($import->analyze($this->uploads()));
            $this->notice = $exception->getMessage().' Non è stato salvato nulla.';

            return;
        }

        Log::info('Import fatture elettroniche applicato', ['user_id' => auth()->id()] + $result);

        $this->resultMessage = self::resultMessage($result);
        $this->resetPreview();
        $this->files = [];
    }

    public function cancel(): void
    {
        $this->resetPreview();
        $this->files = [];
        $this->resultMessage = null;
        $this->resetValidation();
    }

    /** @param  array{invoices: int, contacts: int, unlinkedNotes: int}  $result */
    public static function resultMessage(array $result): string
    {
        $message = $result['invoices'] === 1 ? '1 documento importato' : "{$result['invoices']} documenti importati";

        if ($result['contacts'] > 0) {
            $message .= $result['contacts'] === 1 ? ' e 1 nuovo contatto in rubrica' : " e {$result['contacts']} nuovi contatti in rubrica";
        }

        if ($result['unlinkedNotes'] > 0) {
            $message .= $result['unlinkedNotes'] === 1
                ? '. 1 nota di credito non è stata usata del tutto: applicala dallo scadenzario'
                : ". {$result['unlinkedNotes']} note di credito non sono state usate del tutto: applicale dallo scadenzario";
        }

        return $message.'.';
    }

    /** @return list<array{path: string, name: string}> */
    private function uploads(): array
    {
        return array_map(fn (TemporaryUploadedFile $file) => [
            'path' => $file->getRealPath(),
            'name' => $file->getClientOriginalName(),
        ], array_values($this->files));
    }

    private function showPlan(array $plan): void
    {
        $this->notice = null;
        $this->planHash = $plan['fatal'] === null && $plan['invoices'] !== [] ? $plan['hash'] : null;

        $rows = array_map(fn (array $entry) => [
            'number' => $entry['data']['number'],
            'issuedOn' => $entry['data']['issuedOn'],
            'direction' => $entry['data']['direction'],
            'isCreditNote' => $entry['isCreditNote'],
            'counterparty' => $entry['counterparty'],
            'isNewContact' => $entry['contactId'] === null,
            'totalCents' => $entry['data']['totalCents'] * ($entry['isCreditNote'] ? -1 : 1),
            'payableCents' => $entry['data']['payableCents'] * ($entry['isCreditNote'] ? -1 : 1),
            'dues' => count($entry['data']['dues']),
            'warnings' => $entry['warnings'],
        ], $plan['invoices']);

        // Le righe con avvisi per prime: sono quelle da controllare anche quando l'elenco è tagliato
        usort($rows, fn (array $a, array $b) => ($b['warnings'] !== []) <=> ($a['warnings'] !== []));

        $this->preview = [
            'fatal' => $plan['fatal'],
            'counts' => [
                'invoices' => count($plan['invoices']),
                'contacts' => count($plan['contacts']),
                'existing' => count($plan['existing']),
                'skipped' => count($plan['skipped']),
            ],
            'ignored' => $plan['ignored'],
            'invoices' => array_slice($rows, 0, self::PREVIEW_ROWS),
            'contacts' => array_slice(array_map(fn (array $contact) => ['name' => $contact['name'], 'vat' => $contact['vat_number'] ?? $contact['tax_code']], array_values($plan['contacts'])), 0, self::PREVIEW_ROWS),
            'existing' => array_slice($plan['existing'], 0, self::PREVIEW_ROWS),
            'skipped' => array_slice($plan['skipped'], 0, self::PREVIEW_ROWS),
        ];
    }

    private function resetPreview(): void
    {
        $this->preview = null;
        $this->planHash = null;
        $this->notice = null;
    }

    public function render()
    {
        return view('livewire.invoice-import-form', [
            'companyReady' => BillingSetting::current()->identifiesCompany(),
            'previewRows' => self::PREVIEW_ROWS,
        ]);
    }
}
