<?php

namespace App\Livewire\Billing;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\PartyMovement;
use App\Domain\Treasury\PartyReport;
use App\Domain\Treasury\Pdf\PdfDocument;
use App\Domain\Treasury\Pdf\ReceiptDraft;
use App\Domain\Treasury\Pdf\TransferReceiptReader;
use App\Models\BankTransfer;
use App\Models\BillingContact;
use App\Services\Billing\PdfArchive;
use App\Services\Treasury\ContactFinder;
use App\Services\Treasury\PartyMovements;
use App\Services\Treasury\TransactionMatching;
use App\Services\Treasury\TransferTracking;
use App\Support\Billing\BillingTab;
use App\Support\Billing\Iban;
use App\Support\Billing\Wording;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Session;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Scheda "Bonifici": archivio delle ricevute e riepilogo per nome dei bonifici fatti e ricevuti.
 *
 * Il testo dei PDF lo estrae il browser. Le ricevute scelte insieme si controllano una alla volta; una distinta
 * contiene più bonifici e ognuno conserva la sua copia del PDF.
 */
class TransfersTab extends Tab
{
    use WithFileUploads;

    public const VIEWS = [
        'elenco' => 'Elenco e ricevute',
        'fatti' => 'Fatti, per beneficiario',
        'ricevuti' => 'Ricevuti, per cliente',
    ];

    /** Scelte di "In rubrica". Vuoto: il contatto non si aggiunge */
    public const ROLES = [
        'fornitore' => 'Fornitore',
        'altro' => 'Altro (persona, ente)',
        'cliente' => 'Cliente',
        '' => 'Non aggiungere',
    ];

    private const MAX_FILES = 20;

    private const MAX_DRAFTS = 200;

    #[Session]
    public string $view = 'elenco';

    /** @var array<int, TemporaryUploadedFile> */
    public $pdfs = [];

    /** @var list<array<string, mixed>>  bonifici letti e ancora da controllare: il primo è quello nella finestra */
    #[Locked]
    public array $queue = [];

    /** @var array<string, mixed>|null */
    public ?array $form = null;

    public ?string $formError = null;

    #[Locked]
    public int $archived = 0;

    #[Locked]
    public ?int $deletingId = null;

    #[Locked]
    public ?string $openName = null;

    protected function tab(): BillingTab
    {
        return BillingTab::Transfers;
    }

    public function show(string $view): void
    {
        $this->view = isset(self::VIEWS[$view]) ? $view : 'elenco';
        $this->reset(['openName', 'notice']);
    }

    /**
     * Prepara i bonifici da controllare dopo il caricamento dei PDF.
     *
     * @param  array<int, mixed>  $texts  per ogni PDF, le parole estratte dal browser o l'errore di lettura
     */
    public function read(array $texts, ContactFinder $contacts): void
    {
        $this->authorize('create', BankTransfer::class);
        $this->reset(['queue', 'archived', 'notice']);
        $this->view = 'elenco';
        $files = array_filter($this->pdfs, fn (mixed $pdf) => $pdf instanceof TemporaryUploadedFile);

        foreach ($files as $pdf) {
            if ($pdf->getMimeType() !== 'application/pdf' || $pdf->getSize() > 10 * 1024 * 1024) {
                $this->pdfs = [];
                $this->complain('Serve la ricevuta in PDF, fino a 10 MB.');

                return;
            }
        }

        if ($files === [] || count($files) > self::MAX_FILES) {
            $this->pdfs = [];
            $this->complain($files === [] ? 'Serve la ricevuta in PDF.' : 'Puoi caricare al massimo '.self::MAX_FILES.' PDF alla volta.');

            return;
        }

        foreach ($files as $index => $pdf) {
            [$drafts, $problem] = $this->draftsFrom(is_array($texts[$index] ?? null) ? $texts[$index] : []);

            foreach ($drafts as $draft) {
                if (Iban::isValid((string) $draft->orderingIban)) {
                    $contacts->rememberOwnIban(Iban::normalize($draft->orderingIban));
                }

                if (count($this->queue) < self::MAX_DRAFTS) {
                    $this->queue[] = [
                        'file' => $index,
                        'problem' => $problem,
                        'beneficiary' => $draft->beneficiary,
                        'iban' => $draft->iban,
                        'cents' => $draft->cents,
                        'orderedOn' => $draft->orderedOn,
                        'reference' => $draft->reference,
                        'description' => $draft->description,
                        'bankStatus' => $draft->bankStatus,
                        'payeeMismatch' => $draft->payeeMismatch(),
                    ];
                }
            }
        }

        $this->openNext($contacts);
    }

    public function skip(ContactFinder $contacts): void
    {
        array_shift($this->queue);
        $this->openNext($contacts);
    }

    public function archive(ContactFinder $contacts, TransactionMatching $matching): void
    {
        $this->authorize('create', BankTransfer::class);
        $draft = $this->queue[0] ?? null;

        if ($draft === null || $this->form === null) {
            return;
        }

        $values = array_map(fn (mixed $value) => is_scalar($value) ? trim((string) $value) : '', $this->form);
        $iban = Iban::normalize($values['iban']);
        $cents = Cents::typed($values['amount']);
        $orderedOn = Wording::typedDate($values['ordered_on']);

        $this->formError = match (true) {
            $values['beneficiary_name'] === '' || mb_strlen($values['beneficiary_name']) > 80 => 'Scrivi il beneficiario.',
            $cents === null || $cents <= 0 => 'L\'importo non è valido.',
            $iban !== null && ! Iban::isValid($iban) => 'L\'IBAN non è valido: controlla le cifre o lascialo vuoto.',
            $orderedOn === null => 'La data non è valida.',
            $values['reference'] !== '' && BankTransfer::query()->where('reference', $values['reference'])->exists() => 'Questo bonifico è già archiviato: stesso CRO, TRN o numero distinta.',
            default => null,
        };

        if ($this->formError !== null) {
            return;
        }

        PdfArchive::transaction(function (PdfArchive $pdfs) use ($contacts, $values, $iban, $cents, $orderedOn, $draft): void {
            $transfer = BankTransfer::create([
                'billing_contact_id' => $this->contactFor($contacts, $values, $iban)?->id,
                'beneficiary_name' => $values['beneficiary_name'],
                'iban' => $iban,
                'amount' => Cents::toDecimal($cents),
                'ordered_on' => $orderedOn,
                'reference' => mb_substr($values['reference'], 0, 100) ?: null,
                'description' => mb_substr($values['description'], 0, 1000) ?: null,
                'bank_status' => mb_substr((string) $draft['bankStatus'], 0, 100) ?: null,
                'payee_mismatch' => $draft['payeeMismatch'],
                'user_id' => $this->user()->id,
            ]);
            $pdfs->put($transfer, $this->pdfs[$draft['file']], "Bonifico {$orderedOn->toDateString()} {$values['beneficiary_name']}");
        });

        $matching->relinkTransfers();
        $this->archived++;
        array_shift($this->queue);
        $this->openNext($contacts);
    }

    public function setCounted(int $id, bool $isCounted): void
    {
        $transfer = BankTransfer::findOrFail($id);
        $this->authorize('update', $transfer);
        $transfer->update(['count_in_forecast' => $isCounted]);
    }

    public function askDelete(int $id): void
    {
        $this->authorize('delete', BankTransfer::findOrFail($id));
        $this->deletingId = $id;
    }

    public function cancelDelete(): void
    {
        $this->deletingId = null;
    }

    public function delete(TransactionMatching $matching): void
    {
        if ($this->deletingId !== null) {
            $transfer = BankTransfer::findOrFail($this->deletingId);
            $this->authorize('delete', $transfer);
            PdfArchive::deleteOwner($transfer);
            $matching->relinkTransfers();
            $this->reset(['deletingId', 'notice']);
        }
    }

    /** Il browser non è riuscito a caricare i file */
    public function fail(string $message): void
    {
        $this->complain(mb_substr($message, 0, 300));
    }

    public function openPerson(?string $name): void
    {
        $this->openName = $name;
    }

    /** @return array{list<ReceiptDraft>, ?string} */
    private function draftsFrom(array $text): array
    {
        $document = is_string($text['words'] ?? null) ? PdfDocument::decode($text['words']) : null;

        return match (true) {
            $document === null => [[new ReceiptDraft], is_string($text['error'] ?? null) ? mb_substr($text['error'], 0, 200) : 'Non riesco a leggere questo PDF.'],
            $document->isScan() => [[new ReceiptDraft], 'È una scansione senza testo.'],
            default => [TransferReceiptReader::read($document), null],
        };
    }

    /** Mette nella finestra il prossimo bonifico, o chiude quando sono finiti */
    private function openNext(ContactFinder $contacts): void
    {
        $this->formError = null;
        $draft = $this->queue[0] ?? null;

        if ($draft === null) {
            if ($this->archived > 0) {
                Log::info('Ricevute di bonifici archiviate', ['user_id' => $this->user()->id, 'transfers' => $this->archived]);
                $this->say("Bonifici archiviati: {$this->archived}.");
            }

            $this->reset(['form', 'pdfs', 'queue', 'archived']);

            return;
        }

        $contact = $contacts->find($draft['iban'], $draft['beneficiary']);
        // Con lo stesso IBAN vale il nome che c'è già in rubrica
        $isSameIban = $contact !== null && $draft['iban'] !== null && ! $contacts->isOwnIban($draft['iban']) && $contact->iban === $draft['iban'];

        $this->form = [
            'beneficiary_name' => mb_substr($isSameIban ? $contact->name : $draft['beneficiary'], 0, 80),
            'iban' => Iban::format($draft['iban']),
            'amount' => Cents::plain($draft['cents']),
            'ordered_on' => (string) $draft['orderedOn'],
            'reference' => $draft['reference'],
            'description' => $draft['description'],
            'role' => $contact !== null && isset(self::ROLES[$contact->role]) ? $contact->role : 'fornitore',
            'update_iban' => false,
        ];
    }

    private function contactFor(ContactFinder $contacts, array $values, ?string $iban): ?BillingContact
    {
        $contact = $contacts->find($iban, $values['beneficiary_name']);
        $iban = $contacts->isOwnIban($iban) ? null : $iban;

        if (! $this->user()->can('create', BillingContact::class)) {
            return $contact;
        }

        if ($contact === null) {
            return $values['role'] !== '' && isset(self::ROLES[$values['role']])
                ? BillingContact::create(['name' => $values['beneficiary_name'], 'role' => $values['role'], 'iban' => $iban])
                : null;
        }

        if ($iban !== null && (blank($contact->iban) || $values['update_iban'] !== '')) {
            $contact->update(['iban' => $iban]);
        }

        return $contact;
    }

    /** Che cosa sapere del bonifico nella finestra prima di archiviarlo @return array{list<string>, bool}  avvisi, e se l'IBAN in rubrica è diverso */
    private function draftWarnings(ContactFinder $contacts): array
    {
        $draft = $this->queue[0];
        $text = fn (string $field): string => is_scalar($this->form[$field] ?? null) ? trim((string) $this->form[$field]) : '';
        $iban = Iban::normalize($text('iban'));
        $name = $text('beneficiary_name');
        $isOwn = $contacts->isOwnIban($iban);
        $contact = $name === '' && $iban === null ? null : $contacts->find($iban, $name);
        $isDifferent = $contact !== null && filled($contact->iban) && $iban !== null && ! $isOwn && $contact->iban !== $iban;
        $cents = Cents::typed($text('amount'));
        $orderedOn = Wording::typedDate($text('ordered_on'));

        return [array_values(array_filter([
            $isOwn ? 'ATTENZIONE: questo è l\'IBAN del tuo conto, non quello del beneficiario. Controlla la distinta prima di firmarla. In rubrica non lo salvo.' : null,
            $draft['payeeMismatch'] ? 'La banca segnala che nome e IBAN non corrispondono.' : null,
            $draft['bankStatus'] !== '' ? "Stato della distinta: {$draft['bankStatus']}." : null,
            match (true) {
                $isDifferent => "Attenzione: {$contact->name} in rubrica ha un IBAN diverso (".Iban::format($contact->iban).'). Verifica con il beneficiario che il cambio sia vero.',
                $contact !== null => "Già in rubrica: {$contact->name}".(filled($contact->iban) || $iban === null || $isOwn ? '.' : '. Aggiungo l\'IBAN.'),
                default => null,
            },
            $cents !== null && $orderedOn !== null && $name !== '' && BankTransfer::similarExists($name, $orderedOn->toDateString(), $cents)
                ? 'Ne hai già archiviato uno uguale: stesso beneficiario, data e importo.' : null,
        ])), $isDifferent];
    }

    public function render(ContactFinder $contacts, TransferTracking $tracking)
    {
        $data = ['canEdit' => $this->user()->canEditTreasury()];

        if ($this->view !== 'elenco') {
            $isReceived = $this->view === 'ricevuti';
            $movements = app(PartyMovements::class);
            $movements = $isReceived ? $movements->received() : $movements->sent(withPending: true);
            $report = new PartyReport($movements->values()->all());
            $personMovements = $this->openName === null ? [] : $report->movementsOf($this->openName);

            return view('livewire.billing.transfers-tab', $data + [
                'isReceived' => $isReceived,
                'report' => $report,
                'from' => $movements->min('on'),
                'to' => $movements->max('on'),
                'personMovements' => $personMovements,
                'receipts' => BankTransfer::query()->with('media')->findMany(array_filter(array_map(fn (PartyMovement $movement) => $movement->transferId, $personMovements)))
                    ->mapWithKeys(fn (BankTransfer $transfer) => [$transfer->id => $transfer->media->last()]),
            ]);
        }

        $transfers = BankTransfer::query()->with(['transaction', 'media'])->orderByDesc('ordered_on')->orderByDesc('id')->get();
        $draft = $this->form === null ? null : $this->queue[0] ?? null;
        [$draftWarnings, $hasOtherIban] = $draft === null ? [[], false] : $this->draftWarnings($contacts);

        return view('livewire.billing.transfers-tab', $data + [
            'transfers' => $transfers,
            'pending' => $transfers->toBase()->filter($tracking->isPending(...)),
            'coverage' => $tracking->coverage(),
            'tracking' => $tracking,
            'contacts' => $contacts,
            'draft' => $draft,
            'draftFile' => $draft === null ? null : $this->pdfs[$draft['file']]->getClientOriginalName(),
            'missing' => $draft === null ? [] : array_keys(array_filter([
                'beneficiario' => $draft['beneficiary'] === '',
                'IBAN' => $draft['iban'] === null,
                'importo' => $draft['cents'] === null,
                'data' => $draft['orderedOn'] === null,
            ])),
            'draftWarnings' => $draftWarnings,
            'hasOtherIban' => $hasOtherIban,
            'canAddContacts' => $this->user()->can('create', BillingContact::class),
        ]);
    }
}
