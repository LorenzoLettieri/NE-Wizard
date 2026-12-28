<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Domain\Billing\Cents;
use App\Domain\Billing\InvoiceBalance;
use App\Support\Billing\BillingClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Fattura emessa o ricevuta. Si crea e si modifica solo con InvoiceWriter, che tiene allineate le rate.
 */
class Invoice extends Model
{
    public const ISSUED = 'emessa';

    public const RECEIVED = 'ricevuta';

    public const DIRECTIONS = [
        self::ISSUED => 'Emessa',
        self::RECEIVED => 'Ricevuta',
    ];

    public const CREDIT_NOTE_TYPE = 'TD04';

    /** Documenti gestiti: integrazioni e autofatture (TD16-TD20) restano fuori per non contare due volte il costo */
    public const DOCUMENT_TYPES = [
        'TD01' => 'Fattura',
        'TD02' => 'Acconto su fattura',
        'TD03' => 'Acconto su parcella',
        'TD04' => 'Nota di credito',
        'TD05' => 'Nota di debito',
        'TD06' => 'Parcella',
        'TD24' => 'Fattura differita',
        'TD25' => 'Fattura differita (triangolazione)',
        'TD26' => 'Cessione di beni ammortizzabili',
    ];

    public const SOURCE_MANUAL = 'manuale';

    public const SOURCE_XML = 'xml';

    public const SOURCE_PROTOTYPE = 'prototipo';

    protected $fillable = [
        'direction',
        'document_type',
        'number',
        'issued_on',
        'billing_contact_id',
        'counterparty_name',
        'counterparty_vat',
        'taxable_amount',
        'vat_amount',
        'withholding_amount',
        'total_amount',
        'payable_amount',
        'vat_code',
        'split_payment',
        'description',
        'source',
        'source_file',
        'credited_invoice_id',
        'credited_invoice_number',
        'credited_invoice_date',
        'dedupe_key',
    ];

    protected function casts(): array
    {
        return [
            'issued_on' => DateOnly::class,
            'credited_invoice_date' => DateOnly::class,
            'taxable_amount' => 'decimal:2',
            'vat_amount' => 'decimal:2',
            'withholding_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'payable_amount' => 'decimal:2',
            'split_payment' => 'boolean',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(BillingContact::class, 'billing_contact_id');
    }

    public function dues(): HasMany
    {
        // Le rate senza scadenza vanno in fondo, su MySQL come su SQLite
        return $this->hasMany(InvoiceDue::class)->orderByRaw('invoice_dues.due_on is null')->orderBy('invoice_dues.due_on')->orderBy('invoice_dues.id');
    }

    public function payments(): HasManyThrough
    {
        return $this->hasManyThrough(InvoicePayment::class, InvoiceDue::class);
    }

    public function creditedInvoice(): BelongsTo
    {
        return $this->belongsTo(self::class, 'credited_invoice_id');
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(self::class, 'credited_invoice_id');
    }

    /** Riduzioni applicate da questa nota di credito alle rate di altre fatture */
    public function creditApplications(): HasMany
    {
        return $this->hasMany(InvoicePayment::class, 'credit_note_id');
    }

    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable');
    }

    public function isCreditNote(): bool
    {
        return $this->document_type === self::CREDIT_NOTE_TYPE;
    }

    public function isReceived(): bool
    {
        return $this->direction === self::RECEIVED;
    }

    /** Gli importi di una fattura elettronica sono quelli del documento: non si correggono a mano */
    public function hasLockedAmounts(): bool
    {
        return $this->source === self::SOURCE_XML;
    }

    /** Le note di credito si salvano con importi positivi e contano in negativo */
    public function signedCents(string $attribute): int
    {
        return Cents::from($this->{$attribute}) * ($this->isCreditNote() ? -1 : 1);
    }

    /** Parte di una nota di credito che non ha ancora ridotto nessuna fattura */
    public function unappliedCreditCents(): int
    {
        if (! $this->isCreditNote()) {
            return 0;
        }

        return max(Cents::from($this->payable_amount) - $this->creditApplications->sum(fn (InvoicePayment $payment) => Cents::from($payment->amount)), 0);
    }

    public function balance(?CarbonImmutable $today = null): InvoiceBalance
    {
        return new InvoiceBalance(
            $this->dues->map(fn (InvoiceDue $due) => $due->toLine())->all(),
            $today ?? BillingClock::today(),
        );
    }

    public function documentLabel(): string
    {
        return self::DOCUMENT_TYPES[$this->document_type] ?? $this->document_type;
    }

    public function scopeInvoicesOnly(Builder $query): Builder
    {
        return $query->where('invoices.document_type', '!=', self::CREDIT_NOTE_TYPE);
    }
}
