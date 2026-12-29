<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Una rata: importo, scadenza e quanto ne è già stato pagato.
 */
final readonly class DueLine
{
    public function __construct(
        public int $amountCents,
        public ?CarbonImmutable $dueOn = null,
        public int $paidCents = 0,
        public ?CarbonImmutable $expectedOn = null,
        public ?int $id = null,
    ) {}

    public function residualCents(): int
    {
        return max($this->amountCents - $this->paidCents, 0);
    }
}
