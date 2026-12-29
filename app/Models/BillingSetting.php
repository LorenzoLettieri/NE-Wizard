<?php

namespace App\Models;

use App\Casts\DateOnly;
use App\Domain\Billing\Cents;
use App\Models\Concerns\HasEncryptedIban;
use Illuminate\Database\Eloquent\Model;

/**
 * Dati della nostra azienda: servono a distinguere le fatture emesse da quelle ricevute. Una sola riga.
 */
class BillingSetting extends Model
{
    use HasEncryptedIban;

    public const TAX_REGIMES = [
        'RF01' => 'RF01 ordinario',
        'RF19' => 'RF19 forfettario',
    ];

    /** Punti base usati finché nessuno li cambia: Istat di novembre 2026 e mora tra aziende del secondo semestre 2026 */
    private const DEFAULT_INFLATION = 540;

    private const DEFAULT_LATE_INTEREST = 1040;

    protected $fillable = [
        'company_name',
        'vat_number',
        'tax_code',
        'address',
        'street_number',
        'postal_code',
        'city',
        'province',
        'tax_regime',
        'iban',
        'cash_balance',
        'cash_balance_on',
        'inflation_rate',
        'late_interest_rate',
        'owners_count',
        'owners_net_yearly',
        'owners_vat_rate',
        'owners_tax_rate',
        'owners_withholding_rate',
        'owners_missing_reserve',
        'owners_minimum_cash',
        'owners_monthly_income',
        'owners_monthly_costs',
    ];

    protected function casts(): array
    {
        return [
            'cash_balance' => 'decimal:2',
            'cash_balance_on' => DateOnly::class,
            'inflation_rate' => 'decimal:2',
            'late_interest_rate' => 'decimal:2',
            'owners_count' => 'integer',
            'owners_net_yearly' => 'decimal:2',
            'owners_vat_rate' => 'decimal:2',
            'owners_tax_rate' => 'decimal:2',
            'owners_withholding_rate' => 'decimal:2',
            'owners_missing_reserve' => 'decimal:2',
            'owners_minimum_cash' => 'decimal:2',
            'owners_monthly_income' => 'decimal:2',
            'owners_monthly_costs' => 'decimal:2',
        ];
    }

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? self::create()->refresh();
    }

    /** Senza partita IVA o codice fiscale non si può sapere da che parte sta una fattura */
    public function identifiesCompany(): bool
    {
        return filled($this->vat_number) || filled($this->tax_code);
    }

    /** Inflazione annua in punti base (5,40% = 540) */
    public function inflationPoints(): int
    {
        return $this->inflation_rate === null ? self::DEFAULT_INFLATION : Cents::from($this->inflation_rate);
    }

    /** Interessi di mora annui in punti base */
    public function lateInterestPoints(): int
    {
        return $this->late_interest_rate === null ? self::DEFAULT_LATE_INTEREST : Cents::from($this->late_interest_rate);
    }

    public function cashBalanceCents(): ?int
    {
        return $this->cash_balance === null ? null : Cents::from($this->cash_balance);
    }
}
