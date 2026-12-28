<?php

namespace Tests\Feature\Treasury;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoicePayments;
use App\Services\Treasury\TransactionMatching;
use Carbon\CarbonImmutable;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\BuildsInvoices;

class TransactionMatchingTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    /** Caso che il pacchetto sbaglia: segnava incassata l'intera fattura */
    public function test_a_500_euro_transfer_on_a_1000_euro_invoice_leaves_500(): void
    {
        $due = $this->invoice(['totalCents' => 100000])->dues->sole();
        $transaction = $this->transaction(50000);

        $this->matching()->match($transaction, [$due->id => 50000], $this->admin());

        $this->assertSame(50000, $due->refresh()->residualCents());
        $payment = $due->payments->sole();
        $this->assertSame(['banca', '2026-12-10', $transaction->id], [$payment->source, $payment->paid_on->toDateString(), $payment->bank_transaction_id]);
        $this->assertSame(0, $transaction->refresh()->unmatchedCents());
    }

    /** Caso che il pacchetto sbaglia: annullava anche gli incassi scritti a mano */
    public function test_deleting_a_statement_keeps_payments_recorded_by_hand(): void
    {
        $due = $this->invoice(['totalCents' => 100000])->dues->sole();
        $transaction = $this->transaction(40000);
        app(InvoicePayments::class)->record($due, 30000, CarbonImmutable::parse('2026-12-05'));
        $this->matching()->match($transaction, [$due->id => 40000]);

        $transaction->statement->delete();

        $this->assertSame([InvoicePayment::SOURCE_MANUAL], $due->refresh()->payments->pluck('source')->all());
        $this->assertSame(70000, $due->residualCents());
    }

    public function test_one_movement_can_cover_many_dues_and_one_due_many_movements(): void
    {
        $first = $this->invoice(['number' => '1', 'totalCents' => 30000])->dues->sole();
        $second = $this->invoice(['number' => '2', 'totalCents' => 50000])->dues->sole();

        $this->matching()->match($this->transaction(60000), [$first->id => 30000, $second->id => 30000]);
        $this->matching()->match($this->transaction(20000), [$second->id => 20000]);

        $this->assertSame([0, 0], [$first->refresh()->residualCents(), $second->refresh()->residualCents()]);
    }

    public function test_amounts_cannot_exceed_the_movement_or_the_due(): void
    {
        $due = $this->invoice(['totalCents' => 100000])->dues->sole();

        $this->assertRefused(fn () => $this->matching()->match($this->transaction(5000), [$due->id => 6000]), 'superano');
        $this->assertRefused(fn () => $this->matching()->match($this->transaction(200000), [$due->id => 150000]), 'residuo');
        $this->assertSame(0, InvoicePayment::count());
    }

    public function test_income_goes_to_issued_invoices_and_expenses_to_received_ones(): void
    {
        $issued = $this->invoice()->dues->sole();
        $received = $this->invoice(['direction' => Invoice::RECEIVED])->dues->sole();

        $this->assertRefused(fn () => $this->matching()->match($this->transaction(-100000), [$issued->id => 100000]), 'ricevuta');
        $this->matching()->match($this->transaction(-100000), [$received->id => 100000]);

        $this->assertSame(0, $received->refresh()->residualCents());
    }

    public function test_an_internal_transfer_is_never_matched(): void
    {
        $due = $this->invoice()->dues->sole();
        $transaction = $this->transaction(100000, attributes: ['is_internal_transfer' => true]);

        $this->assertSame([], $this->matching()->invoiceProposals());
        $this->assertRefused(fn () => $this->matching()->match($transaction, [$due->id => 100000]), 'conti propri');
    }

    public function test_proposals_cover_both_directions_and_skip_matched_movements(): void
    {
        $issued = $this->invoice(['number' => '7'])->dues->sole();
        $received = $this->invoice(['direction' => Invoice::RECEIVED, 'totalCents' => 25000, 'contactId' => $this->contact('Fornitore Prova')->id])->dues->sole();
        $income = $this->transaction(100000, description: 'Da CLIENTE PROVA SRL; fatt 7');
        $expense = $this->transaction(-25000, description: 'VS DISP');

        $proposals = $this->matching()->invoiceProposals();
        $this->assertTrue($proposals[$income->id]->isStrong);
        $this->assertSame([$issued->id => 100000], $proposals[$income->id]->dues);
        $this->assertFalse($proposals[$expense->id]->isStrong);
        $this->assertSame([$received->id => 25000], $proposals[$expense->id]->dues);

        $this->matching()->match($income, $proposals[$income->id]->dues);
        $this->assertArrayNotHasKey($income->id, $this->matching()->invoiceProposals());

        $this->matching()->unmatch($income);
        $this->assertArrayHasKey($income->id, $this->matching()->invoiceProposals());
    }

    public function test_the_description_of_the_linked_transfer_helps_the_match(): void
    {
        $this->invoice(['number' => '55', 'direction' => Invoice::RECEIVED, 'contactId' => $this->contact('Fornitore Prova')->id]);
        $transaction = $this->transaction(-100000, description: 'VS DISP TELEMATICA');
        $this->transfer(100000, attributes: ['beneficiary_name' => 'Fornitore Prova', 'description' => 'Saldo fattura 55', 'bank_transaction_id' => $transaction->id]);

        $this->assertTrue($this->matching()->invoiceProposals()[$transaction->id]->isStrong);
    }

    public function test_bank_payments_are_not_removed_from_the_due_window(): void
    {
        $due = $this->invoice()->dues->sole();
        $this->matching()->match($this->transaction(100000), [$due->id => 100000]);

        $this->assertRefused(fn () => app(InvoicePayments::class)->remove($due->payments()->sole()), 'movimento bancario');
    }

    public function test_a_movement_is_linked_to_one_transfer_with_the_same_amount(): void
    {
        $transaction = $this->transaction(-5000);
        $transfer = $this->transfer(5000);
        $other = $this->transfer(5000);

        $this->assertSame([$transfer->id => $transaction->id], $this->matching()->transferProposals());
        $this->matching()->linkTransfer($transfer, $transaction);
        $this->assertSame([], $this->matching()->transferProposals());
        $this->assertRefused(fn () => $this->matching()->linkTransfer($other, $transaction), 'altro bonifico');
        $this->assertRefused(fn () => $this->matching()->linkTransfer($this->transfer(1), $this->transaction(-2)), 'importi diversi');

        // Eliminando l'estratto conto il bonifico torna in attesa
        $transaction->statement->delete();
        $this->assertNull($transfer->refresh()->bank_transaction_id);
    }

    private function matching(): TransactionMatching
    {
        return app(TransactionMatching::class);
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
        } catch (BillingException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());

            return;
        }

        $this->fail('Operazione accettata');
    }
}
