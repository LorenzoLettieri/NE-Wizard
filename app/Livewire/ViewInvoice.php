<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\Invoice;
use App\Models\User;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class ViewInvoice extends Component
{
    use AuthorizesComponentAccess;

    #[Locked]
    public ?int $invoiceId = null;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canAccessInvoices();
    }

    #[On('view-invoice')]
    public function show(int $id): void
    {
        $this->authorize('view', Invoice::findOrFail($id));
        $this->invoiceId = $id;
    }

    public function render()
    {
        return view('livewire.view-invoice', [
            'invoice' => $this->invoiceId === null ? null : Invoice::with([
                'contact', 'dues.payments.creditNote', 'dues.payments.user', 'creditedInvoice', 'creditNotes', 'creditApplications', 'media',
            ])->find($this->invoiceId),
        ]);
    }
}
