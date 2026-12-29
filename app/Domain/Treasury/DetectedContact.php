<?php

namespace App\Domain\Treasury;

/**
 * Un cliente o un fornitore nominato nei documenti della banca.
 */
final readonly class DetectedContact
{
    public function __construct(
        public string $name,
        /** Uno dei ruoli di BillingContact::ROLES */
        public string $role,
        public ?string $iban = null,
        public ?string $address = null,
    ) {}

    /** Le due letture dello stesso nome: si tiene il nome più lungo e i dati che mancano */
    public function mergedWith(self $other): self
    {
        return new self(
            mb_strlen($other->name) > mb_strlen($this->name) ? $other->name : $this->name,
            $this->role === $other->role ? $this->role : 'entrambi',
            $this->iban ?? $other->iban,
            $this->address ?? $other->address,
        );
    }
}
