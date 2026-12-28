<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\BillingSetting;
use App\Models\LateInterestRate;
use App\Models\User;
use App\Services\Billing\LateCosts;
use App\Support\Billing\BillingClock;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Tassi usati dal costo dei ritardi, nelle impostazioni. Non ci sono valori predefiniti: li scrive l'amministrazione.
 */
class LateInterestRatesManager extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation;

    private const RATE = ['decimal:0,2', 'min:0', 'max:99.99'];

    public $inflation_rate;

    public $valid_from;

    public $rate;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditTreasury();
    }

    public function mount(): void
    {
        $this->inflation_rate = BillingSetting::current()->inflation_rate;
    }

    public function saveInflation(): void
    {
        $this->inflation_rate = $this->inflation_rate === '' ? null : $this->inflation_rate;
        $this->validate(['inflation_rate' => ['nullable', ...self::RATE]], attributes: ['inflation_rate' => 'inflazione']);
        BillingSetting::current()->update(['inflation_rate' => $this->inflation_rate]);
        $this->dispatch('notify', message: 'Inflazione salvata.', type: 'success');
    }

    public function addRate(): void
    {
        $data = $this->validate([
            'valid_from' => ['required', 'date_format:Y-m-d', Rule::unique('late_interest_rates', 'valid_from')],
            'rate' => ['required', ...self::RATE],
        ], ['valid_from.unique' => 'C\'è già un tasso da questa data: eliminalo prima di riscriverlo.'] + $this->messages(), [
            'valid_from' => 'data di inizio',
            'rate' => 'tasso',
        ]);

        LateInterestRate::create($data);
        $this->reset(['valid_from', 'rate']);
        $this->dispatch('notify', message: 'Tasso aggiunto.', type: 'success');
    }

    public function deleteRate(int $id): void
    {
        LateInterestRate::findOrFail($id)->delete();
    }

    public function render(LateCosts $costs)
    {
        return view('livewire.late-interest-rates-manager', [
            'rates' => LateInterestRate::query()->orderByDesc('valid_from')->get(),
            'isOutdated' => $costs->rates()->isOutdated(BillingClock::today()),
        ]);
    }
}
