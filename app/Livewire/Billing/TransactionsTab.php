<?php

namespace App\Livewire\Billing;

use App\Models\BankTransaction;
use App\Services\Billing\BillingException;
use App\Services\Treasury\AccountBalances;
use App\Services\Treasury\TransactionMatching;
use App\Support\Billing\BillingTab;
use Livewire\Attributes\Locked;

/**
 * Scheda "Movimenti banca": tutti i movimenti importati e a che cosa sono collegati.
 */
class TransactionsTab extends Tab
{
    private const PAGE = 200;

    public string $search = '';

    public bool $onlyUnlinked = false;

    #[Locked]
    public int $visible = self::PAGE;

    protected function tab(): BillingTab
    {
        return BillingTab::Transactions;
    }

    public function updatedSearch(): void
    {
        $this->visible = self::PAGE;
    }

    public function updatedOnlyUnlinked(): void
    {
        $this->visible = self::PAGE;
    }

    public function showMore(): void
    {
        $this->visible += self::PAGE;
    }

    public function setLink(int $id, string $link, TransactionMatching $matching): void
    {
        $transaction = BankTransaction::findOrFail($id);
        $this->authorize('update', $transaction);
        $this->notice = null;

        try {
            $matching->connect($transaction, $link, $this->user());
        } catch (BillingException $exception) {
            $this->complain($exception->getMessage());
        }
    }

    public function render(TransactionMatching $matching, AccountBalances $balances)
    {
        $search = trim($this->search);
        $found = BankTransaction::query()
            ->when($search !== '', fn ($query) => $query->whereRaw("description like ? escape '!'", ['%'.preg_replace('/[!%_]/', '!$0', $search).'%']))
            ->when($this->onlyUnlinked, fn ($query) => $query->unlinked())
            ->orderByDesc('booked_on')->orderBy('id');
        $transactions = (clone $found)->with(BankTransaction::LINKS)->limit($this->visible)->get();
        $canEdit = $this->user()->canEditTreasury();
        $incoming = BankTransaction::query()->incoming()->sum('amount');
        $outgoing = BankTransaction::query()->outgoing()->sum('amount');

        return view('livewire.billing.transactions-tab', [
            'from' => BankTransaction::query()->orderBy('booked_on')->first()?->booked_on,
            'to' => BankTransaction::query()->orderByDesc('booked_on')->first()?->booked_on,
            'incomingCents' => (int) round($incoming * 100),
            'outgoingCents' => (int) round(-$outgoing * 100),
            'balance' => $balances->fromBank(),
            'count' => $found->count(),
            'transactions' => $transactions,
            'citedLinks' => $canEdit ? $matching->citedLinks($transactions) : [],
            'choices' => ['in' => $matching->invoiceChoices(), 'out' => $matching->recurringChoices()],
            'canEdit' => $canEdit,
        ]);
    }
}
