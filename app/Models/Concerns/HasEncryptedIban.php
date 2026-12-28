<?php

namespace App\Models\Concerns;

use App\Support\Billing\Iban;
use Illuminate\Database\Eloquent\Builder;

/**
 * IBAN cifrato nel database e tenuto fuori dalle serializzazioni. L'impronta si aggiorna da sola a ogni modifica.
 */
trait HasEncryptedIban
{
    public function initializeHasEncryptedIban(): void
    {
        $this->mergeCasts(['iban' => 'encrypted']);
        $this->makeHidden(['iban', 'iban_hash']);
    }

    public static function bootHasEncryptedIban(): void
    {
        static::saving(function (self $model): void {
            // Con select parziali la colonna può mancare: in quel caso l'impronta non si tocca
            if (! array_key_exists('iban', $model->getAttributes())) {
                return;
            }

            $iban = Iban::normalize($model->iban);

            if ($iban !== $model->iban) {
                $model->iban = $iban;
            }

            $model->iban_hash = Iban::hash($iban);
        });
    }

    public function scopeWhereIban(Builder $query, ?string $iban): Builder
    {
        return $query->where($this->qualifyColumn('iban_hash'), Iban::hash($iban) ?? '');
    }
}
