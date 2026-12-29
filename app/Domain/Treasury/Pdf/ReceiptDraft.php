<?php

namespace App\Domain\Treasury\Pdf;

/**
 * Un bonifico letto da una ricevuta o da una distinta, ancora da controllare.
 */
final readonly class ReceiptDraft
{
    public function __construct(
        public string $beneficiary = '',
        public ?string $iban = null,
        public ?int $cents = null,
        /** Y-m-d */
        public ?string $orderedOn = null,
        public string $description = '',
        /** CRO, TRN o numero della distinta */
        public string $reference = '',
        /** Stato della distinta scritto dalla banca */
        public string $bankStatus = '',
        /** Esito della verifica tra nome e IBAN del beneficiario (VOP) */
        public string $payeeCheck = '',
        /** Il conto da cui parte il bonifico */
        public ?string $orderingIban = null,
    ) {}

    public function payeeMismatch(): bool
    {
        return preg_match('/non corr/iu', $this->payeeCheck) === 1;
    }
}
