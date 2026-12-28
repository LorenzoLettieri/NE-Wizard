<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\Invoice;
use App\Models\User;
use App\Support\Billing\BillingClock;
use Illuminate\Database\Eloquent\Builder;
use Rappasoft\LaravelLivewireTables\DataTableComponent;
use Rappasoft\LaravelLivewireTables\Views\Column;
use Rappasoft\LaravelLivewireTables\Views\Filters\DateRangeFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\SelectFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\TextFilter;

class InvoicesTable extends DataTableComponent
{
    use AuthorizesComponentAccess;

    protected $listeners = [
        'invoice-payments-changed' => '$refresh',
    ];

    protected function canAccessComponent(User $user): bool
    {
        return $user->canAccessInvoices();
    }

    public function builder(): Builder
    {
        return Invoice::query()
            ->with(['dues.payments', 'creditApplications'])
            ->withCount('media');
    }

    public function configure(): void
    {
        $this->setPrimaryKey('id');
        $this->setSearchLive();
        $this->setDefaultSort('issued_on', 'desc');
        $this->setPerPageAccepted([10, 25, 50, 100]);
        $this->setTableWrapperAttributes(['class' => 'table-sticky-head-wrapper table-sticky-actions']);
        $this->setTableAttributes(['class' => 'table-hover']);
        $this->setTheadAttributes(['class' => 'table-sticky-head']);
        $this->setSecondaryHeaderStatus(true);
        // Servono a stato, segno degli importi e azioni anche se non sono colonne della tabella
        $this->setAdditionalSelects([
            'invoices.id as id',
            'invoices.payable_amount as payable_amount',
            'invoices.billing_contact_id as billing_contact_id',
            'invoices.source as source',
        ]);
    }

    public function filters(): array
    {
        return [
            SelectFilter::make('Direzione', 'direction')
                ->options(['' => 'Tutte'] + Invoice::DIRECTIONS)
                ->filter(fn (Builder $builder, string $value) => $builder->where('invoices.direction', $value)),

            DateRangeFilter::make('Data', 'issued_on')
                ->config(['allowInput' => true, 'altFormat' => 'd/m/Y', 'dateFormat' => 'Y-m-d', 'placeholder' => 'Periodo', 'locale' => 'it'])
                ->filter(fn (Builder $builder, array $range) => $builder
                    ->where('invoices.issued_on', '>=', $range['minDate'])
                    ->where('invoices.issued_on', '<=', $range['maxDate'])),

            TextFilter::make('Numero', 'number')
                ->config(['placeholder' => 'Numero'])
                ->filter(fn (Builder $builder, string $value) => $builder->where('invoices.number', 'like', "%$value%")),

            TextFilter::make('Contatto', 'counterparty')
                ->config(['placeholder' => 'Contatto'])
                ->filter(fn (Builder $builder, string $value) => $builder->where('invoices.counterparty_name', 'like', "%$value%")),

            SelectFilter::make('Tipo', 'type')
                ->options(['' => 'Tutti', 'invoice' => 'Fatture', 'credit_note' => 'Note di credito'])
                ->filter(fn (Builder $builder, string $value) => $value === 'invoice'
                    ? $builder->invoicesOnly()
                    : $builder->where('invoices.document_type', Invoice::CREDIT_NOTE_TYPE)),

            SelectFilter::make('Stato', 'status')
                ->options([
                    '' => 'Tutti',
                    'open' => 'Da saldare',
                    'overdue' => 'Scadute',
                    'partial' => 'Parziali',
                    'settled' => 'Saldate',
                ])
                ->filter(function (Builder $builder, string $value): void {
                    match ($value) {
                        'open' => $builder->whereHas('dues', fn ($dues) => $dues->open()),
                        'overdue' => $builder->whereHas('dues', fn ($dues) => $dues->open()->where('due_on', '<', BillingClock::today()->toDateString())),
                        'partial' => $builder->whereHas('dues', fn ($dues) => $dues->open())->whereHas('payments'),
                        'settled' => $builder->invoicesOnly()->whereDoesntHave('dues', fn ($dues) => $dues->open()),
                        default => null,
                    };
                }),
        ];
    }

    public function columns(): array
    {
        return [
            Column::make('Data', 'issued_on')->format(fn ($value) => $value?->format('d/m/Y'))->sortable()->secondaryHeaderFilter('issued_on'),
            Column::make('Numero', 'number')->sortable()->searchable()->secondaryHeaderFilter('number'),
            Column::make('Direzione', 'direction')->format(fn ($value) => Invoice::DIRECTIONS[$value] ?? $value)->sortable()->secondaryHeaderFilter('direction'),
            Column::make('Tipo', 'document_type')->format(fn ($value) => Invoice::DOCUMENT_TYPES[$value] ?? $value)->sortable()->secondaryHeaderFilter('type'),
            Column::make('Contatto', 'counterparty_name')->sortable()->searchable()->secondaryHeaderFilter('counterparty'),
            Column::make('Totale', 'total_amount')->format(fn ($value, Invoice $row) => Cents::format($row->signedCents('total_amount')))->sortable(),
            Column::make('Residuo')->label(fn (Invoice $row) => Cents::format($row->isCreditNote() ? -$row->unappliedCreditCents() : $row->balance()->residualCents())),
            Column::make('Stato')->label(fn (Invoice $row) => view('invoices.status-badge', ['invoice' => $row]))->html()->secondaryHeaderFilter('status'),
            Column::make('Prossima scadenza')->label(fn (Invoice $row) => $row->balance()->nextDueOn()?->format('d/m/Y') ?? '-'),
            Column::make('Allegati')
                ->label(fn ($row) => ($row->media_count ?? 0) > 0
                    ? '<span class="badge rounded-pill text-bg-success" title="Allegati presenti"><i class="bi bi-check-lg"></i></span>'
                    : '<span class="badge rounded-pill text-bg-secondary" title="Nessun allegato"><i class="bi bi-x-lg"></i></span>')
                ->html(),
            Column::make('Azioni')->label(fn ($row) => view('invoices.invoices-table-actions')->with('row', $row))->html(),
        ];
    }
}
