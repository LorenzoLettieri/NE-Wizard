<?php

namespace Tests\Feature\Billing;

use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\InvoicePayment;
use Illuminate\Database\QueryException;

class BillingModelsTest extends BillingTestCase
{
    use BuildsInvoices;

    public function test_deleting_an_invoice_removes_dues_and_payments(): void
    {
        $invoice = $this->invoice();
        $invoice->dues->first()->payments()->create(['amount' => 10, 'paid_on' => '2026-12-01']);

        $invoice->delete();

        $this->assertSame(0, InvoiceDue::count());
        $this->assertSame(0, InvoicePayment::count());
    }

    public function test_contact_with_invoices_cannot_be_deleted(): void
    {
        $invoice = $this->invoice();

        $this->expectException(QueryException::class);
        $invoice->contact->delete();
    }

    public function test_contact_survives_its_company(): void
    {
        $company = Company::create(['name' => 'Impresa Uno']);
        $contact = $this->contact('Impresa Uno Srl', ['company_id' => $company->id]);

        $this->assertTrue($company->billingContacts->first()->is($contact));
        $company->delete();

        $this->assertNull(BillingContact::find($contact->id)->company_id);
    }

    public function test_database_rejects_a_repeated_key(): void
    {
        $invoice = $this->invoice();

        $this->expectException(QueryException::class);
        Invoice::query()->insert(collect($invoice->getAttributes())->except('id')->all());
    }

    public function test_open_scope_considers_partial_payments(): void
    {
        $due = $this->invoice(['totalCents' => 30])->dues->first();

        // 0,10 + 0,20 in virgola mobile non fa 0,30
        $due->payments()->create(['amount' => 0.10]);
        $this->assertSame(1, InvoiceDue::open()->count());

        $due->payments()->create(['amount' => 0.20]);
        $this->assertSame(0, InvoiceDue::open()->count());
    }

    public function test_dates_are_stored_without_time(): void
    {
        $this->invoice();

        $this->assertDatabaseHas('invoices', ['issued_on' => '2026-11-01']);
        $this->assertSame(1, Invoice::where('issued_on', '<=', '2026-11-01')->count());
    }

    public function test_settings_are_a_single_row(): void
    {
        BillingSetting::current()->update(['vat_number' => '12345678903']);

        $this->assertSame('12345678903', BillingSetting::current()->vat_number);
        $this->assertSame(1, BillingSetting::count());
    }
}
