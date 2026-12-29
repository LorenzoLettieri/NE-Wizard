<?php

namespace Tests\Feature\Billing;

use App\Livewire\RevenueStats;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Services\Billing\InvoicePayments;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Tests\Feature\Treasury\BuildsTreasury;

class RevenueStatsTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    public function test_access(): void
    {
        $this->actingAs($this->userWith())->get(route('reports.fatturato'))->assertForbidden();
        $this->actingAs($this->userWith(P::FATTURE_ACCESS))->get(route('reports.fatturato'))->assertOk();
        Livewire::actingAs($this->userWith())->test(RevenueStats::class)->assertForbidden();
    }

    public function test_received_invoices_and_credit_notes_are_not_revenue_or_collections(): void
    {
        $invoice = $this->invoice(['number' => '1']);
        $this->invoice(['number' => '99', 'direction' => Invoice::RECEIVED]);
        $this->invoice(['number' => '2', 'documentType' => 'TD04', 'totalCents' => 20000, 'creditedNumber' => '1', 'issuedOn' => CarbonImmutable::parse('2026-12-10')]);
        app(InvoicePayments::class)->record($invoice->fresh()->dues->first(), 50000, CarbonImmutable::parse('2026-12-20'));
        $invoice->dues->first()->payments()->create(['amount' => 10, 'paid_on' => null]);

        $stats = Livewire::actingAs($this->admin())->test(RevenueStats::class)
            ->assertSee('Da controllare')->assertSee('1 incasso senza data');

        $this->assertSame(['taxable' => 80000, 'vat' => 0, 'total' => 80000, 'collected' => 50000], $stats->viewData('totals'));
        $stats->set('year', 'abc')->assertOk();
    }

    public function test_costs_of_the_year_come_from_the_bank(): void
    {
        $auto = ExpenseCategory::create(['name' => 'Auto prova']);
        $fund = ExpenseCategory::create(['name' => 'Fondi prova', 'is_investment' => true]);
        $this->transaction(-10000, '2026-10-05', 'RATA AUTO OTTOBRE', attributes: ['expense_category_id' => $auto->id]);
        $this->transaction(-20000, '2026-12-05', 'RATA AUTO DICEMBRE', attributes: ['expense_category_id' => $auto->id]);
        $this->transaction(-70000, '2026-12-06', attributes: ['expense_category_id' => $fund->id]);
        $this->transaction(-5000, '2025-12-06', 'ANNO PRIMA');
        $this->transaction(30000, '2026-12-07');

        $stats = Livewire::actingAs($this->admin())->test(RevenueStats::class);
        $costs = $stats->viewData('costs');

        $this->assertSame([30000, 70000, '2026-12-07'], [$costs['breakdown']->costs, $costs['investments'], $costs['lastOn']->toDateString()]);
        $this->assertSame([10000, 0, 20000], array_slice($costs['months'], 9));
        // Dicembre non è finito, ottobre e dicembre hanno movimenti
        $this->assertSame([0, 1, 2, 3, 4, 5, 6, 7, 8, 10], $costs['missingMonths']);
        $stats->assertSee('Mancano i movimenti della banca di: gennaio')->assertSee('più dell\'incassato registrato', false)
            ->assertDontSee('RATA AUTO')->call('showCosts', 'Auto prova')->assertSee('RATA AUTO OTTOBRE')->assertSee('RATA AUTO DICEMBRE')
            ->set('year', 2025)->assertSet('category', '')->assertDontSee('RATA AUTO')->call('showCosts', 'Senza categoria')->assertSee('ANNO PRIMA');
    }

    /** I costi mostrano gli stipendi: con le sole fatture non devono arrivare */
    public function test_costs_need_the_treasury(): void
    {
        $this->transaction(-10000, '2026-10-05', 'STIPENDI RISERVATI');

        $stats = Livewire::actingAs($this->userWith(P::FATTURE_ACCESS))->test(RevenueStats::class)->call('showCosts', 'Senza categoria')
            ->assertDontSee('Costi')->assertDontSee('RISERVATI');
        $this->assertNull($stats->viewData('costs'));
    }

    public function test_a_month_opens_its_invoices(): void
    {
        $this->invoice(['number' => 'NOVEMBRE-1']);
        $this->invoice(['number' => 'OTTOBRE-1', 'issuedOn' => CarbonImmutable::parse('2026-10-31')]);

        Livewire::actingAs($this->userWith(P::FATTURE_ACCESS))->test(RevenueStats::class)
            ->assertDontSee('Fatture di')
            ->call('showMonth', 11)->assertSee('Fatture di novembre 2026')->assertSeeHtml('<td>NOVEMBRE-1</td>')->assertDontSeeHtml('<td>OTTOBRE-1</td>')
            ->call('closeDetails')->assertDontSee('Fatture di')
            ->set('month', 'abc')->assertOk();
    }
}
