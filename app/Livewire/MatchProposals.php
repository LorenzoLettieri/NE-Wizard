<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\InvoiceDue;
use App\Models\User;
use App\Services\Billing\BillingException;
use App\Services\Treasury\TransactionMatching;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Abbinamenti proposti tra movimenti, fatture e bonifici. Nessuna fattura diventa pagata senza questa conferma.
 */
class MatchProposals extends Component
{
    use AuthorizesComponentAccess;

    private const MAX_ROWS = 50;

    /**
     * Proposte da confermare: "f<movimento>" per le fatture, "b<bonifico>" per i bonifici, "s<movimento>" per le spese previste.
     *
     * @var list<string>
     */
    public array $selected = [];

    public ?string $errorMessage = null;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditTreasury();
    }

    public function mount(TransactionMatching $matching): void
    {
        $this->selectStrong($matching);
    }

    #[On('bank-transactions-changed')]
    public function refreshProposals(TransactionMatching $matching): void
    {
        $this->selectStrong($matching);
    }

    public function confirm(TransactionMatching $matching): void
    {
        // Le proposte si ricalcolano: dal browser arrivano solo le scelte, non gli importi
        $invoices = $matching->invoiceProposals();
        $transfers = $matching->transferProposals();
        $expenses = $matching->expenseProposals();
        $done = 0;
        $errors = [];

        foreach ($this->selected as $key) {
            $id = (int) substr((string) $key, 1);

            try {
                if (str_starts_with((string) $key, 'f') && isset($invoices[$id])) {
                    $matching->match(BankTransaction::findOrFail($id), $invoices[$id]->dues, auth()->user());
                    $done++;
                } elseif (str_starts_with((string) $key, 'b') && isset($transfers[$id])) {
                    $matching->linkTransfer(BankTransfer::findOrFail($id), BankTransaction::findOrFail($transfers[$id]));
                    $done++;
                } elseif (str_starts_with((string) $key, 's') && isset($expenses[$id])) {
                    $transaction = BankTransaction::findOrFail($id);
                    $expenses[$id]['recurring'] !== null
                        ? $matching->linkRecurring($expenses[$id]['recurring'], $transaction->booked_on, $transaction)
                        : $matching->linkPlanned($expenses[$id]['planned'], $transaction);
                    $done++;
                }
            } catch (BillingException $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        $this->errorMessage = $errors === [] ? null : implode(' ', array_unique($errors));
        $this->selectStrong($matching);

        if ($done > 0) {
            $this->dispatch('bank-transactions-changed');
            $this->dispatch('notify', message: $done === 1 ? '1 abbinamento confermato.' : "{$done} abbinamenti confermati.", type: 'success');
        }
    }

    private function selectStrong(TransactionMatching $matching): void
    {
        $this->selected = [];

        foreach ($matching->invoiceProposals() as $id => $proposal) {
            if ($proposal->isStrong) {
                $this->selected[] = "f{$id}";
            }
        }

        foreach (array_keys($matching->transferProposals()) as $id) {
            $this->selected[] = "b{$id}";
        }
    }

    public function render(TransactionMatching $matching)
    {
        $invoices = $matching->invoiceProposals();
        $transfers = $matching->transferProposals();
        // Un'uscita già proposta per una fattura non si propone anche come spesa prevista
        $expenses = array_diff_key($matching->expenseProposals(), $invoices);

        // Le più sicure in cima, poi le più recenti
        uasort($invoices, fn ($a, $b) => [$b->isStrong, $b->movementId] <=> [$a->isStrong, $a->movementId]);
        $shown = array_slice($invoices, 0, self::MAX_ROWS, true);
        $shownTransfers = array_slice($transfers, 0, self::MAX_ROWS, true);
        $shownExpenses = array_slice($expenses, 0, self::MAX_ROWS, true);
        $total = count($invoices) + count($transfers) + count($expenses);

        return view('livewire.match-proposals', [
            'invoices' => $shown,
            'transfers' => $shownTransfers,
            'expenses' => $shownExpenses,
            'total' => $total,
            'hidden' => $total - count($shown) - count($shownTransfers) - count($shownExpenses),
            'transactions' => BankTransaction::query()->findMany([...array_keys($shown), ...array_values($shownTransfers), ...array_keys($shownExpenses)])->keyBy('id'),
            'dues' => InvoiceDue::with('invoice')->findMany(array_merge([], ...array_map(fn ($proposal) => array_keys($proposal->dues), array_values($shown))))->keyBy('id'),
            'transferModels' => BankTransfer::query()->findMany(array_keys($shownTransfers))->keyBy('id'),
        ]);
    }
}
