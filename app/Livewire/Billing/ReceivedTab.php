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
    protected function tab(): BillingTab
    {
        return BillingTab::Received;
    }

    /** @return Collection<int, Collection<int, Invoice>>  per fornitore in ordine alfabetico, dalla fattura più recente */
    private function suppliers(): Collection
    {
        return Invoice::query()->where('direction', Invoice::RECEIVED)->with(['contact', 'media', 'dues'])
            ->orderByDesc('issued_on')->orderByDesc('id')->get()->toBase()
            ->groupBy('billing_contact_id')
            ->sortBy(fn (Collection $invoices) => mb_strtolower($invoices->first()->contact->name), SORT_NATURAL)
            ->values();
    }

    public function render()
    {
        // I bonifici mostrano i movimenti del conto: senza i permessi della tesoreria la colonna non c'è
        $showsPayments = $this->user()->canViewTreasury();

        return view('livewire.billing.received-tab', [
            'suppliers' => $this->suppliers(),
            'canImport' => BillingTab::Import->isOpenTo($this->user()),
            'payments' => $showsPayments ? app(SupplierPayments::class) : null,
            'transfers' => $showsPayments ? app(TransferTracking::class) : null,
            'contacts' => $showsPayments ? app(ContactFinder::class) : null,
        ]);
    }
}
