<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Domain\Billing\Cents;
use App\Domain\Billing\DueLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InvoiceDue extends Model
{
    /**
     * Residuo calcolato dal database. L'arrotondamento serve a SQLite, che somma numeri in virgola mobile:
     * senza, una rata saldata in più volte potrebbe risultare aperta per una frazione di centesimo.
     */
    public const RESIDUAL_SQL = 'ROUND(invoice_dues.amount - COALESCE((select SUM(invoice_payments.amount) from invoice_payments where invoice_payments.invoice_due_id = invoice_dues.id), 0), 2)';

    protected $fillable = [
        'invoice_id',
        'due_on',
        'expected_on',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'due_on' => DateOnly::class,
            'expected_on' => DateOnly::class,
            'amount' => 'decimal:2',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class)->orderBy('paid_on')->orderBy('id');
    }

    /** Rate non ancora saldate del tutto */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereRaw(self::RESIDUAL_SQL.' > 0');
    }

    public function paidCents(): int
    {
        return $this->payments->sum(fn (InvoicePayment $payment) => Cents::from($payment->amount));
    }

    public function residualCents(): int
    {
        return $this->toLine()->residualCents();
    }

    /** Quanto si deve incassare in tutto: l'importo della rata meno le note di credito */
    public function netCents(): int
    {
        return Cents::from($this->amount) - $this->payments
            ->where('source', InvoicePayment::SOURCE_CREDIT_NOTE)
            ->sum(fn (InvoicePayment $payment) => Cents::from($payment->amount));
    }

    /** Una rata azzerata da una nota di credito non è stata incassata */
    public function isCollected(): bool
    {
        return $this->residualCents() === 0 && $this->payments->contains(fn (InvoicePayment $payment) => $payment->source !== InvoicePayment::SOURCE_CREDIT_NOTE);
    }

    /** Giorno dell'incasso, solo se risulta da un movimento della banca */
    public function collectedOn(): ?CarbonImmutable
    {
        return $this->payments->filter(fn (InvoicePayment $payment) => $payment->isFromBank())->max('paid_on');
    }

    public function toLine(): DueLine
    {
        return new DueLine(Cents::from($this->amount), $this->due_on, $this->paidCents(), $this->expected_on, $this->id);
    }
}
