<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Domain\Billing\Cents;
use Illuminate\Database\Eloquent\Model;

/**
 * Spesa presunta, una tantum. Esce dalla previsione quando arriva il suo bonifico o il movimento della banca.
 */
class PlannedExpense extends Model
{
    protected $fillable = [
        'description',
        'amount',
        'planned_on',
        'is_counted',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'planned_on' => DateOnly::class,
            'is_counted' => 'boolean',
        ];
    }

    public function cents(): int
    {
        return Cents::from($this->amount);
    }
}
