<?php

namespace Tests\Feature\Billing;

use App\Livewire\InvoiceForm;
use App\Livewire\InvoicesTable;
use App\Livewire\ViewInvoice;
use App\Models\Invoice;
use App\Services\Billing\InvoicePayments;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

class InvoiceAccessTest extends BillingTestCase
{
    use BuildsInvoices;

    public function test_pages_and_actions_follow_permissions(): void
    {
        $invoice = $this->invoice();
        $outsider = $this->userWith();
        $reader = $this->userWith(P::FATTURE_ACCESS);
        $editor = $this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT);

        $this->get(route('fatture.table'))->assertRedirect();

        foreach ([route('fatture.table'), route('fatture.create'), route('fatture.edit', $invoice)] as $url) {
            $this->actingAs($outsider)->get($url)->assertForbidden();
            $this->actingAs($editor)->get($url)->assertOk();
            $this->actingAs($this->admin())->get($url)->assertOk();
        }

        $this->actingAs($reader)->get(route('fatture.table'))->assertOk();
        $this->actingAs($reader)->get(route('fatture.create'))->assertForbidden();
        $this->actingAs($reader)->get(route('fatture.edit', $invoice))->assertForbidden();
        $this->actingAs($editor)->delete(route('fatture.delete', $invoice))->assertForbidden();

        Livewire::actingAs($outsider)->test(InvoicesTable::class)->assertForbidden();
        Livewire::actingAs($outsider)->test(ViewInvoice::class)->assertForbidden();
        Livewire::actingAs($reader)->test(InvoiceForm::class)->assertForbidden();
        $this->assertSame(1, Invoice::count());
    }

    public function test_permission_is_checked_again_on_every_action(): void
    {
        $editor = $this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT);
        $form = Livewire::actingAs($editor)->test(InvoiceForm::class);

        $editor->revokePermissionTo(P::FATTURE_EDIT);

        $form->call('save')->assertForbidden();
    }

    public function test_menu_is_shown_only_with_access(): void
    {
        $this->actingAs($this->userWith())->get(route('profile'))->assertDontSee(route('fatture.table'));
        $this->actingAs($this->userWith(P::FATTURE_ACCESS))->get(route('profile'))
            ->assertSee(route('fatture.table'))->assertDontSee(route('fatture.impostazioni'));
    }

    public function test_table_shows_residual_status_and_filters(): void
    {
        $late = $this->invoice(['number' => 'TARDI', 'totalCents' => 123456]);
        app(InvoicePayments::class)->record($late->dues->first(), 23456, CarbonImmutable::parse('2026-12-10'));
        $this->invoice(['number' => 'FUTURA', 'dues' => [$this->line(100000, '2027-03-01')]]);
        $this->invoice(['number' => 'NOTA', 'documentType' => 'TD04', 'totalCents' => 5000]);

        $table = Livewire::actingAs($this->userWith(P::FATTURE_ACCESS))->test(InvoicesTable::class)
            ->assertSee('1.234,56 €')->assertSee('1.000,00 €')->assertSee('Scaduta da 27 giorni')->assertSee('-50,00 €')
            ->assertDontSee('Sì, elimina');

        $table->call('setFilter', 'status', 'overdue')->assertSee('TARDI')->assertDontSee('FUTURA')->assertDontSee('NOTA');
        $table->call('setFilter', 'status', 'partial')->assertSee('TARDI')->assertDontSee('FUTURA');
        $table->call('setFilter', 'status', 'open')->assertSee('TARDI')->assertSee('FUTURA')->assertDontSee('NOTA');
        $table->call('setFilter', 'status', 'settled')->assertDontSee('TARDI')->assertDontSee('FUTURA');
    }

    public function test_detail_shows_dues_and_payments(): void
    {
        $invoice = $this->invoice();
        app(InvoicePayments::class)->record($invoice->dues->first(), 25000, CarbonImmutable::parse('2026-12-10'));

        Livewire::actingAs($this->userWith(P::FATTURE_ACCESS))->test(ViewInvoice::class)
            ->call('show', $invoice->id)
            ->assertSee('Cliente Prova Srl')->assertSee('10/12/2026')->assertSee('750,00 €')
            ->assertDontSee(route('fatture.edit', $invoice));
    }
}
