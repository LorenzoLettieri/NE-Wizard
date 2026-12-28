<?php

namespace Tests\Feature\Billing;

use App\Livewire\InvoiceForm;
use App\Models\Invoice;
use App\Models\Media;
use App\Models\MediaUploadSession;
use App\Support\Authorization\PermissionCatalog as P;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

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

    public function test_upload_requires_edit(): void
    {
        $invoice = $this->invoice();
        $reader = $this->userWith(P::FATTURE_ACCESS);
        $editor = $this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT);
        $headers = ['Upload-Length' => '9', 'Upload-Name' => 'fattura.pdf'];

        foreach (['model_id' => $invoice->id, 'form_token' => 'nuova'] as $key => $value) {
            $url = route('media.uploads.process', ['context' => 'invoice', $key => $value]);
            $this->actingAs($reader)->post($url, [], $headers)->assertForbidden();
            $this->actingAs($editor)->post($url, [], $headers)->assertSuccessful();
        }

        $this->assertSame(2, MediaUploadSession::count());
    }

    public function test_attachment_is_removed_when_the_form_is_saved(): void
    {
        $invoice = $this->invoice();
        $media = $this->attach($invoice);

        $form = Livewire::actingAs($this->admin())->test(InvoiceForm::class, ['invoice' => $invoice])
            ->assertSee('fattura.pdf')
            ->call('toggleMediaRemoval', $media->id);
        Storage::disk('local')->assertExists($media->file_path);

        $form->call('save')->assertHasNoErrors();
        Storage::disk('local')->assertMissing($media->file_path);
    }

    public function test_deleting_an_invoice_deletes_its_files(): void
    {
        $invoice = $this->invoice();
        $media = $this->attach($invoice);

        $this->actingAs($this->admin())->delete(route('fatture.delete', $invoice))->assertRedirect();

        $this->assertSame(0, Media::count());
        Storage::disk('local')->assertMissing($media->file_path);
    }
}
