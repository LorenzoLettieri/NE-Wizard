<?php

namespace Tests\Feature\Treasury;

use App\Livewire\LateCostSummary;
use App\Livewire\LateInterestRatesManager;
use App\Livewire\OwnersWithdrawalSimulator;
use App\Livewire\TreasuryStats;
use App\Models\BillingSetting;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\LateInterestRate;
use App\Services\Billing\InvoicePayments;
use App\Services\Billing\LateCosts;
use App\Services\Treasury\CashAnalysis;
use App\Services\Treasury\TransactionMatching;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\BuildsInvoices;

/** Oggi è il 28/12/2026 */
class TreasuryReportsTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    public function test_late_cost_reads_only_issued_dues_of_the_year(): void
    {
        LateInterestRate::create(['valid_from' => '2026-07-01', 'rate' => '10.00']);
        BillingSetting::current()->update(['inflation_rate' => '2.00']);
        $late = $this->invoice(['number' => 'TARDI', 'totalCents' => 1000000, 'dues' => [$this->line(1000000, '2026-11-01')]]);
        $onTime = $this->invoice(['number' => 'PUNTUALE', 'dues' => [$this->line(100000, '2026-12-01')]]);
        $this->invoice(['number' => 'FUTURA', 'dues' => [$this->line(100000, '2027-01-31')]]);
        $this->invoice(['number' => 'FORNITORE', 'direction' => Invoice::RECEIVED, 'dues' => [$this->line(100000, '2026-11-01')]]);
        $payments = app(InvoicePayments::class);
        $payments->record($late->dues->sole(), 1000000, CarbonImmutable::parse('2026-11-11'));
        $payments->record($onTime->dues->sole(), 100000, CarbonImmutable::parse('2026-12-01'));

        $cost = app(LateCosts::class)->forYear(2026);

        $this->assertSame(['TARDI'], array_column($cost->rows, 'number'));
        $this->assertSame([10, 548, 2740], [$cost->rows[0]['days'], $cost->rows[0]['inflationCents'], $cost->rows[0]['interestCents']]);
        $this->assertSame([], app(LateCosts::class)->forYear(2025)->rows);
    }

    public function test_the_summary_says_which_rates_are_missing(): void
    {
        $this->invoice(['dues' => [$this->line(100000, '2026-11-01')]]);
        $reader = $this->userWith(P::FATTURE_ACCESS);

        Livewire::actingAs($reader)->test(LateCostSummary::class)->assertSee('la mora non è calcolata')->assertSee('manca il tasso')->assertDontSee('Aggiorna i tassi');
        Livewire::actingAs($this->admin())->test(LateCostSummary::class)->assertSee('Aggiorna i tassi');

        LateInterestRate::create(['valid_from' => '2026-01-01', 'rate' => '10.00']);
        Livewire::actingAs($reader)->test(LateCostSummary::class)->assertDontSee('la mora non è calcolata')->assertSee('più di sei mesi');
        $this->actingAs($reader)->get(route('fatture.scadenze'))->assertSee('Quanto costano i ritardi');
        $this->actingAs($reader)->get(route('fatture.scadenze', ['direzione' => 'ricevute']))->assertDontSee('Quanto costano i ritardi');
    }

    public function test_rates_are_managed_in_the_settings(): void
    {
        $manager = Livewire::actingAs($this->admin())->test(LateInterestRatesManager::class)
            ->set(['valid_from' => '2026-07-01', 'rate' => '10.155'])->call('addRate')->assertHasErrors('rate')
            ->set('rate', '10.15')->call('addRate')->assertHasNoErrors()
            ->set(['valid_from' => '2026-07-01', 'rate' => '9'])->call('addRate')->assertHasErrors('valid_from')
            ->set('inflation_rate', '1.5')->call('saveInflation')->assertHasNoErrors();
        $this->assertSame('1.50', BillingSetting::current()->inflation_rate);

        $manager->set('inflation_rate', '')->call('saveInflation')->assertHasNoErrors()->call('deleteRate', LateInterestRate::sole()->id);
        $this->assertSame([null, 0], [BillingSetting::current()->inflation_rate, LateInterestRate::count()]);
    }

    public function test_costs_exclude_internal_transfers_and_investments(): void
    {
        $fixed = ExpenseCategory::create(['name' => 'Affitto prova', 'is_fixed_cost' => true]);
        $fund = ExpenseCategory::create(['name' => 'Fondi prova', 'is_investment' => true]);
        $this->account()->update(['manual_balance' => '900.00', 'manual_balance_on' => '2026-12-31']);
        $this->transaction(-30000, '2026-11-02', attributes: ['expense_category_id' => $fixed->id]);
        $this->transaction(-60000, '2026-12-26');
        $this->transaction(-500000, '2026-12-10', attributes: ['expense_category_id' => $fund->id]);
        $this->transaction(700000, '2026-12-11', attributes: ['is_internal_transfer' => true]);
        $this->transaction(200000, '2026-12-12');

        $averages = app(CashAnalysis::class)->averages();
        $this->assertSame([100000, 45000, 15000], [$averages->averageIncome, $averages->averageCosts, $averages->averageFixedCosts]);

        // 900 € con 450 € al mese: 61 giorni; con i soli costi fissi 182
        Livewire::actingAs($this->admin())->test(TreasuryStats::class)
            ->assertSee('61 giorni')->assertSee('182 giorni')->assertSee('Affitto prova')->assertDontSee('Fondi prova')->assertSee('Ci sono solo 2 mesi');
    }

    public function test_collection_days_come_only_from_matched_movements(): void
    {
        $matched = $this->invoice(['number' => '1', 'issuedOn' => CarbonImmutable::parse('2026-10-01')])->dues->sole();
        $manual = $this->invoice(['number' => '2', 'issuedOn' => CarbonImmutable::parse('2026-01-01')])->dues->sole();
        app(TransactionMatching::class)->match($this->transaction(100000, '2026-11-10'), [$matched->id => 100000]);
        app(InvoicePayments::class)->record($manual, 100000, CarbonImmutable::parse('2026-12-01'));

        $this->assertSame(['average' => 40, 'payments' => 1, 'clients' => [['name' => 'Cliente Prova Srl', 'payments' => 1, 'average' => 40]]], app(CashAnalysis::class)->collectionDays(CarbonImmutable::parse('2025-12-28')));
    }

    public function test_the_report_works_without_data(): void
    {
        Livewire::actingAs($this->admin())->test(TreasuryStats::class)->assertSee('Servono i movimenti della banca');
        Livewire::actingAs($this->admin())->test(OwnersWithdrawalSimulator::class)->assertSee('scrivi tu entrate e uscite')->assertSee('Il saldo del conto non è noto');
    }

    public function test_fixed_costs_are_marked_from_the_report(): void
    {
        $rent = ExpenseCategory::create(['name' => 'Affitto prova']);
        $this->account()->update(['manual_balance' => '1000.00', 'manual_balance_on' => '2026-12-31']);
        $this->transaction(-30400, '2026-12-26', attributes: ['expense_category_id' => $rent->id]);

        Livewire::actingAs($this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS))->test(TreasuryStats::class)
            ->assertSee('Nessun costo fisso')->call('toggleFixed', 'Affitto prova')->assertForbidden();
        // 1.000 € con 304 € al mese: 100 giorni dal 31 dicembre
        Livewire::actingAs($this->admin())->test(TreasuryStats::class)->call('toggleFixed', 'Affitto prova')
            ->assertDontSee('Nessun costo fisso')->assertSee('100 giorni')->assertSee('Fino al 10/04/2027');
        $this->assertTrue($rent->refresh()->is_fixed_cost);
    }

    public function test_the_simulator_compares_taxes_and_months(): void
    {
        $statement = $this->statement(attributes: ['period_from' => '2026-10-01', 'closing_balance' => '50000.00', 'closing_on' => '2026-12-26']);
        foreach (['2026-10-01' => 500000, '2026-11-15' => 100000, '2026-12-26' => 300000] as $day => $cents) {
            $this->transaction($cents, $day, statement: $statement);
        }

        $page = Livewire::actingAs($this->admin())->test(OwnersWithdrawalSimulator::class)
            ->set(['owners_count' => 1, 'owners_net_yearly' => '12000', 'owners_vat_rate' => '22', 'owners_tax_rate' => '50', 'owners_withholding_rate' => '50', 'owners_missing_reserve' => '0', 'owners_minimum_cash' => '20000'])
            ->assertHasNoErrors()->assertSee('Senza tasse di prelievo');
        [$untaxed, $taxed] = array_values($page->viewData('result')['scenarios']);

        // Media 3.000 € al mese: 1.000 bastano senza tasse, con le tasse ne servono 4.000 più IVA sulla differenza
        $this->assertSame([-244000, 100, 200000], [$untaxed['missing'], $untaxed['covered'], $untaxed['maximumCosts']]);
        $this->assertSame([122000, 75, -100000], [$taxed['missing'], $taxed['covered'], $taxed['maximumCosts']]);
        $this->assertSame(['2026-10' => -100000, '2026-11' => 300000, '2026-12' => 100000], $taxed['months']);

        $rows = $page->viewData('cash')['rows'];
        $this->assertSame([['Fine ottobre 2026', 4600000], ['Fine novembre 2026', 4700000], ['Adesso', 5000000]], array_map(fn (array $row) => [$row['label'], $row['cents']], array_slice($rows, 0, 3)));
        $this->assertSame([3000000, 750000], [$rows[2]['untaxed'], $rows[2]['net']]);

        // Entrate più alte portano anche più IVA da versare
        $page->set('monthly_income', '4220');
        $this->assertSame(22000, $page->viewData('result')['costs']);
    }

    public function test_the_simulator_recalculates_and_remembers_the_parameters(): void
    {
        $this->account()->update(['manual_balance' => '50000.00', 'manual_balance_on' => '2026-12-20']);
        $this->transfer(500000, '2026-12-27');

        Livewire::actingAs($this->admin())->test(OwnersWithdrawalSimulator::class)
            ->assertSet('owners_count', 2)
            ->set(['owners_count' => 1, 'owners_net_yearly' => '12000', 'owners_vat_rate' => '22', 'owners_tax_rate' => '0', 'owners_withholding_rate' => '0', 'owners_missing_reserve' => '0', 'monthly_income' => '10000', 'monthly_costs' => '9600'])
            ->assertHasNoErrors()
            // Mancano 600 € al mese più IVA; in cassa 50.000 meno 5.000 di bonifici e 20.000 da lasciare
            ->assertSee("10.732,00\u{00A0}€")->assertSee("25.000,00\u{00A0}€")
            ->call('save')->assertHasNoErrors()
            ->set('owners_withholding_rate', '100')->assertHasErrors('owners_withholding_rate')->assertSee('Correggi i campi')
            ->call('save')->assertHasErrors();

        $this->assertSame([1, '12000.00', '0.00'], [BillingSetting::current()->owners_count, BillingSetting::current()->owners_net_yearly, BillingSetting::current()->owners_withholding_rate]);
    }
}
