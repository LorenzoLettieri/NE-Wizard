<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Estratto conto importato. Eliminarlo toglie i suoi movimenti e solo i pagamenti che ne derivano.
 */
class BankStatement extends Model
{
    protected $fillable = [
        'bank_account_id',
        'file_name',
        'period_from',
        'period_to',
        'opening_balance',
        'closing_balance',
        'closing_on',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'period_from' => DateOnly::class,
            'period_to' => DateOnly::class,
            'closing_on' => DateOnly::class,
            'opening_balance' => 'decimal:2',
            'closing_balance' => 'decimal:2',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
