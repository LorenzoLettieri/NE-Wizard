<?php

namespace App\Services\Treasury;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\CashAverages;
use App\Domain\Treasury\OwnersWithdrawal;
use App\Models\BankTransfer;
use App\Models\BillingSetting;
use Carbon\CarbonImmutable;

/**
 * "Prelievo soci": quanto deve entrare ogni mese e quanto si può prelevare adesso, dai valori scritti nelle caselle.
 */
final class OwnersSimulation
{
    /** Casella => colonna delle impostazioni */
    private const COLUMNS = [
        'count' => 'owners_count',
        'yearly' => 'owners_net_yearly',
        'income' => 'owners_monthly_income',
        'costs' => 'owners_monthly_costs',
        'vat' => 'owners_vat_rate',
        'withholding' => 'owners_withholding_rate',
        'taxes' => 'owners_tax_rate',
        'reserve' => 'owners_missing_reserve',
        'cash' => 'owners_minimum_cash',
    ];

    private const FORECAST_MONTHS = 3;

    public function __construct(
        private readonly AccountBalances $balances,
        private readonly TransferTracking $transfers,
        private readonly CashAnalysis $analysis,
    ) {}

    /** @return array<string, string>  come si scrivono nelle caselle: 25000 e non 25000,00 */
    public static function typedValues(BillingSetting $settings): array
    {
        return array_map(function (string $column) use ($settings): string {
            $value = $settings->getAttribute($column);

            return match (true) {
                $value === null => '',
                $column === 'owners_count' => (string) $value,
                default => (string) preg_replace('/,00$|(,\d)0$/', '$1', Cents::plain(Cents::from($value))),
            };
        }, self::COLUMNS);
    }

    /** @return array<string, mixed>  la colonna da salvare per una casella, vuoto se la casella non esiste */
    public static function column(string $field, mixed $typed): array
    {
        if (! isset(self::COLUMNS[$field])) {
            return [];
        }

        return [self::COLUMNS[$field] => match ($field) {
            'count' => self::count($typed),
            'vat', 'withholding', 'taxes' => Cents::toDecimal(self::rate($typed)),
            'income', 'costs' => trim((string) $typed) === '' ? null : Cents::toDecimal(self::amount($typed)),
            default => Cents::toDecimal(self::amount($typed)),
        }];
    }

    /**
     * @param  array<string, mixed>  $typed
     * @return array<string, mixed>
     */
    public function results(array $typed, CashAverages $averages): array
    {
        $typed += array_fill_keys(array_keys(self::COLUMNS), '');
        $withTaxes = new OwnersWithdrawal(
            self::count($typed['count']),
            self::amount($typed['yearly']),
            self::rate($typed['vat']),
            self::rate($typed['taxes']),
            self::rate($typed['withholding']),
            self::amount($typed['reserve']),
        );
        $scenarios = [$withTaxes->withoutTaxes(), $withTaxes];

        return [
            'ownersCount' => $withTaxes->owners,
            'goal' => $this->goal($typed, $averages, $scenarios),
            'cash' => $this->cash(self::amount($typed['cash']), $averages, $scenarios),
        ];
    }

    /**
     * Quanto deve entrare ogni mese per il prelievo voluto.
     *
     * @param  array<string, mixed>  $typed
     * @param  list<OwnersWithdrawal>  $scenarios
     * @return array{income: int, costs: int, surplus: int, scenarios: list<array<string, mixed>>}
     */
    private function goal(array $typed, CashAverages $averages, array $scenarios): array
    {
        $income = trim((string) $typed['income']) === '' ? $averages->averageIncome : self::amount($typed['income']);
        $costs = trim((string) $typed['costs']) === ''
            ? $averages->averageCosts + $scenarios[1]->vatIn($income - $averages->averageIncome)
            : self::amount($typed['costs']);
        $surplus = $income - $costs;

        return ['income' => $income, 'costs' => $costs, 'surplus' => $surplus, 'scenarios' => array_map(function (OwnersWithdrawal $scenario) use ($income, $costs, $surplus): array {
            $parts = $scenario->required();
            $monthly = (int) round($parts['required'] / 12);
            $needed = $scenario->requiredMonthlyIncome($income, $costs);

            return $parts + [
                'monthly' => $monthly,
                'income' => $needed,
                'missing' => $needed - $income,
                'isCovered' => $monthly <= $surplus,
                'coveredShare' => $monthly > 0 ? max(0, min(100, $surplus / $monthly * 100)) : 100,
                'maximumCosts' => $income - $monthly,
                'possible' => $scenario->netPerOwnerFrom($surplus * 12),
            ];
        }, $scenarios)];
    }

    /**
     * Quanto si può prelevare subito lasciando in cassa la cifra scelta: saldi veri dei mesi passati, poi l'andamento medio.
     *
     * @param  list<OwnersWithdrawal>  $scenarios
     * @return array<string, mixed>|null null se il saldo non si conosce
     */
    private function cash(int $minimum, CashAverages $averages, array $scenarios): ?array
    {
        $balance = $this->balances->current();

        if ($balance === null) {
            return null;
        }

        $pending = $this->transfers->pending()->where('count_in_forecast', true)->sum(fn (BankTransfer $transfer) => $transfer->cents());
        $available = $balance['cents'] - $pending;
        $trend = $this->analysis->monthlyTrend(array_keys($averages->months));
        $current = $balance['on']->startOfMonth();
        $rows = [];

        foreach ($this->balances->atMonthEnds(array_keys($averages->months)) as $month => $cents) {
            $rows[] = ['month' => CarbonImmutable::parse("{$month}-01"), 'cents' => $cents, 'kind' => 'past'];
        }

        $rows[] = ['month' => $current, 'cents' => $available, 'kind' => 'now'];

        for ($step = 1; $step <= self::FORECAST_MONTHS; $step++) {
            $rows[] = ['month' => $current->addMonths($step), 'cents' => $available + $trend * $step, 'kind' => 'forecast'];
        }

        $perOwner = fn (int $cents): array => array_map(fn (OwnersWithdrawal $scenario) => $scenario->netPerOwnerFrom($cents), $scenarios);

        return [
            'balance' => $balance,
            'pending' => $pending,
            'minimum' => $minimum,
            'extra' => $available - $minimum,
            'perOwner' => $perOwner($available - $minimum),
            'trend' => $trend,
            'rows' => array_map(fn (array $row) => $row + ['extra' => $row['cents'] - $minimum, 'perOwner' => $perOwner($row['cents'] - $minimum)], $rows),
        ];
    }

    private static function count(mixed $typed): int
    {
        return max(1, min(20, (int) $typed ?: 1));
    }

    /** Un importo negativo o illeggibile vale zero */
    private static function amount(mixed $typed): int
    {
        return max(0, Cents::typed($typed) ?? 0);
    }

    /** Percentuale in punti base, zero se non ha senso */
    private static function rate(mixed $typed): int
    {
        $points = Cents::typed($typed) ?? 0;

        return $points >= 0 && $points < 10000 ? $points : 0;
    }
}
