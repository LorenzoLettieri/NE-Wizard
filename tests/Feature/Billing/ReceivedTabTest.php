<?php

namespace Tests\Feature\Billing;

use App\Livewire\Billing\ReceivedTab;
use App\Models\Invoice;
use App\Support\Authorization\PermissionCatalog as P;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Treasury\BuildsTreasury;

class ReceivedTabTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    /** @return list<string> */
    private function numbers(Testable $tab): array
    {
        return $tab->viewData('suppliers')->flatten()->pluck('number')->sort()->values()->all();
    }

    public function test_only_unpaid_invoices_can_be_shown(): void
    {
        $mario = $this->contact('Mario Rossi')->id;
        $received = ['direction' => Invoice::RECEIVED];
        $this->invoice($received + ['number' => 'DA PAGARE', 'contactId' => $mario]);
        $this->invoice($received + ['number' => 'PAGATA', 'contactId' => $mario, 'totalCents' => 70000]);
        $this->invoice($received + ['number' => 'ALTRO FORNITORE', 'totalCents' => 80000]);
        $this->invoice($received + ['number' => 'NOTA', 'contactId' => $mario, 'documentType' => Invoice::CREDIT_NOTE_TYPE]);
        $this->transfer(70000);
        $this->transfer(80000, attributes: ['beneficiary_name' => 'Cliente Prova Srl']);

        $tab = Livewire::actingAs($this->admin())->test(ReceivedTab::class)->assertSee('Solo da pagare');
        $this->assertSame(['ALTRO FORNITORE', 'DA PAGARE', 'NOTA', 'PAGATA'], $this->numbers($tab));

        $tab->set('onlyUnpaid', true)->assertSee('fatture: 1');
        $this->assertSame(['DA PAGARE'], $this->numbers($tab));

        $this->transfer(100000);
        $tab->call('$refresh')->assertSee('Nessuna fattura da pagare.');
    }

    /** Senza i permessi della tesoreria i bonifici non si vedono, quindi nemmeno chi non li ha */
    public function test_the_filter_needs_the_treasury(): void
    {
        $this->invoice(['direction' => Invoice::RECEIVED, 'number' => 'PAGATA', 'totalCents' => 70000, 'contactId' => $this->contact('Mario Rossi')->id]);
        $this->transfer(70000);

        $tab = Livewire::actingAs($this->userWith(P::FATTURE_ACCESS))->test(ReceivedTab::class)->assertDontSee('Solo da pagare')->set('onlyUnpaid', true);
        $this->assertSame(['PAGATA'], $this->numbers($tab));
    }
}
