<?php

namespace Tests\Feature\Billing;

use App\Models\Invoice;
use App\Models\Media;
use App\Support\Authorization\PermissionCatalog as P;
use Illuminate\Support\Facades\Storage;

class InvoiceMediaTest extends BillingTestCase
{
    use BuildsInvoices;

    private function attach(Invoice $invoice): Media
    {
        Storage::fake('local');
        Storage::disk('local')->put('invoices_media/fattura.pdf', 'contenuto');

        return $invoice->media()->create(['file_path' => 'invoices_media/fattura.pdf', 'file_name' => 'fattura.pdf', 'mime_type' => 'application/pdf', 'size' => 9]);
    }

    public function test_download_requires_access(): void
    {
        $media = $this->attach($this->invoice());

        $this->actingAs($this->userWith())->get(route('media.download', $media))->assertForbidden();
        $this->actingAs($this->userWith(P::FATTURE_ACCESS))->get(route('media.download', $media))->assertOk()->assertDownload('fattura.pdf');
    }
}
