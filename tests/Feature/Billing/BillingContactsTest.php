<?php

namespace Tests\Feature\Billing;

use App\Livewire\BillingContactForm;
use App\Livewire\BillingContactsTable;
use App\Livewire\BillingSettingsForm;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\Company;
use App\Support\Authorization\PermissionCatalog as P;
use Livewire\Livewire;

class BillingContactsTest extends BillingTestCase
{
    use BuildsInvoices;

    public function test_pages_follow_permissions(): void
    {
        $reader = $this->userWith(P::FATTURE_ACCESS);

        $this->actingAs($this->userWith())->get(route('fatture.contatti'))->assertForbidden();
        $this->actingAs($reader)->get(route('fatture.contatti'))->assertOk()->assertDontSee('create-billing-contact');
        $this->actingAs($reader)->get(route('fatture.impostazioni'))->assertForbidden();
        $this->actingAs($this->admin())->get(route('fatture.contatti'))->assertOk()->assertSee('create-billing-contact');
        $this->actingAs($this->admin())->get(route('fatture.impostazioni'))->assertOk();
        Livewire::actingAs($reader)->test(BillingContactForm::class)->assertForbidden();
        Livewire::actingAs($reader)->test(BillingSettingsForm::class)->assertForbidden();
        Livewire::actingAs($this->userWith())->test(BillingContactsTable::class)->assertForbidden();
    }

    public function test_creates_and_edits_a_contact_linked_to_a_company(): void
    {
        $company = Company::create(['name' => 'Impresa Uno']);

        $form = Livewire::actingAs($this->admin())->test(BillingContactForm::class)
            ->call('create', 'fornitore')
            ->assertSet('role', 'fornitore')
            ->set('name', 'Alfa Srl')
            ->set('vat_number', 'IT 12345678903')
            ->set('postal_code', '20100')
            ->set('province', 'mi')
            ->set('company_id', $company->id)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('billing-contact-saved');

        $contact = BillingContact::sole();
        $this->assertSame('12345678903', $contact->vat_number);
        $this->assertSame('MI', $contact->province);
        $this->assertTrue($contact->company->is($company));

        $form->call('edit', $contact->id)->set('name', 'Alfa Spa')->call('save')->assertHasNoErrors();
        $this->assertSame('Alfa Spa', BillingContact::sole()->name);
    }

    public function test_validates_italian_data(): void
    {
        $this->contact('Beta Srl', ['vat_number' => '12345678903']);
        $form = Livewire::actingAs($this->admin())->test(BillingContactForm::class)->set('name', 'Gamma');

        $form->set('vat_number', '12345678901')->set('postal_code', '123')->set('sdi_code', 'AB')->call('save')
            ->assertHasErrors(['vat_number', 'postal_code', 'sdi_code']);
        $form->set('vat_number', '12345678903')->set('postal_code', null)->set('sdi_code', null)->call('save')
            ->assertHasErrors('vat_number')->assertSee('già in rubrica: Beta Srl');
        // Nazione estera: niente cifra di controllo italiana
        $form->set('country', 'DE')->set('vat_number', 'DE123456789')->call('save')->assertHasNoErrors();
    }

    public function test_contact_with_invoices_is_not_deleted(): void
    {
        $invoice = $this->invoice();
        $free = $this->contact('Libero Srl');
        $admin = $this->admin();

        $this->actingAs($admin)->delete(route('fatture.contatti.delete', $invoice->contact))->assertSessionHasErrors('contact');
        $this->actingAs($admin)->delete(route('fatture.contatti.delete', $free))->assertSessionHasNoErrors();
        $this->actingAs($this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT))->delete(route('fatture.contatti.delete', $invoice->contact))->assertForbidden();

        $this->assertSame([$invoice->billing_contact_id], BillingContact::pluck('id')->all());
    }

    public function test_table_filters_by_role(): void
    {
        $this->contact('Solo Cliente', ['role' => 'cliente']);
        $this->contact('Solo Fornitore', ['role' => 'fornitore']);
        $this->contact('Tutti e due', ['role' => 'entrambi']);

        Livewire::actingAs($this->admin())->test(BillingContactsTable::class)
            ->assertSee('Solo Cliente')
            ->call('setFilter', 'role', 'fornitore')
            ->assertSee('Solo Fornitore')->assertSee('Tutti e due')->assertDontSee('Solo Cliente');
    }

    public function test_saves_company_settings(): void
    {
        Livewire::actingAs($this->admin())->test(BillingSettingsForm::class)
            ->set('company_name', 'Nostra Srl')->set('vat_number', '123')->call('save')->assertHasErrors('vat_number')
            ->set('vat_number', '12345678903')->call('save')->assertHasNoErrors();

        $this->assertSame('Nostra Srl', BillingSetting::current()->company_name);
    }

    public function test_contact_lookup_is_reserved(): void
    {
        $this->contact('Alfa Srl');

        $this->actingAs($this->userWith())->getJson(route('lookups.show', ['type' => 'billing-contacts', 'q' => 'Alfa']))->assertForbidden();
        $this->actingAs($this->userWith(P::FATTURE_ACCESS))->getJson(route('lookups.show', ['type' => 'billing-contacts', 'q' => 'Alfa']))
            ->assertOk()->assertJsonFragment(['text' => 'Alfa Srl']);
    }
}
