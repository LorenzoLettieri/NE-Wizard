<?php

namespace App\Services\Treasury;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\DetectedContact;
use App\Domain\Treasury\ParsedStatement;
use App\Domain\Treasury\PartyName;
use App\Domain\Treasury\Pdf\CredemStatementReader;
use App\Domain\Treasury\Pdf\GenericStatementReader;
use App\Domain\Treasury\StatementColumns;
use App\Domain\Treasury\StatementParser;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\BankTransaction;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\User;
use App\Services\Billing\BillingException;
use App\Support\Billing\BillingClock;
use Illuminate\Support\Facades\DB;

/**
 * Importa un estratto conto: analyze() legge il file senza scrivere, apply() lo rilegge con il conto
 * bloccato e scrive solo se il contenuto è identico a quello mostrato all'utente.
 *
 * @phpstan-type Line array{bookedOn: string, description: string, cents: int, isDuplicate: bool}
 */
final class StatementImport
{
    public function __construct(
        private readonly StatementFileReader $reader,
        private readonly ExpenseCategorizer $categorizer,
        private readonly InternalTransfers $internalTransfers,
        private readonly ContactFinder $contacts,
        private readonly TransactionMatching $matching,
    ) {}

    /** @return array{statement: ParsedStatement, lines: list<Line>, newContacts: list<DetectedContact>, hash: string} */
    public function analyze(string $path, int $accountId): array
    {
        $statement = $this->read($path);

        if ($statement->lines === []) {
            throw new BillingException('Non ho riconosciuto le colonne di questo file. Servono almeno la data e l\'importo, oppure dare e avere.');
        }

        if ($statement->periodTo() > BillingClock::today()->toDateString()) {
            throw new BillingException('Il file contiene movimenti con una data futura: controlla che sia quello giusto.');
        }

        // Senza segno una riga può essere già stata importata come entrata o come uscita
        $key = fn (string $bookedOn, int $cents) => $bookedOn.'|'.($statement->signsUnknown ? abs($cents) : $cents);
        $existing = BankTransaction::query()
            ->where('bank_account_id', $accountId)
            ->whereBetween('booked_on', [$statement->periodFrom(), $statement->periodTo()])
            ->get(['id', 'booked_on', 'amount'])
            ->countBy(fn (BankTransaction $transaction) => $key($transaction->booked_on->toDateString(), $transaction->cents()));
        $seen = [];
        $lines = [];

        foreach ($statement->lines as $line) {
            $id = $key($line->bookedOn, $line->cents);
            $seen[$id] = ($seen[$id] ?? 0) + 1;

            $lines[] = [
                'bookedOn' => $line->bookedOn,
                'description' => $line->description,
                'cents' => $line->cents,
                // La banca riscrive le descrizioni dopo qualche giorno: contano data, importo e quante volte si ripetono
                'isDuplicate' => $seen[$id] <= $existing->get($id, 0),
            ];
        }

        return [
            'statement' => $statement,
            'lines' => $lines,
            'newContacts' => $this->contacts->compare($statement->contacts)['new'],
            'hash' => hash('sha256', (string) json_encode([$accountId, $lines, $statement->closingCents, $statement->closingOn], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)),
        ];
    }

    /** @return array{transactions: int, linked: int, contacts: int, balanceOn: ?string}|null null se i dati sono cambiati dopo il controllo */
    public function apply(string $path, string $fileName, StatementImportOptions $options, string $expectedHash, ?User $user = null): ?array
    {
        return DB::transaction(function () use ($path, $fileName, $options, $expectedHash, $user): ?array {
            // Due persone che importano lo stesso file insieme non devono raddoppiare i movimenti
            $account = BankAccount::query()->lockForUpdate()->findOrFail($options->accountId);
            $plan = $this->analyze($path, $account->id);

            if (! hash_equals($plan['hash'], $expectedHash)) {
                return null;
            }

            $parsed = $plan['statement'];
            $closingOn = $parsed->closingOn ?? $parsed->periodTo();
            $lines = array_filter($plan['lines'], fn (array $line, int $index) => ! $line['isDuplicate'] && ! in_array($index, $options->skipped, true), ARRAY_FILTER_USE_BOTH);
            $links = array_intersect_key(array_filter($options->links), $lines);

            // Il saldo della banca serve anche quando i movimenti c'erano già tutti
            if ($lines !== [] || $parsed->closingCents !== null) {
                $statement = $account->statements()->create([
                    'file_name' => mb_substr($fileName, 0, 255),
                    'period_from' => $parsed->periodFrom(),
                    'period_to' => $parsed->periodTo(),
                    'opening_balance' => $parsed->openingCents === null ? null : Cents::toDecimal($parsed->openingCents),
                    'closing_balance' => $parsed->closingCents === null ? null : Cents::toDecimal($parsed->closingCents),
                    'closing_on' => $parsed->closingCents === null ? null : $closingOn,
                    'user_id' => $user?->id,
                ]);

                $this->insert($account, $statement->id, $lines, $options->flipped);
                $transactions = $statement->transactions()->orderBy('id')->get()->all();
                $byLine = array_combine(array_keys($lines), $transactions);

                foreach ($links as $index => $link) {
                    $this->matching->connect($byLine[$index], $link, $user);
                }

                $this->internalTransfers->mark($statement);
                $this->matching->relinkTransfers();
            }

            if ($options->balanceCents !== null) {
                BillingSetting::current()->update(['cash_balance' => Cents::toDecimal($options->balanceCents), 'cash_balance_on' => $closingOn]);
            }

            return [
                'transactions' => count($lines),
                'linked' => count($links),
                'contacts' => $this->updateContacts($parsed->contacts, $options->addContacts),
                'balanceOn' => $options->balanceCents === null ? null : $closingOn,
            ];
        });
    }

    /** Toglie i movimenti di un estratto conto: le fatture e le voci collegate tornano da incassare o da pagare */
    public function delete(BankStatement $statement): void
    {
        DB::transaction(function () use ($statement): void {
            $statement->transactions()
                ->where(fn ($query) => $query->whereNotNull('recurring_expense_id')->orWhereHas('payments'))
                ->get()->each(fn (BankTransaction $transaction) => $this->matching->disconnect($transaction));
            $statement->delete();
            $this->matching->relinkTransfers();
        });
    }

    private function read(string $path): ParsedStatement
    {
        $document = $this->reader->pdf($path);

        if ($document !== null) {
            // Il formato Credem si riconosce da sé; per le altre banche si prova la tabella generica
            return CredemStatementReader::read($document) ?? GenericStatementReader::read($document, BillingClock::today()->toDateString());
        }

        $rows = $this->reader->rows($path);
        $columns = StatementColumns::detect($rows);

        return $columns?->isComplete() ? StatementParser::parse($rows, $columns) : new ParsedStatement([]);
    }

    /**
     * @param  array<int, Line>  $lines
     * @param  list<int>  $flipped
     */
    private function insert(BankAccount $account, int $statementId, array $lines, array $flipped): void
    {
        $now = now();
        $rows = [];

        foreach ($lines as $index => $line) {
            $cents = in_array($index, $flipped, true) ? -$line['cents'] : $line['cents'];
            $rows[] = [
                'bank_account_id' => $account->id,
                'bank_statement_id' => $statementId,
                'booked_on' => $line['bookedOn'],
                'description' => $line['description'],
                'amount' => Cents::toDecimal($cents),
                'expense_category_id' => $cents < 0 ? $this->categorizer->categoryIdFor($line['description']) : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            BankTransaction::insert($chunk);
        }
    }

    /**
     * Chi è già in rubrica senza IBAN riceve quello letto dalla banca.
     *
     * @param  list<DetectedContact>  $detected
     * @return int contatti aggiunti
     */
    private function updateContacts(array $detected, bool $addNew): int
    {
        $compared = $this->contacts->compare($detected);
        $iban = fn (DetectedContact $contact) => $this->contacts->isOwnIban($contact->iban) ? null : $contact->iban;

        foreach ($compared['known'] as [$contact, $found]) {
            if (blank($contact->iban) && $iban($found) !== null) {
                $contact->update(['iban' => $iban($found)]);
            }
        }

        foreach ($addNew ? $compared['new'] : [] as $contact) {
            BillingContact::create([
                'name' => mb_substr(PartyName::display($contact->name), 0, 255),
                'role' => $contact->role,
                'iban' => $iban($contact),
                // Via, CAP e città arrivano su una riga sola: dividerli a caso darebbe un indirizzo sbagliato
                'notes' => $contact->address === null ? null : 'Indirizzo dalla banca: '.PartyName::display($contact->address),
            ]);
        }

        return $addNew ? count($compared['new']) : 0;
    }
}
