<?php

namespace App\Services\Treasury;

use App\Domain\Billing\Cents;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Saldo dei conti: ultimo saldo certo di un estratto conto più i movimenti successivi.
 * Se nessun estratto ne contiene uno, vale quello scritto a mano.
 */
final class AccountBalances
{
    /** @return Collection<int, array{account: BankAccount, cents: ?int, on: ?CarbonImmutable, isManual: bool}> */
    public function all(): Collection
    {
        return BankAccount::query()->orderBy('name')->get()->toBase()->map(function (BankAccount $account): array {
            $statement = $account->statements()
                ->whereNotNull('closing_balance')
                ->orderByDesc('closing_on')
                ->orderByDesc('id')
                ->first();

            [$cents, $on] = match (true) {
                $statement !== null => [Cents::from($statement->closing_balance), $statement->closing_on],
                $account->manual_balance !== null && $account->manual_balance_on !== null => [Cents::from($account->manual_balance), $account->manual_balance_on],
                default => [null, null],
            };

            if ($cents !== null) {
                $later = $account->transactions()->where('booked_on', '>', $on->toDateString())->get(['id', 'booked_on', 'amount']);
                $cents += $later->sum(fn (BankTransaction $transaction) => $transaction->cents());
                $on = $later->max('booked_on') ?? $on;
            }

            return ['account' => $account, 'cents' => $cents, 'on' => $on, 'isManual' => $statement === null && $cents !== null];
        });
    }

    /**
     * Somma dei conti con un saldo noto. Null se non ce n'è nessuno: la previsione non mostra un totale inventato.
     *
     * @return array{cents: ?int, on: ?CarbonImmutable, unknown: int}
     */
    public function total(): array
    {
        $balances = $this->all();
        $known = $balances->whereNotNull('cents');

        return [
            'cents' => $known->isEmpty() ? null : $known->sum('cents'),
            // Il saldo complessivo è aggiornato quanto il conto fermo da più tempo
            'on' => $known->min('on'),
            'unknown' => $balances->count() - $known->count(),
        ];
    }
}
