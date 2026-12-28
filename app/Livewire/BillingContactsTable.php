<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\BillingContact;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Rappasoft\LaravelLivewireTables\DataTableComponent;
use Rappasoft\LaravelLivewireTables\Views\Column;
use Rappasoft\LaravelLivewireTables\Views\Filters\SelectFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\TextFilter;

class BillingContactsTable extends DataTableComponent
{
    use AuthorizesComponentAccess;

    protected $listeners = [
        'billing-contact-saved' => '$refresh',
    ];

    protected function canAccessComponent(User $user): bool
    {
        return $user->canAccessInvoices();
    }

    public function builder(): Builder
    {
        return BillingContact::query()->with('company')->withCount('invoices');
    }

    public function configure(): void
    {
        $this->setPrimaryKey('id');
        $this->setSearchLive();
        $this->setDefaultSort('name', 'asc');
        $this->setPerPageAccepted([10, 25, 50, 100]);
        $this->setTableWrapperAttributes(['class' => 'table-sticky-head-wrapper table-sticky-actions']);
        $this->setTableAttributes(['class' => 'table-hover']);
        $this->setTheadAttributes(['class' => 'table-sticky-head']);
        $this->setSecondaryHeaderStatus(true);
        $this->setAdditionalSelects(['billing_contacts.id as id']);
    }

    public function filters(): array
    {
        return [
            TextFilter::make('Nome', 'name')
                ->config(['placeholder' => 'Nome'])
                ->filter(fn (Builder $builder, string $value) => $builder->where('billing_contacts.name', 'like', "%$value%")),

            SelectFilter::make('Ruolo', 'role')
                ->options(['' => 'Tutti'] + BillingContact::ROLES)
                ->filter(fn (Builder $builder, string $value) => $value === 'cliente' || $value === 'fornitore'
                    // Chi è cliente e fornitore compare in entrambi i filtri
                    ? $builder->whereIn('billing_contacts.role', [$value, 'entrambi'])
                    : $builder->where('billing_contacts.role', $value)),

            SelectFilter::make('Impresa collegata', 'linked')
                ->options(['' => 'Tutti', '1' => 'SI', '0' => 'NO'])
                ->filter(fn (Builder $builder, string $value) => $value === '1'
                    ? $builder->whereNotNull('billing_contacts.company_id')
                    : $builder->whereNull('billing_contacts.company_id')),
        ];
    }

    public function columns(): array
    {
        return [
            Column::make('Nome', 'name')->sortable()->searchable()->secondaryHeaderFilter('name'),
            Column::make('Ruolo', 'role')->format(fn ($value) => BillingContact::ROLES[$value] ?? $value)->sortable()->secondaryHeaderFilter('role'),
            Column::make('Partita IVA', 'vat_number')->format(fn ($value) => $value ?: '-')->sortable()->searchable(),
            Column::make('Codice fiscale', 'tax_code')->format(fn ($value) => $value ?: '-')->searchable(),
            Column::make('Città', 'city')->format(fn ($value) => $value ?: '-')->sortable()->searchable(),
            Column::make('Telefono', 'phone')->format(fn ($value) => $value ?: '-'),
            Column::make('PEC', 'pec')->format(fn ($value) => $value ?: '-'),
            Column::make('Impresa collegata', 'company.name')->format(fn ($value) => $value ?: '-')->sortable()->secondaryHeaderFilter('linked'),
            Column::make('Fatture')->label(fn ($row) => $row->invoices_count),
            Column::make('Azioni')->label(fn ($row) => view('billing.contacts-table-actions')->with('row', $row))->html(),
        ];
    }
}
