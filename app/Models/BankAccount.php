<?php

namespace App\Models;

use App\Models\Concerns\HasEncryptedIban;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankAccount extends Model
{
    use HasEncryptedIban;

    protected $fillable = [
        'name',
        'iban',
    ];

    public function statements(): HasMany
    {
        return $this->hasMany(BankStatement::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class);
    }
}
