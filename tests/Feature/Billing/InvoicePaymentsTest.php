<?php

namespace Tests\Feature\Billing;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoicePayments;
use Carbon\CarbonImmutable;
use Tests\Feature\Treasury\BuildsTreasury;

class InvoicePaymentsTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    /** Come nel pacchetto, una fattura è incassata per intero oppure no: a mano la data non si conosce */
    public function test_collecting_settles_the_whole_due(): void
    {
        $due = $this->invoice()->dues->sole();
        $this->payments()->collect($due);

        $this->assertTrue($due->isCollected());
        $this->assertSame(['1000.00', null, InvoicePayment::SOURCE_MANUAL], [$due->payments->sole()->amount, $due->payments->sole()->paid_on, $due->payments->sole()->source]);
        $this->assertNull($due->collectedOn());

        $this->expectException(BillingException::class);
        $this->payments()->collect($due);
    }

    public function test_collecting_from_the_bank_keeps_its_date(): void
    {
        $due = $this->invoice()->dues->sole();
        $this->payments()->collectFromBank($due, $this->transaction(99000, '2026-12-10'));

        $this->assertSame([0, '2026-12-10'], [$due->residualCents(), $due->collectedOn()->toDateString()]);
    }

    public function test_only_income_collects_only_issued_invoices(): void
    {
        $issued = $this->invoice()->dues->sole();
        $received = $this->invoice(['direction' => Invoice::RECEIVED])->dues->sole();

        foreach ([[$issued, -100000], [$received, 100000]] as [$due, $cents]) {
            try {
                $this->payments()->collectFromBank($due, $this->transaction($cents));
                $this->fail('Il collegamento andava rifiutato.');
            } catch (BillingException) {
                $this->assertSame(0, InvoicePayment::count());
            }
        }
    }

    public function test_reopening_keeps_the_credit_note(): void
    {
        $invoice = $this->invoice();
        $this->invoice(['documentType' => 'TD04', 'number' => 'NC1', 'totalCents' => 40000, 'creditedNumber' => '1', 'issuedOn' => CarbonImmutable::parse('2026-12-10')]);
        $due = $invoice->fresh()->dues->sole();
        $this->payments()->collect($due);
        $this->assertTrue($due->isCollected());

        $this->payments()->reopen($due);

        $this->assertSame([60000, 60000, false], [$due->residualCents(), $due->netCents(), $due->isCollected()]);
    }

    private function payments(): InvoicePayments
    {
        return app(InvoicePayments::class);
    }
}
