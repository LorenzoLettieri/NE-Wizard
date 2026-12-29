<?php

namespace Tests\Feature\Treasury;

use App\Models\BankStatement;
use App\Models\BankTransaction;
use App\Models\BillingSetting;
use App\Models\ExpenseCategory;
use App\Models\RecurringExpense;
use App\Services\Billing\BillingException;
use App\Services\Treasury\AccountBalances;
use App\Services\Treasury\ExpenseCategorizer;
use App\Services\Treasury\StatementImport;
use App\Services\Treasury\StatementImportOptions;
use App\Services\Treasury\TransactionMatching;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\BuildsInvoices;

class StatementImportTest extends BillingTestCase
{
    use BuildsInvoices;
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

        // Il saldo della banca resta, la giacenza cambia solo se lo si sceglie
        $this->assertSame(150000, app(AccountBalances::class)->fromBank()['cents']);
        $this->assertNull(BillingSetting::current()->cash_balance);
        $this->assertNull($result['balanceOn']);
    }

    public function test_reimporting_the_same_file_creates_nothing(): void
    {
        $csv = $this->csv([['02/12/2026', 'Uno', '-10,00'], ['02/12/2026', 'Due', '-10,00']]);
        $this->import($csv);

        $plan = $this->analyze($csv);
        $this->assertSame([true, true], array_column($plan['lines'], 'isDuplicate'));

        $this->assertSame(0, $this->import($csv)['transactions']);
        $this->assertSame([2, 1], [BankTransaction::count(), BankStatement::count()]);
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

    public function test_transfers_between_own_accounts_are_marked_with_their_twin(): void
    {
        BillingSetting::current()->update(['company_name' => 'Azienda Prova Srl']);
        $this->import($this->csv([
            ['02/12/2026', 'VS DISP GIROCONTO', '-300,00'],
            ['02/12/2026', 'Da AZIENDA PROVA S.R.L. giro', '300,00'],
            ['02/12/2026', 'Da CLIENTE saldo', '400,00'],
        ]));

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

    /** Importi tutti senza segno: la persona scambia dare e avere riga per riga */
    public function test_rows_are_skipped_and_flipped(): void
    {
        $csv = $this->csv([['02/12/2026', 'Uno', '10,00'], ['03/12/2026', 'Due', '20,00'], ['04/12/2026', 'Tre', '30,00']]);
        $this->assertTrue($this->analyze($csv)['statement']->signsUnknown);

        $this->import($csv, new StatementImportOptions($this->account()->id, skipped: [2], flipped: [1]));

        $this->assertSame([1000, -2000], BankTransaction::orderBy('id')->get()->map(fn (BankTransaction $transaction) => $transaction->cents())->all());
        // La riga scambiata c'è già anche se nel file è senza segno
        $this->assertSame([true, true, false], array_column($this->analyze($csv)['lines'], 'isDuplicate'));
    }

    /** @return array<string, array{string}> */
    public static function refusedFiles(): array
    {
        return [
            'colonne sconosciute' => ["Quando;Cosa;Quanto\n02/12/2026;Spesa;-10,00"],
            'date future' => ["Data;Descrizione;Importo\n02/12/2027;Uno;-10,00"],
            'vuoto' => [''],
        ];
    }

    #[DataProvider('refusedFiles')]
    public function test_unusable_files_are_refused(string $csv): void
    {
        $this->expectException(BillingException::class);
        $this->analyze($csv);
    }

    public function test_the_balance_updates_the_cash_when_chosen(): void
    {
        $result = $this->import($this->csv([['02/12/2026', 'Uno', '-10,00']]), new StatementImportOptions($this->account()->id, balanceCents: 5000));

        $settings = BillingSetting::current();
        $this->assertSame(['50.00', '2026-12-02', '2026-12-02'], [$settings->cash_balance, $settings->cash_balance_on->toDateString(), $result['balanceOn']]);
    }

    public function test_deleting_a_statement_reopens_what_it_had_paid(): void
    {
        $invoice = $this->invoice(['number' => '12']);
        $rent = RecurringExpense::create(['name' => 'Affitto', 'amount' => '500.00']);
        $csv = $this->csv([['02/12/2026', 'Fattura 12', '1.000,00'], ['03/12/2026', 'Affitto', '-500,00']]);
        $links = app(TransactionMatching::class)->suggestLinks($this->analyze($csv)['lines']);
        $this->assertSame(['f'.$invoice->dues->sole()->id, 'v'.$rent->id], $links);

        $this->assertSame(2, $this->import($csv, new StatementImportOptions($this->account()->id, links: $links))['linked']);
        $month = CarbonImmutable::parse('2026-12-01');
        $this->assertSame(0, $this->residual($invoice->fresh()));
        $this->assertTrue($rent->fresh()->isPaidIn($month));

        app(StatementImport::class)->delete(BankStatement::sole());

        $this->assertSame(100000, $this->residual($invoice->fresh()));
        $this->assertFalse($rent->fresh()->isPaidIn($month));
        $this->assertSame(0, BankTransaction::count());
    }

    private function importOptions(): StatementImportOptions
    {
        return new StatementImportOptions($this->account()->id);
    }

    private function analyze(string $csv, ?StatementImportOptions $options = null): array
    {
        return app(StatementImport::class)->analyze($this->file($csv), ($options ?? $this->importOptions())->accountId);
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
