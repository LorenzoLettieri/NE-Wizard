<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * "Se la descrizione contiene questo testo, la spesa è di questa categoria". Vale la prima che corrisponde.
 */
class ExpenseCategoryRule extends Model
{
    protected $fillable = [
        'expense_category_id',
        'contains',
        'position',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }
}
