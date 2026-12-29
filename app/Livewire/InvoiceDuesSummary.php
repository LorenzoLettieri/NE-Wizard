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

    /** Mese (1-12) di cui si vedono le rate */
    public $month = null;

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

    public function updatedYear(): void
    {
        $this->month = null;
    }

    public function showMonth(int $month): void
    {
        $this->month = $month;
    }

    public function close(): void
    {
        $this->month = null;
    }

    public function render()
    {
        $dues = InvoiceDue::query()
            ->open()
            ->with(['payments', 'invoice'])
            ->whereHas('invoice', fn ($invoice) => $invoice->where('direction', $this->direction))
            ->get();
        $calendar = new DueCalendar($dues->map(fn (InvoiceDue $due) => $due->toLine())->all(), BillingClock::today());

        return view('livewire.invoice-dues-summary', [
            'summary' => $calendar->summary(),
            'years' => $calendar->years(),
            'calendar' => $calendar->year((int) $this->year),
            'monthDues' => $dues
                ->filter(fn (InvoiceDue $due) => $due->due_on?->year === (int) $this->year && $due->due_on->month === (is_numeric($this->month) ? (int) $this->month : 0))
                ->sortBy([fn (InvoiceDue $a, InvoiceDue $b) => [$a->due_on, $a->invoice->counterparty_name] <=> [$b->due_on, $b->invoice->counterparty_name]])
                ->values(),
            'today' => BillingClock::today(),
            'isReceived' => $this->direction === Invoice::RECEIVED,
        ]);
    }
}
