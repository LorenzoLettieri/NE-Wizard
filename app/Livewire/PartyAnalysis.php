<?php

namespace App\Livewire;

use App\Domain\Treasury\PartyReport;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\BankStatement;
use App\Models\BankTransfer;
use App\Models\User;
use App\Services\Treasury\CashAnalysis;
use App\Services\Treasury\PartyMovements;
use App\Support\Billing\BillingClock;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Chi ci paga, chi paghiamo e dove vanno i soldi, in un periodo a scelta e con il dettaglio di ogni nome.
 */
class PartyAnalysis extends Component
{
    use AuthorizesComponentAccess;

    public const VIEWS = [
        'clienti' => 'Clienti',
        'fornitori' => 'Fornitori',
        'spese' => 'Dove vanno i soldi',
    ];

    public const PERIODS = [
        'tutto' => 'Tutto il periodo caricato',
        'ultimo' => 'Ultimo estratto conto',
        'anno' => 'Quest\'anno',
        'scorso' => 'Anno scorso',
        'date' => 'Date scelte da me',
    ];

    #[Url(as: 'vista')]
    public $view = 'clienti';

    #[Url(as: 'periodo')]
    public $period = 'tutto';

    #[Url(as: 'dal')]
    public $from = '';

    #[Url(as: 'al')]
    public $to = '';

    public $search = '';

    /** Nome o tipo di spesa di cui si vedono i movimenti */
    #[Url(as: 'nome')]
    public $detail = '';

    protected function canAccessComponent(User $user): bool
    {
        return $user->canViewTreasury();
    }

    public function updatedView(): void
    {
        $this->reset(['search', 'detail']);
    }

    public function show(string $name): void
    {
        $this->detail = $name;
    }

    public function close(): void
    {
        $this->detail = '';
    }

    public function render(PartyMovements $movements, CashAnalysis $analysis)
    {
        // I valori arrivano anche dall'indirizzo della pagina
        $view = is_string($this->view) && isset(self::VIEWS[$this->view]) ? $this->view : 'clienti';
        $period = is_string($this->period) && isset(self::PERIODS[$this->period]) ? $this->period : 'tutto';
        $detail = is_string($this->detail) ? $this->detail : '';
        $coverage = $analysis->coverage();
        [$from, $to] = $this->range($period, $coverage);

        $data = ['selected' => $view, 'selectedPeriod' => $period, 'from_on' => $from, 'to_on' => $to, 'coverage' => $coverage, 'detailName' => $detail];

        if ($view === 'spese') {
            $breakdown = $analysis->breakdown($from, $to);

            return view('livewire.party-analysis', $data + [
                'report' => null,
                'breakdown' => $breakdown,
                'rows' => collect($breakdown->categories),
                'movements' => in_array($detail, array_column($breakdown->categories, 'name'), true) ? $analysis->costsIn($detail, $from, $to) : collect(),
                'receipts' => collect(),
            ]);
        }

        $report = new PartyReport(($view === 'clienti' ? $movements->received($from, $to) : $movements->sent($from, $to))->all());
        $details = collect($report->movementsOf($detail));

        return view('livewire.party-analysis', $data + [
            'report' => $report,
            'breakdown' => null,
            'rows' => $this->matching(collect($report->parties)),
            'movements' => $details,
            'receipts' => $this->receipts($details->pluck('transferId')->filter()),
        ]);
    }

    /**
     * @param  array{CarbonImmutable, CarbonImmutable}|null  $coverage
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function range(string $period, ?array $coverage): array
    {
        $today = BillingClock::today();
        $firstTransfer = BankTransfer::query()->orderBy('ordered_on')->first(['id', 'ordered_on'])?->ordered_on;
        $lastTransfer = BankTransfer::query()->orderByDesc('ordered_on')->first(['id', 'ordered_on'])?->ordered_on;
        $starts = array_filter([$coverage[0] ?? null, $firstTransfer]);
        $ends = array_filter([$coverage[1] ?? null, $lastTransfer]);
        $all = [$starts === [] ? $today : min($starts), $ends === [] ? $today : max($ends)];

        if ($period === 'ultimo') {
            $statement = BankStatement::query()->orderByDesc('period_to')->orderByDesc('period_from')->first();

            return $statement === null ? $all : [$statement->period_from, $statement->period_to];
        }

        return match ($period) {
            'anno' => [$today->startOfYear(), $today],
            'scorso' => [$today->subYear()->startOfYear(), $today->subYear()->endOfYear()->startOfDay()],
            'date' => [$this->day($this->from) ?? $all[0], $this->day($this->to) ?? $all[1]],
            default => $all,
        };
    }

    private function day(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (InvalidFormatException) {
            return null;
        }
    }

    /** @param  Collection<int, array<string, mixed>>  $parties */
    private function matching(Collection $parties): Collection
    {
        $search = is_string($this->search) ? trim($this->search) : '';

        return $search === '' ? $parties : $parties->filter(fn (array $party) => mb_stripos($party['name'], $search) !== false)->values();
    }

    /**
     * @param  Collection<int, int>  $transferIds
     * @return Collection<int, Collection> per bonifico
     */
    private function receipts(Collection $transferIds): Collection
    {
        return $transferIds->isEmpty()
            ? collect()
            : BankTransfer::query()->with('media')->findMany($transferIds->all())->mapWithKeys(fn (BankTransfer $transfer) => [$transfer->id => $transfer->media]);
    }
}
