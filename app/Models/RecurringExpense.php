<?php

namespace App\Models;

use App\Domain\Billing\Cents;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spesa che torna ogni mese: affitto, stipendi, canoni. Le spunte dei singoli mesi stanno in RecurringExpenseMonth.
 */
class RecurringExpense extends Model
{
    protected $fillable = [
        'name',
        'amount',
        'day_of_month',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'day_of_month' => 'integer',
        ];
    }

    public function months(): HasMany
    {
        return $this->hasMany(RecurringExpenseMonth::class);
    }

    public function cents(): int
    {
        return Cents::from($this->amount);
    }

    public function label(): string
    {
        return $this->name !== '' ? $this->name : 'Voce senza nome';
    }

    /** Vale l'ultima scelta fatta in quel mese o prima. Senza scelte la voce è attiva */
    public function isActiveIn(CarbonImmutable $month): bool
    {
        $key = $month->format('Y-m');

        return $this->months
            ->filter(fn (RecurringExpenseMonth $state) => $state->is_active !== null && $state->month->format('Y-m') <= $key)
            ->sortBy(fn (RecurringExpenseMonth $state) => $state->month->format('Y-m'))
            ->last()?->is_active ?? true;
    }

    /** Senza un giorno scritto la spesa esce a fine mese */
    public function dateIn(CarbonImmutable $month): CarbonImmutable
    {
        return $month->startOfMonth()->setDay(min(max($this->day_of_month ?: 31, 1), $month->daysInMonth));
    }

    public function isPaidIn(CarbonImmutable $month): bool
    {
        $key = $month->format('Y-m');

        return $this->months->contains(fn (RecurringExpenseMonth $state) => $state->paid && $state->month->format('Y-m') === $key);
    }

    /** @param  array{is_active?: bool, paid?: bool}  $values */
    public function setMonth(CarbonImmutable $month, array $values): void
    {
        $this->months()->updateOrCreate(['month' => $month->startOfMonth()->toDateString()], $values);
        $this->unsetRelation('months');
    }
}
