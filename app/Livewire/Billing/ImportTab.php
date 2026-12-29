<?php

namespace App\Livewire\Billing;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\ParsedStatement;
use App\Domain\Treasury\StatementSection;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoiceImport;
use App\Services\Treasury\StatementImport;
use App\Services\Treasury\StatementImportOptions;
use App\Services\Treasury\TransactionMatching;
use App\Support\Billing\BillingTab;
use App\Support\Billing\Wording;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * Scheda "Importa": estratti conto della banca, da controllare riga per riga, e fatture dell'Agenzia delle Entrate.
 *
 * I movimenti letti non restano nello stato della pagina: il file si rilegge a ogni richiesta e alla conferma si salva
 * solo se il contenuto è lo stesso che si vedeva.
 */
class ImportTab extends Tab
{
    use WithFileUploads;

    private const PAGE = 200;

    /** @var list<TemporaryUploadedFile> */
    public $invoiceFiles = [];

    public $statementFile = null;

    #[Locked]
    public ?int $accountId = null;

    /** Impronta di ciò che si sta controllando, null se non c'è un file aperto */
    #[Locked]
    public ?string $reviewHash = null;

    /** @var list<int> righe da non importare */
    #[Locked]
    public array $skipped = [];

    /** @var list<int> righe di cui scambiare dare e avere */
    #[Locked]
    public array $flipped = [];

    /** @var array<int, string>  riga => collegamento */
    #[Locked]
    public array $links = [];

    #[Locked]
    public int $visible = self::PAGE;

    public bool $addContacts = true;

    public bool $updateBalance = false;

    public string $typedBalance = '';

    #[Locked]
    public ?int $deletingId = null;

    protected function tab(): BillingTab
    {
        return BillingTab::Import;
    }

    public function mount(): void
    {
        if ($this->user()->canEditTreasury()) {
            $this->accountId = BankAccount::query()->orderBy('id')->value('id');
        }
    }

    // Fatture

    public function importInvoices(InvoiceImport $import): void
    {
        abort_unless($this->user()->canImportInvoices(), 403);
        $files = array_filter($this->invoiceFiles, fn (mixed $file) => $file instanceof TemporaryUploadedFile);
        $this->invoiceFiles = [];

        foreach ($files as $file) {
            if (! in_array(strtolower($file->getClientOriginalExtension()), ['xml', 'zip', 'p7m'], true)) {
                $this->complain('Servono lo ZIP o gli XML scaricati da «Fatture e Corrispettivi».');

                return;
            }
        }

        if ($files === []) {
            return;
        }

        try {
            $result = $import->import(array_map(fn (TemporaryUploadedFile $file) => ['path' => $file->getRealPath(), 'name' => $file->getClientOriginalName()], array_values($files)), $this->user());
        } catch (BillingException $exception) {
            $this->complain($exception->getMessage());

            return;
        }

        Log::info('Fatture elettroniche importate', ['user_id' => $this->user()->id, 'received' => $result->received, 'issued' => $result->issued]);

        if ($result->received > 0 || $result->issued > 0) {
            $this->goTo($result->received > 0 ? BillingTab::Received : BillingTab::Issued, $result->message(), ! $result->isComplete());

            return;
        }

        $result->isComplete() ? $this->say($result->message()) : $this->complain($result->message());
    }

    // Estratto conto

    public function chooseAccount(int $id): void
    {
        $this->authorizeBank();
        $this->accountId = BankAccount::findOrFail($id)->id;
    }

    /** Il file è caricato: si legge e si mostra da controllare */
    public function review(StatementImport $import, TransactionMatching $matching): void
    {
        $this->authorizeBank();
        $this->notice = null;

        if (! $this->statementFile instanceof TemporaryUploadedFile
            || ! in_array(strtolower($this->statementFile->getClientOriginalExtension()), ['csv', 'txt', 'xls', 'xlsx', 'pdf'], true)) {
            $this->cancelReview();
            $this->complain('Serve l\'estratto conto in CSV, Excel o PDF.');

            return;
        }

        $this->accountId ??= BankAccount::create(['name' => 'Conto corrente'])->id;

        try {
            $plan = $import->analyze($this->statementFile->getRealPath(), $this->accountId);
        } catch (BillingException $exception) {
            $this->cancelReview();
            $this->complain($exception->getMessage());

            return;
        }

        $statement = $plan['statement'];
        $balanceOn = BillingSetting::current()->cash_balance_on?->toDateString();
        $this->reset(['skipped', 'flipped', 'visible', 'addContacts', 'typedBalance']);
        $this->reviewHash = $plan['hash'];
        $this->links = $matching->suggestLinks($plan['lines']);
        // Un estratto conto vecchio non deve sostituire una giacenza più recente
        $this->updateBalance = $statement->closingCents !== null && ($statement->closingOn ?? $statement->periodTo()) >= ($balanceOn ?? '');
    }

    /** Il browser non è riuscito a leggere o a caricare il file */
    public function fail(string $message): void
    {
        $this->complain(mb_substr($message, 0, 300));
    }

    public function setIncluded(int $line, bool $isIncluded): void
    {
        $this->skipped = self::toggle($this->skipped, $line, ! $isIncluded);
    }

    /** Con il segno cambia anche a che cosa si può collegare la riga */
    public function flip(int $line, bool $isFlipped): void
    {
        $this->flipped = self::toggle($this->flipped, $line, $isFlipped);
        unset($this->links[$line]);
    }

    public function setLink(int $line, string $link): void
    {
        $this->links[$line] = $link;
    }

    public function showMore(): void
    {
        $this->visible += self::PAGE;
    }

    public function cancelReview(): void
    {
        $this->reset(['statementFile', 'reviewHash', 'skipped', 'flipped', 'links', 'visible', 'addContacts', 'updateBalance', 'typedBalance']);
    }

    public function saveReview(StatementImport $import): void
    {
        $this->authorizeBank();

        if ($this->reviewHash === null || $this->accountId === null) {
            return;
        }

        $path = $this->statementFile->getRealPath();
        $closing = $import->analyze($path, $this->accountId)['statement']->closingCents;
        $typed = trim($this->typedBalance) === '' ? null : Cents::typed($this->typedBalance);

        if ($closing === null && $typed === null && trim($this->typedBalance) !== '') {
            $this->complain('Il saldo scritto non è un numero valido.');

            return;
        }

        try {
            $result = $import->apply($path, $this->statementFile->getClientOriginalName(), new StatementImportOptions(
                accountId: $this->accountId,
                skipped: $this->skipped,
                flipped: $this->flipped,
                links: $this->links,
                balanceCents: $closing === null ? $typed : ($this->updateBalance ? $closing : null),
                addContacts: $this->addContacts && $this->canAddContacts(),
            ), $this->reviewHash, $this->user());
        } catch (BillingException $exception) {
            $this->complain($exception->getMessage().' Non ho importato nulla.');

            return;
        }

        if ($result === null) {
            $this->review($import, app(TransactionMatching::class));
            $this->complain('Nel frattempo qualcuno ha importato altri movimenti: controlla di nuovo prima di confermare.');

            return;
        }

        Log::info('Estratto conto importato', ['user_id' => $this->user()->id, 'transactions' => $result['transactions']]);
        $message = ($result['contacts'] > 0 ? "Contatti aggiunti in rubrica: {$result['contacts']}. " : '')
            ."Movimenti importati: {$result['transactions']}. Collegati a fatture o voci: {$result['linked']}."
            .($result['balanceOn'] !== null ? ' Giacenza aggiornata al '.self::date($result['balanceOn']).'.' : '');
        $this->cancelReview();
        $result['transactions'] > 0 ? $this->goTo(BillingTab::Transactions, $message) : $this->say($message);
    }

    // Estratti conto importati

    public function askDelete(int $id): void
    {
        $this->authorize('delete', BankStatement::findOrFail($id));
        $this->deletingId = $id;
    }

    public function cancelDelete(): void
    {
        $this->deletingId = null;
    }

    public function deleteStatement(StatementImport $import): void
    {
        if ($this->deletingId !== null) {
            $statement = BankStatement::findOrFail($this->deletingId);
            $this->authorize('delete', $statement);
            Log::info('Estratto conto eliminato', ['user_id' => $this->user()->id, 'bank_statement_id' => $statement->id]);
            $import->delete($statement);
            $this->reset(['deletingId', 'notice']);
        }
    }

    private function authorizeBank(): void
    {
        abort_unless($this->user()->canEditTreasury(), 403);
    }

    private function canAddContacts(): bool
    {
        return $this->user()->can('create', BillingContact::class);
    }

    /**
     * @param  list<int>  $lines
     * @return list<int>
     */
    private static function toggle(array $lines, int $line, bool $isIn): array
    {
        $others = array_values(array_diff($lines, [$line]));

        return $isIn ? [...$others, $line] : $others;
    }

    private static function date(string $day): string
    {
        return Wording::date(CarbonImmutable::parse($day));
    }

    /** I saldi della banca dicono se i movimenti ci sono tutti @return array{string, string}  testo e stile */
    private static function balanceCheck(ParsedStatement $statement): array
    {
        $dates = fn (array $days): string => implode(', ', array_map(self::date(...), $days));

        if ($statement->sections !== []) {
            $wrong = $statement->unbalancedSections();
            $gaps = $statement->sectionsAfterGap();
            $count = count($statement->sections);
            /** @var StatementSection $first */
            $first = $statement->sections[0];
            $last = $statement->sections[$count - 1];
            $text = $wrong !== []
                ? "I conti non tornano negli estratti conto al {$dates($wrong)}: controlla quei movimenti."
                : 'I conti tornano in '.($count === 1 ? 'un estratto conto' : "tutti i {$count} estratti conto").': da '.Cents::format($first->openingCents).' a '.Cents::format($last->closingCents).' al '.self::date($last->closingOn).'.';

            return [$text.($gaps !== [] ? "\nManca qualche estratto conto prima di quello al {$dates($gaps)}." : ''), $wrong === [] && $gaps === [] ? 'positive' : 'negative'];
        }

        if ($statement->openingCents === null || $statement->closingCents === null) {
            $missing = match (true) {
                $statement->openingCents === null && $statement->closingCents === null => 'i saldi iniziale e finale',
                $statement->openingCents === null => 'il saldo iniziale',
                default => 'il saldo finale',
            };

            return ["Nel file non ho trovato {$missing}: non posso verificare che i movimenti ci siano tutti. Confrontali con il file della banca.", 'warning'];
        }

        [$opening, $closing, $difference] = [Cents::format($statement->openingCents), Cents::format($statement->closingCents), $statement->differenceCents()];

        return $difference === 0
            ? ["I conti tornano: da {$opening} a {$closing}.", 'positive']
            : ["I conti non tornano: {$opening} più i movimenti non dà {$closing}. Differenza ".Cents::format($difference).'. Controlla segni e righe mancanti.', 'negative'];
    }

    /** @return array<string, mixed>|null */
    private function reviewData(): ?array
    {
        if ($this->reviewHash === null || ! $this->statementFile instanceof TemporaryUploadedFile) {
            return null;
        }

        $plan = app(StatementImport::class)->analyze($this->statementFile->getRealPath(), $this->accountId);
        $matching = app(TransactionMatching::class);
        $statement = $plan['statement'];
        $lines = array_slice($plan['lines'], 0, $this->visible, true);

        return [
            'fileName' => $this->statementFile->getClientOriginalName(),
            'lines' => $lines,
            'count' => count($plan['lines']),
            'check' => self::balanceCheck($statement->withChoices($this->skipped, $this->flipped)),
            'signsUnknown' => $statement->signsUnknown,
            'partialMonths' => array_map(Wording::month(...), $statement->partialMonths),
            'newContacts' => $this->canAddContacts() ? count($plan['newContacts']) : 0,
            'closingCents' => $statement->closingCents,
            'closingOn' => self::date($statement->closingOn ?? $statement->periodTo()),
            'linkTexts' => $matching->linkTexts(array_intersect_key($this->links, $lines)),
            'choices' => ['in' => $matching->invoiceChoices(), 'out' => $matching->recurringChoices()],
        ];
    }

    public function render()
    {
        $canEditBank = $this->user()->canEditTreasury();

        return view('livewire.billing.import-tab', [
            'canImportInvoices' => $this->user()->canImportInvoices(),
            'canEditBank' => $canEditBank,
            'accounts' => $canEditBank ? BankAccount::query()->orderBy('id')->pluck('name', 'id') : collect(),
            'reviewed' => $canEditBank ? $this->reviewData() : null,
            // Un file con i movimenti già tutti presenti si conserva solo per il suo saldo: qui non serve
            'statements' => $canEditBank
                ? BankStatement::query()->has('transactions')->withCount('transactions')->withMin('transactions', 'booked_on')->withMax('transactions', 'booked_on')->orderBy('id')->get()
                : collect(),
        ]);
    }
}
