<?php

namespace App\Domain\Treasury;

/**
 * Propone con quale movimento è uscito dal conto ogni bonifico.
 */
final class TransferMatcher
{
    /** La banca può addebitare qualche giorno prima della data scritta sulla ricevuta */
    private const DAYS_BEFORE = 3;

    private const DAYS_AFTER = 7;

    /** Bonifici eseguiti molto dopo: servono sia l'importo sia il nome del beneficiario */
    private const LATE_DAYS = 45;

    /**
     * @param  list<PendingTransfer>  $transfers
     * @param  list<BankMovement>  $movements  uscite non ancora collegate a un bonifico
     * @return array<int, int>  id del bonifico => id del movimento
     */
    public static function propose(array $transfers, array $movements): array
    {
        $matches = [];
        $used = [];
        usort($transfers, fn (PendingTransfer $a, PendingTransfer $b) => [$a->orderedOn, $a->id] <=> [$b->orderedOn, $b->id]);

        foreach ([[-self::DAYS_BEFORE, self::DAYS_AFTER, false], [0, self::LATE_DAYS, true]] as [$from, $to, $needsName]) {
            foreach ($transfers as $transfer) {
                if (isset($matches[$transfer->id])) {
                    continue;
                }

                $best = null;
                $bestScore = null;

                foreach ($movements as $movement) {
                    $days = (int) $transfer->orderedOn->diffInDays($movement->bookedOn);

                    if (isset($used[$movement->id]) || $movement->cents !== $transfer->cents || $days < $from || $days > $to) {
                        continue;
                    }

                    $isNamed = PartyName::appearsIn($movement->description, $transfer->beneficiary);

                    if ($needsName && ! $isNamed) {
                        continue;
                    }

                    // A parità di importo vince chi nomina il beneficiario, poi la data più vicina
                    $score = [$isNamed ? 0 : 1, abs($days), $movement->id];

                    if ($bestScore === null || $score < $bestScore) {
                        [$best, $bestScore] = [$movement, $score];
                    }
                }

                if ($best !== null) {
                    $matches[$transfer->id] = $best->id;
                    $used[$best->id] = true;
                }
            }
        }

        return $matches;
    }
}
