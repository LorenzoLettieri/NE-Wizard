<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\CashAverages;
use App\Domain\Treasury\ForecastMonth;
use App\Domain\Treasury\OwnersWithdrawal;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\BankTransfer;
use App\Models\BillingSetting;
use App\Models\User;
use App\Services\Treasury\AccountBalances;
use App\Services\Treasury\CashAnalysis;
use App\Services\Treasury\CashForecaster;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Livewire\Component;

/**
 * Simulazione del prelievo dei soci: quanto deve entrare ogni mese e quanto si può prelevare adesso.
 */
class OwnersWithdrawalSimulator extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation;

    private const SAVED_FIELDS = [
        'owners_count', 'owners_net_yearly', 'owners_vat_rate', 'owners_tax_rate',
        'owners_withholding_rate', 'owners_missing_reserve', 'owners_minimum_cash',
    ];

    public $owners_count;

    public $owners_net_yearly;

    public $owners_vat_rate;

    public $owners_tax_rate;

    public $owners_withholding_rate;

    public $owners_missing_reserve;

    public $owners_minimum_cash;

    /** Vuote: si usano le medie dei movimenti */
    public $monthly_income;

    public $monthly_costs;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canViewOwnersWithdrawal();
    }

    public function mount(): void
    {
        $this->fill(BillingSetting::current()->only(self::SAVED_FIELDS));
    }

    public function updated(string $property): void
    {
        $this->resetValidation($property);
        $this->validateOnly($property);
    }

    public function save(): void
    {
        abort_unless(auth()->user()->canEditTreasury(), 403);

        $data = $this->validate();
        BillingSetting::current()->update(array_intersect_key($data, array_flip(self::SAVED_FIELDS)));
        $this->dispatch('notify', message: 'Valori salvati.', type: 'success');
    }

    public function render(CashAnalysis $analysis, AccountBalances $balances, CashForecaster $forecaster)
    {
        // Con un campo da correggere i risultati non si mostrano: sarebbero calcolati su un valore sbagliato
        $isValid = Validator::make($this->only(array_keys($this->rules())), $this->rules())->passes();
        $averages = $analysis->averages();

        return view('livewire.owners-withdrawal-simulator', [
            'averages' => $averages,
            'result' => $isValid && ($this->hasFlows() || ! $averages->isEmpty()) ? $this->result($averages) : null,
            'cash' => $isValid ? $this->cash($balances, $forecaster, $averages) : null,
            'isValid' => $isValid,
            'canSave' => auth()->user()->canEditTreasury(),
        ]);
    }

    protected function rules(): array
    {
        $rate = ['required', 'decimal:0,2', 'min:0', 'max:90'];
        $amount = ['decimal:0,2', 'min:0', 'max:999999999.99'];

        return [
            'owners_count' => ['required', 'integer', 'min:1', 'max:20'],
            'owners_net_yearly' => ['required', ...$amount],
            'owners_vat_rate' => $rate,
            'owners_tax_rate' => $rate,
            'owners_withholding_rate' => $rate,
            'owners_missing_reserve' => ['required', ...$amount],
            'owners_minimum_cash' => ['required', ...$amount],
            'monthly_income' => ['nullable', ...$amount],
            'monthly_costs' => ['nullable', ...$amount],
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'owners_count' => 'numero di soci',
            'owners_net_yearly' => 'prelievo',
            'owners_vat_rate' => 'IVA',
            'owners_tax_rate' => 'IRES e IRAP',
            'owners_withholding_rate' => 'ritenuta',
            'owners_missing_reserve' => 'riserva',
            'owners_minimum_cash' => 'cassa da lasciare',
            'monthly_income' => 'entrate',
            'monthly_costs' => 'uscite',
        ];
    }

    private function hasFlows(): bool
    {
        return filled($this->monthly_income) && filled($this->monthly_costs);
    }

    private function withdrawal(): OwnersWithdrawal
    {
        return new OwnersWithdrawal(
            (int) $this->owners_count,
            Cents::from($this->owners_net_yearly),
            Cents::from($this->owners_vat_rate),
            Cents::from($this->owners_tax_rate),
            Cents::from($this->owners_withholding_rate),
            Cents::from($this->owners_missing_reserve),
        );
    }

    /**
     * Due conti affiancati: senza tasse di prelievo, solo per confronto, e con le tasse attuali.
     *
     * @return array<string, mixed>
     */
    private function result(CashAverages $averages): array
    {
        $withdrawal = $this->withdrawal();
        $income = filled($this->monthly_income) ? Cents::from($this->monthly_income) : $averages->averageIncome;
        $costs = filled($this->monthly_costs)
            ? Cents::from($this->monthly_costs)
            : max($averages->averageCosts + $withdrawal->vatIn($income - $averages->averageIncome), 0);

        $scenario = function (OwnersWithdrawal $withdrawal) use ($income, $costs, $averages): array {
            $yearly = $withdrawal->required();
            $monthly = (int) round($yearly['required'] / 12);
            $needed = $withdrawal->requiredMonthlyIncome($income, $costs);

            return [
                'needed' => $needed,
                'missing' => $needed - $income,
                'covered' => $monthly === 0 ? 100 : (int) round(min(max(($income - $costs) / $monthly * 100, 0), 100)),
                'maximumCosts' => $income - $monthly,
                'possible' => $withdrawal->netPerOwnerFrom(($income - $costs) * 12),
                'yearly' => $yearly,
                // Quanto è mancato, mese per mese, all'avanzo che serve. Zero o meno: raggiunto
                'months' => array_map(fn (array $month) => $monthly - ($month['income'] - $month['costs']), $averages->months),
            ];
        };

        return [
            'income' => $income,
            'costs' => $costs,
            'surplus' => $income - $costs,
            'scenarios' => ['Senza tasse di prelievo' => $scenario($withdrawal->withoutTaxes()), 'Con le tasse attuali' => $scenario($withdrawal)],
        ];
    }

    /** @return array{balance: ?int, pending: int, rows: list<array{label: string, kind: string, cents: int, available: int, net: int, untaxed: int}>} */
    private function cash(AccountBalances $balances, CashForecaster $forecaster, CashAverages $averages): array
    {
        $balance = $balances->total();
        $pending = BankTransfer::query()->pending()->where('count_in_forecast', true)->get()->sum(fn (BankTransfer $transfer) => $transfer->cents());

        if ($balance['cents'] === null) {
            return ['balance' => null, 'pending' => $pending, 'rows' => []];
        }

        $withdrawal = $this->withdrawal();
        $minimum = Cents::from($this->owners_minimum_cash);
        $row = fn (string $label, string $kind, int $cents) => [
            'label' => $label,
            'kind' => $kind,
            'cents' => $cents,
            'available' => $cents - $minimum,
            'net' => $withdrawal->netPerOwnerFrom($cents - $minimum),
            'untaxed' => $withdrawal->withoutTaxes()->netPerOwnerFrom($cents - $minimum),
        ];
        $monthName = fn (CarbonImmutable $month) => 'Fine '.$month->locale('it')->translatedFormat('F Y');
        $past = $balances->atMonthEnds(array_map(fn (string $month) => CarbonImmutable::parse($month.'-01'), array_keys($averages->months)));

        return ['balance' => $balance['cents'], 'pending' => $pending, 'rows' => [
            ...array_map(fn (array $month) => $row($monthName($month['month']), 'past', $month['cents']), $past),
            $row($pending > 0 ? 'Adesso, tolti i bonifici in attesa' : 'Adesso', 'now', $balance['cents'] - $pending),
            ...array_map(
                fn (ForecastMonth $month) => $row($monthName($month->month).', previsto', 'forecast', $month->closingCents),
                $forecaster->forecast()->months,
            ),
        ]];
    }
}
