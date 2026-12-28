<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\User;
use App\Support\Billing\BillingClock;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Rappasoft\LaravelLivewireTables\DataTableComponent;
use Rappasoft\LaravelLivewireTables\Views\Column;
use Rappasoft\LaravelLivewireTables\Views\Filters\DateRangeFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\SelectFilter;
use Rappasoft\LaravelLivewireTables\Views\Filters\TextFilter;

class InvoiceDuesTable extends DataTableComponent
{
    use AuthorizesComponentAccess;

    #[Locked]
    public string $direction = Invoice::ISSUED;

    protected $listeners = [
        'invoice-payments-changed' => '$refresh',
    ];

    protected function canAccessComponent(User $user): bool
    {
        return $user->canAccessInvoices();
    }

    public function builder(): Builder
    {
        $query = InvoiceDue::query()
            ->with('payments')
            ->where('invoice.direction', $this->direction);

        // Di norma si vedono solo le rate da saldare; quelle saldate servono per annullare un incasso
        return $this->getAppliedFilterWithValue('status') === 'settled' ? $query : $query->open();
    }

    public function configure(): void
    {
        $this->setPrimaryKey('id');
        $this->setSearchLive();
        $this->setDefaultSort('due_on', 'asc');
        $this->setPerPageAccepted([10, 25, 50, 100]);
        $this->setTableWrapperAttributes(['class' => 'table-sticky-head-wrapper table-sticky-actions']);
        $this->setTableAttributes(['class' => 'table-hover']);
        $this->setTheadAttributes(['class' => 'table-sticky-head']);
        $this->setSecondaryHeaderStatus(true);
        $this->setAdditionalSelects(['invoice_dues.id as id', 'invoice_dues.amount as amount']);
    }

    public function filters(): array
    {
        $today = BillingClock::today()->toDateString();
        $limit = BillingClock::today()->addDays(30)->toDateString();

        return [
            DateRangeFilter::make('Scadenza', 'due_on')
                ->config(['allowInput' => true, 'altFormat' => 'd/m/Y', 'dateFormat' => 'Y-m-d', 'placeholder' => 'Periodo', 'locale' => 'it'])
                ->filter(fn (Builder $builder, array $range) => $builder
                    ->where('invoice_dues.due_on', '>=', $range['minDate'])
                    ->where('invoice_dues.due_on', '<=', $range['maxDate'])),

            SelectFilter::make('Stato', 'status')
                ->options([
                    '' => 'Da saldare',
                    'overdue' => 'Scadute',
                    'soon' => 'Entro 30 giorni',
                    'later' => 'Più avanti',
                    'undated' => 'Senza scadenza',
                    'settled' => 'Saldate',
                ])
                ->filter(function (Builder $builder, string $value) use ($today, $limit): void {
                    match ($value) {
                        'overdue' => $builder->where('invoice_dues.due_on', '<', $today),
                        'soon' => $builder->whereBetween('invoice_dues.due_on', [$today, $limit]),
                        'later' => $builder->where('invoice_dues.due_on', '>', $limit),
                        'undated' => $builder->whereNull('invoice_dues.due_on'),
                        'settled' => $builder->whereRaw(InvoiceDue::RESIDUAL_SQL.' <= 0'),
                        default => null,
                    };
                }),

            TextFilter::make('Contatto', 'counterparty')
                ->config(['placeholder' => 'Contatto'])
                ->filter(fn (Builder $builder, string $value) => $builder->where('invoice.counterparty_name', 'like', "%$value%")),
        ];
    }

    public function columns(): array
    {
        $today = BillingClock::today();

        return [
            Column::make('Scadenza', 'due_on')->format(fn ($value) => $value?->format('d/m/Y') ?? 'Senza scadenza')->sortable()->secondaryHeaderFilter('due_on'),
            Column::make('Stato')->label(function (InvoiceDue $row) use ($today) {
                $line = $row->toLine();

                return match (true) {
                    $line->residualCents() === 0 => '<span class="badge rounded-pill text-bg-success">Saldata</span>',
                    $line->dueOn === null => '<span class="badge rounded-pill text-bg-secondary">Senza scadenza</span>',
                    $line->isOverdue($today) => '<span class="badge rounded-pill text-bg-danger">In ritardo di '.self::days($line->daysLate($today)).'</span>',
                    $line->dueOn->equalTo($today) => '<span class="badge rounded-pill text-bg-warning">Scade oggi</span>',
                    default => '<span class="badge rounded-pill text-bg-primary">Tra '.self::days((int) $today->diffInDays($line->dueOn)).'</span>',
                };
            })->html()->secondaryHeaderFilter('status'),
            Column::make('Fattura', 'invoice.number')->sortable()->searchable(),
            Column::make('Data fattura', 'invoice.issued_on')->format(fn ($value) => $value ? date('d/m/Y', strtotime($value)) : '-')->sortable(),
            Column::make('Contatto', 'invoice.counterparty_name')->sortable()->searchable()->secondaryHeaderFilter('counterparty'),
            Column::make('Importo rata')->label(fn (InvoiceDue $row) => Cents::format(Cents::from($row->amount))),
            Column::make('Residuo')->label(fn (InvoiceDue $row) => Cents::format($row->residualCents())),
            Column::make('Data prevista', 'expected_on')->format(fn ($value) => $value?->format('d/m/Y') ?? '-')->sortable(),
            Column::make('Azioni')->label(fn ($row) => view('invoices.dues-table-actions')->with('row', $row))->html(),
        ];
    }

    private static function days(int $days): string
    {
        return $days === 1 ? '1 giorno' : "{$days} giorni";
    }
}
