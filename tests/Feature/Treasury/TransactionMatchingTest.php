<?php

namespace Tests\Feature\Treasury;

use App\Livewire\Billing\TransactionsTab;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\RecurringExpense;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoicePayments;
use App\Services\Treasury\StatementImport;
use App\Services\Treasury\TransactionMatching;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\BuildsInvoices;

/** "Collegato a": un'entrata paga una o più fatture emesse, un'uscita una voce ricorrente */
class TransactionMatchingTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    public function test_one_movement_pays_more_invoices_and_can_change_its_mind(): void
    {
        $first = $this->invoice(['number' => '1', 'totalCents' => 30000])->dues->sole();
        $second = $this->invoice(['number' => '2', 'totalCents' => 50000])->dues->sole();
        $transaction = $this->transaction(80000);

        $this->matching()->connect($transaction, "f{$first->id}+f{$second->id}", $this->admin());
        $this->assertSame([true, true], [$first->fresh()->isCollected(), $second->fresh()->isCollected()]);
        $this->assertSame(["f{$first->id}+f{$second->id}", 'Fattura 1 + 2'], TransactionMatching::currentLink($transaction->fresh()));

        $this->matching()->connect($transaction, "f{$second->id}");
        $this->assertSame([false, true], [$first->fresh()->isCollected(), $second->fresh()->isCollected()]);

        $this->matching()->connect($transaction, '');
        $this->assertSame(0, InvoicePayment::count());
    }

    public function test_an_expense_pays_a_recurring_item_only_in_its_month(): void
    {
        $rent = RecurringExpense::create(['name' => 'Affitto', 'amount' => '400.00'])->refresh();
        $transaction = $this->transaction(-41000, '2026-12-04');

        $this->matching()->connect($transaction, "v{$rent->id}");
        $this->assertSame([true, false], [$rent->fresh()->isPaidIn($this->month('2026-12')), $rent->fresh()->isPaidIn($this->month('2027-01'))]);

        $this->matching()->connect($transaction, '');
        $this->assertFalse($rent->fresh()->isPaidIn($this->month('2026-12')));
        $this->assertNull($transaction->fresh()->recurring_expense_id);
    }

    public function test_links_of_the_wrong_kind_are_refused(): void
    {
        $issued = $this->invoice()->dues->sole();
        $received = $this->invoice(['direction' => Invoice::RECEIVED])->dues->sole();
        $rent = RecurringExpense::create(['name' => 'Affitto', 'amount' => '400.00']);

        foreach ([[-100000, "f{$issued->id}"], [100000, "f{$received->id}"], [100000, "v{$rent->id}"], [100000, 'x1'], [100000, "f{$issued->id}; drop"]] as [$cents, $link]) {
            try {
                $this->matching()->connect($this->transaction($cents), $link);
                $this->fail("Collegamento accettato: {$link}");
            } catch (BillingException) {
                $this->assertSame(0, InvoicePayment::count());
            }
        }
    }

    public function test_an_invoice_already_collected_is_not_paid_twice(): void
    {
        $due = $this->invoice()->dues->sole();
        $first = $this->transaction(100000);
        $second = $this->transaction(100000);
        $this->matching()->connect($first, "f{$due->id}");

        Livewire::actingAs($this->admin())->test(TransactionsTab::class)->call('setLink', $second->id, "f{$due->id}")
            ->assertSee('La fattura 1 risulta già incassata.');
        $this->assertSame($first->id, InvoicePayment::sole()->bank_transaction_id);
    }

    public function test_only_a_cited_invoice_with_the_right_amount_is_settled_alone(): void
    {
        $cited = $this->invoice(['number' => '7'])->dues->sole();
        $sameAmount = $this->invoice(['number' => '8', 'totalCents' => 30000])->dues->sole();
        $wrongAmount = $this->invoice(['number' => '9', 'totalCents' => 40000])->dues->sole();
        $this->transaction(100000, description: 'Da CLIENTE PROVA SRL; fatt 7');
        $this->transaction(30000, description: 'Bonifico');
        $this->transaction(45000, description: 'Da CLIENTE PROVA SRL; fatt 9');

        $this->assertSame(1, $this->matching()->settleCited());
        $this->assertSame([true, false, false], [$cited->fresh()->isCollected(), $sameAmount->fresh()->isCollected(), $wrongAmount->fresh()->isCollected()]);
        $this->assertSame(0, $this->matching()->settleCited());
    }

    public function test_an_internal_transfer_never_collects_an_invoice(): void
    {
        $this->invoice(['number' => '7']);
        $this->transaction(100000, description: 'fatt 7', attributes: ['is_internal_transfer' => true]);

        $this->assertSame(0, $this->matching()->settleCited());
    }

    public function test_before_importing_a_link_is_proposed_only_when_it_is_clear(): void
    {
        $due = $this->invoice(['totalCents' => 30000])->dues->sole();
        $rent = RecurringExpense::create(['name' => 'Affitto', 'amount' => '400.00']);
        RecurringExpense::create(['name' => 'Assicurazione', 'amount' => '90.00']);
        RecurringExpense::create(['name' => 'Telefono', 'amount' => '90.00']);
        $line = fn (int $cents, string $on, bool $isDuplicate = false) => ['bookedOn' => $on, 'description' => 'Movimento', 'cents' => $cents, 'isDuplicate' => $isDuplicate];

        $links = $this->matching()->suggestLinks([
            $line(30000, '2026-12-01', true),
            $line(30000, '2026-12-02'),
            $line(-40000, '2026-12-03'),
            $line(-40000, '2026-12-04'),
            $line(-40000, '2027-01-04'),
            $line(-9000, '2026-12-05'),
        ]);

        ksort($links);
        $this->assertSame([1 => "f{$due->id}", 2 => "v{$rent->id}", 4 => "v{$rent->id}"], $links);
    }

    /** Caso che il pacchetto sbaglia: annullava anche gli incassi segnati a mano */
    public function test_deleting_a_statement_keeps_the_invoices_collected_by_hand(): void
    {
        $manual = $this->invoice(['number' => '1'])->dues->sole();
        $fromBank = $this->invoice(['number' => '2'])->dues->sole();
        $transaction = $this->transaction(100000);
        app(InvoicePayments::class)->collect($manual);
        $this->matching()->connect($transaction, "f{$fromBank->id}");

        app(StatementImport::class)->delete($transaction->statement);

        $this->assertSame([true, false], [$manual->fresh()->isCollected(), $fromBank->fresh()->isCollected()]);
    }

    public function test_transfers_find_their_movement_and_wait_again_without_it(): void
    {
        $transaction = $this->transaction(-5000, '2026-12-10', 'VS DISP MARIO ROSSI');
        $transfer = $this->transfer(5000);
        $this->transfer(5000);

        $this->matching()->relinkTransfers();
        $this->assertSame($transaction->id, $transfer->fresh()->bank_transaction_id);

        app(StatementImport::class)->delete($transaction->statement);
        $this->assertNull($transfer->fresh()->bank_transaction_id);
    }

    public function test_the_tab_searches_and_links(): void
    {
        $due = $this->invoice(['number' => '7'])->dues->sole();
        $income = $this->transaction(99000, '2026-12-10', 'Da CLIENTE; ACCONTO 100%');
        $this->transaction(-500, '2026-12-11', 'COMMISSIONI');

        $tab = Livewire::actingAs($this->admin())->test(TransactionsTab::class)->assertSee('ACCONTO')->assertSee('COMMISSIONI')
            ->set('search', '100%')->assertSee('ACCONTO')->assertDontSee('COMMISSIONI')
            ->call('setLink', $income->id, "f{$due->id}")->assertSee('Fattura 7, Cliente Prova Srl');
        // La differenza di importo non conta: la fattura risulta incassata
        $this->assertTrue($due->fresh()->isCollected());
        $tab->set('search', 'nulla')->assertDontSee('ACCONTO');

        $reader = $this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS);
        Livewire::actingAs($reader)->test(TransactionsTab::class)->assertSee('ACCONTO')->call('setLink', $income->id, '')->assertForbidden();
        $this->assertTrue($due->fresh()->isCollected());
    }

    public function test_only_movements_to_link_are_listed(): void
    {
        $this->matching()->connect($this->transaction(100000, '2026-12-10', 'PAGATA'), 'f'.$this->invoice()->dues->sole()->id);
        $rent = RecurringExpense::create(['name' => 'Affitto', 'amount' => '400.00']);
        $this->matching()->connect($this->transaction(-40000, '2026-12-10', 'CANONE'), "v{$rent->id}");
        $this->transaction(5000, '2026-12-10', 'GIRO', attributes: ['is_internal_transfer' => true]);
        $this->transfer(70000, attributes: ['bank_transaction_id' => $this->transaction(-70000, '2026-12-10', 'ARCHIVIATO')->id]);
        $this->transaction(3000, '2026-12-10', 'IGNOTA');
        $this->transaction(-500, '2026-12-10', 'COMMISSIONI');

        $tab = Livewire::actingAs($this->admin())->test(TransactionsTab::class);
        $this->assertSame(6, $tab->viewData('count'));
        $tab->set('onlyUnlinked', true);
        $this->assertSame(['IGNOTA', 'COMMISSIONI'], $tab->viewData('transactions')->pluck('description')->all());
        $tab->set('search', 'commi');
        $this->assertSame(1, $tab->viewData('count'));
    }

    public function test_a_cited_invoice_is_linked_with_one_click(): void
    {
        $lastYear = $this->invoice(['number' => '21/A', 'issuedOn' => CarbonImmutable::parse('2025-11-01')]);
        $first = $this->invoice(['number' => '21/A'])->dues->sole();
        $second = $this->invoice(['number' => '22/A', 'totalCents' => 50000])->dues->sole();
        $partial = $this->transaction(60000, '2026-12-10', 'Da CLIENTE; ACCONTO FT 21/A');
        $both = $this->transaction(140000, '2026-12-11', 'Da CLIENTE; SALDO 21/A E 22/A');
        $before = $this->transaction(60000, '2026-10-01', 'Da CLIENTE; SALDO 22/A');
        $links = fn () => Livewire::actingAs($this->admin())->test(TransactionsTab::class);

        $tab = $links()->assertSee("Collega a 21/A, Cliente Prova Srl, 1.000,00\u{00A0}€")->assertSee("400,00\u{00A0}€ in meno: collegando risulta comunque incassata per intero.")
            ->assertSee("Collega a 21/A + 22/A, in tutto 1.500,00\u{00A0}€");
        // Vale la 21/A dell'anno del bonifico, e una fattura non si paga prima di emetterla
        $this->assertSame([$both->id => "f{$first->id}+f{$second->id}", $partial->id => "f{$first->id}"], array_map(fn (array $link) => $link['link'], $tab->viewData('citedLinks')));
        $this->assertArrayNotHasKey($before->id, $tab->viewData('citedLinks'));

        $tab->call('setLink', $both->id, $tab->viewData('citedLinks')[$both->id]['link'])->assertSet('notice', null);
        $this->assertSame([true, true, false], [$first->fresh()->isCollected(), $second->fresh()->isCollected(), $lastYear->dues->sole()->isCollected()]);

        $reader = $this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS);
        Livewire::actingAs($reader)->test(TransactionsTab::class)->assertDontSee('Collega a');
    }

    private function month(string $month): CarbonImmutable
    {
        return CarbonImmutable::parse("{$month}-01");
    }

    private function matching(): TransactionMatching
    {
        return app(TransactionMatching::class);
    }
}
