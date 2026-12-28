<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Dati della nostra azienda: servono a distinguere le fatture emesse da quelle ricevute. Una sola riga.
 */
class BillingSetting extends Model
{
    protected $fillable = [
        'company_name',
        'vat_number',
        'tax_code',
        'inflation_rate',
        'owners_count',
        'owners_net_yearly',
        'owners_vat_rate',
        'owners_tax_rate',
        'owners_withholding_rate',
        'owners_missing_reserve',
        'owners_minimum_cash',
    ];

    protected function casts(): array
    {
        return [
            'inflation_rate' => 'decimal:2',
            'owners_count' => 'integer',
            'owners_net_yearly' => 'decimal:2',
            'owners_vat_rate' => 'decimal:2',
            'owners_tax_rate' => 'decimal:2',
            'owners_withholding_rate' => 'decimal:2',
            'owners_missing_reserve' => 'decimal:2',
            'owners_minimum_cash' => 'decimal:2',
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
}
