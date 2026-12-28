<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Prepara le rate di una fattura. La somma è sempre uguale all'importo da pagare.
 */
final class DueSchedule
{
    /** Termini di pagamento proposti, in giorni dalla data della fattura */
    public const TERMS = [30, 60, 90, 120, 150, 180];

    public static function afterDays(CarbonImmutable $issuedOn, int $days, int $cents): DueLine
    {
        return new DueLine($cents, $issuedOn->addDays($days));
    }

    /**
     * Rate uguali, una per ogni termine: i centesimi che avanzano vanno sull'ultima.
     *
     * @param  list<int>  $terms  giorni dalla data della fattura
     * @return list<DueLine>
     */
    public static function installments(CarbonImmutable $issuedOn, array $terms, int $cents): array
    {
        if ($terms === []) {
            throw new InvalidArgumentException('Serve almeno una rata.');
        }

        $share = intdiv($cents, count($terms));
        $lines = [];

        foreach (array_values($terms) as $index => $days) {
            $isLast = $index === count($terms) - 1;
            $lines[] = self::afterDays($issuedOn, $days, $isLast ? $cents - $share * $index : $share);
        }

        return $lines;
    }
}
