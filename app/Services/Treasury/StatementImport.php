<?php

namespace App\Services\Treasury;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\ParsedStatement;
use App\Domain\Treasury\StatementColumns;
use App\Domain\Treasury\StatementParser;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\BankTransaction;
use App\Models\User;
use App\Services\Billing\BillingException;
use App\Support\Billing\BillingClock;
use Illuminate\Support\Facades\DB;

/**
 * Importa un estratto conto: analyze() prepara il piano senza scrivere, apply() lo ricalcola con il conto
 * bloccato e scrive solo se è identico a quello mostrato all'utente.
 */
final class StatementImport
{
    private const SAMPLE_ROWS = 12;

    public function __construct(
        private readonly StatementFileReader $reader,
        private readonly ExpenseCategorizer $categorizer,
        private readonly InternalTransfers $internalTransfers,
    ) {}

    /**
     * @return array{fatal: ?string, needsColumns: bool, needsDirection: bool, sample: list<list<mixed>>, statement: ?ParsedStatement, lines: list<array{bookedOn: string, description: string, cents: int, isDuplicate: bool, categoryId: ?int}>, hash: string}
     */
    public function analyze(string $path, StatementImportOptions $options): array
    {
        $plan = ['fatal' => null, 'needsColumns' => false, 'needsDirection' => false, 'sample' => [], 'statement' => null, 'lines' => [], 'hash' => ''];

        try {
            $rows = $this->reader->rows($path);
        } catch (BillingException $exception) {
            return ['fatal' => $exception->getMessage()] + $plan;
        }

        $plan['sample'] = array_slice(array_values(array_filter($rows, fn (array $row) => array_filter($row, fn ($cell) => filled($cell)) !== [])), 0, self::SAMPLE_ROWS);

        if ($plan['sample'] === []) {
            return ['fatal' => 'Il file è vuoto.'] + $plan;
        }

        $columns = $options->columns ?? StatementColumns::detect($rows);

        if ($columns === null || ! $columns->isComplete()) {
            return ['needsColumns' => true] + $plan;
        }

        $statement = StatementParser::parse($rows, $columns);

        if ($statement->lines === []) {
            return $options->columns === null
                ? ['needsColumns' => true] + $plan
                : ['fatal' => 'Con queste colonne non si trova nessun movimento: controlla data e importo.', 'needsColumns' => true] + $plan;
        }

        if ($statement->signsUnknown && $options->allOutgoing !== null) {
            $statement = $statement->asOutgoing($options->allOutgoing);
        }

        if ($statement->periodTo() > BillingClock::today()->toDateString()) {
            return ['fatal' => 'Il file contiene movimenti con una data futura: controlla di aver scelto la colonna giusta per la data.', 'needsColumns' => $options->columns !== null] + $plan;
        }

        $existing = $this->existingCounts($options->accountId, $statement);
        $seen = [];

        foreach ($statement->lines as $line) {
            $key = $line->bookedOn.'|'.$line->cents;
            $seen[$key] = ($seen[$key] ?? 0) + 1;

            $plan['lines'][] = [
                'bookedOn' => $line->bookedOn,
                'description' => $line->description,
                'cents' => $line->cents,
                // La banca riscrive le descrizioni dopo qualche giorno: contano data, importo e quante volte si ripetono
                'isDuplicate' => $seen[$key] <= ($existing[$key] ?? 0),
                'categoryId' => $line->cents < 0 ? $this->categorizer->categoryIdFor($line->description) : null,
            ];
        }

        $plan['statement'] = $statement;
        $plan['needsDirection'] = $statement->signsUnknown;
        $plan['hash'] = hash('sha256', (string) json_encode([
            $options->accountId, $plan['lines'], $statement->openingCents, $statement->closingCents, $statement->closingOn,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return $plan;
    }

    /**
     * @return array{statement: BankStatement, transactions: int, internal: int}|null  null se i dati sono cambiati dopo l'anteprima
     */
    public function apply(string $path, string $fileName, StatementImportOptions $options, string $expectedHash, ?User $user = null): ?array
    {
        return DB::transaction(function () use ($path, $fileName, $options, $expectedHash, $user): ?array {
            // Due persone che importano lo stesso file insieme non devono raddoppiare i movimenti
            $account = BankAccount::query()->lockForUpdate()->findOrFail($options->accountId);
            $plan = $this->analyze($path, $options);

            if ($plan['fatal'] !== null || $plan['statement'] === null || $plan['needsDirection'] || ! hash_equals($plan['hash'], $expectedHash)) {
                return null;
            }

            $lines = array_filter($plan['lines'], fn (array $line, int $index) => ! $line['isDuplicate'] || in_array($index, $options->forced, true), ARRAY_FILTER_USE_BOTH);

            if ($lines === []) {
                throw new BillingException('Tutti i movimenti di questo file sono già presenti.');
            }

            $parsed = $plan['statement'];
            $closing = $parsed->closingCents ?? $options->closingCents;

            $statement = $account->statements()->create([
                'file_name' => mb_substr($fileName, 0, 255),
                'period_from' => $parsed->periodFrom(),
                'period_to' => $parsed->periodTo(),
                'opening_balance' => $parsed->openingCents === null ? null : Cents::toDecimal($parsed->openingCents),
                'closing_balance' => $closing === null ? null : Cents::toDecimal($closing),
                'closing_on' => $closing === null ? null : ($parsed->closingOn ?? $parsed->periodTo()),
                'user_id' => $user?->id,
            ]);

            $now = now();

            foreach (array_chunk($lines, 200) as $chunk) {
                BankTransaction::insert(array_map(fn (array $line) => [
                    'bank_account_id' => $account->id,
                    'bank_statement_id' => $statement->id,
                    'booked_on' => $line['bookedOn'],
                    'description' => $line['description'],
                    'amount' => Cents::toDecimal($line['cents']),
                    'expense_category_id' => $line['categoryId'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $chunk));
            }

            return [
                'statement' => $statement,
                'transactions' => count($lines),
                'internal' => $this->internalTransfers->mark($statement),
            ];
        });
    }

    /** @return array<string, int>  "data|centesimi" => quante volte c'è già nel conto */
    private function existingCounts(int $accountId, ParsedStatement $statement): array
    {
        return BankTransaction::query()
            ->where('bank_account_id', $accountId)
            ->whereBetween('booked_on', [$statement->periodFrom(), $statement->periodTo()])
            ->get(['id', 'booked_on', 'amount'])
            ->countBy(fn (BankTransaction $transaction) => $transaction->booked_on->toDateString().'|'.$transaction->cents())
            ->all();
    }
}
