<?php

namespace Tests\Feature\Billing;

use App\Livewire\RevenueStats;
use App\Models\Invoice;
use App\Services\Billing\InvoicePayments;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

class RevenueStatsTest extends BillingTestCase
{
    use BuildsInvoices;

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
}
