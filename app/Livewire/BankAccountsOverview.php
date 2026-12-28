<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\BankStatement;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Services\Treasury\AccountBalances;
use Illuminate\Support\Facades\Log;
use Livewire\Component;

/**
 * Saldo dei conti ed estratti conto importati, con la possibilità di eliminarne uno caricato per errore.
 */
class BankAccountsOverview extends Component
{
    use AuthorizesComponentAccess;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canViewTreasury();
    }

    public function deleteStatement(int $id): void
    {
        $statement = BankStatement::findOrFail($id);
        $this->authorize('delete', $statement);

        Log::info('Estratto conto eliminato', [
            'user_id' => auth()->id(),
            'bank_statement_id' => $statement->id,
            'transactions' => $statement->transactions()->count(),
        ]);
        // Movimenti e pagamenti che ne derivano se ne vanno in cascata; quelli registrati a mano restano
        $statement->delete();

        $this->dispatch('bank-transactions-changed');
        $this->dispatch('notify', message: 'Estratto conto eliminato.', type: 'success');
    }

    public function render(AccountBalances $balances)
    {
        return view('livewire.bank-accounts-overview', [
            'balances' => $balances->all(),
            'statements' => BankStatement::query()
                ->with(['account', 'user'])
                ->withCount('transactions')
                ->addSelect(['payments_count' => InvoicePayment::query()
                    ->selectRaw('count(*)')
                    ->join('bank_transactions', 'bank_transactions.id', '=', 'invoice_payments.bank_transaction_id')
                    ->whereColumn('bank_transactions.bank_statement_id', 'bank_statements.id')])
                ->orderByDesc('period_to')
                ->orderByDesc('id')
                ->get(),
        ]);
    }
}
