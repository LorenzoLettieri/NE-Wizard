<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spunte di una voce ricorrente in un mese. "Attiva" vale anche nei mesi dopo, "Già pagata" solo in quello.
 */
class RecurringExpenseMonth extends Model
{
    protected $fillable = [
        'recurring_expense_id',
        'month',
        'is_active',
        'paid',
    ];

    protected function casts(): array
    {
        return [
            'month' => DateOnly::class,
            'is_active' => 'boolean',
            'paid' => 'boolean',
        ];
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(RecurringExpense::class, 'recurring_expense_id');
    }
}
