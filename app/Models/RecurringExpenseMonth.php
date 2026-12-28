<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Eccezione di una voce ricorrente in un solo mese: saltata o pagata. Non tocca gli altri mesi.
 */
class RecurringExpenseMonth extends Model
{
    protected $fillable = [
        'recurring_expense_id',
        'month',
        'skipped',
        'paid',
        'bank_transaction_id',
    ];

    protected function casts(): array
    {
        return [
            'month' => DateOnly::class,
            'skipped' => 'boolean',
            'paid' => 'boolean',
        ];
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(RecurringExpense::class, 'recurring_expense_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class, 'bank_transaction_id');
    }

    public function isPaid(): bool
    {
        return $this->paid || $this->bank_transaction_id !== null;
    }
}
