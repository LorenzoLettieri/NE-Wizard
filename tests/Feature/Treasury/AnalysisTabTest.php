<?php

namespace Tests\Feature\Treasury;

use App\Livewire\Billing\AnalysisTab;
use App\Models\BillingSetting;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\Media;
use App\Services\Billing\InvoicePayments;
use App\Services\Treasury\PartyMovements;
use App\Services\Treasury\TransactionMatching;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\BuildsInvoices;

/** Oggi è il 28/12/2026 */
class AnalysisTabTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    public function test_received_transfers_get_the_name_of_the_client(): void
    {
        $this->contact('Rossi Srl', ['role' => 'cliente']);
        $this->contact('Rossi Impianti Srl', ['role' => 'cliente']);
        $this->contact('Fornitore Prova', ['role' => 'fornitore']);
        $due = $this->invoice(['issuedOn' => CarbonImmutable::parse('2026-11-01')])->dues->sole();
        app(InvoicePayments::class)->collectFromBank($due, $this->transaction(100000, '2026-12-01', 'Da NOME DIVERSO; SALDO'));
        $this->transaction(100, '2026-12-02', 'Da ROSSI IMPIANTI S.R.L.; FT 9/A DEL 22/11/2026');
        $this->transaction(200, '2026-12-03', 'Da SCONOSCIUTO SPA; ACCONTO');
        $this->transaction(300, '2026-12-04', 'ACCREDITO FORNITORE PROVA');
        $this->transaction(400, '2026-12-05', attributes: ['is_internal_transfer' => true]);

        $movements = app(PartyMovements::class)->received();

        $this->assertSame(['Cliente Prova Srl', 'Rossi Impianti Srl', 'SCONOSCIUTO SPA', 'Altri accrediti'], $movements->pluck('name')->all());
        $this->assertSame([[30], [10], [], []], $movements->pluck('days')->all());
    }

    public function test_sent_transfers_separate_paid_pending_and_unverified(): void
    {
        $wages = ExpenseCategory::query()->where('is_fixed_cost', true)->firstOrFail();
        $this->contact('Officina Prova', ['role' => 'fornitore']);
        $this->invoice(['number' => 'R1', 'direction' => Invoice::RECEIVED, 'contactId' => $this->contact('Mario Rossi')->id, 'totalCents' => 5000, 'issuedOn' => CarbonImmutable::parse('2026-11-10')]);
        $this->transaction(-5000, '2026-12-10', 'VS DISP. TELEMATICHE DIFTT MARIO ROSSI');
        $this->transfer(5000);
        $this->transaction(-600, '2026-12-12', 'VS DISP OFFICINA PROVA');
        $this->transaction(-700, '2026-12-13', 'VS DISP. TELEMATICHE DIFTT STUDIO TECNICO BLU ACCONTO');
        $this->transaction(-800, '2026-12-14', 'BONIFICO STIPENDI', attributes: ['expense_category_id' => $wages->id]);
        $this->transaction(-900, '2026-12-15', 'F24 TELEMATICO');
        $this->transfer(1000, '2026-12-20', ['beneficiary_name' => 'In Attesa']);
        $this->transfer(1100, '2026-11-20', ['beneficiary_name' => 'Vecchio']);
        app(TransactionMatching::class)->relinkTransfers();

        $movements = app(PartyMovements::class)->sent(withPending: true)->keyBy('name');

        $this->assertEqualsCanonicalizing(['Mario Rossi', 'Officina Prova', 'STUDIO TECNICO BLU', 'In Attesa', 'Vecchio'], $movements->keys()->all());
        $this->assertSame([['R1'], [30]], [$movements['Mario Rossi']->invoices, $movements['Mario Rossi']->days]);
        $this->assertSame([true, false], [$movements['In Attesa']->isPending, $movements['Vecchio']->isPending]);
        $this->assertSame([false, true], [$movements['In Attesa']->isUnverified, $movements['Vecchio']->isUnverified]);
    }

    public function test_a_name_opens_its_movements_and_receipts(): void
    {
        $this->transaction(12345, '2026-12-01', 'Da ROSSI SPA; SALDO CANTIERE NORD');
        $transfer = $this->transfer(5000, attributes: ['description' => 'Acconto cantiere', 'bank_transaction_id' => $this->transaction(-5000, '2026-12-10', 'VS DISP')->id]);
        $media = $transfer->media()->create(['file_path' => 'bank_transfers_media/r.pdf', 'file_name' => 'r.pdf', 'mime_type' => 'application/pdf', 'size' => 1]);

        Livewire::actingAs($this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS))->test(AnalysisTab::class)
            ->assertSee('ROSSI SPA')->assertSee("123,45\u{00A0}€")->assertDontSee('SALDO CANTIERE NORD')
            ->call('openDetail', 'ROSSI SPA')->assertSee('SALDO CANTIERE NORD')
            ->call('show', 'fornitori')->assertSet('detail', null)->assertSee('Mario Rossi')
            ->call('openDetail', 'Mario Rossi')->assertSee('Acconto cantiere')->assertSee(route('media.download', $media))
            ->call('openDetail', null)->assertDontSee('Acconto cantiere')
            ->call('show', 'spese')->call('openDetail', 'Collaboratori e fornitori')->assertSee('VS DISP');
    }

    public function test_the_period_can_be_chosen(): void
    {
        $old = $this->statement(attributes: ['file_name' => 'vecchio.csv', 'period_from' => '2025-06-01', 'period_to' => '2026-03-31']);
        $last = $this->statement(attributes: ['period_from' => '2026-12-01', 'period_to' => '2026-12-20']);
        $this->transaction(100, '2025-06-01', 'Da ANNO SCORSO; X', $old);
        $this->transaction(300, '2026-03-05', 'Da MARZO; X', $old);
        $this->transaction(200, '2026-12-05', 'Da ULTIMO; X', $last);
        $tab = Livewire::actingAs($this->admin())->test(AnalysisTab::class);

        $names = fn () => array_column($tab->viewData('report')->parties, 'name');
        $tab->assertSet('period', 'ultimo')->assertSet('from', '2026-12-01')->assertSet('to', '2026-12-20');
        $this->assertSame(['ULTIMO'], $names());

        foreach (['tutto' => ['MARZO', 'ULTIMO', 'ANNO SCORSO'], 'anno' => ['MARZO', 'ULTIMO'], 'scorso' => ['ANNO SCORSO']] as $period => $expected) {
            $tab->set('period', $period);
            $this->assertSame($expected, $names(), $period);
        }

        $tab->set('from', '2026-03-01')->assertSet('period', 'date')->set('to', '2026-03-31');
        $this->assertSame(['MARZO'], $names());
        $tab->set('from', '2026-04-01')->assertOk()->assertViewHas('isReversed', true);
        $tab->set('from', 'non-una-data')->set('to', '2026-02-31')->set('period', 'inventato')->set('view', 'inventata')->assertOk();
    }

    public function test_costs_exclude_internal_transfers_and_investments(): void
    {
        $fixed = ExpenseCategory::create(['name' => 'Affitto prova', 'is_fixed_cost' => true]);
        $fund = ExpenseCategory::create(['name' => 'Fondi prova', 'is_investment' => true]);
        $statement = $this->statement(attributes: ['closing_balance' => '900.00', 'closing_on' => '2026-12-26']);
        $this->transaction(-30000, '2026-11-02', statement: $statement, attributes: ['expense_category_id' => $fixed->id]);
        $this->transaction(-60000, '2026-12-26', statement: $statement);
        $this->transaction(-500000, '2026-12-10', statement: $statement, attributes: ['expense_category_id' => $fund->id]);
        $this->transaction(700000, '2026-12-11', statement: $statement, attributes: ['is_internal_transfer' => true]);
        $this->transaction(200000, '2026-12-12', statement: $statement);

        // 900 € con 450 € al mese: 61 giorni; con i soli costi fissi 182
        $tab = Livewire::actingAs($this->admin())->test(AnalysisTab::class)->call('show', 'autonomia')
            ->assertSee('Circa 61 giorni')->assertSee('Circa 182 giorni')->assertSee('Affitto prova')->assertDontSee('Fondi prova')->assertSee('Sono solo 2 mesi');
        $averages = $tab->viewData('averages');
        $this->assertSame([100000, 45000, 15000], [$averages->averageIncome, $averages->averageCosts, $averages->averageFixedCosts]);
    }

    public function test_fixed_costs_are_marked_from_the_table(): void
    {
        $rent = ExpenseCategory::create(['name' => 'Affitto prova']);
        BillingSetting::current()->update(['cash_balance' => '1000.00', 'cash_balance_on' => '2026-12-28']);
        $this->transaction(-30400, '2026-12-26', attributes: ['expense_category_id' => $rent->id]);

        Livewire::actingAs($this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS))->test(AnalysisTab::class)->call('show', 'autonomia')
            ->call('toggleFixedCost', 'Affitto prova', true)->assertForbidden();
        // 1.000 € con 304 € al mese: 100 giorni
        $tab = Livewire::actingAs($this->admin())->test(AnalysisTab::class)->call('show', 'autonomia');
        $this->assertNull($tab->viewData('daysPayingFixed'));
        $tab->call('toggleFixedCost', 'Affitto prova', true)->assertSee('Fino al 07/04/2027')->call('toggleFixedCost', 'Inventato', true);
        $this->assertSame([100, true], [$tab->viewData('daysPayingFixed'), $rent->refresh()->is_fixed_cost]);
        $this->assertDatabaseMissing('expense_categories', ['name' => 'Inventato']);
    }

    public function test_the_withdrawal_compares_taxes_and_months(): void
    {
        $statement = $this->statement(attributes: ['period_from' => '2026-10-01', 'closing_balance' => '50000.00', 'closing_on' => '2026-12-26']);
        foreach (['2026-10-01' => 500000, '2026-11-15' => 100000, '2026-12-26' => 300000] as $day => $cents) {
            $this->transaction($cents, $day, statement: $statement);
        }

        $tab = Livewire::actingAs($this->admin())->test(AnalysisTab::class)->call('show', 'soci');
        foreach (['count' => '1', 'yearly' => '12.000', 'vat' => '22', 'taxes' => '50', 'withholding' => '50', 'reserve' => '0', 'cash' => '20000'] as $field => $value) {
            $tab->set("owners.{$field}", $value);
        }

        // Media 3.000 € al mese: 1.000 bastano senza tasse, con le tasse ne servono 4.000 più IVA sulla differenza
        [$untaxed, $taxed] = $tab->viewData('goal')['scenarios'];
        $this->assertSame([-244000, true, 200000], [$untaxed['missing'], $untaxed['isCovered'], $untaxed['maximumCosts']]);
        $this->assertSame([122000, false, -100000], [$taxed['missing'], $taxed['isCovered'], $taxed['maximumCosts']]);

        $rows = $tab->viewData('cash')['rows'];
        $this->assertSame([['2026-10', 4600000, 'past'], ['2026-11', 4700000, 'past'], ['2026-12', 5000000, 'now'], ['2027-01', 5300000, 'forecast']],
            array_map(fn (array $row) => [$row['month']->format('Y-m'), $row['cents'], $row['kind']], array_slice($rows, 0, 4)));
        $this->assertSame([3000000, 750000], $rows[2]['perOwner']);

        // Entrate più alte portano anche più IVA da versare
        $tab->set('owners.income', '4220');
        $this->assertSame(22000, $tab->viewData('goal')['costs']);
        $this->assertSame([1, '12000.00', '4220.00'], [BillingSetting::current()->owners_count, BillingSetting::current()->owners_net_yearly, BillingSetting::current()->owners_monthly_income]);
    }

    /** Il prelievo dei soci ha il suo permesso; chi può solo guardare prova i numeri senza salvarli */
    public function test_the_withdrawal_needs_its_own_permission(): void
    {
        $this->transaction(100000, '2026-12-26');
        $editor = $this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS, P::TESORERIA_EDIT);
        Livewire::actingAs($editor)->test(AnalysisTab::class)->assertDontSee('Prelievo soci')->call('show', 'soci')->assertSet('view', 'clienti')
            ->set('owners.count', '5')->assertForbidden();

        $before = BillingSetting::current()->owners_count;
        Livewire::actingAs($this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS, P::TESORERIA_SOCI))->test(AnalysisTab::class)->call('show', 'soci')
            ->set('owners.count', '5')->assertSee('Per 5 soci');
        $this->assertSame($before, BillingSetting::current()->owners_count);
    }
}
