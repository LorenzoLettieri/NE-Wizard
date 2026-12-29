<?php

namespace App\Livewire\Concerns;

use App\Support\Billing\TaxIds;

/**
 * Modulo con i dati anagrafici, uguale per la nostra azienda e per i contatti della rubrica.
 */
trait EditsIdentity
{
    /** Colonna => lunghezza massima */
    private const IDENTITY = [
        'name' => 255,
        'vat_number' => 30,
        'tax_code' => 30,
        'address' => 255,
        'street_number' => 20,
        'postal_code' => 10,
        'city' => 255,
        'province' => 2,
    ];

    /** @var array<string, string> */
    public array $form = [];

    private function typed(string $field, int $max = 255): ?string
    {
        $value = $this->form[$field] ?? null;

        return is_scalar($value) ? (mb_substr(trim((string) $value), 0, $max) ?: null) : null;
    }

    /** @return array<string, ?string> */
    private function typedIdentity(): array
    {
        $identity = [];

        foreach (self::IDENTITY as $field => $max) {
            $identity[$field] = $this->typed($field, $max);
        }

        return [
            'vat_number' => TaxIds::vat($identity['vat_number']),
            'tax_code' => TaxIds::taxCode($identity['tax_code']),
            'province' => $identity['province'] === null ? null : mb_strtoupper($identity['province']),
        ] + $identity;
    }
}
