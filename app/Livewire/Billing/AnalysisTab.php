<?php

namespace App\Livewire\Billing;

use App\Domain\Treasury\CashAverages;
use App\Domain\Treasury\PartyMovement;
use App\Domain\Treasury\PartyReport;
use App\Models\BankStatement;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\BillingSetting;
use App\Models\ExpenseCategory;
use App\Models\InvoiceDue;
use App\Services\Billing\IssuedInvoices;
use App\Services\Treasury\AccountBalances;
use App\Services\Treasury\CashAnalysis;
use App\Services\Treasury\OwnersSimulation;
use App\Services\Treasury\PartyMovements;
use App\Services\Treasury\TransferTracking;
use App\Support\Billing\BillingClock;
use App\Support\Billing\BillingTab;
use App\Support\Billing\Wording;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Session;

/**
 * Scheda "Analisi": chi ci paga, chi paghiamo, dove vanno i soldi, quanto resistiamo e il prelievo dei soci.
 */
class AnalysisTab extends Tab
{
    public const VIEWS = [
        'clienti' => 'Clienti: quanto ci hanno pagato',
        'fornitori' => 'Fornitori: quanto li abbiamo pagati',
        'spese' => 'Dove vanno i soldi',
        'autonomia' => 'Quanto resistiamo',
        'soci' => 'Prelievo soci',
    ];

    public const PERIODS = [
        'ultimo' => 'Ultimo estratto conto',
        'tutto' => 'Tutto il periodo caricato',
        'anno' => "Quest'anno",
        'scorso' => 'Anno scorso',
        'date' => 'Date scelte da me',
    ];

    #[Session]
    public string $view = 'clienti';

    #[Session]
    public string $period = 'ultimo';

    #[Session]
    public string $from = '';

    #[Session]
    public string $to = '';

    /** Nome o tipo di spesa aperto nella finestra di dettaglio */
    #[Locked]
    public ?string $detail = null;

    /** @var array<string, string>  caselle di "Prelievo soci", come sono scritte */
    public array $owners = [];

    protected function tab(): BillingTab
    {
        return BillingTab::Analysis;
    }

    public function mount(): void
    {
        $this->owners = $this->user()->canViewOwnersWithdrawal() ? OwnersSimulation::typedValues(BillingSetting::current()) : [];
        $this->fillDates();
    }

    public function show(string $view): void
    {
        $this->view = isset($this->views()[$view]) ? $view : 'clienti';
        $this->detail = null;
    }

    public function openDetail(?string $name): void
    {
        $this->detail = $name;
    }

    public function updatedPeriod(): void
    {
        $this->fillDates();
    }

    public function updatedFrom(): void
    {
        $this->period = 'date';
    }

    public function updatedTo(): void
    {
        $this->period = 'date';
    }

    public function toggleFixedCost(string $category, bool $isFixed): void
    {
        abort_unless($this->user()->canEditTreasury(), 403);

        // I bonifici a persone e fornitori si riconoscono dalla ricevuta: la categoria può non esistere ancora
        if (in_array($category, array_column(app(CashAnalysis::class)->averages()->categories, 'name'), true)) {
            ExpenseCategory::query()->firstOrCreate(['name' => $category], ['is_investment' => false])->update(['is_fixed_cost' => $isFixed]);
        }
    }

    public function updatedOwners(mixed $value, string $field): void
    {
        abort_unless($this->user()->canViewOwnersWithdrawal(), 403);

        // Chi può solo guardare prova i numeri senza cambiarli agli altri
        if ($this->user()->canEditTreasury()) {
            BillingSetting::current()->update(OwnersSimulation::column($field, $value));
        }
    }

    /** @return array<string, string> */
    private function views(): array
    {
        return $this->user()->canViewOwnersWithdrawal() ? self::VIEWS : array_diff_key(self::VIEWS, ['soci' => true]);
    }

    private function fillDates(): void
    {
        [$from, $to] = $this->dates();
        $this->from = $from->toDateString();
        $this->to = $to->toDateString();
    }

    /** @return array{CarbonImmutable, CarbonImmutable} */
    private function dates(): array
    {
        $today = BillingClock::today();

        if ($this->period === 'anno') {
            return [$today->startOfYear(), $today];
        }

        if ($this->period === 'scorso') {
            return [$today->subYear()->startOfYear(), $today->subYear()->endOfYear()->startOfDay()];
        }

        if ($this->period === 'ultimo' && ($latest = $this->latestStatement()) !== null) {
            return $latest;
        }

        [$first, $last] = $this->loadedDates() ?? [$today, $today];

        return $this->period === 'date'
            ? [Wording::typedDate($this->from) ?? $first, Wording::typedDate($this->to) ?? $today]
            : [$first, $last];
    }

    /** @return array{CarbonImmutable, CarbonImmutable}|null */
    private function latestStatement(): ?array
    {
        $statement = BankStatement::query()->whereNotNull('period_from')->whereNotNull('period_to')->orderByDesc('period_to')->orderByDesc('period_from')->first();

        return $statement === null ? null : [$statement->period_from, $statement->period_to];
    }

    /** @return array{CarbonImmutable, CarbonImmutable}|null  dalla prima all'ultima data tra movimenti e ricevute */
    private function loadedDates(): ?array
    {
        $dates = array_filter([
            BankTransaction::query()->min('booked_on'), BankTransaction::query()->max('booked_on'),
            BankTransfer::query()->min('ordered_on'), BankTransfer::query()->max('ordered_on'),
        ]);

        return $dates === [] ? null : [CarbonImmutable::parse(min($dates))->startOfDay(), CarbonImmutable::parse(max($dates))->startOfDay()];
    }

    /** Il periodo di cui parlano i numeri: quello scelto, ristretto ai movimenti caricati */
    private function periodText(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $firstKnown, CarbonImmutable $lastKnown): string
    {
        return 'dal '.Wording::date($from->max($firstKnown)).' al '.Wording::date($to->min($lastKnown));
    }

    /** @return array<string, mixed> */
    private function parties(CarbonImmutable $from, CarbonImmutable $to, ?array $coverage): array
    {
        $isReceived = $this->view === 'clienti';
        $movements = app(PartyMovements::class);
        $movements = ($isReceived ? $movements->received() : $movements->sent())
            ->filter(fn (PartyMovement $movement) => $movement->on->betweenIncluded($from, $to))->values();
        $report = new PartyReport($movements->all());
        $data = ['isReceived' => $isReceived, 'report' => $report];

        if ($report->parties === []) {
            return $data;
        }

        // Le ricevute possono essere più vecchie dei movimenti caricati
        $first = $isReceived || ($coverage && $movements->min('on')->gt($coverage[0]) && $report->unverifiedCount === 0) ? $coverage[0] : $movements->min('on');
        $open = $isReceived ? app(IssuedInvoices::class)->open() : collect();

        return $data + [
            'periodText' => $this->periodText($from, $to, $first, $coverage[1] ?? $movements->max('on')),
            'openCount' => $open->count(),
            'openCents' => $open->sum(fn (InvoiceDue $due) => $due->netCents()),
        ] + $this->partyDetail($report);
    }

    /** @return array<string, mixed> */
    private function partyDetail(PartyReport $report): array
    {
        $movements = $this->detail === null ? [] : $report->movementsOf($this->detail);

        return [
            'detailMovements' => $movements,
            'receipts' => BankTransfer::query()->with('media')->findMany(array_filter(array_map(fn (PartyMovement $movement) => $movement->transferId, $movements)))
                ->mapWithKeys(fn (BankTransfer $transfer) => [$transfer->id => $transfer->media->last()]),
        ];
    }

    /** @return array<string, mixed> */
    private function spending(CarbonImmutable $from, CarbonImmutable $to, ?array $coverage): array
    {
        $transactions = app(CashAnalysis::class)->movements($from, $to);

        return ['breakdown' => CashAnalysis::breakdown($transactions)] + ($transactions->isEmpty() ? [] : [
            'periodText' => $this->periodText($from, $to, ...$coverage),
            'detailTransactions' => $this->detail === null ? new Collection : $transactions
                ->filter(fn (BankTransaction $transaction) => ! $transaction->isIncoming() && CashAnalysis::categoryOf($transaction) === $this->detail)
                ->reverse()->values(),
        ]);
    }

    /** @return array<string, mixed> */
    private function runway(CashAverages $averages): array
    {
        $balance = app(AccountBalances::class)->current();

        return [
            'averages' => $averages,
            'balance' => $balance,
            'daysPayingAll' => CashAverages::autonomyDays($balance['cents'] ?? null, $averages->averageCosts),
            'daysPayingFixed' => CashAverages::autonomyDays($balance['cents'] ?? null, $averages->averageFixedCosts),
            'pendingCents' => app(TransferTracking::class)->pending()->sum(fn (BankTransfer $transfer) => $transfer->cents()),
            'canEdit' => $this->user()->canEditTreasury(),
        ];
    }

    /** @return array<string, mixed> */
    private function ownersData(CashAverages $averages): array
    {
        return ['averages' => $averages] + ($averages->isEmpty() ? [] : app(OwnersSimulation::class)->results($this->owners, $averages));
    }

    public function render()
    {
        $views = $this->views();
        $this->view = isset($views[$this->view]) ? $this->view : 'clienti';
        $this->period = isset(self::PERIODS[$this->period]) ? $this->period : 'ultimo';
        $data = ['views' => $views, 'hasPeriod' => ! in_array($this->view, ['autonomia', 'soci'], true)];

        if (! $data['hasPeriod']) {
            $averages = app(CashAnalysis::class)->averages();

            return view('livewire.billing.analysis-tab', $data + ($this->view === 'soci' ? $this->ownersData($averages) : $this->runway($averages)));
        }

        [$from, $to] = $this->dates();
        $coverage = app(TransferTracking::class)->coverage();

        if ($from->gt($to)) {
            return view('livewire.billing.analysis-tab', $data + ['isReversed' => true]);
        }

        return view('livewire.billing.analysis-tab', $data + [
            'isReversed' => false,
            'coverage' => $coverage,
            'isBeyondLoaded' => $this->period !== 'tutto' && $coverage !== null
                && (($this->view !== 'fornitori' && $from->lt($coverage[0])) || ($to->gt($coverage[1]) && $to->lte(BillingClock::today()))),
            'coverageText' => $coverage === null ? 'Nessun estratto conto caricato.'
                : 'Movimenti della banca caricati dal '.Wording::date($coverage[0]).' al '.Wording::date($coverage[1]).'.',
            'detailFrom' => $from,
            'detailTo' => $to,
        ] + ($this->view === 'spese' ? $this->spending($from, $to, $coverage) : $this->parties($from, $to, $coverage)));
    }
}
