<?php

namespace Tests\Feature\Treasury;

use App\Domain\Billing\Cents;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\Media;
use App\Models\PlannedExpense;
use App\Models\RecurringExpense;
use App\Services\Treasury\AccountBalances;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Billing\BillingTestCase;

class PrototypeImportTest extends BillingTestCase
{
    use BuildsTreasury;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Media::PRIVATE_DISK);
        $this->file = tempnam(sys_get_temp_dir(), 'prototipo');
        Company::create(['name' => 'Impresa Uno']);
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_everything_reaches_its_table(): void
    {
        $this->import()->expectsOutputToContain('Importazione completata')->assertSuccessful();

        $settings = BillingSetting::current();
        $this->assertSame(['Azienda Prova Srl', '1.50', 3, '30000.00', '28.82', '0.00'], [$settings->company_name, $settings->inflation_rate, $settings->owners_count, $settings->owners_net_yearly, $settings->owners_tax_rate, $settings->owners_missing_reserve]);

        $client = BillingContact::query()->where('name', 'Cliente Uno Srl')->sole();
        $this->assertSame(['entrambi', self::OTHER_IBAN, 'Impresa Uno'], [$client->role, $client->iban, $client->company->name]);
        $this->assertSame(0, BillingContact::query()->where('name', 'Cliente Reti Alfa S.p.A.')->count(), 'gli esempi non si importano');

        $first = $this->issued('1/A');
        $this->assertSame(['1000.00', '220.00', '1220.00', '22', 'prototipo'], [$first->taxable_amount, $first->vat_amount, $first->total_amount, $first->vat_code, $first->source]);
        $this->assertSame(['2026-10-31', '2026-11-15'], [$first->dues->sole()->due_on->toDateString(), $first->dues->sole()->expected_on->toDateString()]);
        $this->assertNull($this->issued('M7')->taxable_amount);
        $this->assertSame(0, Invoice::query()->where('number', '9/2026')->count(), 'le prove di Nuova fattura non si importano');

        $account = BankAccount::query()->where('name', 'Conto principale')->sole();
        $this->assertSame([self::IBAN, '2026-11-01'], [$account->iban, $account->statements()->sole()->period_from->toDateString()]);
        $this->assertSame(900000, app(AccountBalances::class)->fromBank()['cents']);

        $transfer = BankTransfer::sole();
        $this->assertSame(['TRN123', false, $client->id], [$transfer->reference, $transfer->count_in_forecast, $transfer->billing_contact_id]);
        $this->assertSame(['Saldo', false], [$transfer->description, $transfer->payee_mismatch]);
        Storage::disk(Media::PRIVATE_DISK)->assertExists($transfer->media()->sole()->file_path);

        $this->assertSame([['Notaio', true], ['Portatile', true]], PlannedExpense::query()->orderBy('planned_on')->get()->map(fn ($expense) => [$expense->description, $expense->is_counted])->all());
    }

    public function test_links_become_payments_without_inventing_money(): void
    {
        $this->import()->expectsOutputToContain('La fattura 1/A del 01/11/2026 è già registrata')->assertSuccessful();

        // Un movimento da 1.720 € su due fatture da 1.220 € e 500 €
        $this->assertSame([0, 0], [$this->residual('1/A'), $this->residual('2/A')]);
        // Come nel prototipo, una fattura segnata incassata lo è per intero anche con un acconto di 500 € su 1.000 €
        $this->assertSame(0, $this->residual('3/A'));
        // Incassata senza movimento: pagamento senza data
        $payment = $this->issued('M7')->dues->sole()->payments->sole();
        $this->assertSame(['manuale', null, '300.00'], [$payment->source, $payment->paid_on, $payment->amount]);
        // Nota di credito da 100 € su 800 €
        $this->assertSame(70000, $this->residual('4/A'));
        // La fattura ricevuta cita il codice del bonifico che la paga
        $received = Invoice::query()->where('direction', Invoice::RECEIVED)->where('number', 'F-1')->sole();
        $this->assertSame(['1100.00', '1000.00', BankTransfer::sole()->id], [$received->total_amount, $received->payable_amount, $received->bank_transfer_id]);
    }

    public function test_recurring_expenses_are_rebuilt_month_by_month(): void
    {
        $this->import()->assertSuccessful();

        $rent = RecurringExpense::query()->where('name', 'Affitto')->sole();
        $this->assertSame([120050, 5], [$rent->cents(), $rent->day_of_month]);
        $months = fn (RecurringExpense $expense, string $check): array => array_map(fn (string $month) => $expense->{$check}(CarbonImmutable::parse($month)), ['2026-09-01', '2026-10-01', '2026-11-01', '2027-01-01']);
        // Spento a ottobre, riacceso a novembre e pagato con un movimento
        $this->assertSame([true, false, true, true], $months($rent, 'isActiveIn'));
        $this->assertSame([false, false, true, false], $months($rent, 'isPaidIn'));
        $this->assertSame($rent->id, BankTransaction::query()->where('description', 'AFFITTO')->sole()->recurring_expense_id);

        // Spento da novembre e mai riacceso
        $this->assertSame([true, true, false, false], $months(RecurringExpense::query()->where('name', 'Leasing')->sole(), 'isActiveIn'));
        $this->assertSame(2, RecurringExpense::count());
    }

    /** Criterio di accettazione: i totali coincidono, salvo le differenze elencate */
    public function test_totals_match_the_backup(): void
    {
        $this->import()->assertSuccessful();

        // La seconda 1/A dello stesso anno è un doppione: resta fuori ed è elencata
        $issued = Invoice::query()->where('direction', Invoice::ISSUED)->invoicesOnly()->get();
        $this->assertSame(122000 + 50000 + 100000 + 80000 + 30000, $issued->sum(fn ($invoice) => Cents::from($invoice->total_amount)));
        $this->assertSame([222000, -100000 - 120050], [
            BankTransaction::query()->incoming()->get()->sum(fn ($transaction) => $transaction->cents()),
            BankTransaction::query()->outgoing()->get()->sum(fn ($transaction) => $transaction->cents()),
        ]);
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->import(dryRun: true)->expectsOutputToContain('non è stato scritto nulla')->assertSuccessful();

        $this->assertSame([0, 0, 0, 0, 0], [BillingContact::count(), Invoice::count(), BankAccount::count(), RecurringExpense::count(), Media::count()]);
        $this->assertSame([], Storage::disk(Media::PRIVATE_DISK)->allFiles());
    }

    public function test_it_refuses_to_run_twice_or_on_other_files(): void
    {
        $this->import()->assertSuccessful();
        $dues = InvoiceDue::count();
        $this->import()->expectsOutputToContain('contiene già dei dati')->assertFailed();
        $this->assertSame($dues, InvoiceDue::count());

        file_put_contents($this->file, '{"formato":"altro"}');
        $this->artisan('fatturazione:import-prototype', ['file' => $this->file])->expectsOutputToContain('non è una copia')->assertFailed();
        file_put_contents($this->file, 'non json');
        $this->artisan('fatturazione:import-prototype', ['file' => $this->file])->assertFailed();
        $this->artisan('fatturazione:import-prototype', ['file' => $this->file.'-assente'])->assertFailed();
    }

    public function test_broken_rows_are_listed_and_never_stop_the_import(): void
    {
        $data = $this->backup();
        $data['dati']['em'][] = ['id' => 90, 'num' => 'X', 'data' => 'ieri', 'ext' => ['tot' => 'mille']];
        $data['dati']['bk']['mv'][] = ['d' => '2026-02-31', 't' => ['strano'], 'c' => 5];
        $data['dati']['bk']['mv'][] = ['d' => '2026-11-10', 't' => 'collegato a nulla', 'c' => 500, 'lk' => 'f999', 'im' => 40];
        $data['dati']['bon'][] = 'testo';
        $data['dati']['cs']['voci'][] = ['id' => 9, 'n' => 'Senza importo', 'p' => ''];
        $data['pdf']['30'] = base64_encode('<script>non è un pdf</script>');

        $this->import($data)->expectsOutputToContain('Collegamenti da rivedere')->assertSuccessful();
        $this->assertSame(0, Media::count());
        // Una voce senza importo resta, da completare
        $this->assertNull(RecurringExpense::query()->where('name', 'Senza importo')->sole()->amount);
    }

    private function import(?array $data = null, bool $dryRun = false)
    {
        file_put_contents($this->file, json_encode($data ?? $this->backup()));

        return $this->artisan('fatturazione:import-prototype', ['file' => $this->file, '--dry-run' => $dryRun]);
    }

    private function issued(string $number): Invoice
    {
        return Invoice::query()->where('direction', Invoice::ISSUED)->invoicesOnly()->where('number', $number)->sole();
    }

    private function residual(string $number): int
    {
        return $this->issued($number)->dues->sole()->residualCents();
    }

    /** Copia inventata con i casi che il prototipo produce davvero */
    private function backup(): array
    {
        $issued = fn (int $id, string $number, int $taxable, int $vat, array $more = []) => $more + [
            'id' => $id, 'cid' => 10, 'cli' => ['id' => 10, 'nome' => 'Cliente Uno Srl'], 'tipo' => 'TD01', 'num' => $number, 'data' => '2026-09-01', 'gg' => '60',
            'scad' => '2026-10-31', 'cau' => 'Lavori', 'rif' => '', 'split' => false, 'cod' => '22', 'stato' => 'Gestionale', 'righe' => [],
            'ext' => ['imp' => $taxable, 'iva' => $vat, 'tot' => $taxable + $vat, 'pag' => $taxable + $vat], 'inc' => false,
        ];

        return ['formato' => 'newizard-fatturazione-1', 'del' => '2026-12-10T08:00:00.000Z', 'pdf' => ['30' => base64_encode('%PDF-1.4 ricevuta')], 'dati' => [
            'az' => ['nome' => 'Azienda Prova Srl', 'piva' => '01234567897', 'cf' => '', 'iban' => self::IBAN],
            'rub' => [
                ['id' => 1, 'nome' => 'Cliente Reti Alfa S.p.A.', 'ruolo' => 'Cliente'],
                ['id' => 10, 'nome' => 'Cliente Uno Srl', 'ruolo' => 'Entrambi', 'piva' => '11111111115', 'iban' => self::OTHER_IBAN, 'impresa' => 'impresa uno', 'pr' => 'rm'],
                ['id' => 11, 'nome' => 'Studio Due', 'ruolo' => 'Fornitore', 'piva' => '22222222220', 'iban' => 'IT00', 'impresa' => 'Sconosciuta'],
            ],
            'em' => [
                $issued(20, '1/A', 100000, 22000, ['inc' => true, 'prev' => '2026-11-15']),
                $issued(21, '2/A', 50000, 0, ['inc' => true, 'cod' => 'N6.3']),
                $issued(22, '3/A', 100000, 0, ['inc' => true]),
                $issued(23, '4/A', 80000, 0),
                $issued(24, '4/A', 10000, 0, ['tipo' => 'TD04', 'rif' => '4/A', 'data' => '2026-09-10', 'scad' => '']),
                $issued(25, '1/A', 50000, 0, ['data' => '2026-11-01']),
                ['id' => 26, 'cid' => 10, 'num' => '9/2026', 'data' => '2026-12-01', 'tipo' => 'TD01', 'righe' => [['d' => 'Prova', 'q' => '1', 'p' => '1500', 'i' => '22']], 'stato' => 'Pronta'],
            ],
            'ri' => [
                ['id' => 27, 'piva' => '22222222220', 'nome' => 'Studio Due', 'num' => 'F-1', 'data' => '2026-11-05', 'tot' => 110000, 'netto' => 100000, 'tipo' => 'TD06', 'scad' => '2026-12-05', 'trn' => 'TRN123', 'file' => 'f1.xml'],
                ['id' => 28, 'piva' => '33333333330', 'nome' => 'Fornitore Nuovo', 'num' => 'F-2', 'data' => '2026-11-06', 'tot' => 5000, 'tipo' => 'TD01', 'file' => 'f2.xml'],
                ['id' => 3, 'piva' => '22222222220', 'nome' => 'Materiali Ottici Beta S.r.l.', 'num' => '118/A', 'data' => '2026-12-04', 'tot' => 36600, 'tipo' => 'TD01', 'file' => 'esempio.xml'],
            ],
            'bon' => [['id' => 30, 'nome' => 'Cliente Uno Srl', 'iban' => self::OTHER_IBAN, 'imp' => 100000, 'data' => '2026-11-20', 'trn' => 'TRN123', 'cau' => 'Saldo', 'stato' => 'Eseguito', 'vop' => 'Corrisponde', 'no' => true]],
            'bk' => [
                'im' => [['id' => 40, 'file' => 'novembre.xlsx', 'il' => '2026-12-01', 'da' => '2026-11-01', 'a' => '2026-11-30']],
                'saldi' => [['d' => '2026-11-30', 'c' => 900000], ['d' => '2026-10-31', 'c' => 100]],
                'mv' => [
                    ['d' => '2026-11-15', 't' => 'BONIFICO DA CLIENTE UNO', 'c' => 172000, 'lk' => 'f20+f21', 'im' => 40],
                    ['d' => '2026-11-16', 't' => 'ACCONTO FATT 3', 'c' => 50000, 'lk' => 'f22', 'im' => 40],
                    ['d' => '2026-11-05', 't' => 'AFFITTO', 'c' => -120050, 'lk' => 'v1', 'im' => 40],
                    ['d' => '2026-11-21', 't' => 'VS DISP A FAVORE CLIENTE UNO', 'c' => -100000, 'im' => 40],
                ],
            ],
            'cs' => [
                'saldo' => '18.500,00', 'al' => '2026-12-09',
                'voci' => [['id' => 1, 'n' => 'Affitto', 'p' => '1.200,50', 'g' => '5'], ['id' => 2, 'n' => 'Leasing', 'p' => '300', 'g' => '']],
                'fl' => ['2026-10' => ['1' => false], '2026-11' => ['1' => true, '2' => false], '2026-09' => ['1' => true]],
                'pg' => ['2026-11' => ['1' => true]],
                'man' => [['id' => 7, 'nome' => 'Cliente Uno', 'num' => 'M7', 'imp' => 30000, 'data' => '2026-10-10', 'inc' => true], ['id' => 1, 'nome' => 'Cliente Reti Alfa S.p.A.', 'num' => 'esempio 41', 'imp' => 1, 'data' => '2026-10-10']],
            ],
            'prog' => [['id' => 50, 'ok' => true, 'nome' => 'Portatile', 'imp' => 90000, 'data' => '2026-12-20'], ['id' => 51, 'ok' => true, 'nome' => 'Notaio', 'imp' => 20000, 'data' => '2026-10-20']],
            'miei' => [self::IBAN],
            'rit' => ['inf' => '1,5', 'mora' => '10,15'],
            'soc' => ['n' => '3', 'p' => '30.000', 'tax' => 'boh', 'ris' => '0'],
        ]];
    }
}
