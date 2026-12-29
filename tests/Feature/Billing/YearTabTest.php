<?php

namespace Tests\Feature\Billing;

use App\Livewire\Billing\YearTab;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Tests\Feature\Treasury\BuildsTreasury;

class YearTabTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    public function test_revenue_comes_only_from_the_issued_invoices(): void
    {
        $this->invoice(['number' => '1/A']);
        $this->invoice(['number' => '4/A']);
        $this->invoice(['number' => '99', 'direction' => Invoice::RECEIVED]);
        $this->invoice(['number' => '5/A', 'source' => Invoice::SOURCE_SCHEDULE]);
        $this->invoice(['number' => 'NC', 'documentType' => 'TD04', 'totalCents' => 20000, 'issuedOn' => CarbonImmutable::parse('2026-12-10')]);

        $tab = Livewire::actingAs($this->admin())->test(YearTab::class)
            ->assertSee('2 fatture, note di credito tolte: 1')
            ->assertSee('mancano 2 fatture: 2/A, 3/A.')
            ->assertSee('Non contate: 1 fatture aggiunte a mano in «Scadenze fatture»');

        $revenue = $tab->viewData('revenue');
        $this->assertSame([180000, 180000, 0], [$revenue->total, $revenue->taxable, $revenue->vat]);
        $tab->set('year', 'abc')->assertSet('year', '2026');
    }

    public function test_costs_and_income_come_from_the_bank(): void
    {
        $auto = ExpenseCategory::create(['name' => 'Auto prova']);
        $fund = ExpenseCategory::create(['name' => 'Fondi prova', 'is_investment' => true]);
        $this->transaction(-10000, '2026-10-05', 'RATA AUTO OTTOBRE', attributes: ['expense_category_id' => $auto->id]);
        $this->transaction(-20000, '2026-12-05', 'RATA AUTO DICEMBRE', attributes: ['expense_category_id' => $auto->id]);
        $this->transaction(-70000, '2026-12-06', attributes: ['expense_category_id' => $fund->id]);
        $this->transaction(-5000, '2025-12-06', 'ANNO PRIMA');
        $this->transaction(30000, '2026-12-07');

        $tab = Livewire::actingAs($this->admin())->test(YearTab::class);
        $bank = $tab->viewData('bank');

        $this->assertSame([30000, 70000, 30000, '2026-12-07'], [$bank['costs']->costs, $bank['invested'], $bank['collected'], $bank['lastOn']->toDateString()]);
        $tab->assertSee('Mancano i movimenti della banca di: gennaio, febbraio')->assertDontSee('RATA AUTO')
            ->call('openCategory', 'Auto prova')->assertSee('RATA AUTO OTTOBRE')->assertSee('RATA AUTO DICEMBRE')
            ->set('year', '2025')->assertSet('category', null)->assertDontSee('RATA AUTO');
    }

    /** I costi mostrano gli stipendi: con le sole fatture non devono arrivare */
    public function test_costs_need_the_treasury(): void
    {
        $this->transaction(-10000, '2025-10-05', 'STIPENDI RISERVATI');

        $tab = Livewire::actingAs($this->userWith(P::FATTURE_ACCESS))->test(YearTab::class)->call('openCategory', 'Da classificare')
            ->assertDontSee('RISERVATI')->assertDontSee('movimenti della banca');
        $this->assertNull($tab->viewData('bank'));
        $this->assertSame(['2026'], $tab->viewData('years'));
    }
}
