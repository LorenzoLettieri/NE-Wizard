<?php

namespace Tests\Feature\Billing;

use App\Models\BankAccount;
use App\Models\BillingSetting;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\RecurringExpense;
use App\Models\User;
use App\Services\Billing\InvoicePayments;
use App\Services\Treasury\TransactionMatching;
use App\Support\Authorization\PermissionCatalog as P;
use App\Support\Billing\BillingTab;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Treasury\BuildsTreasury;

/**
 * Le dodici schede: nomi e ordine scelti da chi le usa, permessi e pagine che si aprono con e senza dati.
 */
class BillingTabsTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    private const LABELS = [
        'Importa', 'Emesse', 'Ricevute', 'Scadenze fatture', 'Entrate e uscite', 'Voci ricorrenti',
        'Movimenti banca', 'Bonifici', 'Analisi', 'Fatturato e costi', 'Rubrica', 'Dati azienda',
    ];

    /** Testo che si legge solo nei movimenti della banca */
    private const SECRET = 'STIPENDIO RISERVATO ROSSI';

    public static function tabs(): array
    {
        return collect(BillingTab::cases())->mapWithKeys(fn (BillingTab $tab) => [$tab->label() => [$tab]])->all();
    }

    public static function views(): array
    {
        $views = [];

        foreach (['clienti', 'fornitori', 'spese', 'autonomia', 'soci'] as $view) {
            $views["analisi {$view}"] = [\App\Livewire\Billing\AnalysisTab::class, $view];
        }

        foreach (['elenco', 'fatti', 'ricevuti'] as $view) {
            $views["bonifici {$view}"] = [\App\Livewire\Billing\TransfersTab::class, $view];
        }

        return $views;
    }

    public function test_tabs_have_the_names_and_the_order_of_the_client(): void
    {
        $this->actingAs($this->admin())->get(route('fatturazione.tab', BillingTab::Issued))
            ->assertOk()
            ->assertSeeInOrder(array_map(fn (string $label) => ">{$label}</a>", self::LABELS), false)
            ->assertSee('Apri il manuale');
    }

    public function test_the_tabs_bar_shows_only_inside_the_module(): void
    {
        $bar = 'aria-label="Schede della Fatturazione"';
        $this->actingAs($this->admin());

        $this->get(BillingTab::Dues->url())->assertSee($bar, false);
        $this->get(route('fatturazione.impostazioni'))->assertSee($bar, false)->assertDontSee('Apri il manuale');
        $this->get(route('profile'))->assertOk()->assertDontSee($bar, false);
    }

    #[DataProvider('tabs')]
    public function test_every_tab_opens_without_data(BillingTab $tab): void
    {
        $this->actingAs($this->admin())->get($tab->url())->assertOk()->assertSee('aria-current="page"', false);
    }

    #[DataProvider('tabs')]
    public function test_every_tab_opens_with_data(BillingTab $tab): void
    {
        $this->seedEverything();
        $this->actingAs($this->admin())->get($tab->url())->assertOk();
    }

    #[DataProvider('views')]
    public function test_every_view_opens_with_and_without_data(string $component, string $view): void
    {
        $this->actingAs($this->admin());
        \Livewire\Livewire::test($component)->call('show', $view)->assertOk()->assertSet('view', $view);
        $this->seedEverything();
        \Livewire\Livewire::test($component)->call('show', $view)->assertOk()->assertSet('view', $view);
    }

    public function test_invoices_permission_opens_only_the_tabs_without_bank_data(): void
    {
        $this->seedEverything();
        $user = $this->userWith(P::FATTURE_ACCESS);
        $open = [BillingTab::Issued, BillingTab::Received, BillingTab::Dues, BillingTab::Year, BillingTab::Contacts];

        $this->assertSame($open, BillingTab::openTo($user));

        foreach (BillingTab::cases() as $tab) {
            $response = $this->actingAs($user)->get($tab->url());

            if (! in_array($tab, $open, true)) {
                $response->assertForbidden();

                continue;
            }

            $response->assertOk()->assertDontSee(self::SECRET)->assertDontSee(self::IBAN)->assertDontSee('IT60 X054')
                ->assertDontSee('Bonifici ricevuti: ');
        }
    }

    public function test_first_page_is_the_first_tab_the_user_can_open(): void
    {
        $this->actingAs($this->admin())->get(route('fatturazione'))->assertRedirect(BillingTab::Import->url());
        $this->actingAs($this->userWith(P::FATTURE_ACCESS))->get(route('fatturazione'))->assertRedirect(BillingTab::Issued->url());
        $this->actingAs(User::factory()->create())->get(route('fatturazione'))->assertForbidden();
        $this->actingAs($this->admin())->get('/fatturazione/altro')->assertNotFound();
    }

    public function test_treasury_permission_without_invoices_opens_nothing(): void
    {
        $user = $this->userWith(P::TESORERIA_ACCESS, P::TESORERIA_EDIT);

        foreach (BillingTab::cases() as $tab) {
            $this->actingAs($user)->get($tab->url())->assertForbidden();
        }
    }

    public function test_menu_has_one_entry_for_the_module(): void
    {
        $this->actingAs($this->userWith(P::FATTURE_ACCESS))->get(BillingTab::Issued->url())
            ->assertSee('href="'.route('fatturazione').'">Fatturazione</a>', false)
            ->assertDontSee('Conti e tipi di spesa');
        $this->actingAs($this->admin())->get(route('fatturazione.impostazioni'))->assertOk()->assertSee('Conti e tipi di spesa');
    }

    private function seedEverything(): void
    {
        BillingSetting::current()->update(['company_name' => 'Azienda Prova Srl', 'vat_number' => '01234567897', 'iban' => self::IBAN, 'cash_balance' => '1000', 'cash_balance_on' => '2026-12-28']);
        $supplier = $this->contact('Fornitore Prova Srl', ['role' => 'fornitore', 'iban' => self::IBAN]);
        $collected = $this->invoice(['number' => '1/A', 'issuedOn' => \Carbon\CarbonImmutable::parse('2026-10-01')]);
        $this->invoice(['number' => '3/A', 'issuedOn' => \Carbon\CarbonImmutable::parse('2026-11-01')]);
        $this->invoice(['number' => 'NC1', 'documentType' => Invoice::CREDIT_NOTE_TYPE, 'totalCents' => 5000]);
        $this->invoice(['number' => '9', 'direction' => Invoice::RECEIVED, 'contactId' => $supplier->id, 'totalCents' => 30000]);

        $this->statement(BankAccount::firstOrCreate(['name' => 'Conto Prova'], ['iban' => self::OTHER_IBAN]), ['period_from' => '2026-10-01', 'closing_balance' => '5000', 'closing_on' => '2026-12-20']);
        $salaries = ExpenseCategory::query()->where('name', 'Stipendi')->value('id');
        $income = $this->transaction(100000, '2026-11-15', 'Da CLIENTE PROVA SRL; saldo fattura 1/A');
        $this->transaction(-80000, '2026-11-27', self::SECRET, attributes: ['expense_category_id' => $salaries]);
        $this->transaction(-90000, '2026-12-20', 'F24 ACCISE');
        app(InvoicePayments::class)->collectFromBank($collected->dues->first(), $income);

        $this->transfer(30000, '2026-12-05', ['beneficiary_name' => 'Fornitore Prova Srl', 'iban' => self::IBAN, 'bank_transaction_id' => $this->transaction(-30000, '2026-12-05', 'VS DISP TELEMATICHE')->id]);
        $this->transfer(12000, '2026-12-27', ['beneficiary_name' => 'Mario Bianchi']);
        RecurringExpense::create(['name' => 'Affitto ufficio', 'amount' => '700', 'day_of_month' => 5]);
        app(TransactionMatching::class);
    }
}
