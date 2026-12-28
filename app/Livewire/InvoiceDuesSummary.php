<?php

namespace App\Livewire;

use App\Domain\Billing\DueCalendar;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\User;
use App\Support\Billing\BillingClock;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class InvoiceDuesSummary extends Component
{
    use AuthorizesComponentAccess;

    #[Locked]
    public string $direction = Invoice::ISSUED;

    public $year;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canAccessInvoices();
    }

    public function mount(): void
    {
        $this->year = BillingClock::today()->year;
    }

    #[On('invoice-payments-changed')]
    public function refreshTotals(): void {}

    public function render()
    {
        $calendar = new DueCalendar(
            InvoiceDue::query()
                ->open()
                ->with('payments')
                ->whereHas('invoice', fn ($invoice) => $invoice->where('direction', $this->direction))
                ->get()
                ->map(fn (InvoiceDue $due) => $due->toLine())
                ->all(),
            BillingClock::today(),
        );

        return view('livewire.invoice-dues-summary', [
            'summary' => $calendar->summary(),
            'years' => $calendar->years(),
            'calendar' => $calendar->year((int) $this->year),
            'isReceived' => $this->direction === Invoice::RECEIVED,
        ]);
    }
}
