<?php

namespace App\Livewire\Billing;

use App\Models\Invoice;
use App\Services\Billing\SupplierPayments;
use App\Services\Treasury\ContactFinder;
use App\Services\Treasury\TransferTracking;
use App\Support\Billing\BillingTab;
use Illuminate\Support\Collection;

/**
 * Scheda "Ricevute": le fatture dei fornitori, fornitore per fornitore, con il bonifico che le paga.
 */
class ReceivedTab extends Tab
{
    /** Solo le fatture per cui non si trova un bonifico */
    public bool $onlyUnpaid = false;

    protected function tab(): BillingTab
    {
        return BillingTab::Received;
    }

    /**
     * @param  SupplierPayments|null  $unpaidBy  per tenere solo le fatture da pagare
     * @return Collection<int, Collection<int, Invoice>> per fornitore in ordine alfabetico, dalla fattura più recente
     */
    private function suppliers(?SupplierPayments $unpaidBy): Collection
    {
        return Invoice::query()->where('direction', Invoice::RECEIVED)->with(['contact', 'media', 'dues'])
            ->orderByDesc('issued_on')->orderByDesc('id')->get()->toBase()
            ->when($unpaidBy, fn (Collection $invoices) => $invoices->filter(fn (Invoice $invoice) => $unpaidBy->isUnpaid($invoice)))
            ->groupBy('billing_contact_id')
            ->sortBy(fn (Collection $invoices) => mb_strtolower($invoices->first()->contact->name), SORT_NATURAL)
            ->values();
    }

    public function render()
    {
        // I bonifici mostrano i movimenti del conto: senza i permessi della tesoreria la colonna non c'è
        $showsPayments = $this->user()->canViewTreasury();
        $payments = $showsPayments ? app(SupplierPayments::class) : null;

        return view('livewire.billing.received-tab', [
            'suppliers' => $this->suppliers($this->onlyUnpaid ? $payments : null),
            'canImport' => BillingTab::Import->isOpenTo($this->user()),
            'payments' => $payments,
            'transfers' => $showsPayments ? app(TransferTracking::class) : null,
            'contacts' => $showsPayments ? app(ContactFinder::class) : null,
        ]);
    }
}
