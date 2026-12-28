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
    ];

    public static function current(): self
    {
        return self::query()->orderBy('id')->first() ?? self::create();
    }

    /** Senza partita IVA o codice fiscale non si può sapere da che parte sta una fattura */
    public function identifiesCompany(): bool
    {
        return filled($this->vat_number) || filled($this->tax_code);
    }
}
