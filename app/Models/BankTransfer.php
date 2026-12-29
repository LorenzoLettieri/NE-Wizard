<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Domain\Billing\Cents;
use App\Domain\Treasury\PartyName;
use App\Models\Concerns\HasEncryptedIban;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Bonifico disposto. È "in attesa" finché non è collegato al movimento con cui esce dal conto.
 */
class BankTransfer extends Model
{
    use HasEncryptedIban;

    protected $fillable = [
        'billing_contact_id',
        'beneficiary_name',
        'iban',
        'amount',
        'ordered_on',
        'reference',
        'description',
        'bank_status',
        'count_in_forecast',
        'bank_transaction_id',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'ordered_on' => DateOnly::class,
            'count_in_forecast' => 'boolean',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(BillingContact::class, 'billing_contact_id');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(BankTransaction::class, 'bank_transaction_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function media(): MorphMany
    {
        return $this->morphMany(Media::class, 'mediable');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('bank_transfers.bank_transaction_id');
    }

    /** Lo stesso bonifico registrato due volte: beneficiario, data e importo uguali */
    public static function similarExists(string $beneficiary, string $orderedOn, int $cents, ?int $exceptId = null): bool
    {
        return self::query()
            ->when($exceptId, fn (Builder $query) => $query->whereKeyNot($exceptId))
            ->where('ordered_on', $orderedOn)
            ->where('amount', Cents::toDecimal($cents))
            ->pluck('beneficiary_name')
            ->contains(fn (string $name) => PartyName::same($name, $beneficiary));
    }

    public function cents(): int
    {
        return Cents::from($this->amount);
    }
}
