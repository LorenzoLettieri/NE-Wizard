<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Domain\Billing\Cents;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Spesa che torna ogni mese: affitto, stipendi, canoni. Lo stato di ogni mese sta in RecurringExpenseMonth.
 */
class RecurringExpense extends Model
{
    protected $fillable = [
        'name',
        'amount',
        'day_of_month',
        'active_from',
        'active_until',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'day_of_month' => 'integer',
            'active_from' => DateOnly::class,
            'active_until' => DateOnly::class,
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

    public function isActiveIn(CarbonImmutable $month): bool
    {
        $month = $month->startOfMonth();

        return $this->active_from->startOfMonth()->lte($month)
            && ($this->active_until === null || $this->active_until->startOfMonth()->gte($month));
    }

    /** Stato di un mese, creato quando serve */
    public function monthState(CarbonImmutable $month): RecurringExpenseMonth
    {
        return $this->months()->firstOrCreate(['month' => $month->startOfMonth()->toDateString()]);
    }
}
