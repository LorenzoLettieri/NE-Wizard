<?php

namespace App\Services\Treasury;

use App\Domain\Billing\Cents;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\BillingSetting;
use Carbon\CarbonImmutable;

/**
 * Saldo secondo la banca: ultimo saldo certo di un estratto conto più i movimenti successivi, sommato su tutti i conti.
 */
final class AccountBalances
{
    /** @return array{cents: int, on: CarbonImmutable, from: CarbonImmutable}|null  null se nessun estratto conto contiene un saldo */
    public function fromBank(): ?array
    {
        $known = [];

        foreach (BankAccount::query()->orderBy('id')->get() as $account) {
            $statement = $account->statements()->whereNotNull('closing_balance')->orderByDesc('closing_on')->orderByDesc('id')->first();

            if ($statement !== null) {
                $later = $account->transactions()->where('booked_on', '>', $statement->closing_on->toDateString())->get(['id', 'booked_on', 'amount']);
                $known[] = [
                    'cents' => Cents::from($statement->closing_balance) + $later->sum(fn (BankTransaction $transaction) => $transaction->cents()),
                    'on' => $later->max('booked_on') ?? $statement->closing_on,
                    'from' => $statement->closing_on,
                ];
            }
        }

        // Il saldo complessivo è aggiornato quanto il conto fermo da più tempo
        return $known === [] ? null : [
            'cents' => array_sum(array_column($known, 'cents')),
            'on' => min(array_column($known, 'on')),
            'from' => min(array_column($known, 'from')),
        ];
    }

    /** @return array{cents: int, on: CarbonImmutable, isFromBank: bool}|null  in mancanza di quello della banca vale la giacenza scritta a mano */
    public function current(): ?array
    {
        $bank = $this->fromBank();

        if ($bank !== null) {
            return ['cents' => $bank['cents'], 'on' => $bank['on'], 'isFromBank' => true];
        }

        $settings = BillingSetting::current();

        return $settings->cashBalanceCents() === null || $settings->cash_balance_on === null ? null : [
            'cents' => $settings->cashBalanceCents(),
            'on' => $settings->cash_balance_on,
            'isFromBank' => false,
        ];
    }

    /**
     * Saldo alla fine di mesi già passati, tolti i movimenti successivi da quello di oggi.
     *
     * @param  list<string>  $months  Y-m
     * @return array<string, int>
     */
    public function atMonthEnds(array $months): array
    {
        $bank = $this->fromBank();

        if ($bank === null) {
            return [];
        }

        $transactions = BankTransaction::query()->get(['id', 'booked_on', 'amount'])->toBase();
        $balances = [];

        foreach ($months as $month) {
            // Il mese dell'ultimo movimento non è finito: vale il saldo di adesso
            if ($month < $bank['on']->format('Y-m')) {
                $balances[$month] = $bank['cents'] - $transactions
                    ->filter(fn (BankTransaction $transaction) => $transaction->booked_on->format('Y-m') > $month)
                    ->sum(fn (BankTransaction $transaction) => $transaction->cents());
            }
        }

        return $balances;
    }
}
