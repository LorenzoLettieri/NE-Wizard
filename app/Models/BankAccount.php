<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Models\Concerns\HasEncryptedIban;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankAccount extends Model
{
    use HasEncryptedIban;

    protected $fillable = [
        'name',
        'iban',
        'manual_balance',
        'manual_balance_on',
    ];

    protected function casts(): array
    {
        return [
            'manual_balance' => 'decimal:2',
            'manual_balance_on' => DateOnly::class,
        ];
    }

    public function statements(): HasMany
    {
        return $this->hasMany(BankStatement::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class);
    }
}
