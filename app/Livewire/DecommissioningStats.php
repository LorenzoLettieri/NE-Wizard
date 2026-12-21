<?php

namespace App\Livewire;

use App\Models\Company;
use App\Models\Decommissioning;
use App\Models\User;
use App\Support\Authorization\PermissionCatalog;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Component;

class DecommissioningStats extends Component
{
    use AuthorizesComponentAccess;

    // Il report è fatto di totali economici
    protected function canAccessComponent(User $user): bool
    {
        return $user->canViewDecommissioningReport();
    }

    private const TIMEZONE = 'Europe/Rome';
    private const COUNTED_STATUSES = [
        'in_progress_count' => 'In Lavorazione',
        'suspended_count' => 'Sospeso',
        'completed_count' => 'Fine Lavori',
    ];

    public $startDate;

    public $endDate;

    public $designerId = '';

    public $companyId = '';

    public function mount(): void
    {
        $now = Carbon::now(self::TIMEZONE);
        $this->startDate = $now->copy()->startOfMonth()->toDateString();
        $this->endDate = $now->toDateString();
    }

    public function render()
    {
        [$startDate, $endDate] = $this->resolveReportRange($this->startDate, $this->endDate);
        $designers = $this->resolveDesigners();
        $rows = $this->buildRows($designers, $startDate, $endDate);

        return view('livewire.decommissioning-stats', [
            'rows' => $rows,
            'summary' => $this->buildSummary($rows),
            'designerOptions' => User::permission(PermissionCatalog::DECO_ASSIGNABLE)->orderBy('name')->get(['id', 'name']),
            'companyOptions' => Company::orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function resetFilters(): void
    {
        $this->designerId = '';
        $this->companyId = '';

        $now = Carbon::now(self::TIMEZONE);
        $this->startDate = $now->copy()->startOfMonth()->toDateString();
        $this->endDate = $now->toDateString();
    }

    private function resolveReportRange(string $startDate, string $endDate): array
    {
        return [
            Carbon::parse($startDate, self::TIMEZONE)->startOfDay()->setTimezone('UTC'),
            Carbon::parse($endDate, self::TIMEZONE)->endOfDay()->setTimezone('UTC'),
        ];
    }

    private function resolveDesigners(): Collection
    {
        return User::permission(PermissionCatalog::DECO_ASSIGNABLE)
            ->when($this->designerId !== '', fn (Builder $query) => $query->whereKey($this->designerId))
            ->orderBy('name')
            ->get();
    }

    private function buildRows(Collection $designers, Carbon $startDate, Carbon $endDate): array
    {
        if ($designers->isEmpty()) {
            return [];
        }

        $decommissionings = Decommissioning::query()
            ->whereIn('progettista_id', $designers->pluck('id')->all())
            ->whereBetween('created_at', [$startDate, $endDate])
            ->when($this->companyId !== '', fn (Builder $query) => $query->where('company_id', $this->companyId))
            ->get()
            ->groupBy('progettista_id');

        return $designers
            ->map(fn (User $designer): array => $this->buildDesignerRow(
                $designer,
                $decommissionings->get($designer->id, collect()),
            ))
            ->values()
            ->all();
    }

    private function buildDesignerRow(User $designer, Collection $decommissionings): array
    {
        $completed = $decommissionings->where('status', 'Fine Lavori');

        return [
            'designer_id' => $designer->id,
            'designer_name' => $designer->name,
            ...$this->statusCounts($decommissionings),
            'rework_count' => $decommissionings->where('rework', true)->count(),
            'paid_prog_total' => $this->sumAmount($completed->where('pagata_prog', true), 'tot_prog'),
            'unpaid_prog_total' => $this->sumAmount($completed->where('pagata_prog', false), 'tot_prog'),
            'paid_ne_total' => $this->sumAmount($completed->where('pagata_ne', true), 'tot_ne'),
            'agio_total' => $this->sumAmount($completed, 'agio'),
        ];
    }

    private function statusCounts(Collection $decommissionings): array
    {
        $counts = [];

        foreach (self::COUNTED_STATUSES as $key => $status) {
            $counts[$key] = $decommissionings->where('status', $status)->count();
        }

        return $counts;
    }

    private function sumAmount(Collection $decommissionings, string $field): float
    {
        return round((float) $decommissionings->sum(fn (Decommissioning $decommissioning) => (float) ($decommissioning->{$field} ?? 0)), 2);
    }

    private function buildSummary(array $rows): array
    {
        return [
            'in_progress_count' => array_sum(array_column($rows, 'in_progress_count')),
            'suspended_count' => array_sum(array_column($rows, 'suspended_count')),
            'completed_count' => array_sum(array_column($rows, 'completed_count')),
            'paid_prog_total' => round(array_sum(array_column($rows, 'paid_prog_total')), 2),
            'unpaid_prog_total' => round(array_sum(array_column($rows, 'unpaid_prog_total')), 2),
            'paid_ne_total' => round(array_sum(array_column($rows, 'paid_ne_total')), 2),
            'agio_total' => round(array_sum(array_column($rows, 'agio_total')), 2),
        ];
    }
}
