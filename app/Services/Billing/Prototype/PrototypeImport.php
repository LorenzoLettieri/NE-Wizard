<?php

namespace App\Services\Billing\Prototype;

use App\Domain\Billing\Cents;
use App\Domain\Billing\DueLine;
use App\Domain\Billing\InvoiceKey;
use App\Domain\Treasury\PartyName;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\InvoicePayment;
use App\Models\Media;
use App\Models\PlannedExpense;
use App\Models\RecurringExpense;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoiceData;
use App\Services\Billing\InvoiceWriter;
use App\Services\Billing\Prototype\PrototypeBackup as Backup;
use App\Services\Treasury\ExpenseCategorizer;
use App\Services\Treasury\InternalTransfers;
use App\Services\Treasury\TransactionMatching;
use App\Support\Billing\Iban;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Porta nelle tabelle del modulo i dati raccolti con il prototipo. Si usa una volta sola, a tabelle vuote.
 */
final class PrototypeImport
{
    private const MODULE_TABLES = ['billing_contacts', 'invoices', 'bank_accounts', 'bank_transfers', 'recurring_expenses', 'planned_expenses'];

    private const EXAMPLE_CONTACTS = ['Cliente Reti Alfa S.p.A.', 'Materiali Ottici Beta S.r.l.'];

    private const ROLES = ['Cliente' => 'cliente', 'Fornitore' => 'fornitore', 'Entrambi' => 'entrambi'];

    private Backup $backup;

    private PrototypeReport $report;

    private bool $storesFiles = false;

    /** @var list<string>  file scritti, da togliere se l'importazione fallisce */
    private array $storedFiles = [];

    /** @var array<string, BillingContact>  per id del prototipo */
    private array $contacts = [];

    /** @var array<string, array{invoice: Invoice, collected: bool}>  per chiave del prototipo: "f<id>" o "m<id>" */
    private array $credits = [];

    /** @var array<string, RecurringExpense> */
    private array $recurring = [];

    public function __construct(
        private readonly InvoiceWriter $invoices,
        private readonly TransactionMatching $matching,
        private readonly ExpenseCategorizer $categorizer,
        private readonly InternalTransfers $internalTransfers,
    ) {}

    public function run(Backup $backup, bool $dryRun): PrototypeReport
    {
        foreach (self::MODULE_TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new BillingException("La tabella {$table} contiene già dei dati: l'importazione si può fare solo una volta, prima di usare il modulo.");
            }
        }

        $this->backup = $backup;
        $this->report = new PrototypeReport;
        $this->storesFiles = ! $dryRun;
        $this->storedFiles = $this->contacts = $this->credits = $this->recurring = [];

        DB::beginTransaction();

        try {
            $this->report->source('PDF', $backup->pdfCount());
            $this->importSettings();
            $this->importContacts();
            $this->importIssuedInvoices();
            $this->importManualCredits();
            $this->importReceivedInvoices();
            $this->importRecurringExpenses();
            $this->importTransactions();
            $this->markCollectedInvoices();
            $this->importTransfers();
            $this->importPlannedExpenses();

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (Throwable $exception) {
            DB::rollBack();
            Storage::disk(Media::PRIVATE_DISK)->delete($this->storedFiles);

            throw $exception;
        }

        return $this->report;
    }

    private function importSettings(): void
    {
        $settings = BillingSetting::current();

        // I dati azienda già scritti nelle impostazioni valgono più di quelli del prototipo
        foreach (['company_name' => 'nome', 'vat_number' => 'piva', 'tax_code' => 'cf'] as $column => $key) {
            $settings->{$column} ??= Backup::text($this->backup->value("az.{$key}"), $column === 'company_name' ? 255 : 30) ?: null;
        }

        // Percentuali e importi della simulazione dei soci: se non sono leggibili restano i valori di partenza
        $settings->inflation_rate ??= $this->rate('rit.inf');
        $settings->fill(array_filter([
            'owners_count' => min(max((int) $this->backup->value('soc.n'), 0), 20),
            'owners_net_yearly' => $this->amount('soc.p'),
            'owners_vat_rate' => $this->rate('soc.iva'),
            'owners_tax_rate' => $this->rate('soc.tax'),
            'owners_withholding_rate' => $this->rate('soc.rit'),
            'owners_missing_reserve' => $this->amount('soc.ris'),
            'owners_minimum_cash' => $this->amount('soc.cassa'),
        ], fn ($value) => $value !== null && $value !== 0));
        $settings->save();

        if (($lateRate = $this->rate('rit.mora')) !== null) {
            $this->report->note('Tasso di mora da inserire nelle impostazioni, con la data da cui vale', str_replace('.', ',', $lateRate).'%');
        }

        foreach ($this->backup->map('fx') as $name => $isFixed) {
            if (ExpenseCategory::query()->where('name', (string) $name)->update(['is_fixed_cost' => (bool) $isFixed]) === 0) {
                $this->report->note('Categorie non trovate (costo fisso sì/no da impostare a mano)', (string) $name);
            }
        }
    }

    private function rate(string $key): ?string
    {
        $rate = Backup::typedCents($this->backup->value($key));

        return $rate === null || $rate < 0 || $rate >= 10000 ? null : Cents::toDecimal($rate);
    }

    private function amount(string $key): ?string
    {
        $cents = Backup::typedCents($this->backup->value($key));

        return $cents === null || $cents < 0 ? null : Cents::toDecimal($cents);
    }

    private function importContacts(): void
    {
        $rows = $this->backup->rows('rub');
        $this->report->source('Contatti', count($rows));

        foreach ($rows as $row) {
            $name = Backup::text($row['nome'] ?? null, 255);

            if ($name === '' || in_array($name, self::EXAMPLE_CONTACTS, true)) {
                $this->report->note('Contatti saltati: esempi o senza nome', $name ?: 'senza nome');

                continue;
            }

            $contact = $this->createContact($row, self::ROLES[Backup::text($row['ruolo'] ?? null)] ?? 'altro');
            $this->contacts[Backup::text($row['id'] ?? null)] = $contact;
            $this->report->imported('Contatti');
        }
    }

    /** @param  array<string, mixed>  $row */
    private function createContact(array $row, string $role): BillingContact
    {
        $text = fn (string $key, int $max) => Backup::text($row[$key] ?? null, $max) ?: null;
        $name = (string) $text('nome', 255);
        $iban = Iban::normalize($text('iban', 60));

        if ($iban !== null && ! Iban::isValid($iban)) {
            $this->report->note('IBAN non validi, non importati', $name);
            $iban = null;
        }

        $sdi = strtoupper((string) $text('sdi', 20));

        return BillingContact::create([
            'name' => $name,
            'role' => $role,
            'vat_number' => $text('piva', 30),
            'tax_code' => $text('cf', 30),
            'address' => $text('ind', 255),
            'postal_code' => $text('cap', 10),
            'city' => $text('com', 255),
            'province' => strtoupper((string) $text('pr', 2)) ?: null,
            'sdi_code' => preg_match('/^[A-Z0-9]{6,7}$/', $sdi) === 1 ? $sdi : null,
            'pec' => $text('pec', 255),
            'iban' => $iban,
            'notes' => $text('note', 5000),
            'company_id' => $this->companyId($text('impresa', 255), $name),
        ])->refresh();
    }

    private function companyId(?string $company, string $contact): ?int
    {
        if ($company === null) {
            return null;
        }

        $found = Company::query()->get(['id', 'name'])->filter(fn (Company $candidate) => mb_strtolower(trim($candidate->name)) === mb_strtolower($company));

        if ($found->count() !== 1) {
            $this->report->note('Imprese non trovate con lo stesso nome (da collegare a mano)', "{$contact}: {$company}");

            return null;
        }

        return $found->first()->id;
    }

    /** @param  array<string, mixed>  $details  dati da usare se il contatto va creato */
    private function contactFor(mixed $id, array $details, string $role): BillingContact
    {
        $contact = $this->contacts[Backup::text($id)] ?? null;

        if ($contact !== null) {
            return $contact;
        }

        $vat = Backup::text($details['piva'] ?? null, 30);
        $name = Backup::text($details['nome'] ?? null, 255) ?: 'Senza nome';
        $existing = BillingContact::query()->orderBy('id')->get();
        $contact = $existing->first(fn (BillingContact $candidate) => $vat !== '' && $candidate->vat_number === $vat)
            ?? $existing->first(fn (BillingContact $candidate) => ($vat === '' || blank($candidate->vat_number)) && PartyName::same($candidate->name, $name));

        if ($contact === null) {
            $contact = $this->createContact(['nome' => $name] + $details, $role);
            $this->report->note('Contatti creati perché mancavano in rubrica', $name);
        }

        return $contact;
    }

    private function importIssuedInvoices(): void
    {
        // Le prove di "Nuova fattura" non hanno gli importi del gestionale
        [$rows, $tests] = collect($this->backup->rows('em'))->partition(fn (array $row) => is_array($row['ext'] ?? null) && Backup::text($row['num'] ?? null) !== '');

        foreach ($tests as $row) {
            $this->report->note('Fatture di prova saltate («Nuova fattura»)', Backup::text($row['num'] ?? null, 50) ?: 'bozza senza numero');
        }

        $isNote = fn (array $row) => ($row['tipo'] ?? null) === Invoice::CREDIT_NOTE_TYPE;

        foreach (['Fatture emesse' => $rows->reject($isNote), 'Note di credito emesse' => $rows->filter($isNote)] as $label => $group) {
            $this->report->source($label, $group->count(), $group->sum(fn (array $row) => Backup::cents($row['ext']['tot'] ?? null) ?? 0));

            foreach ($group as $row) {
                $this->importIssuedInvoice($label, $row, $isNote($row));
            }
        }
    }

    /** @param  array<string, mixed>  $row */
    private function importIssuedInvoice(string $label, array $row, bool $isNote): void
    {
        $issuedOn = Backup::date($row['data'] ?? null);
        $total = Backup::cents($row['ext']['tot'] ?? null);
        $payable = Backup::cents($row['ext']['pag'] ?? null) ?? $total;

        if ($issuedOn === null || $total === null) {
            $this->report->note('Fatture saltate: data o importo non leggibili', "{$label}: {$row['num']}");

            return;
        }

        $dueOn = Backup::date($row['scad'] ?? null);
        $invoice = $this->write($label, new InvoiceData(
            direction: Invoice::ISSUED,
            documentType: $isNote ? Invoice::CREDIT_NOTE_TYPE : 'TD01',
            number: Backup::text($row['num'], 50),
            issuedOn: $issuedOn,
            contactId: $this->contactFor($row['cid'] ?? null, is_array($row['cli'] ?? null) ? $row['cli'] : [], 'cliente')->id,
            totalCents: $total,
            payableCents: $payable,
            dues: $isNote || $payable <= 0 ? [] : [new DueLine($payable, $dueOn, expectedOn: $this->expectedOn($row['prev'] ?? null, $dueOn))],
            taxableCents: Backup::cents($row['ext']['imp'] ?? null),
            vatCents: Backup::cents($row['ext']['iva'] ?? null),
            vatCode: Backup::text($row['cod'] ?? null, 10) ?: null,
            splitPayment: (bool) ($row['split'] ?? false),
            description: Backup::text($row['cau'] ?? null) ?: null,
            source: Invoice::SOURCE_PROTOTYPE,
            creditedNumber: $isNote ? (Backup::text($row['rif'] ?? null, 50) ?: null) : null,
        ));

        if ($invoice === null) {
            return;
        }

        if (! $isNote) {
            $this->credits['f'.Backup::text($row['id'] ?? null)] = ['invoice' => $invoice, 'collected' => (bool) ($row['inc'] ?? false)];
        } elseif ($invoice->credited_invoice_id === null) {
            $this->report->note('Note di credito senza la loro fattura', $invoice->number);
        }

        $this->attachPdf($invoice, $row['id'] ?? null, 'invoices_media', "fattura-{$invoice->number}");
    }

    /** Scadenze scritte a mano: hanno solo l'importo finale, quindi non entrano nel fatturato */
    private function importManualCredits(): void
    {
        $label = 'Fatture aggiunte a mano nelle scadenze';
        $rows = array_filter($this->backup->rows('cs.man'), fn (array $row) => ! str_starts_with(Backup::text($row['num'] ?? null), 'esempio'));
        $this->report->source($label, count($rows), array_sum(array_map(fn (array $row) => Backup::cents($row['imp'] ?? null) ?? 0, $rows)));

        foreach ($rows as $row) {
            $number = Backup::text($row['num'] ?? null, 50);
            $cents = Backup::cents($row['imp'] ?? null);
            $expected = Backup::date($row['data'] ?? null);
            $dueOn = isset($row['scad']) ? Backup::date($row['scad']) : $expected;
            $issuedOn = Backup::date($row['emes'] ?? null) ?? ($dueOn ?? $expected)?->min($this->backup->savedOn);

            if ($number === '' || $cents === null || $cents <= 0 || $issuedOn === null) {
                $this->report->note('Fatture saltate: data o importo non leggibili', "{$label}: ".($number ?: 'senza numero'));

                continue;
            }

            $invoice = $this->write($label, new InvoiceData(
                direction: Invoice::ISSUED,
                documentType: 'TD01',
                number: $number,
                issuedOn: $issuedOn,
                contactId: $this->contactFor(null, ['nome' => $row['nome'] ?? null], 'cliente')->id,
                totalCents: $cents,
                payableCents: $cents,
                dues: [new DueLine($cents, $dueOn, expectedOn: $this->expectedOn($expected?->toDateString(), $dueOn))],
                source: Invoice::SOURCE_PROTOTYPE,
            ));

            if ($invoice === null) {
                continue;
            }

            $this->credits['m'.Backup::text($row['id'] ?? null)] = ['invoice' => $invoice, 'collected' => (bool) ($row['inc'] ?? false)];
            $this->report->note('Fatture senza imponibile: escluse dal fatturato finché non lo scrivi', $number);

            if (Backup::date($row['emes'] ?? null) === null) {
                $this->report->note('Data di emissione mancante: scritta quella della scadenza, da correggere', $number);
            }
        }
    }

    private function importReceivedInvoices(): void
    {
        $label = 'Fatture ricevute';
        $rows = array_filter($this->backup->rows('ri'), fn (array $row) => ($row['file'] ?? null) !== 'esempio.xml');
        $this->report->source($label, count($rows), array_sum(array_map(fn (array $row) => Backup::cents($row['tot'] ?? null) ?? 0, $rows)));
        $unpaid = 0;

        foreach ($rows as $row) {
            $number = Backup::text($row['num'] ?? null, 50);
            $issuedOn = Backup::date($row['data'] ?? null);
            $total = Backup::cents($row['tot'] ?? null);

            if ($number === '' || $issuedOn === null || $total === null || $total < 0) {
                $this->report->note('Fatture saltate: data o importo non leggibili', "{$label}: ".($number ?: 'senza numero'));

                continue;
            }

            $type = Backup::text($row['tipo'] ?? null, 4);
            $type = isset(Invoice::DOCUMENT_TYPES[$type]) ? $type : 'TD01';
            $isNote = $type === Invoice::CREDIT_NOTE_TYPE;
            $payable = Backup::cents($row['netto'] ?? null) ?: $total;
            $payable = $payable > 0 && $payable <= $total ? $payable : $total;

            $invoice = $this->write($label, new InvoiceData(
                direction: Invoice::RECEIVED,
                documentType: $type,
                number: $number,
                issuedOn: $issuedOn,
                contactId: $this->contactFor(null, ['nome' => $row['nome'] ?? null, 'piva' => $row['piva'] ?? null], 'fornitore')->id,
                totalCents: $total,
                payableCents: $payable,
                dues: $isNote || $payable === 0 ? [] : [new DueLine($payable, Backup::date($row['scad'] ?? null))],
                source: Invoice::SOURCE_PROTOTYPE,
                sourceFile: Backup::text($row['file'] ?? null, 255) ?: null,
            ));

            if ($invoice === null) {
                continue;
            }

            $this->attachPdf($invoice, $row['id'] ?? null, 'invoices_media', "fattura-{$invoice->number}");
            $transfer = $this->transferPaying($row);

            // Solo il codice del bonifico scritto sulla fattura è un legame certo
            if ($transfer !== null && ($due = $invoice->dues->first()) !== null) {
                $this->payManually($due, min($transfer['cents'], $payable), $transfer['on']);
            } elseif (! $isNote) {
                $unpaid++;
            }
        }

        if ($unpaid > 0) {
            $this->report->note('Fatture ricevute da pagare', "{$unpaid} senza un bonifico collegato: abbina i movimenti o segna il pagamento");
        }
    }

    /**
     * @param  array<string, mixed>  $invoice
     * @return array{cents: int, on: CarbonImmutable}|null
     */
    private function transferPaying(array $invoice): ?array
    {
        $reference = Backup::text($invoice['trn'] ?? null);

        foreach ($reference === '' ? [] : $this->backup->rows('bon') as $transfer) {
            $cents = Backup::cents($transfer['imp'] ?? null);
            $on = Backup::date($transfer['data'] ?? null);

            if (Backup::text($transfer['trn'] ?? null) === $reference && $cents > 0 && $on !== null) {
                return ['cents' => $cents, 'on' => $on];
            }
        }

        return null;
    }

    /**
     * Nel prototipo una voce spenta in un mese resta spenta anche nei successivi: qui lo stato si ricostruisce mese per mese.
     */
    private function importRecurringExpenses(): void
    {
        $rows = $this->backup->rows('cs.voci');
        $this->report->source('Voci ricorrenti', count($rows));
        $flags = array_filter($this->backup->map('cs.fl'), 'is_array');
        $paid = array_filter($this->backup->map('cs.pg'), 'is_array');

        $known = array_filter([...array_keys($flags), ...array_keys($paid), $this->backup->savedOn->format('Y-m')], fn ($month) => preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', (string) $month) === 1);
        $months = [];

        for ($month = CarbonImmutable::parse(min($known).'-01'); $month->format('Y-m') <= max($known); $month = $month->addMonth()) {
            $months[] = $month->format('Y-m');
        }

        foreach ($rows as $row) {
            $id = Backup::text($row['id'] ?? null);
            $name = Backup::text($row['n'] ?? null, 255) ?: 'Voce senza nome';
            $cents = Backup::typedCents($row['p'] ?? null);

            if ($cents === null || $cents <= 0) {
                $this->report->note('Voci ricorrenti saltate: importo mancante', $name);

                continue;
            }

            $isActive = true;
            $active = [];

            foreach ($months as $month) {
                $isActive = array_key_exists($id, $flags[$month] ?? []) ? (bool) $flags[$month][$id] : $isActive;
                $active[$month] = $isActive;
            }

            // Una voce mai attiva resta in elenco, spenta, limitata al primo mese
            $on = array_keys(array_filter($active)) ?: [$months[0]];
            $expense = RecurringExpense::create([
                'name' => $name,
                'amount' => Cents::toDecimal($cents),
                'day_of_month' => min(max((int) (Backup::text($row['g'] ?? null) ?: 31), 1), 31),
                'active_from' => $on[0].'-01',
                'active_until' => end($active) ? null : end($on).'-01',
            ])->refresh();

            foreach ($active as $month => $isActive) {
                if (! $isActive && $month >= $on[0] && $month <= end($on)) {
                    $expense->monthState(CarbonImmutable::parse($month.'-01'))->update(['skipped' => true]);
                }

                if (! empty($paid[$month][$id])) {
                    $expense->monthState(CarbonImmutable::parse($month.'-01'))->update(['paid' => true]);
                }
            }

            if (! end($active)) {
                $this->report->note('Voci ricorrenti spente nel prototipo: importate come terminate', $name);
            }

            $this->recurring[$id] = $expense;
            $this->report->imported('Voci ricorrenti');
        }
    }

    private function importTransactions(): void
    {
        $rows = $this->backup->rows('bk.mv');
        $sum = fn (int $sign) => array_sum(array_map(fn (array $row) => max($sign * (Backup::cents($row['c'] ?? null) ?? 0), 0), $rows));
        $count = fn (int $sign) => count(array_filter($rows, fn (array $row) => $sign * (Backup::cents($row['c'] ?? null) ?? 0) > 0));
        $this->report->source('Entrate in banca', $count(1), $sum(1));
        $this->report->source('Uscite dalla banca', $count(-1), $sum(-1));

        $balance = Backup::typedCents($this->backup->value('cs.saldo'));
        $balanceOn = Backup::date($this->backup->value('cs.al'));
        $ibans = collect([$this->backup->value('az.iban'), ...array_map(fn ($iban) => Backup::text($iban), $this->backup->map('miei'))])
            ->map(fn (string $iban) => Iban::normalize($iban))->filter(fn (?string $iban) => $iban !== null && Iban::isValid($iban))->unique()->values();

        if ($rows === [] && $balance === null && $ibans->isEmpty()) {
            return;
        }

        // Il prototipo non distingue i conti: i movimenti vanno tutti sul principale
        $account = BankAccount::create([
            'name' => 'Conto principale',
            'iban' => $ibans->first(),
            'manual_balance' => $balance === null || $balanceOn === null ? null : Cents::toDecimal($balance),
            'manual_balance_on' => $balance === null ? null : $balanceOn,
        ]);

        foreach ($ibans->slice(1) as $index => $iban) {
            BankAccount::create(['name' => "Altro conto {$index}", 'iban' => $iban]);
            $this->report->note('Altri conti trovati, senza movimenti né saldo', "Altro conto {$index}");
        }

        $statements = $this->importStatements($account, $rows);
        $links = [];

        foreach ($rows as $row) {
            $bookedOn = Backup::date($row['d'] ?? null);
            $cents = Backup::cents($row['c'] ?? null);

            if ($bookedOn === null || $cents === null || $cents === 0) {
                $this->report->note('Movimenti saltati: data o importo non leggibili', Str::limit(Backup::text($row['t'] ?? null), 80) ?: 'senza descrizione');

                continue;
            }

            $description = Backup::text($row['t'] ?? null) ?: 'Senza descrizione';
            $transaction = $statements[Backup::text($row['im'] ?? null)]->transactions()->create([
                'bank_account_id' => $account->id,
                'booked_on' => $bookedOn,
                'description' => $description,
                'amount' => Cents::toDecimal($cents),
                'expense_category_id' => $cents < 0 ? $this->categorizer->categoryIdFor($description) : null,
            ]);
            $this->report->imported($cents > 0 ? 'Entrate in banca' : 'Uscite dalla banca', abs($cents));

            if (($link = Backup::text($row['lk'] ?? null)) !== '') {
                $links[$transaction->id] = $link;
            }
        }

        foreach ($statements as $statement) {
            $this->internalTransfers->mark($statement);
        }

        foreach ($links as $transactionId => $link) {
            $this->link(BankTransaction::findOrFail($transactionId), $link);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $movements
     * @return array<string, BankStatement>  per id dell'importazione nel prototipo
     */
    private function importStatements(BankAccount $account, array $movements): array
    {
        $imports = collect($this->backup->rows('bk.im'))->keyBy(fn (array $row) => Backup::text($row['id'] ?? null));
        $periods = [];

        foreach ($movements as $row) {
            if ($date = Backup::date($row['d'] ?? null)) {
                $periods[Backup::text($row['im'] ?? null)][] = $date->toDateString();
            }
        }

        $statements = [];

        foreach ($periods as $id => $dates) {
            $import = $imports->get($id, []);
            $statements[(string) $id] = $account->statements()->create([
                'file_name' => Backup::text($import['file'] ?? null, 255) ?: 'Importato dal prototipo',
                'period_from' => Backup::date($import['da'] ?? null) ?? min($dates),
                'period_to' => Backup::date($import['a'] ?? null) ?? max($dates),
            ]);
        }

        $balances = collect($this->backup->rows('bk.saldi'))
            ->filter(fn (array $row) => Backup::date($row['d'] ?? null) !== null && Backup::cents($row['c'] ?? null) !== null)
            ->sortByDesc('d');

        // Conta soprattutto il saldo più recente, da cui parte la previsione
        foreach ($balances as $row) {
            $free = array_filter($statements, fn (BankStatement $statement) => $statement->closing_balance === null);
            uasort($free, fn (BankStatement $a, BankStatement $b) => $this->distance($a, $row['d']) <=> $this->distance($b, $row['d']));

            if ($free === []) {
                break;
            }

            reset($free)->update(['closing_balance' => Cents::toDecimal(Backup::cents($row['c'])), 'closing_on' => $row['d']]);
        }

        return $statements;
    }

    private function distance(BankStatement $statement, string $date): int
    {
        return (int) abs($statement->period_to->diffInDays(CarbonImmutable::parse($date)));
    }

    /** "v<id>" è una voce ricorrente, "f<id>" e "m<id>" sono fatture, anche più di una separate da "+" */
    private function link(BankTransaction $transaction, string $link): void
    {
        $label = $transaction->booked_on->format('d/m/Y').', '.Cents::format($transaction->cents());

        if ($transaction->is_internal_transfer) {
            $transaction->update(['is_internal_transfer' => false]);
        }

        try {
            if ($link[0] === 'v') {
                $expense = $this->recurring[substr($link, 1)] ?? throw new BillingException('la voce ricorrente non c\'è più.');
                $state = $expense->monthState($transaction->booked_on);

                if ($transaction->isIncoming() || $state->bank_transaction_id !== null) {
                    throw new BillingException("«{$expense->name}» ha già un altro movimento in quel mese.");
                }

                $state->update(['bank_transaction_id' => $transaction->id, 'paid' => false, 'skipped' => false]);

                return;
            }

            $available = $transaction->cents();
            $dues = [];

            foreach (explode('+', $link) as $key) {
                $due = ($this->credits[$key]['invoice'] ?? null)?->dues()->with('payments')->first();
                $amount = min($available, $due?->residualCents() ?? 0);

                if ($due === null || $amount <= 0) {
                    $this->report->note('Collegamenti da rivedere', "{$label}: una fattura collegata non c'è o è già saldata");

                    continue;
                }

                $dues[$due->id] = $amount;
                $available -= $amount;

                if ($amount < $due->residualCents()) {
                    $this->report->note('Incassi parziali: nel prototipo la fattura risultava saldata', sprintf('%s: incassati %s, restano %s', $due->invoice->number, Cents::format($amount), Cents::format($due->residualCents() - $amount)));
                }
            }

            if ($dues !== []) {
                $this->matching->match($transaction, $dues);

                if ($available > 0) {
                    $this->report->note('Collegamenti da rivedere', "{$label}: ".Cents::format($available).' in più rispetto alle fatture');
                }
            }
        } catch (BillingException $exception) {
            $this->report->note('Collegamenti da rivedere', "{$label}: {$exception->getMessage()}");
        }
    }

    /** Fatture segnate incassate senza un movimento: il pagamento c'è stato, ma non si sa quando */
    private function markCollectedInvoices(): void
    {
        foreach ($this->credits as ['invoice' => $invoice, 'collected' => $collected]) {
            $due = $invoice->dues()->with('payments')->first();

            if (! $collected || $due === null || $due->residualCents() === 0 || $due->payments->contains(fn (InvoicePayment $payment) => $payment->isFromBank())) {
                continue;
            }

            $this->payManually($due, $due->residualCents(), null);
            $this->report->note('Fatture incassate senza la data del pagamento', $invoice->number);
        }
    }

    private function importTransfers(): void
    {
        $rows = $this->backup->rows('bon');
        $this->report->source('Bonifici', count($rows), array_sum(array_map(fn (array $row) => Backup::cents($row['imp'] ?? null) ?? 0, $rows)));

        foreach ($rows as $row) {
            $name = Backup::text($row['nome'] ?? null, 255);
            $cents = Backup::cents($row['imp'] ?? null);
            $orderedOn = Backup::date($row['data'] ?? null);

            if ($name === '' || $cents === null || $cents <= 0 || $orderedOn === null) {
                $this->report->note('Bonifici saltati: beneficiario, data o importo mancanti', $name ?: 'senza nome');

                continue;
            }

            $iban = Iban::normalize(Backup::text($row['iban'] ?? null, 60));

            if ($iban !== null && ! Iban::isValid($iban)) {
                $this->report->note('IBAN non validi, non importati', "Bonifico a {$name}");
                $iban = null;
            }

            $check = Backup::text($row['vop'] ?? null, 500);
            $contact = ($iban === null ? null : BillingContact::query()->whereIban($iban)->first())
                ?? BillingContact::query()->get()->first(fn (BillingContact $contact) => PartyName::same($contact->name, $name));

            $transfer = BankTransfer::create([
                'billing_contact_id' => $contact?->id,
                'beneficiary_name' => $name,
                'iban' => $iban,
                'amount' => Cents::toDecimal($cents),
                'ordered_on' => $orderedOn,
                'reference' => Backup::text($row['trn'] ?? null, 100) ?: null,
                'description' => trim(Backup::text($row['cau'] ?? null).($check === '' ? '' : "\nVerifica del beneficiario: {$check}")) ?: null,
                'bank_status' => Backup::text($row['stato'] ?? null, 100) ?: null,
                'count_in_forecast' => empty($row['no']),
            ]);
            $this->report->imported('Bonifici', $cents);
            $this->attachPdf($transfer, $row['id'] ?? null, 'bank_transfers_media', "bonifico-{$orderedOn->toDateString()}");
        }

        $proposals = count($this->matching->transferProposals());

        if ($proposals > 0) {
            $this->report->note('Da fare nella pagina Movimenti', "confermare {$proposals} abbinamenti tra bonifici e movimenti: fino ad allora quei bonifici risultano in attesa");
        }
    }

    private function importPlannedExpenses(): void
    {
        $rows = $this->backup->rows('prog');
        $this->report->source('Spese presunte', count($rows), array_sum(array_map(fn (array $row) => Backup::cents($row['imp'] ?? null) ?? 0, $rows)));

        foreach ($rows as $row) {
            $name = Backup::text($row['nome'] ?? null, 255);
            $cents = Backup::cents($row['imp'] ?? null);
            $plannedOn = Backup::date($row['data'] ?? null);

            if ($name === '' || $cents === null || $cents <= 0 || $plannedOn === null) {
                $this->report->note('Spese presunte saltate: dati mancanti', $name ?: 'senza nome');

                continue;
            }

            // Nel prototipo le spese dei mesi passati sparivano da sole: qui conterebbero come ancora da pagare
            $isPast = $plannedOn->lt($this->backup->savedOn->startOfMonth());

            if ($isPast) {
                $this->report->note('Spese presunte di mesi passati: importate ma non contate nella previsione', $name);
            }

            PlannedExpense::create([
                'description' => $name,
                'amount' => Cents::toDecimal($cents),
                'planned_on' => $plannedOn,
                'is_counted' => ! $isPast && ($row['ok'] ?? true) !== false,
            ]);
            $this->report->imported('Spese presunte', $cents);
        }
    }

    private function write(string $label, InvoiceData $data): ?Invoice
    {
        try {
            $invoice = $this->invoices->create($data);
        } catch (BillingException $exception) {
            $this->report->note('Fatture non importate', "{$data->number}: {$exception->getMessage()}");

            return null;
        }

        $this->report->imported($label, $data->totalCents);

        return $invoice;
    }

    private function expectedOn(mixed $value, ?CarbonImmutable $dueOn): ?CarbonImmutable
    {
        $expected = Backup::date($value);

        return $expected === null || $dueOn?->equalTo($expected) ? null : $expected;
    }

    private function payManually(InvoiceDue $due, int $cents, ?CarbonImmutable $paidOn): void
    {
        $due->payments()->create(['amount' => Cents::toDecimal($cents), 'paid_on' => $paidOn, 'source' => InvoicePayment::SOURCE_MANUAL]);
    }

    private function attachPdf(Model $model, mixed $id, string $directory, string $name): void
    {
        $content = $this->backup->pdf($id);

        if ($content === null) {
            return;
        }

        $path = $directory.'/'.Str::uuid().'.pdf';

        if ($this->storesFiles) {
            $this->storedFiles[] = $path;

            if (! Storage::disk(Media::PRIVATE_DISK)->put($path, $content)) {
                throw new RuntimeException('Il PDF non è stato salvato: controlla lo spazio e i permessi della cartella storage.');
            }
        }

        $model->media()->create([
            'file_path' => $path,
            'file_name' => preg_replace('/[^\pL\pN._-]+/u', '-', $name).'.pdf',
            'mime_type' => 'application/pdf',
            'size' => strlen($content),
        ]);
        $this->report->imported('PDF');
    }
}
