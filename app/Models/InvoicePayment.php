<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Incasso o pagamento di una rata, anche parziale. Si registra solo con InvoicePayments.
 */
class InvoicePayment extends Model
{
    public const SOURCE_MANUAL = 'manuale';

    public const SOURCE_CREDIT_NOTE = 'nota_credito';

    /** Nasce da un movimento bancario: si annulla solo dalla pagina dei movimenti */
    public const SOURCE_BANK = 'banca';

    protected $fillable = [
        'invoice_due_id',
        'amount',
        'paid_on',
        'source',
        'credit_note_id',
        'bank_transaction_id',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_on' => DateOnly::class,
        ];
    }

    public function due(): BelongsTo
    {
        return $this->belongsTo(InvoiceDue::class, 'invoice_due_id');
    }

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'credit_note_id');
    }

    public function bankTransaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isCreditNote(): bool
    {
        return $this->source === self::SOURCE_CREDIT_NOTE;
    }

    public function isFromBank(): bool
    {
        return $this->source === self::SOURCE_BANK;
    }
}
