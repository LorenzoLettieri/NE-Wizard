<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\PartyName;
use App\Domain\Treasury\Pdf\PdfDocument;
use App\Domain\Treasury\Pdf\ReceiptDraft;
use App\Domain\Treasury\Pdf\TransferReceiptReader;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\BankTransfer;
use App\Models\BillingContact;
use App\Models\Media;
use App\Models\User;
use App\Rules\ValidIban;
use App\Services\Treasury\ContactFinder;
use App\Support\Billing\Iban;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use RuntimeException;
use Throwable;

/**
 * Archivia i bonifici dalle ricevute in PDF. Il testo lo estrae il browser; qui diventa una bozza per ogni
 * bonifico, da controllare. Una distinta ne contiene più di uno: ognuno conserva la sua copia del PDF.
 */
class BankTransferReceiptsForm extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation {
        messages as private italianMessages;
    }
    use WithFileUploads;

    public const MAX_FILES = 20;

    private const MAX_DRAFTS = 100;

    private const MEDIA_DIRECTORY = 'bank_transfers_media';

    /** Il contatto non si aggiunge in rubrica */
    private const NO_CONTACT = '';

    public array $pdfs = [];

    /** @var array<int, array<string, mixed>>  campi modificabili di ogni bonifico */
    public array $drafts = [];

    /** @var list<array{file: int, fileName: string, problem: ?string, payeeMismatch: bool}>  da dove viene ogni bozza */
    #[Locked]
    public array $sources = [];

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditTreasury();
    }

    /**
     * Prepara le bozze dopo il caricamento dei PDF.
     *
     * @param  array<int, mixed>  $texts  per ogni PDF, le parole estratte dal browser o l'errore di lettura
     */
    public function read(array $texts): void
    {
        $this->validate([
            'pdfs' => ['required', 'array', 'max:'.self::MAX_FILES],
            'pdfs.*' => ['file', 'max:10240', 'mimetypes:application/pdf'],
        ]);
        $this->reset(['drafts', 'sources']);

        foreach ($this->pdfs as $index => $pdf) {
            $text = is_array($texts[$index] ?? null) ? $texts[$index] : [];
            [$drafts, $problem] = $this->draftsFrom($text);

            foreach ($drafts as $draft) {
                if (count($this->drafts) >= self::MAX_DRAFTS) {
                    break 2;
                }

                $this->addDraft($draft, (int) $index, $problem);
            }
        }
    }

    public function cancel(): void
    {
        $this->reset(['pdfs', 'drafts', 'sources']);
        $this->resetValidation();
    }

    public function save(ContactFinder $contacts)
    {
        $included = array_filter($this->sources, fn (int $index) => (bool) ($this->drafts[$index]['include'] ?? false), ARRAY_FILTER_USE_KEY);

        if ($included === []) {
            $this->addError('drafts', 'Scegli almeno un bonifico da archiviare.');

            return null;
        }

        foreach (array_keys($included) as $index) {
            $this->drafts[$index]['iban'] = Iban::normalize((string) ($this->drafts[$index]['iban'] ?? ''));
        }

        $this->validate($this->draftRules(array_keys($included)));

        if ($this->hasRepeatedReferences(array_keys($included))) {
            return null;
        }

        $storedPaths = [];

        try {
            DB::transaction(function () use ($included, $contacts, &$storedPaths): void {
                foreach ($included as $index => $source) {
                    $this->archive($this->drafts[$index], $source, $contacts, $storedPaths);
                }
            });
        } catch (Throwable $exception) {
            Storage::disk(Media::PRIVATE_DISK)->delete($storedPaths);

            throw $exception;
        }

        Log::info('Ricevute di bonifici archiviate', ['user_id' => auth()->id(), 'transfers' => count($included)]);
        session()->flash('success', count($included) === 1 ? '1 bonifico archiviato con successo!' : count($included).' bonifici archiviati con successo!');

        return $this->redirect(route('tesoreria.bonifici'));
    }

    /** @return array{list<ReceiptDraft>, ?string} */
    private function draftsFrom(array $text): array
    {
        $document = is_string($text['words'] ?? null) ? PdfDocument::decode($text['words']) : null;

        return match (true) {
            $document === null => [[new ReceiptDraft], is_string($text['error'] ?? null) ? mb_substr($text['error'], 0, 200) : 'Non sono riuscito a leggere questo PDF.'],
            $document->isScan() => [[new ReceiptDraft], 'È una scansione senza testo.'],
            default => [TransferReceiptReader::read($document), null],
        };
    }

    private function addDraft(ReceiptDraft $draft, int $file, ?string $problem): void
    {
        $finder = app(ContactFinder::class);
        $contact = $finder->find($draft->iban, $draft->beneficiary);
        // Con lo stesso IBAN vale il nome che c'è già in rubrica
        $isSameIban = $contact !== null && $draft->iban !== null && $contact->iban_hash === Iban::hash($draft->iban);

        $this->sources[] = [
            'file' => $file,
            'fileName' => $this->pdfs[$file]->getClientOriginalName(),
            'problem' => $problem,
            'payeeMismatch' => $draft->payeeMismatch(),
        ];
        $this->drafts[] = [
            'include' => ! $this->isArchived($draft->reference),
            'beneficiary_name' => $isSameIban ? $contact->name : PartyName::display($draft->beneficiary),
            'iban' => Iban::format($draft->iban),
            'amount' => $draft->cents === null ? null : Cents::toDecimal($draft->cents),
            'ordered_on' => $draft->orderedOn,
            'reference' => $draft->reference,
            'description' => $draft->description,
            'bank_status' => $draft->bankStatus,
            'role' => $this->canAddContacts() ? 'fornitore' : self::NO_CONTACT,
            'update_contact_iban' => false,
        ];
    }

    /** @param  list<string>  $storedPaths  file scritti finora, da togliere se qualcosa va storto */
    private function archive(array $draft, array $source, ContactFinder $contacts, array &$storedPaths): void
    {
        $isOwnIban = $contacts->isOwnIban($draft['iban']);
        $contact = $contacts->find($draft['iban'], $draft['beneficiary_name']);

        if ($contact === null && $draft['role'] !== self::NO_CONTACT && $this->canAddContacts()) {
            $contact = BillingContact::create(['name' => $draft['beneficiary_name'], 'role' => $draft['role'], 'iban' => $isOwnIban ? null : $draft['iban']]);
            $contacts->remember($contact);
        } elseif ($contact !== null && filled($draft['iban']) && ! $isOwnIban && (blank($contact->iban) || $draft['update_contact_iban'])) {
            $contact->update(['iban' => $draft['iban']]);
        }

        $transfer = BankTransfer::create([
            'billing_contact_id' => $contact?->id,
            'beneficiary_name' => $draft['beneficiary_name'],
            'iban' => $draft['iban'],
            'amount' => $draft['amount'],
            'ordered_on' => $draft['ordered_on'],
            'reference' => $draft['reference'] ?: null,
            'description' => $draft['description'] ?: null,
            'bank_status' => $draft['bank_status'] ?: null,
            'user_id' => auth()->id(),
        ]);

        $pdf = $this->pdfs[$source['file']];
        // Una copia per ogni bonifico: eliminarne uno non deve togliere il PDF agli altri della distinta
        $path = $pdf->storeAs(self::MEDIA_DIRECTORY, Str::random(40).'.pdf', Media::PRIVATE_DISK);

        if (! is_string($path) || $path === '') {
            throw new RuntimeException('Impossibile salvare la ricevuta del bonifico.');
        }

        $storedPaths[] = $path;
        $transfer->media()->create([
            'file_path' => $path,
            'file_name' => mb_substr($source['fileName'], 0, 255),
            'mime_type' => 'application/pdf',
            'size' => $pdf->getSize(),
        ]);
    }

    /** @param  list<int>  $indexes */
    private function draftRules(array $indexes): array
    {
        $rules = [];

        foreach ($indexes as $index) {
            $rules += [
                "drafts.{$index}.beneficiary_name" => ['required', 'string', 'max:255'],
                "drafts.{$index}.iban" => ['nullable', new ValidIban],
                "drafts.{$index}.amount" => ['required', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
                "drafts.{$index}.ordered_on" => ['required', 'date_format:Y-m-d'],
                "drafts.{$index}.reference" => ['nullable', 'string', 'max:100'],
                "drafts.{$index}.description" => ['nullable', 'string', 'max:1000'],
                "drafts.{$index}.bank_status" => ['nullable', 'string', 'max:100'],
                "drafts.{$index}.role" => ['nullable', Rule::in(array_keys(BillingContact::ROLES))],
                "drafts.{$index}.update_contact_iban" => ['boolean'],
            ];
        }

        return $rules;
    }

    /** @param  list<int>  $indexes */
    private function hasRepeatedReferences(array $indexes): bool
    {
        $seen = [];

        foreach ($indexes as $index) {
            $reference = trim((string) $this->drafts[$index]['reference']);

            if ($reference !== '' && (isset($seen[$reference]) || $this->isArchived($reference))) {
                $this->addError("drafts.{$index}.reference", 'Questo bonifico è già archiviato: stesso CRO, TRN o numero di distinta.');
            }

            $seen[$reference] = true;
        }

        return $this->getErrorBag()->isNotEmpty();
    }

    private function isArchived(string $reference): bool
    {
        return trim($reference) !== '' && BankTransfer::query()->where('reference', trim($reference))->exists();
    }

    private function canAddContacts(): bool
    {
        return (bool) auth()->user()?->can('create', BillingContact::class);
    }

    /**
     * Che cosa sapere di ogni bozza prima di salvarla.
     *
     * @return array<int, array{isOwnIban: bool, contact: ?string, knownIban: ?string, isArchived: bool, isSimilar: bool, missing: list<string>}>
     */
    private function checks(): array
    {
        $contacts = app(ContactFinder::class);
        $checks = [];

        foreach (array_keys($this->sources) as $index) {
            $draft = $this->drafts[$index] ?? [];
            $text = fn (string $field): string => is_scalar($draft[$field] ?? null) ? trim((string) $draft[$field]) : '';
            $iban = Iban::normalize($text('iban'));
            $cents = Cents::tryFrom($text('amount'));
            $contact = $text('beneficiary_name') === '' && $iban === null ? null : $contacts->find($iban, $text('beneficiary_name'));
            $isOwnIban = $contacts->isOwnIban($iban);

            $checks[$index] = [
                'isOwnIban' => $isOwnIban,
                'contact' => $contact?->name,
                'knownIban' => $contact !== null && filled($contact->iban) && $iban !== null && ! $isOwnIban && $contact->iban !== $iban ? Iban::format($contact->iban) : null,
                'isArchived' => $this->isArchived($text('reference')),
                'isSimilar' => $cents !== null && $text('beneficiary_name') !== '' && preg_match('/^\d{4}-\d\d-\d\d$/', $text('ordered_on')) === 1
                    && BankTransfer::similarExists($text('beneficiary_name'), $text('ordered_on'), $cents),
                'missing' => array_keys(array_filter(['beneficiario' => $text('beneficiary_name') === '', 'IBAN' => $iban === null, 'importo' => $cents === null, 'data' => $text('ordered_on') === ''])),
            ];
        }

        return $checks;
    }

    protected function messages(): array
    {
        return [
            'pdfs.required' => 'Scegli almeno una ricevuta in PDF.',
            'pdfs.max' => 'Puoi caricare al massimo '.self::MAX_FILES.' PDF alla volta.',
            'pdfs.*.mimetypes' => 'Serve la ricevuta in PDF.',
            'pdfs.*.max' => 'Ogni PDF può pesare al massimo 10 MB.',
        ] + $this->italianMessages();
    }

    protected function validationAttributes(): array
    {
        $names = ['beneficiary_name' => 'beneficiario', 'amount' => 'importo', 'ordered_on' => 'data', 'reference' => 'riferimento', 'description' => 'causale', 'bank_status' => 'stato', 'role' => 'ruolo'];
        $attributes = [];

        foreach (array_keys($this->sources) as $index) {
            foreach ($names as $field => $name) {
                $attributes["drafts.{$index}.{$field}"] = $name;
            }
        }

        return $attributes;
    }

    public function render()
    {
        return view('livewire.bank-transfer-receipts-form', [
            'checks' => $this->checks(),
            'canAddContacts' => $this->canAddContacts(),
            'maxFiles' => self::MAX_FILES,
        ]);
    }
}
