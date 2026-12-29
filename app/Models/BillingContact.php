<?php

namespace App\Models;

use App\Models\Concerns\HasEncryptedIban;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillingContact extends Model
{
    use HasEncryptedIban;

    public const ROLES = [
        'cliente' => 'Cliente',
        'fornitore' => 'Fornitore',
        'entrambi' => 'Cliente e fornitore',
        'altro' => 'Altro (persona, ente)',
    ];

    protected $fillable = [
        'name',
        'role',
        'vat_number',
        'tax_code',
        'address',
        'street_number',
        'postal_code',
        'city',
        'province',
        'country',
        'sdi_code',
        'pec',
        'phone',
        'iban',
        'notes',
        'company_id',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(BankTransfer::class);
    }

    /** Il contatto resta "entrambi" quando si comporta sia da cliente sia da fornitore */
    public function ensureRoleFor(string $direction): void
    {
        $needed = $direction === Invoice::ISSUED ? 'cliente' : 'fornitore';

        if (in_array($this->role, [$needed, 'entrambi'], true)) {
            return;
        }

        $this->update(['role' => $this->role === 'altro' ? $needed : 'entrambi']);
    }
}
