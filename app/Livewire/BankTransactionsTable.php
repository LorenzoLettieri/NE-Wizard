<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Rappasoft\LaravelLivewireTables\DataTableComponent;
use Rappasoft\LaravelLivewireTables\Views\Column;
use Rappasoft\LaravelLivewireTables\Views\Filters\DateRangeFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\SelectFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\TextFilter;

class BankTransactionsTable extends DataTableComponent
{
    use AuthorizesComponentAccess;

    protected $listeners = [
        'bank-transactions-changed' => '$refresh',
    ];

    protected function canAccessComponent(User $user): bool
    {
        return $user->canViewTreasury();
    }

    public function builder(): Builder
    {
        return BankTransaction::query()->with(BankTransaction::LINKS);
    }

    public function configure(): void
    {
        $this->setPrimaryKey('id');
        $this->setSearchLive();
        $this->setDefaultSort('booked_on', 'desc');
        $this->setPerPageAccepted([25, 50, 100]);
        $this->setTableWrapperAttributes(['class' => 'table-sticky-head-wrapper table-sticky-actions']);
        $this->setTableAttributes(['class' => 'table-hover']);
        $this->setTheadAttributes(['class' => 'table-sticky-head']);
        $this->setSecondaryHeaderStatus(true);
        $this->setAdditionalSelects([
            'bank_transactions.id as id',
            'bank_transactions.amount as amount',
            'bank_transactions.is_internal_transfer as is_internal_transfer',
        ]);
        // Le descrizioni della banca sono lunghe: vanno a capo invece di allargare la tabella
        $this->setTdAttributes(fn (Column $column) => $column->getTitle() === 'Descrizione'
            ? ['class' => 'text-wrap text-break', 'style' => 'min-width: 18rem']
            : []);
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('Data', 'booked_on')
                ->config(['allowInput' => true, 'altFormat' => 'd/m/Y', 'dateFormat' => 'Y-m-d', 'placeholder' => 'Periodo', 'locale' => 'it'])
                ->filter(fn (Builder $builder, array $range) => $builder
                    ->where('bank_transactions.booked_on', '>=', $range['minDate'])
                    ->where('bank_transactions.booked_on', '<=', $range['maxDate'])),

            SelectFilter::make('Conto', 'account')
                ->options(['' => 'Tutti'] + BankAccount::query()->orderBy('name')->pluck('name', 'id')->all())
                ->filter(fn (Builder $builder, string $value) => $builder->where('bank_transactions.bank_account_id', $value)),

            TextFilter::make('Descrizione', 'description')
                ->config(['placeholder' => 'Descrizione'])
                ->filter(fn (Builder $builder, string $value) => $builder->where('bank_transactions.description', 'like', "%$value%")),

            SelectFilter::make('Categoria', 'category')
                ->options(['' => 'Tutte', 'none' => 'Uscite senza categoria'] + ExpenseCategory::query()->orderBy('name')->pluck('name', 'id')->all())
                ->filter(fn (Builder $builder, string $value) => $value === 'none'
                    ? $builder->outgoing()->whereNull('bank_transactions.expense_category_id')->where('bank_transactions.is_internal_transfer', false)
                    : $builder->where('bank_transactions.expense_category_id', $value)),

            SelectFilter::make('Direzione', 'direction')
                ->options(['' => 'Tutti', 'in' => 'Entrate', 'out' => 'Uscite'])
                ->filter(fn (Builder $builder, string $value) => $value === 'in' ? $builder->incoming() : $builder->outgoing()),

            SelectFilter::make('Abbinamento', 'match')
                ->options(['' => 'Tutti', 'open' => 'Da abbinare', 'matched' => 'Abbinati', 'internal' => 'Giri tra conti propri'])
                ->filter(function (Builder $builder, string $value): void {
                    match ($value) {
                        'open' => $builder->unlinked(),
                        'matched' => $builder->linked(),
                        'internal' => $builder->where('bank_transactions.is_internal_transfer', true),
                        default => null,
                    };
                }),
        ];
    }

    public function columns(): array
    {
        return [
            Column::make('Data', 'booked_on')->format(fn ($value) => $value?->format('d/m/Y'))->sortable()->secondaryHeaderFilter('booked_on'),
            Column::make('Conto', 'account.name')->sortable()->secondaryHeaderFilter('account'),
            Column::make('Descrizione', 'description')->searchable()->secondaryHeaderFilter('description'),
            Column::make('Categoria', 'category.name')->format(fn ($value) => $value ?: '-')->sortable()->secondaryHeaderFilter('category'),
            Column::make('Abbinato a')->label(fn (BankTransaction $row) => view('treasury.transaction-links')->with('row', $row))->html()->secondaryHeaderFilter('match'),
            Column::make('Importo', 'amount')
                ->format(fn ($value, BankTransaction $row) => '<span class="text-nowrap '.($row->isIncoming() ? 'text-success-emphasis' : '').'">'.Cents::format($row->cents()).'</span>')
                ->html()->sortable()->secondaryHeaderFilter('direction'),
            Column::make('Azioni')
                ->label(fn (BankTransaction $row) => view('treasury.transactions-table-actions')->with('row', $row))
                ->html()
                ->hideIf(! auth()->user()->canEditTreasury()),
        ];
    }
}
