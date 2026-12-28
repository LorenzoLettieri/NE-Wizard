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
     * Proposte da confermare, come "f<movimento>" per le fatture e "b<bonifico>" per i bonifici.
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

        // Le più sicure in cima, poi le più recenti
        uasort($invoices, fn ($a, $b) => [$b->isStrong, $b->movementId] <=> [$a->isStrong, $a->movementId]);
        $shown = array_slice($invoices, 0, self::MAX_ROWS, true);
        $shownTransfers = array_slice($transfers, 0, self::MAX_ROWS, true);

        return view('livewire.match-proposals', [
            'invoices' => $shown,
            'transfers' => $shownTransfers,
            'total' => count($invoices) + count($transfers),
            'hidden' => count($invoices) + count($transfers) - count($shown) - count($shownTransfers),
            'transactions' => BankTransaction::query()->findMany([...array_keys($shown), ...array_values($shownTransfers)])->keyBy('id'),
            'dues' => InvoiceDue::with('invoice')->findMany(array_merge([], ...array_map(fn ($proposal) => array_keys($proposal->dues), array_values($shown))))->keyBy('id'),
            'transferModels' => BankTransfer::query()->findMany(array_keys($shownTransfers))->keyBy('id'),
        ]);
    }
}
