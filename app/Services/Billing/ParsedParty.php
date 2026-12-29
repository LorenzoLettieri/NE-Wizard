<?php

namespace App\Services\Billing;

use App\Support\Billing\TaxIds;

/**
 * Cedente o cessionario letto da una fattura elettronica.
 */
final readonly class ParsedParty
{
    public function __construct(
        public string $name,
        public ?string $vatNumber,
        public ?string $taxCode,
        public ?string $address = null,
        public ?string $streetNumber = null,
        public ?string $postalCode = null,
        public ?string $city = null,
        public ?string $province = null,
        public string $country = 'IT',
        public ?string $phone = null,
        public ?string $sdiCode = null,
        public ?string $pec = null,
    ) {}

    /** @return array<string, ?string>  campi comuni a rubrica e dati azienda */
    public function addressAttributes(): array
    {
        return [
            'address' => $this->address,
            'street_number' => $this->streetNumber,
            'postal_code' => $this->postalCode,
            'city' => $this->city,
            'province' => $this->province,
        ];
    }

    public function matches(?string $vatNumber, ?string $taxCode): bool
    {
        $vat = TaxIds::vat($vatNumber);
        $code = TaxIds::taxCode($taxCode);

        return ($vat !== null && $vat === $this->vatNumber) || ($code !== null && $code === $this->taxCode);
    }
}
