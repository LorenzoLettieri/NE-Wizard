<?php

namespace App\Livewire\Concerns;

use App\Domain\Treasury\CashForecast;
use App\Support\Billing\BillingClock;
use App\Support\Billing\Wording;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Session;

/**
 * Mese scelto in "Entrate e uscite" e in "Voci ricorrenti": è lo stesso per tutte e due le schede.
 */
trait ChoosesForecastMonth
{
    /** Y-m */
    #[Session(key: 'billing.month')]
    public string $month = '';

    /** Primo giorno del mese scelto, quello in corso se la scelta non vale più */
    protected function chosenMonth(): CarbonImmutable
    {
        $months = CashForecast::monthsFrom(BillingClock::today());

        foreach ($months as $month) {
            if ($month->format('Y-m') === $this->month) {
                return $month;
            }
        }

        $this->month = $months[0]->format('Y-m');

        return $months[0];
    }

    /** @return array<string, string> */
    protected function monthOptions(): array
    {
        $options = [];

        foreach (CashForecast::monthsFrom(BillingClock::today()) as $month) {
            $options[$month->format('Y-m')] = Wording::month($month);
        }

        return $options;
    }
}
