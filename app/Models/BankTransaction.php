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
    public const LINKS = ['payments.due.invoice', 'transfer', 'recurringMonth.expense', 'plannedExpense'];

    protected $fillable = [
        'bank_account_id',
        'bank_statement_id',
        'booked_on',
        'description',
        'amount',
        'expense_category_id',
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

    /** Voce ricorrente pagata con questo movimento, in un certo mese */
    public function recurringMonth(): HasOne
    {
        return $this->hasOne(RecurringExpenseMonth::class);
    }

    public function plannedExpense(): HasOne
    {
        return $this->hasOne(PlannedExpense::class);
    }

    public function scopeIncoming(Builder $query): Builder
    {
        return $query->where('bank_transactions.amount', '>', 0);
    }

    public function scopeOutgoing(Builder $query): Builder
    {
        return $query->where('bank_transactions.amount', '<', 0);
    }

    /** Movimenti che corrispondono a una fattura, un bonifico o una spesa prevista */
    public function scopeLinked(Builder $query): Builder
    {
        return $query->where(fn (Builder $links) => $links
            ->has('payments')->orHas('transfer')->orHas('recurringMonth')->orHas('plannedExpense'));
    }

    /** Movimenti ancora senza un corrispondente. I giri tra conti propri non ne hanno bisogno */
    public function scopeUnlinked(Builder $query): Builder
    {
        return $query->where('bank_transactions.is_internal_transfer', false)
            ->doesntHave('payments')
            ->doesntHave('transfer')
            ->doesntHave('recurringMonth')
            ->doesntHave('plannedExpense');
    }

    /** Il movimento ha già pagato una spesa prevista: non può pagare anche una fattura */
    public function isExpectedExpense(): bool
    {
        return $this->recurringMonth !== null || $this->plannedExpense !== null;
    }

    public function cents(): int
    {
        return Cents::from($this->amount);
    }

    public function isIncoming(): bool
    {
        return $this->cents() > 0;
    }

    /** Fatture che questo movimento può saldare: incassi con le emesse, pagamenti con le ricevute */
    public function invoiceDirection(): string
    {
        return $this->isIncoming() ? Invoice::ISSUED : Invoice::RECEIVED;
    }

    public function matchedCents(): int
    {
        return $this->payments->sum(fn (InvoicePayment $payment) => Cents::from($payment->amount));
    }

    /** Parte del movimento non ancora abbinata a fatture */
    public function unmatchedCents(): int
    {
        return max(abs($this->cents()) - $this->matchedCents(), 0);
    }
}
