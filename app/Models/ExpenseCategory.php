<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    protected $fillable = [
        'name',
        'is_fixed_cost',
        'is_investment',
    ];

    protected function casts(): array
    {
        return [
            'is_fixed_cost' => 'boolean',
            'is_investment' => 'boolean',
        ];
    }

    public function rules(): HasMany
    {
        return $this->hasMany(ExpenseCategoryRule::class)->orderBy('position');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class);
    }
}
