<?php

namespace Tests\Feature\Treasury;

use App\Domain\Treasury\StatementColumns;
use App\Models\BankTransaction;
use App\Models\BillingSetting;
use App\Models\ExpenseCategory;
use App\Services\Billing\BillingException;
use App\Services\Treasury\AccountBalances;
use App\Services\Treasury\ExpenseCategorizer;
use App\Services\Treasury\StatementImport;
use App\Services\Treasury\StatementImportOptions;
use Tests\Feature\Billing\BillingTestCase;

class StatementImportTest extends BillingTestCase
{
    use BuildsTreasury;

    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->paths);
        parent::tearDown();
    }

    public function test_imports_movements_and_the_balance_matches_the_bank(): void
    {
        $result = $this->import($this->csv([
            ['02/12/2026', 'STIPENDI DICEMBRE', '-1.500,00'],
            ['05/12/2026', 'Da CLIENTE PROVA', '2.000,00'],
        ], '1.000,00', '1.500,00'));

        $this->assertSame(2, $result['transactions']);
        $salaries = BankTransaction::where('description', 'STIPENDI DICEMBRE')->sole();
        $this->assertSame('Stipendi', $salaries->category->name);
        $this->assertSame('2026-12-02', $salaries->booked_on->toDateString());
        // Le entrate non hanno una categoria di spesa
        $this->assertNull(BankTransaction::incoming()->sole()->expense_category_id);

        $balance = app(AccountBalances::class)->all()->sole();
        $this->assertSame([150000, '2026-12-05', false], [$balance['cents'], $balance['on']->toDateString(), $balance['isManual']]);
    }

    public function test_reimporting_the_same_file_creates_nothing(): void
    {
        $csv = $this->csv([['02/12/2026', 'Uno', '-10,00'], ['02/12/2026', 'Due', '-10,00']]);
        $this->import($csv);

        $plan = $this->analyze($csv);
        $this->assertSame([true, true], array_column($plan['lines'], 'isDuplicate'));

        $this->expectException(BillingException::class);
        $this->import($csv);
    }

    public function test_duplicates_count_repetitions_and_ignore_the_description(): void
    {
        $this->import($this->csv([['02/12/2026', 'Descrizione provvisoria', '-10,00']]));

        // Due spese uguali nello stesso giorno: una c'è già, l'altra è nuova
        $csv = $this->csv([['02/12/2026', 'Descrizione definitiva', '-10,00'], ['02/12/2026', 'Seconda spesa', '-10,00']]);

        $this->assertSame([true, false], array_column($this->analyze($csv)['lines'], 'isDuplicate'));
        $this->assertSame(1, $this->import($csv)['transactions']);
        $this->assertSame(2, BankTransaction::count());
    }

    public function test_the_user_can_force_a_probable_duplicate(): void
    {
        $csv = $this->csv([['02/12/2026', 'Caffè', '-10,00']]);
        $this->import($csv);

        $this->import($csv, new StatementImportOptions($this->account()->id, forced: [0]));

        $this->assertSame(2, BankTransaction::count());
    }

    public function test_the_same_movement_in_another_account_is_not_a_duplicate(): void
    {
        $csv = $this->csv([['02/12/2026', 'Uno', '-10,00']]);
        $this->import($csv);
        $this->import($csv, new StatementImportOptions($this->account('Secondo conto')->id));

        $this->assertSame(2, BankTransaction::count());
    }

    public function test_nothing_is_written_when_the_data_changed_after_the_preview(): void
    {
        $csv = $this->csv([['02/12/2026', 'Uno', '-10,00']]);
        $hash = $this->analyze($csv)['hash'];
        $this->import($csv);

        $this->assertNull(app(StatementImport::class)->apply($this->file($csv), 'x.csv', $this->importOptions(), $hash));
        $this->assertSame(1, BankTransaction::count());
    }

    public function test_amounts_without_sign_require_a_choice(): void
    {
        $csv = $this->csv([['02/12/2026', 'Uno', '10,00'], ['03/12/2026', 'Due', '20,00']]);
        $plan = $this->analyze($csv);

        $this->assertTrue($plan['needsDirection']);
        $this->assertNull(app(StatementImport::class)->apply($this->file($csv), 'x.csv', $this->importOptions(), $plan['hash']));

        $this->import($csv, new StatementImportOptions($this->account()->id, allOutgoing: true));
        $this->assertSame(-3000, BankTransaction::all()->sum(fn ($transaction) => $transaction->cents()));
    }

    public function test_columns_are_asked_when_the_header_is_not_recognised(): void
    {
        $csv = "Quando;Cosa;Quanto\n02/12/2026;Spesa;-10,00";
        $plan = $this->analyze($csv);

        $this->assertTrue($plan['needsColumns']);
        $this->assertSame(['Quando', 'Cosa', 'Quanto'], $plan['sample'][0]);

        $options = new StatementImportOptions($this->account()->id, new StatementColumns(-1, 0, [1], amount: 2));
        $this->assertSame(1, $this->import($csv, $options)['transactions']);
    }

    public function test_future_dates_are_refused(): void
    {
        $this->assertNotNull($this->analyze($this->csv([['02/12/2027', 'Uno', '-10,00']]))['fatal']);
    }

    public function test_a_balance_written_by_hand_is_used_when_the_file_has_none(): void
    {
        $this->import($this->csv([['02/12/2026', 'Uno', '-10,00']]), new StatementImportOptions($this->account()->id, closingCents: 5000));

        $this->assertSame(5000, app(AccountBalances::class)->total()['cents']);
    }

    public function test_balance_adds_later_movements_and_falls_back_to_the_manual_one(): void
    {
        $account = $this->account('Conto Prova', ['manual_balance' => '100.00', 'manual_balance_on' => '2026-12-01']);
        $this->statement($account);
        $this->transaction(-2500, '2026-12-01');
        $this->transaction(-3000, '2026-12-02');

        $balance = app(AccountBalances::class)->all()->sole();
        $this->assertSame([7000, true], [$balance['cents'], $balance['isManual']]);

        $this->statement($account, ['closing_balance' => '500.00', 'closing_on' => '2026-12-01']);
        $this->assertSame(47000, app(AccountBalances::class)->total()['cents']);
    }

    public function test_accounts_without_any_balance_are_reported_as_unknown(): void
    {
        $this->account();

        $this->assertSame(['cents' => null, 'on' => null, 'unknown' => 1], app(AccountBalances::class)->total());
    }

    public function test_transfers_between_own_accounts_are_marked_with_their_twin(): void
    {
        BillingSetting::current()->update(['company_name' => 'Azienda Prova Srl']);
        $result = $this->import($this->csv([
            ['02/12/2026', 'VS DISP GIROCONTO', '-300,00'],
            ['02/12/2026', 'Da AZIENDA PROVA S.R.L. giro', '300,00'],
            ['02/12/2026', 'Da CLIENTE saldo', '400,00'],
        ]));

        $this->assertSame(2, $result['internal']);
        $this->assertSame(2, BankTransaction::where('is_internal_transfer', true)->whereNull('expense_category_id')->count());
    }

    public function test_the_iban_of_another_own_account_marks_an_internal_transfer(): void
    {
        $this->account('Secondo conto', ['iban' => self::IBAN]);
        $this->import($this->csv([['02/12/2026', 'BONIFICO A IT60 X054 2811 1010 0000 0123 456', '-300,00']]));

        $this->assertTrue(BankTransaction::sole()->is_internal_transfer);
    }

    public function test_rules_do_not_change_categories_already_assigned(): void
    {
        $manual = ExpenseCategory::create(['name' => 'Scelta a mano']);
        $assigned = $this->transaction(-100, description: 'F24 ACCISE', attributes: ['expense_category_id' => $manual->id]);
        $missing = $this->transaction(-200, description: 'f24 contributi');
        $income = $this->transaction(300, description: 'Rimborso F24');

        $this->assertSame(1, app(ExpenseCategorizer::class)->categorizeMissing());
        $this->assertSame($manual->id, $assigned->refresh()->expense_category_id);
        $this->assertSame('Tasse e contributi (F24)', $missing->refresh()->category->name);
        $this->assertNull($income->refresh()->expense_category_id);
    }

    private function importOptions(): StatementImportOptions
    {
        return new StatementImportOptions($this->account()->id);
    }

    private function analyze(string $csv, ?StatementImportOptions $options = null): array
    {
        return app(StatementImport::class)->analyze($this->file($csv), $options ?? $this->importOptions());
    }

    private function import(string $csv, ?StatementImportOptions $options = null): array
    {
        $options ??= $this->importOptions();
        $result = app(StatementImport::class)->apply($this->file($csv), 'conto.csv', $options, $this->analyze($csv, $options)['hash'], $this->admin());
        $this->assertNotNull($result);

        return $result;
    }

    private function file(string $content): string
    {
        $this->paths[] = $path = (string) tempnam(sys_get_temp_dir(), 'conto');
        file_put_contents($path, $content);

        return $path;
    }
}
