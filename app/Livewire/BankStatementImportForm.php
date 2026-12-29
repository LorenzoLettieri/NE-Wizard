<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\DetectedContact;
use App\Domain\Treasury\PartyName;
use App\Domain\Treasury\StatementColumns;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\BankAccount;
use App\Models\BillingContact;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Services\Billing\BillingException;
use App\Services\Treasury\StatementImport;
use App\Services\Treasury\StatementImportOptions;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Importa un estratto conto: caricamento, eventuale scelta delle colonne, anteprima, conferma.
 *
 * Il piano non resta nello stato Livewire: alla conferma il file viene riletto e si salva solo se
 * il risultato è identico all'anteprima.
 */
class BankStatementImportForm extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation {
        messages as private italianMessages;
    }
    use WithFileUploads;

    private const PREVIEW_ROWS = 300;

    /** Campi che l'utente può assegnare a una colonna del file */
    public const COLUMN_FIELDS = [
        'date' => 'Data del movimento',
        'description' => 'Descrizione',
        'amount' => 'Importo con segno',
        'debit' => 'Dare (uscite)',
        'credit' => 'Avere (entrate)',
        'sign' => 'Colonna Dare/Avere',
        'balance' => 'Saldo progressivo',
    ];

    public $file;

    public $bank_account_id;

    /** @var array<string, string>  campo => numero di colonna, vuoto se assente */
    public array $columns = [];

    /** L'utente ha indicato le colonne: da qui in poi valgono le sue */
    #[Locked]
    public bool $manualColumns = false;

    /** in, out o vuoto: serve solo se il file non dice il segno degli importi */
    public $allAmounts = '';

    /** @var list<string> righe già presenti da importare comunque */
    public array $forced = [];

    /** @var list<string> righe nuove da non importare */
    public array $skipped = [];

    /** @var list<int> righe di un PDF di cui l'utente ha invertito il segno */
    #[Locked]
    public array $flipped = [];

    public $add_contacts = true;

    public $closing_balance;

    #[Locked]
    public ?array $preview = null;

    #[Locked]
    public ?string $planHash = null;

    public ?string $notice = null;

    public ?string $resultMessage = null;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditTreasury();
    }

    public function mount(): void
    {
        $accounts = BankAccount::query()->limit(2)->pluck('id');
        $this->bank_account_id = $accounts->count() === 1 ? $accounts->first() : null;
        $this->columns = array_fill_keys(array_keys(self::COLUMN_FIELDS), '');
    }

    protected function rules(): array
    {
        return [
            'bank_account_id' => ['required', 'integer', 'exists:bank_accounts,id'],
            'file' => ['required', 'file', 'max:10240', 'extensions:csv,txt,xls,xlsx,pdf'],
            'add_contacts' => ['boolean'],
            'closing_balance' => ['nullable', 'decimal:0,2'],
        ];
    }

    protected function messages(): array
    {
        return [
            'file.required' => 'Seleziona l\'estratto conto.',
            'file.extensions' => 'Sono ammessi solo file CSV, XLS, XLSX e PDF.',
            'file.max' => 'Il file può pesare al massimo 10 MB.',
        ] + $this->italianMessages();
    }

    protected function validationAttributes(): array
    {
        return ['bank_account_id' => 'conto', 'closing_balance' => 'saldo'];
    }

    public function updatedFile(): void
    {
        $this->resetPlan();
        $this->validateOnly('file');
    }

    public function analyze(StatementImport $import): void
    {
        $this->validate();
        $this->resultMessage = null;
        $this->showPlan($import->analyze($this->file->getRealPath(), $this->options()));
    }

    public function useColumns(StatementImport $import): void
    {
        $this->resetValidation('columns');

        if (! $this->chosenColumns()?->isComplete()) {
            $this->addError('columns', 'Indica la data e l\'importo, oppure la data con dare e avere in due colonne diverse.');

            return;
        }

        $this->manualColumns = true;
        $this->analyze($import);
    }

    /** Le colonne riconosciute da sole sono sbagliate: si torna alla scelta a mano */
    public function chooseColumnsAgain(StatementImport $import): void
    {
        $this->validate();
        $plan = $import->analyze($this->file->getRealPath(), $this->options());
        $this->showPlan(['needsColumns' => true] + $plan);
    }

    public function updatedAllAmounts(): void
    {
        $this->allAmounts = in_array($this->allAmounts, ['in', 'out'], true) ? $this->allAmounts : '';

        if ($this->preview !== null) {
            $this->analyze(app(StatementImport::class));
        }
    }

    /** Dalle tabelle in PDF il segno si ricava dalla posizione: una riga può essere letta al contrario */
    public function flip(int $index): void
    {
        if (! ($this->preview['isPdf'] ?? false)) {
            return;
        }

        $this->flipped = in_array($index, $this->flipped, true) ? array_values(array_diff($this->flipped, [$index])) : [...$this->flipped, $index];
        [$skipped, $forced] = [$this->skipped, $this->forced];
        $this->analyze(app(StatementImport::class));
        [$this->skipped, $this->forced] = [$skipped, $forced];
    }

    public function apply(StatementImport $import): void
    {
        $this->validate();

        if ($this->planHash === null) {
            return;
        }

        $path = $this->file->getRealPath();

        try {
            $result = $import->apply($path, $this->file->getClientOriginalName(), $this->options(), $this->planHash, auth()->user());
        } catch (BillingException $exception) {
            $this->notice = $exception->getMessage();

            return;
        }

        if ($result === null) {
            $this->showPlan($import->analyze($path, $this->options()));
            $this->notice = 'I dati sono cambiati dopo l\'anteprima: controlla di nuovo prima di confermare.';

            return;
        }

        Log::info('Estratto conto importato', [
            'user_id' => auth()->id(),
            'bank_statement_id' => $result['statement']->id,
            'transactions' => $result['transactions'],
        ]);

        $message = $result['transactions'] === 1 ? '1 movimento importato' : "{$result['transactions']} movimenti importati";
        $this->resetPlan();
        $this->file = null;
        $this->resultMessage = $message.($result['internal'] > 0 ? ", di cui {$result['internal']} giri tra conti propri" : '').'.'
            .($result['contacts'] > 0 ? ' Contatti aggiunti in rubrica: '.$result['contacts'].'.' : '');
    }

    public function cancel(): void
    {
        $this->resetPlan();
        $this->file = null;
        $this->resultMessage = null;
        $this->resetValidation();
    }

    private function options(): StatementImportOptions
    {
        return new StatementImportOptions(
            accountId: (int) $this->bank_account_id,
            columns: $this->manualColumns ? $this->chosenColumns() : null,
            allOutgoing: $this->allAmounts === '' ? null : $this->allAmounts === 'out',
            forced: array_map(intval(...), array_values($this->forced)),
            closingCents: Cents::tryFrom($this->closing_balance),
            skipped: array_map(intval(...), array_values($this->skipped)),
            flipped: $this->flipped,
            addContacts: $this->add_contacts && $this->canAddContacts(),
        );
    }

    private function canAddContacts(): bool
    {
        return (bool) auth()->user()?->can('create', BillingContact::class);
    }

    /** Le righe senza data valida, intestazione compresa, si scartano da sole: non serve sapere dove iniziano i dati */
    private function chosenColumns(): ?StatementColumns
    {
        $column = fn (string $field): ?int => is_numeric($this->columns[$field] ?? '') ? max((int) $this->columns[$field], 0) : null;

        if ($column('date') === null) {
            return null;
        }

        return new StatementColumns(
            headerRow: -1,
            date: $column('date'),
            description: $column('description') === null ? [] : [$column('description')],
            debit: $column('debit'),
            credit: $column('credit'),
            amount: $column('amount'),
            sign: $column('sign'),
            balance: $column('balance'),
        );
    }

    private function showPlan(array $plan): void
    {
        $this->notice = null;
        $this->forced = $this->skipped = [];
        $statement = $plan['statement'];
        $new = array_filter($plan['lines'], fn (array $line) => ! $line['isDuplicate']);
        $duplicates = array_filter($plan['lines'], fn (array $line) => $line['isDuplicate']);
        $isReady = $plan['fatal'] === null && ! $plan['needsColumns'] && ! $plan['needsDirection'];

        $this->planHash = $isReady ? $plan['hash'] : null;
        $this->preview = [
            'fatal' => $plan['fatal'],
            'isPdf' => $plan['isPdf'],
            // Solo i nomi: gli IBAN letti dal PDF non devono passare dal browser
            'newContacts' => $this->canAddContacts() ? array_map(fn (DetectedContact $contact) => PartyName::display($contact->name), $plan['newContacts']) : [],
            'sections' => count($statement?->sections ?? []),
            'unbalanced' => $statement?->unbalancedSections() ?? [],
            'gaps' => $statement?->sectionsAfterGap() ?? [],
            'partialMonths' => $statement?->partialMonths ?? [],
            'needsColumns' => $plan['needsColumns'],
            'needsDirection' => $plan['needsDirection'],
            // Excel conserva i numeri come float: per la scelta delle colonne basta un testo leggibile
            'sample' => $plan['needsColumns'] ? array_map(fn (array $row) => array_map(fn (mixed $cell) => mb_substr((string) $cell, 0, 60), $row), $plan['sample']) : [],
            'opening' => $statement?->openingCents,
            'closing' => $statement?->closingCents,
            'closingOn' => $statement?->closingOn,
            'difference' => $statement?->differenceCents(),
            'from' => $statement?->periodFrom(),
            'to' => $statement?->periodTo(),
            'counts' => ['new' => count($new), 'duplicates' => count($duplicates)],
            'new' => array_slice($new, 0, self::PREVIEW_ROWS, true),
            'duplicates' => array_slice($duplicates, 0, self::PREVIEW_ROWS, true),
        ];
    }

    private function resetPlan(): void
    {
        $this->reset(['preview', 'planHash', 'notice', 'forced', 'skipped', 'flipped', 'add_contacts', 'allAmounts', 'closing_balance', 'manualColumns']);
        $this->columns = array_fill_keys(array_keys(self::COLUMN_FIELDS), '');
        $this->resultMessage = null;
    }

    public function render()
    {
        return view('livewire.bank-statement-import-form', [
            'accounts' => BankAccount::query()->orderBy('name')->pluck('name', 'id'),
            'categories' => $this->preview === null ? collect() : ExpenseCategory::query()->pluck('name', 'id'),
            'columnCount' => max([0, ...array_map(count(...), $this->preview['sample'] ?? [])]),
            'previewRows' => self::PREVIEW_ROWS,
        ]);
    }
}
