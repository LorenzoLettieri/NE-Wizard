<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Company extends Model
{
    protected $fillable = [
        "name",
    ];

    public function works(){
        return $this->hasMany(Work::class);
    }

    public function decommissionings(): HasMany
    {
        return $this->hasMany(Decommissioning::class);
    }

    public function workPhaseRates(): HasMany
    {
        return $this->hasMany(CompanyWorkPhaseRate::class);
    }

    public function billingContacts(): HasMany
    {
        return $this->hasMany(BillingContact::class);
    }

    public function decommissioningRates(): HasMany
    {
        return $this->hasMany(CompanyDecommissioningRate::class);
    }
}
