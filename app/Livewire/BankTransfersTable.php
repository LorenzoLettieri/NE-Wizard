<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\BankTransfer;
use App\Models\User;
use App\Support\Billing\Iban;
use Illuminate\Database\Eloquent\Builder;
use Rappasoft\LaravelLivewireTables\DataTableComponent;
use Rappasoft\LaravelLivewireTables\Views\Column;
use Rappasoft\LaravelLivewireTables\Views\Filters\DateRangeFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\SelectFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\TextFilter;

class BankTransfersTable extends DataTableComponent
{
    use AuthorizesComponentAccess;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canViewTreasury();
    }

    public function builder(): Builder
    {
        return BankTransfer::query()->with(['transaction', 'media']);
    }

    public function configure(): void
    {
        $this->setPrimaryKey('id');
        $this->setSearchLive();
        $this->setDefaultSort('ordered_on', 'desc');
        $this->setPerPageAccepted([10, 25, 50, 100]);
        $this->setTableWrapperAttributes(['class' => 'table-sticky-head-wrapper table-sticky-actions']);
        $this->setTableAttributes(['class' => 'table-hover']);
        $this->setTheadAttributes(['class' => 'table-sticky-head']);
        $this->setSecondaryHeaderStatus(true);
        $this->setAdditionalSelects([
            'bank_transfers.id as id',
            'bank_transfers.iban as iban',
            'bank_transfers.bank_transaction_id as bank_transaction_id',
            'bank_transfers.count_in_forecast as count_in_forecast',
            'bank_transfers.bank_status as bank_status',
        ]);
    }

    public function filters(): array
    {
        return [
            DateRangeFilter::make('Data', 'ordered_on')
                ->config(['allowInput' => true, 'altFormat' => 'd/m/Y', 'dateFormat' => 'Y-m-d', 'placeholder' => 'Periodo', 'locale' => 'it'])
                ->filter(fn (Builder $builder, array $range) => $builder
                    ->where('bank_transfers.ordered_on', '>=', $range['minDate'])
                    ->where('bank_transfers.ordered_on', '<=', $range['maxDate'])),

            TextFilter::make('Beneficiario', 'beneficiary')
                ->config(['placeholder' => 'Beneficiario'])
                ->filter(fn (Builder $builder, string $value) => $builder->where('bank_transfers.beneficiary_name', 'like', "%$value%")),

            SelectFilter::make('In banca', 'status')
                ->options(['' => 'Tutti', 'pending' => 'In attesa', 'done' => 'Usciti dal conto'])
                ->filter(fn (Builder $builder, string $value) => $value === 'pending'
                    ? $builder->pending()
                    : $builder->whereNotNull('bank_transfers.bank_transaction_id')),
        ];
    }

    public function columns(): array
    {
        return [
            Column::make('Data', 'ordered_on')->format(fn ($value) => $value?->format('d/m/Y'))->sortable()->secondaryHeaderFilter('ordered_on'),
            Column::make('Beneficiario', 'beneficiary_name')->sortable()->searchable()->secondaryHeaderFilter('beneficiary'),
            Column::make('IBAN')->label(fn (BankTransfer $row) => $row->iban ? Iban::format($row->iban) : '-'),
            Column::make('Causale', 'description')->format(fn ($value) => $value ?: '-')->searchable(),
            Column::make('Riferimento', 'reference')->format(fn ($value) => $value ?: '-')->searchable(),
            Column::make('Importo', 'amount')->format(fn ($value, BankTransfer $row) => Cents::format($row->cents()))->sortable(),
            Column::make('In banca')->label(fn (BankTransfer $row) => match (true) {
                $row->transaction !== null => '<span class="badge rounded-pill text-bg-success">Uscito il '.$row->transaction->booked_on->format('d/m/Y').'</span>',
                $row->count_in_forecast => '<span class="badge rounded-pill text-bg-warning">In attesa</span>',
                default => '<span class="badge rounded-pill text-bg-secondary">In attesa, escluso dalla previsione</span>',
            })->html()->secondaryHeaderFilter('status'),
            Column::make('Ricevuta')->label(fn (BankTransfer $row) => view('treasury.transfer-media')->with('row', $row))->html(),
            Column::make('Azioni')->label(fn (BankTransfer $row) => view('treasury.transfers-table-actions')->with('row', $row))->html(),
        ];
    }
}
