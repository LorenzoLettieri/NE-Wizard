<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Domain\Billing\Cents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spesa presunta, una tantum. Esce dalla previsione quando si collega al movimento con cui è stata pagata.
 */
class PlannedExpense extends Model
{
    protected $fillable = [
        'description',
        'amount',
        'planned_on',
        'is_counted',
        'bank_transaction_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'planned_on' => DateOnly::class,
            'is_counted' => 'boolean',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class, 'bank_transaction_id');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('planned_expenses.bank_transaction_id');
    }

    public function cents(): int
    {
        return Cents::from($this->amount);
    }
}
