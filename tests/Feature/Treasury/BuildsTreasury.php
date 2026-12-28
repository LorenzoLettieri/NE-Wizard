<?php

namespace Tests\Feature\Treasury;

use App\Domain\Billing\Cents;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\BankTransaction;
use App\Models\BankTransfer;

/**
 * Conti e movimenti inventati per i test.
 */
trait BuildsTreasury
{
    /** IBAN di esempio, formalmente validi */
    protected const IBAN = 'IT60X0542811101000000123456';

    protected const OTHER_IBAN = 'IT28W8000000292100645211151';

    protected function account(string $name = 'Conto Prova', array $attributes = []): BankAccount
    {
        return BankAccount::firstOrCreate(['name' => $name], $attributes)->refresh();
    }

    protected function statement(?BankAccount $account = null, array $attributes = []): BankStatement
    {
        return ($account ?? $this->account())->statements()->create($attributes + [
            'file_name' => 'conto.csv',
            'period_from' => '2026-12-01',
            'period_to' => '2026-12-31',
        ]);
    }

    protected function transaction(int $cents, string $bookedOn = '2026-12-10', string $description = 'Movimento', ?BankStatement $statement = null, array $attributes = []): BankTransaction
    {
        $statement ??= BankStatement::first() ?? $this->statement();

        return $statement->transactions()->create($attributes + [
            'bank_account_id' => $statement->bank_account_id,
            'booked_on' => $bookedOn,
            'description' => $description,
            'amount' => Cents::toDecimal($cents),
        ])->refresh();
    }

    protected function transfer(int $cents, string $orderedOn = '2026-12-10', array $attributes = []): BankTransfer
    {
        return BankTransfer::create($attributes + [
            'beneficiary_name' => 'Mario Rossi',
            'amount' => Cents::toDecimal($cents),
            'ordered_on' => $orderedOn,
        ])->refresh();
    }

    /** @param  list<array{string, string, string}>  $rows  data, descrizione, importo */
    protected function csv(array $rows, ?string $opening = null, ?string $closing = null): string
    {
        $lines = ['Data;Descrizione;Importo'];

        if ($opening !== null) {
            $lines[] = ";Saldo iniziale;{$opening}";
        }

        foreach ($rows as $row) {
            $lines[] = implode(';', $row);
        }

        if ($closing !== null) {
            $lines[] = ";Saldo finale;{$closing}";
        }

        return implode("\n", $lines);
    }
}
