<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\InvoiceBalance;
use App\Models\Invoice;
use App\Services\Billing\BillingException;
use App\Services\Billing\DuplicateInvoiceException;
use App\Services\Billing\InvoicePayments;
use App\Services\Billing\InvoiceWriter;
use Carbon\CarbonImmutable;

class InvoiceWriterTest extends BillingTestCase
{
    use BuildsInvoices;

    private function writer(): InvoiceWriter
    {
        return app(InvoiceWriter::class);
    }

    private function note(array $overrides = []): Invoice
    {
        return $this->invoice($overrides + [
            'documentType' => 'TD04',
            'number' => 'NC1',
            'issuedOn' => CarbonImmutable::parse('2026-12-10'),
            'totalCents' => 40000,
            'creditedNumber' => '1',
        ]);
    }

    public function test_creates_invoice_with_dues_and_counterparty_copy(): void
    {
        $contact = $this->contact('Alfa Srl', ['vat_number' => '12345678903', 'role' => 'fornitore']);
        $invoice = $this->invoice(['contactId' => $contact->id, 'dues' => [$this->line(60000, '2026-12-01'), $this->line(40000, '2027-01-01')]]);

        $this->assertSame('1000.00', $invoice->payable_amount);
        $this->assertCount(2, $invoice->dues);
        $this->assertSame('Alfa Srl', $invoice->counterparty_name);
        $this->assertSame('12345678903', $invoice->counterparty_vat);
        $this->assertSame('entrambi', $contact->fresh()->role);
    }

    public function test_same_number_in_the_same_year_is_a_duplicate(): void
    {
        $this->invoice(['number' => '135/A']);

        try {
            $this->invoice(['number' => '135 / a', 'issuedOn' => CarbonImmutable::parse('2026-12-02')]);
            $this->fail('Il doppione non è stato rifiutato.');
        } catch (DuplicateInvoiceException $exception) {
            $this->assertStringContainsString('già registrata', $exception->getMessage());
        }

        $this->assertSame(1, Invoice::count());
        $this->invoice(['number' => '135/A', 'issuedOn' => CarbonImmutable::parse('2025-12-02')]);
        $this->assertSame(2, Invoice::count());
    }

    public function test_dues_must_match_the_payable_amount(): void
    {
        $this->expectException(BillingException::class);
        $this->invoice(['dues' => [$this->line(99999)]]);
    }

    public function test_credit_note_reduces_the_farthest_due_first(): void
    {
        $invoice = $this->invoice(['dues' => [$this->line(70000, '2026-12-01'), $this->line(30000, '2027-02-01')]]);
        $note = $this->note();

        $this->assertTrue($note->creditedInvoice->is($invoice));
        [$near, $far] = $invoice->fresh()->dues->all();
        $this->assertSame(60000, $near->residualCents());
        $this->assertSame(0, $far->residualCents());
        $this->assertSame(0, $note->unappliedCreditCents());
    }

    public function test_credit_note_cannot_go_below_zero(): void
    {
        $invoice = $this->invoice(['totalCents' => 30000]);
        $note = $this->note();

        $this->assertSame(InvoiceBalance::SETTLED, $invoice->fresh()->balance()->status());
        $this->assertSame(10000, $note->unappliedCreditCents());
    }

    public function test_credit_note_waits_for_its_invoice(): void
    {
        $note = $this->note();
        $this->assertNull($note->credited_invoice_id);

        $invoice = $this->invoice();

        $this->assertTrue($note->fresh()->creditedInvoice->is($invoice));
        $this->assertSame(60000, $invoice->balance()->residualCents());
    }

    public function test_credit_note_date_selects_the_right_year(): void
    {
        $this->invoice(['issuedOn' => CarbonImmutable::parse('2026-02-01')]);
        $old = $this->invoice(['issuedOn' => CarbonImmutable::parse('2025-02-01')]);

        $note = $this->note(['creditedDate' => CarbonImmutable::parse('2025-02-01')]);

        $this->assertTrue($note->creditedInvoice->is($old));
    }

    public function test_deleting_a_credit_note_restores_the_residual(): void
    {
        $invoice = $this->invoice();
        $note = $this->note();
        $this->assertSame(60000, $invoice->fresh()->balance()->residualCents());

        $this->writer()->delete($note);

        $this->assertSame(100000, $invoice->fresh()->balance()->residualCents());
    }

    public function test_changing_a_credit_note_recalculates_the_residual(): void
    {
        $invoice = $this->invoice();
        $note = $this->note();

        $this->writer()->update($note, $this->invoiceData([
            'documentType' => 'TD04', 'number' => 'NC1', 'issuedOn' => $note->issued_on,
            'totalCents' => 10000, 'creditedNumber' => '1', 'creditedInvoiceId' => $invoice->id,
        ]));

        $this->assertSame(90000, $invoice->fresh()->balance()->residualCents());
    }

    public function test_update_keeps_dues_and_their_payments(): void
    {
        $invoice = $this->invoice();
        $due = $invoice->dues->first();
        app(InvoicePayments::class)->record($due, 30000, CarbonImmutable::parse('2026-12-01'));

        $updated = $this->writer()->update($invoice, $this->invoiceData([
            'dues' => [$this->line(50000, '2026-12-15', $due->id), $this->line(50000, '2027-01-15')],
        ]));

        $this->assertCount(2, $updated->dues);
        $this->assertSame(70000, $updated->balance()->residualCents());
        $this->assertSame('2026-12-15', $due->fresh()->due_on->toDateString());
    }

    public function test_due_cannot_go_below_what_was_paid_or_disappear(): void
    {
        $invoice = $this->invoice();
        $due = $invoice->dues->first();
        app(InvoicePayments::class)->record($due, 60000, CarbonImmutable::parse('2026-12-01'));

        foreach ([
            [$this->line(50000, '2026-12-15', $due->id), $this->line(50000)],
            [$this->line(100000, '2026-12-15')],
        ] as $dues) {
            try {
                $this->writer()->update($invoice, $this->invoiceData(['dues' => $dues]));
                $this->fail('La modifica andava rifiutata.');
            } catch (BillingException) {
                $this->assertSame(40000, $invoice->fresh()->balance()->residualCents());
                $this->assertCount(1, $invoice->fresh()->dues);
            }
        }
    }

    public function test_xml_amounts_are_locked_but_due_dates_are_not(): void
    {
        $invoice = $this->invoice(['source' => Invoice::SOURCE_XML]);
        $due = $invoice->dues->first();

        $this->writer()->update($invoice, $this->invoiceData(['dues' => [$this->line(100000, '2027-03-01', $due->id)]]));
        $this->assertSame('2027-03-01', $due->fresh()->due_on->toDateString());

        $this->expectException(BillingException::class);
        $this->writer()->update($invoice, $this->invoiceData(['totalCents' => 90000, 'dues' => [$this->line(90000, '2027-03-01', $due->id)]]));
    }
}
