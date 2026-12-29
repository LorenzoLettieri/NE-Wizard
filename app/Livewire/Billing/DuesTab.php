<?php

namespace App\Livewire\Billing;

use App\Domain\Billing\Cents;
use App\Domain\Billing\LateCost;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Services\Billing\BillingException;
use App\Services\Billing\DuplicateInvoiceException;
use App\Services\Billing\InvoiceData;
use App\Services\Billing\InvoicePayments;
use App\Services\Billing\InvoiceWriter;
use App\Services\Billing\IssuedInvoices;
use App\Services\Billing\LateCosts;
use App\Support\Billing\BillingClock;
use App\Support\Billing\BillingTab;
use App\Support\Billing\Wording;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Session;

/**
 * Scheda "Scadenze fatture": chi deve pagare, quando, e quanto costano i ritardi.
 */
class DuesTab extends Tab
{
    public const FILTERS = [
        'a' => 'Da incassare',
        's' => 'Solo scadute',
        'i' => 'Incassate',
        't' => 'Tutte',
    ];

    #[Session]
    public string $view = 'elenco';

    #[Session]
    public string $filter = 'a';

    /** Anno del calendario "Mese per mese" */
    public ?string $year = null;

    /** Mese aperto nella finestra, Y-m */
    #[Locked]
    public ?string $openMonth = null;

    public ?string $lateYear = null;

    public string $inflation = '';

    public string $lateInterest = '';

    /** @var array<string, mixed>|null */
    public ?array $form = null;

    #[Locked]
    public ?int $editingId = null;

    /** La fattura viene da "Emesse": qui si cambia solo la scadenza */
    #[Locked]
    public bool $changesTermOnly = false;

    #[Locked]
    public ?int $deletingId = null;

    public ?string $formError = null;

    /**
     * Ultima spunta su "Incassata", finché si può annullare. Gli incassi sono cifrati: possono venire dalla banca,
     * che chi vede solo le fatture non deve conoscere.
     *
     * @var array{text: string, data: string}|null
     */
    #[Locked]
    public ?array $undo = null;

    protected function tab(): BillingTab
    {
        return BillingTab::Dues;
    }

    public function mount(): void
    {
        $today = BillingClock::today();
        $settings = BillingSetting::current();

        // A dicembre interessa già l'anno che sta per cominciare
        $this->year = (string) ($today->month === 12 ? $today->year + 1 : $today->year);
        $this->lateYear = (string) $today->year;
        $this->inflation = self::percent($settings->inflationPoints());
        $this->lateInterest = self::percent($settings->lateInterestPoints());
    }

    public function updatedInflation(): void
    {
        $this->saveRate('inflation_rate', $this->inflation);
    }

    public function updatedLateInterest(): void
    {
        $this->saveRate('late_interest_rate', $this->lateInterest);
    }

    /** Apre l'elenco delle fatture che scadono nel mese, o lo chiude */
    public function showMonth(?string $month): void
    {
        $this->openMonth = $month;
    }

    public function setExpectedOn(int $dueId, ?string $date): void
    {
        $due = $this->editableDue($dueId);
        $due->update(['expected_on' => Wording::typedDate($date)]);
    }

    public function setCollected(int $dueId, bool $isCollected, InvoicePayments $payments): void
    {
        $due = $this->editableDue($dueId);

        if ($isCollected === $due->isCollected()) {
            return;
        }

        $this->reset(['undo', 'notice']);

        try {
            $change = $isCollected ? ['added' => $payments->collect($due, $this->user())->id] : ['removed' => $payments->reopen($due)];
            $this->undo = [
                'text' => "Fattura {$due->invoice->number} ".($isCollected ? 'segnata come incassata.' : 'di nuovo da incassare.'),
                'data' => encrypt(['due' => $due->id] + $change),
            ];
        } catch (BillingException $exception) {
            $this->complain($exception->getMessage());
        }
    }

    public function undoCollected(InvoicePayments $payments): void
    {
        if ($this->undo === null) {
            return;
        }

        $change = decrypt($this->undo['data']);
        $this->reset(['undo', 'notice']);
        $due = $this->editableDue($change['due']);

        try {
            isset($change['added']) ? $payments->cancel($due, $change['added']) : $payments->restore($due, $change['removed']);
        } catch (BillingException $exception) {
            $this->complain($exception->getMessage());
        }
    }

    public function closeUndo(): void
    {
        $this->undo = null;
    }

    public function add(): void
    {
        $this->authorize('create', Invoice::class);
        $this->closeForm();
        $this->form = [
            'client' => '',
            'number' => '',
            'amount' => '',
            'issued_on' => BillingClock::today()->toDateString(),
            'term' => '60',
            'due_on' => '',
        ];
    }

    public function edit(int $dueId): void
    {
        $due = $this->editableDue($dueId);
        $this->closeForm();
        $this->editingId = $due->id;
        $this->changesTermOnly = $due->invoice->source !== Invoice::SOURCE_SCHEDULE;
        $this->form = [
            'client' => $due->invoice->counterparty_name,
            'number' => $due->invoice->number,
            'amount' => Cents::plain($due->netCents()),
            'issued_on' => $due->invoice->issued_on->toDateString(),
            'term' => Wording::termBetween($due->invoice->issued_on, $due->due_on),
            'due_on' => $due->due_on?->toDateString() ?? '',
        ];
    }

    public function closeForm(): void
    {
        $this->reset(['form', 'editingId', 'changesTermOnly', 'formError']);
    }

    public function save(IssuedInvoices $invoices): void
    {
        $due = $this->editingId === null ? null : $this->editableDue($this->editingId);

        if ($due === null) {
            $this->authorize('create', Invoice::class);
        }

        if ($this->form === null) {
            return;
        }

        if ($due !== null && $this->changesTermOnly) {
            // I dati del documento si rileggono dalla fattura, qualunque cosa arrivi dal browser
            $this->form['issued_on'] = $due->invoice->issued_on->toDateString();
        }

        $this->formError = $this->firstProblem();

        if ($this->formError !== null) {
            return;
        }

        $newClient = null;

        try {
            if ($due !== null && $this->changesTermOnly) {
                $invoices->changeTerm($due, $this->dueOn());
            } else {
                $newClient = $this->saveSchedule($due?->invoice, $invoices);
            }
        } catch (DuplicateInvoiceException) {
            $this->formError = 'Questa fattura è già tra le scadenze.';

            return;
        } catch (BillingException $exception) {
            $this->formError = $exception->getMessage();

            return;
        }

        $this->closeForm();
        $this->notice = null;

        if ($newClient !== null) {
            $this->say("Ho aggiunto {$newClient} in rubrica.");
        }
    }

    public function askDelete(int $dueId): void
    {
        $this->authorize('delete', $this->schedule($dueId)->invoice);
        $this->deletingId = $dueId;
    }

    public function cancelDelete(): void
    {
        $this->deletingId = null;
    }

    public function delete(InvoiceWriter $writer): void
    {
        if ($this->deletingId !== null) {
            $this->authorize('delete', $invoice = $this->schedule($this->deletingId)->invoice);
            $writer->delete($invoice);
            $this->reset(['deletingId', 'notice', 'undo']);
        }
    }

    private function saveSchedule(?Invoice $invoice, IssuedInvoices $invoices): ?string
    {
        return DB::transaction(function () use ($invoice, $invoices): ?string {
            $client = IssuedInvoices::client(trim((string) $this->form['client']));
            $cents = Cents::typed($this->form['amount']);
            $dueOn = $this->dueOn();
            $data = new InvoiceData(
                direction: Invoice::ISSUED,
                documentType: 'TD01',
                number: trim((string) $this->form['number']),
                issuedOn: Wording::typedDate($this->form['issued_on']),
                contactId: $client->id,
                totalCents: $cents,
                payableCents: $cents,
                dues: [IssuedInvoices::due($invoice, $cents, $dueOn)],
                source: Invoice::SOURCE_SCHEDULE,
            );

            $invoice === null
                ? $invoices->create($data, $this->user())
                : $invoices->update($invoice, $data, $invoice->dues->first()?->isCollected() === true, $this->user());

            return $client->wasRecentlyCreated ? $client->name : null;
        });
    }

    private function firstProblem(): ?string
    {
        $text = fn (string $field): string => is_scalar($this->form[$field] ?? null) ? trim((string) $this->form[$field]) : '';
        $issuedOn = Wording::typedDate($text('issued_on'));
        $dueOn = $this->dueOn();

        return match (true) {
            ! $this->changesTermOnly && ($text('client') === '' || $text('number') === '') => 'Scrivi cliente e numero della fattura.',
            ! $this->changesTermOnly && (mb_strlen($text('client')) > 80 || mb_strlen($text('number')) > 20) => 'Il cliente o il numero sono troppo lunghi.',
            ! $this->changesTermOnly && (Cents::typed($text('amount')) ?? 0) <= 0 => 'Importo non valido.',
            $issuedOn === null => 'La data della fattura non è valida.',
            $text('term') === Wording::OTHER_DATE && $dueOn === null => 'Scrivi la data di scadenza.',
            $dueOn?->lt($issuedOn) === true => 'La scadenza è prima della data della fattura.',
            default => null,
        };
    }

    private function dueOn()
    {
        return Wording::dueDate($this->form['issued_on'] ?? null, $this->form['term'] ?? null, $this->form['due_on'] ?? null);
    }

    private function editableDue(int $id): InvoiceDue
    {
        $due = $this->dues()->with(['invoice.dues.payments', 'payments'])->findOrFail($id);
        $this->authorize('update', $due->invoice);

        return $due;
    }

    /** Scadenza aggiunta a mano: è l'unica che si elimina da qui */
    private function schedule(int $dueId): InvoiceDue
    {
        $due = $this->editableDue($dueId);
        abort_unless($due->invoice->source === Invoice::SOURCE_SCHEDULE, 403);

        return $due;
    }

    private function dues()
    {
        return InvoiceDue::query()->whereHas('invoice', fn ($invoice) => $invoice->where('direction', Invoice::ISSUED)->invoicesOnly());
    }

    private function saveRate(string $column, string $value): void
    {
        abort_unless($this->user()->canEditInvoices(), 403);
        $points = Cents::typed($value);

        // Un valore non valido conta come zero nei calcoli finché non lo si corregge, ma non si conserva
        if ($points !== null && $points >= 0 && $points < 10000) {
            BillingSetting::current()->update([$column => Cents::toDecimal($points)]);
        }
    }

    private static function points(string $value): int
    {
        $points = Cents::typed($value) ?? 0;

        return $points >= 0 && $points < 10000 ? $points : 0;
    }

    /** 540 punti base = "5,4" */
    private static function percent(int $points): string
    {
        return rtrim(rtrim(Cents::plain($points), '0'), ',');
    }

    /**
     * Calendario di un anno: per ogni mese le fatture ancora da incassare che scadono.
     *
     * @param  Collection<int, InvoiceDue>  $open
     */
    private function calendar(Collection $open): array
    {
        $today = BillingClock::today();
        $dated = $open->whereNotNull('due_on');
        $years = $dated->map(fn (InvoiceDue $due) => $due->due_on->year)->push($today->year, $today->year + 1)->unique()->sort()->values();
        $year = $years->contains((int) $this->year) ? (int) $this->year : $today->year;
        $byMonth = $dated->groupBy(fn (InvoiceDue $due) => $due->due_on->format('Y-m'));
        $months = collect(range(1, 12))->mapWithKeys(fn (int $month) => [
            $key = sprintf('%d-%02d', $year, $month) => $byMonth->get($key, collect())->sortBy('due_on')->values(),
        ]);
        $totals = $months->map(self::total(...));

        return [
            'years' => $years,
            'year' => $year,
            'months' => $months,
            'totals' => $totals,
            'bestMonth' => $totals->max() > 0 ? $totals->search($totals->max()) : null,
            'before' => $dated->filter(fn (InvoiceDue $due) => $due->due_on->year < $year && $due->due_on->lt($today)),
        ];
    }

    /** @param  Collection<int, InvoiceDue>  $dues */
    public static function total(Collection $dues): int
    {
        return $dues->sum(fn (InvoiceDue $due) => $due->netCents());
    }

    public function render()
    {
        $today = BillingClock::today();
        $dues = $this->dues()->with(['invoice', 'payments'])->get()->toBase()
            ->sortBy([
                fn (InvoiceDue $a, InvoiceDue $b) => $a->isCollected() <=> $b->isCollected(),
                fn (InvoiceDue $a, InvoiceDue $b) => ($a->due_on?->toDateString() ?? '9') <=> ($b->due_on?->toDateString() ?? '9'),
                fn (InvoiceDue $a, InvoiceDue $b) => $a->id <=> $b->id,
            ])->values();
        $open = $dues->filter(fn (InvoiceDue $due) => ! $due->isCollected() && $due->netCents() > 0)->values();
        $overdue = $open->filter(fn (InvoiceDue $due) => $due->due_on?->lt($today));
        $nextMonth = $today->addDays(30);

        $data = [
            'open' => $open,
            'overdue' => $overdue,
            'soon' => $open->filter(fn (InvoiceDue $due) => $due->due_on?->between($today, $nextMonth)),
            'later' => $open->filter(fn (InvoiceDue $due) => $due->due_on?->gt($nextMonth)),
            'undated' => $open->whereNull('due_on'),
            'canEdit' => $this->user()->can('create', Invoice::class),
            'canDelete' => $this->user()->can('delete', new Invoice),
            'clients' => $this->form === null ? [] : BillingContact::query()->whereIn('role', ['cliente', 'entrambi'])->orderBy('name')->pluck('name'),
            'formDueOn' => $this->form === null ? null : $this->dueOn(),
        ];

        if ($this->view === 'mesi') {
            return view('livewire.billing.dues-tab', $data + [
                'calendar' => $this->calendar($open),
                'monthDues' => $this->openMonth === null ? null : $open
                    ->filter(fn (InvoiceDue $due) => $due->due_on?->format('Y-m') === $this->openMonth)
                    ->sortBy(fn (InvoiceDue $due) => $due->due_on->toDateString().$due->invoice->counterparty_name)->values(),
            ]);
        }

        $costs = new LateCosts($dues);
        $late = $costs->late();
        $lateYears = LateCost::years($late, $today);
        $lateYear = in_array((int) $this->lateYear, $lateYears, true) ? (int) $this->lateYear : $today->year;

        return view('livewire.billing.dues-tab', $data + [
            'rows' => match ($this->filter) {
                's' => $overdue,
                'i' => $dues->filter(fn (InvoiceDue $due) => $due->isCollected()),
                't' => $dues,
                default => $open,
            },
            'hasLate' => $late !== [],
            'lateYears' => $lateYears,
            'selectedLateYear' => $lateYear,
            'lateCost' => $costs->forYear($lateYear, self::points($this->inflation), self::points($this->lateInterest)),
            'undatedPayments' => $costs->undatedCount(),
            'inflationPoints' => self::points($this->inflation),
        ]);
    }
}
