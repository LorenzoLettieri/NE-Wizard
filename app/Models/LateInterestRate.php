<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;

/**
 * Tasso annuo degli interessi di mora, valido da una data fino al tasso successivo.
 */
class LateInterestRate extends Model
{
    protected $fillable = [
        'valid_from',
        'rate',
    ];

    protected function casts(): array
    {
        return [
            'valid_from' => DateOnly::class,
            'rate' => 'decimal:2',
        ];
    }
}
