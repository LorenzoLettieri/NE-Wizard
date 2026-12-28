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

    public function isOverdue(CarbonImmutable $today): bool
    {
        return $this->residualCents() > 0 && $this->dueOn !== null && $this->dueOn->lt($today);
    }

    public function daysLate(CarbonImmutable $today): int
    {
        return $this->isOverdue($today) ? (int) $this->dueOn->diffInDays($today) : 0;
    }
}
