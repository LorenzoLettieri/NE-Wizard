<?php

namespace App\Livewire;

use App\Models\Company;
use App\Models\Decommissioning;
use App\Models\Regione;
use App\Models\User;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Support\Authorization\PermissionCatalog;
use App\Support\StatusBadge;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Rappasoft\LaravelLivewireTables\DataTableComponent;
use Rappasoft\LaravelLivewireTables\Views\Column;
use Rappasoft\LaravelLivewireTables\Views\Filters\DateRangeFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\SelectFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\TextFilter;

class DecommissioningTable extends DataTableComponent
{
    use AuthorizesComponentAccess;

    protected function canAccessComponent(User $user): bool
    {
        return $user->can(PermissionCatalog::DECO_ACCESS);
    }

    protected $listeners = [
        'decommissioningUpdated' => '$refresh',
    ];

    public function builder(): Builder
    {
        $query = Decommissioning::query()
            ->with(['company', 'central', 'comune', 'regione', 'progettista'])
            ->withCount('media');

        if (Auth::user()->canViewAllDecommissionings()) {
            return $query;
        }

        return $query->where('decommissionings.progettista_id', Auth::id());
    }

    public function configure(): void
    {
        $this->setPrimaryKey('id');
        $this->setSearchLive();
        $this->setDefaultSort('created_at', 'desc');
        $this->setPerPageAccepted([10, 25, 50, 100]);
        $this->setTableWrapperAttributes(['class' => 'table-sticky-head-wrapper table-sticky-actions']);
        $this->setTableAttributes(['class' => 'table-hover']);
        $this->setTheadAttributes(['class' => 'table-sticky-head']);
        $this->setSecondaryHeaderStatus(true);
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('Data Inserimento', 'created_at')
                ->config(['locale' => 'it'])
                ->filter(fn (Builder $builder, array $range) => $builder
                    ->whereDate('decommissionings.created_at', '>=', $range['minDate'])
                    ->whereDate('decommissionings.created_at', '<=', $range['maxDate'])),

            SelectFilter::make('Stato', 'status')
                ->options([
                    '' => 'Tutti',
                    'Da Lavorare' => 'Da Lavorare',
                    'In Lavorazione' => 'In Lavorazione',
                    'Sospeso' => 'Sospeso',
                    'Fine Lavori' => 'Fine Lavori',
                    'Annullato' => 'Annullato',
                ])
                ->filter(fn (Builder $builder, string $value) => $builder->where('status', $value)),

            SelectFilter::make('Rework', 'rework')
                ->options(['' => 'Tutti', '1' => 'SI', '0' => 'NO'])
                ->filter(fn (Builder $builder, string $value) => $builder->where('rework', $value)),

            TextFilter::make('CLLI', 'clli')
                ->filter(fn (Builder $builder, string $value) => $builder->where('clli', 'like', "%{$value}%")),

            SelectFilter::make('Impresa', 'company_id')
                ->options(['' => 'Tutte'] + Company::orderBy('name')->pluck('name', 'id')->toArray())
                ->filter(fn (Builder $builder, string $value) => $builder->where('decommissionings.company_id', $value)),

            // Comuni e centrali sono migliaia: filtro testuale invece di una select con tutte le voci
            TextFilter::make('Centrale', 'central_filter')
                ->config(['placeholder' => 'Centrale'])
                ->filter(fn (Builder $builder, string $value) => $builder->whereHas('central', fn (Builder $query) => $query->where('central', 'like', "%{$value}%"))),

            TextFilter::make('Comune', 'comune_filter')
                ->config(['placeholder' => 'Comune'])
                ->filter(fn (Builder $builder, string $value) => $builder->whereHas('comune', fn (Builder $query) => $query->where('name', 'like', "%{$value}%"))),

            SelectFilter::make('Regione', 'regione_id')
                ->options(['' => 'Tutte'] + Regione::orderBy('nome')->pluck('nome', 'id')->toArray())
                ->filter(fn (Builder $builder, string $value) => $builder->where('regione_id', $value)),

            SelectFilter::make('Progettista', 'progettista_id')
                ->options(['' => 'Tutti'] + User::permission(PermissionCatalog::DECO_ASSIGNABLE)->orderBy('name')->pluck('name', 'id')->toArray())
                ->filter(fn (Builder $builder, string $value) => $builder->where('progettista_id', $value)),

            DateRangeFilter::make('FL Permesso', 'fl_permesso')
                ->config(['locale' => 'it'])
                ->filter(fn (Builder $builder, array $range) => $builder
                    ->whereDate('fl_permesso', '>=', $range['minDate'])
                    ->whereDate('fl_permesso', '<=', $range['maxDate'])),

            DateRangeFilter::make('Data IL', 'data_il')
                ->config(['locale' => 'it'])
                ->filter(fn (Builder $builder, array $range) => $builder
                    ->whereDate('data_il', '>=', $range['minDate'])
                    ->whereDate('data_il', '<=', $range['maxDate'])),

            DateRangeFilter::make('Data FL', 'data_fl')
                ->config(['locale' => 'it'])
                ->filter(fn (Builder $builder, array $range) => $builder
                    ->whereDate('data_fl', '>=', $range['minDate'])
                    ->whereDate('data_fl', '<=', $range['maxDate'])),

            TextFilter::make('Permesso Ente', 'permesso_ente')
                ->filter(fn (Builder $builder, string $value) => $builder->where('permesso_ente', 'like', "%{$value}%")),

            TextFilter::make('Q1', 'qty_1')
                ->filter(fn (Builder $builder, string $value) => $builder->where('qty_1', $value)),

            TextFilter::make('Q2', 'qty_2')
                ->filter(fn (Builder $builder, string $value) => $builder->where('qty_2', $value)),

            TextFilter::make('Q3', 'qty_3')
                ->filter(fn (Builder $builder, string $value) => $builder->where('qty_3', $value)),

            TextFilter::make('Q4', 'qty_4')
                ->filter(fn (Builder $builder, string $value) => $builder->where('qty_4', $value)),

            TextFilter::make('Q5', 'qty_5')
                ->filter(fn (Builder $builder, string $value) => $builder->where('qty_5', $value)),

            TextFilter::make('Q6', 'qty_6')
                ->filter(fn (Builder $builder, string $value) => $builder->where('qty_6', $value)),
        ];
    }

    public function columns(): array
    {
        return [
            Column::make('Data Inserimento', 'created_at')
                ->format(fn ($value) => Carbon::parse($value)->setTimezone('Europe/Rome')->format('d/m/Y'))
                ->sortable()
                ->secondaryHeaderFilter('created_at'),

            Column::make('Stato', 'status')
                ->format(fn ($value) => StatusBadge::decommissioning($value))
                ->html()
                ->sortable()
                ->secondaryHeaderFilter('status'),

            Column::make('Rework', 'rework')
                ->format(fn ($value) => $value ? 'SI' : 'NO')
                ->sortable()
                ->secondaryHeaderFilter('rework'),

            Column::make('CLLI', 'clli')
                ->sortable()
                ->searchable()
                ->secondaryHeaderFilter('clli'),

            Column::make('Impresa', 'company.name')
                ->sortable()
                ->searchable()
                ->secondaryHeaderFilter('company_id'),

            Column::make('Centrale', 'central.central')
                ->sortable()
                ->searchable()
                ->secondaryHeaderFilter('central_filter'),

            Column::make('Comune', 'comune.name')
                ->sortable()
                ->searchable()
                ->secondaryHeaderFilter('comune_filter'),

            Column::make('Regione', 'regione.nome')
                ->sortable()
                ->searchable()
                ->secondaryHeaderFilter('regione_id'),

            Column::make('Permesso Ente', 'permesso_ente')
                ->sortable()
                ->searchable()
                ->secondaryHeaderFilter('permesso_ente'),

            Column::make('FL Permesso', 'fl_permesso')
                ->format(fn ($value) => $value ? Carbon::parse($value)->format('d/m/Y') : '-')
                ->sortable()
                ->secondaryHeaderFilter('fl_permesso'),

            Column::make('Progettista', 'progettista.name')
                ->sortable()
                ->searchable()
                ->secondaryHeaderFilter('progettista_id'),

            Column::make('Data IL', 'data_il')
                ->format(fn ($value) => $value ? Carbon::parse($value)->format('d/m/Y') : '-')
                ->sortable()
                ->secondaryHeaderFilter('data_il'),

            Column::make('Data FL', 'data_fl')
                ->format(fn ($value) => $value ? Carbon::parse($value)->format('d/m/Y') : '-')
                ->sortable()
                ->secondaryHeaderFilter('data_fl'),

            Column::make('Q1', 'qty_1')->sortable()->secondaryHeaderFilter('qty_1'),
            Column::make('Q2', 'qty_2')->sortable()->secondaryHeaderFilter('qty_2'),
            Column::make('Q3', 'qty_3')->sortable()->secondaryHeaderFilter('qty_3'),
            Column::make('Q4', 'qty_4')->sortable()->secondaryHeaderFilter('qty_4'),
            Column::make('Q5', 'qty_5')->sortable()->secondaryHeaderFilter('qty_5'),
            Column::make('Q6', 'qty_6')->sortable()->secondaryHeaderFilter('qty_6'),

            Column::make('Allegati')
                ->label(fn ($row) => ($row->media_count ?? 0) > 0
                    ? '<span class="badge rounded-pill text-bg-success" title="Allegati presenti"><i class="bi bi-check-lg"></i></span>'
                    : '<span class="badge rounded-pill text-bg-danger" title="Nessun allegato"><i class="bi bi-x-lg"></i></span>')
                ->html(),

            // Colonne economiche: aggiunte solo a chi può vederle, non solo nascoste,
            // così non si possono nemmeno ordinare o filtrare dal browser
            ...(Auth::user()->canViewDecommissioningFinance() ? [
                Column::make('Tot Prog', 'tot_prog')
                    ->format(fn ($value) => number_format((float) $value, 2, ',', '.') . ' €'),

                Column::make('Tot NE', 'tot_ne')
                    ->format(fn ($value) => number_format((float) $value, 2, ',', '.') . ' €'),

                Column::make('Agio', 'agio')
                    ->format(fn ($value) => number_format((float) $value, 2, ',', '.') . ' €'),

                Column::make('Pagata Prog', 'pagata_prog')
                    ->format(fn ($value) => $value ? 'SI' : 'NO'),

                Column::make('Pagata NE', 'pagata_ne')
                    ->format(fn ($value) => $value ? 'SI' : 'NO'),

                Column::make('Val', 'val')
                    ->label(fn ($row) => $row->val
                        ? '<span class="badge rounded-pill text-bg-success" title="Vero"><i class="bi bi-check-lg"></i></span>'
                        : '<span class="badge rounded-pill text-bg-danger" title="Falso"><i class="bi bi-x-lg"></i></span>')
                    ->html(),
            ] : []),

            Column::make('Azioni')
                ->label(fn ($row) => view('decommissionings.decommissionings-table-actions', ['row' => $row]))
                ->html(),
        ];
    }
}
