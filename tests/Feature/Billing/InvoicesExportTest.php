<?php

namespace Tests\Feature\Billing;

use App\Exports\InvoicesExport;
use App\Models\Invoice;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

class InvoicesExportTest extends BillingTestCase
{
    use BuildsInvoices;

    public function test_requires_the_export_permission(): void
    {
        Excel::fake();
        $query = ['start' => '2026-01-01', 'end' => '2026-12-31'];

        $this->actingAs($this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT))->get(route('exports.fatture', $query))->assertForbidden();
        $this->actingAs($this->userWith(P::FATTURE_ACCESS, P::FATTURE_EXPORT))->get(route('exports.fatture', $query))->assertOk();
        $this->actingAs($this->admin())->get(route('exports.fatture', ['start' => '2026-12-31', 'end' => '2026-01-01']))->assertSessionHasErrors('end');
        Excel::assertDownloaded('fatture_2026-01-01_2026-12-31.xlsx');
    }

    public function test_file_contents(): void
    {
        $this->invoice(['number' => '001', 'contactId' => $this->contact('=1+1')->id]);
        $this->invoice(['number' => 'NC1', 'documentType' => 'TD04', 'totalCents' => 5000]);
        $this->invoice(['number' => 'X', 'direction' => Invoice::RECEIVED]);
        $this->invoice(['number' => 'VECCHIA', 'issuedOn' => CarbonImmutable::parse('2025-11-01')]);

        $path = tempnam(sys_get_temp_dir(), 'export');
        file_put_contents($path, Excel::raw(new InvoicesExport('2026-01-01', '2026-12-31', Invoice::ISSUED), \Maatwebsite\Excel\Excel::XLSX));
        $sheet = IOFactory::createReader('Xlsx')->load($path)->getActiveSheet();
        unlink($path);

        $this->assertSame(3, $sheet->getHighestRow());
        $this->assertSame('01/11/2026', $sheet->getCell('A2')->getFormattedValue());
        $this->assertSame('001', $sheet->getCell('D2')->getValue());
        $this->assertSame(['=1+1', 's'], [$sheet->getCell('E2')->getValue(), $sheet->getCell('E2')->getDataType()]);
        $this->assertEquals(1000, $sheet->getCell('O2')->getValue());
        $this->assertEquals(-50, $sheet->getCell('L3')->getValue());
    }
}
