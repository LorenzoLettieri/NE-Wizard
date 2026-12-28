<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\InvoiceBalance;
use App\Models\InvoiceDue;
use App\Models\InvoicePayment;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoicePayments;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

class InvoicePaymentsTest extends BillingTestCase
{
    use BuildsInvoices;

    private function record(InvoiceDue $due, int $cents, string $date = '2026-12-20'): InvoicePayment
    {
        return app(InvoicePayments::class)->record($due, $cents, CarbonImmutable::parse($date));
    }

    public function test_partial_payments_settle_the_due(): void
    {
        $invoice = $this->invoice();
        $due = $invoice->dues->first();

        $this->record($due, 50000);
        $this->assertSame(InvoiceBalance::PARTIAL, $invoice->fresh()->balance()->status());
        $this->assertSame(50000, $invoice->fresh()->balance()->residualCents());

        $this->record($due, 50000);
        $this->assertSame(InvoiceBalance::SETTLED, $invoice->fresh()->balance()->status());
    }

    /** @return array<string, array{0: int, 1: string}> */
    public static function refused(): array
    {
        return [
            'zero' => [0, '2026-12-20'],
            'negativo' => [-100, '2026-12-20'],
            'oltre il residuo' => [100001, '2026-12-20'],
            'data futura' => [100, '2026-12-29'],
        ];
    }

    #[DataProvider('refused')]
    public function test_refuses_invalid_payments(int $cents, string $date): void
    {
        $due = $this->invoice()->dues->first();

        try {
            $this->record($due, $cents, $date);
            $this->fail('Il pagamento andava rifiutato.');
        } catch (BillingException) {
            $this->assertSame(0, InvoicePayment::count());
        }
    }

    public function test_removing_a_payment_reopens_the_due(): void
    {
        $invoice = $this->invoice();
        $payment = $this->record($invoice->dues->first(), 100000);

        app(InvoicePayments::class)->remove($payment);

        $this->assertSame(100000, $invoice->fresh()->balance()->residualCents());
    }

    public function test_leftover_credit_can_be_used_on_another_due_of_the_same_contact(): void
    {
        $this->invoice(['number' => '1', 'totalCents' => 30000]);
        $other = $this->invoice(['number' => '2']);
        $note = $this->invoice(['documentType' => 'TD04', 'number' => 'NC1', 'totalCents' => 40000, 'creditedNumber' => '1', 'issuedOn' => CarbonImmutable::parse('2026-12-10')]);
        $foreign = $this->invoice(['number' => '3', 'contactId' => $this->contact('Beta Srl')->id]);
        $payments = app(InvoicePayments::class);

        $payments->applyCreditNote($other->dues->first(), $note, 10000);
        $this->assertSame(90000, $other->fresh()->balance()->residualCents());
        $this->assertSame(0, $note->fresh()->unappliedCreditCents());

        $this->expectException(BillingException::class);
        $payments->applyCreditNote($foreign->dues->first(), $note->fresh(), 1);
    }
}
