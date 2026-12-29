<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Domain\Billing\Cents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BankTransaction extends Model
{
    /** Tutto ciò a cui un movimento può essere collegato: serve per dire a cosa corrisponde */
    public const LINKS = ['payments.due.invoice', 'transfer', 'recurringExpense'];

    protected $fillable = [
        'bank_account_id',
        'bank_statement_id',
        'booked_on',
        'description',
        'amount',
        'expense_category_id',
        'recurring_expense_id',
        'is_internal_transfer',
    ];

    protected function casts(): array
    {
        return [
            'booked_on' => DateOnly::class,
            'amount' => 'decimal:2',
            'is_internal_transfer' => 'boolean',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(BankStatement::class, 'bank_statement_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    /** Rate coperte da questo movimento */
    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class);
    }

    public function transfer(): HasOne
    {
        return $this->hasOne(BankTransfer::class);
    }

    /** Voce ricorrente pagata con questo movimento, nel suo mese */
    public function recurringExpense(): BelongsTo
    {
        return $this->belongsTo(RecurringExpense::class);
    }

    public function scopeIncoming(Builder $query): Builder
    {
        return $query->where('bank_transactions.amount', '>', 0);
    }

    public function scopeOutgoing(Builder $query): Builder
    {
        return $query->where('bank_transactions.amount', '<', 0);
    }

    /**
     * Movimenti ancora da spiegare: senza fattura né voce ricorrente. Restano fuori i giri tra i propri conti
     * e le uscite già riconosciute in un bonifico archiviato.
     */
    public function scopeUnlinked(Builder $query): Builder
    {
        return $query->where('is_internal_transfer', false)->whereNull('recurring_expense_id')->doesntHave('payments')->doesntHave('transfer');
    }

    public function cents(): int
    {
        return Cents::from($this->amount);
    }

    public function isIncoming(): bool
    {
        return $this->cents() > 0;
    }
}
