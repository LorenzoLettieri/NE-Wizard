<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Una rata emessa con i suoi pagamenti, per calcolare quanto è costato il ritardo.
 */
final readonly class LateDue
{
    /** @param  list<array{on: ?CarbonImmutable, cents: int}>  $payments */
    public function __construct(
        public int $invoiceId,
        public string $number,
        public string $client,
        public int $amountCents,
        public CarbonImmutable $dueOn,
        public array $payments = [],
    ) {}

    /** Senza la data di un pagamento non si sa quanto è durato il ritardo */
    public function hasUndatedPayment(): bool
    {
        return in_array(null, array_column($this->payments, 'on'), true);
    }

    /** Quanto manca ancora alla fine di un giorno */
    public function residualAfter(CarbonImmutable $day): int
    {
        $paid = 0;

        foreach ($this->payments as $payment) {
            $paid += $payment['on'] !== null && $payment['on']->lte($day) ? $payment['cents'] : 0;
        }

        return max($this->amountCents - $paid, 0);
    }
}
