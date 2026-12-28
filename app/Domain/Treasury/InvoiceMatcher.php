<?php

namespace App\Domain\Treasury;

/**
 * Propone quali rate salda ogni movimento.
 *
 * Proposta forte: la causale cita una o più fatture dello stesso cliente e i residui danno l'importo.
 * Proposta debole: una sola rata ha quel residuo. Nel dubbio non propone nulla.
 */
final class InvoiceMatcher
{
    /**
     * @param  list<BankMovement>  $movements
     * @param  list<OpenDue>  $dues
     * @return array<int, MatchProposal>  per id del movimento
     */
    public static function propose(array $movements, array $dues): array
    {
        $proposals = [];
        $used = [];

        // Prima tutte le forti: una rata citata per numero non deve finire in una proposta debole
        foreach ([true, false] as $strong) {
            foreach ($movements as $movement) {
                if (isset($proposals[$movement->id])) {
                    continue;
                }

                $available = array_filter($dues, fn (OpenDue $due) => ! isset($used[$due->id]) && $due->issuedOn->lte($movement->bookedOn));
                $chosen = $strong ? self::cited($movement, $available) : self::sameAmount($movement, $available);

                if ($chosen === []) {
                    continue;
                }

                $cents = [];

                foreach ($chosen as $due) {
                    $cents[$due->id] = $due->residualCents;
                    $used[$due->id] = true;
                }

                $proposals[$movement->id] = new MatchProposal($movement->id, $cents, $strong);
            }
        }

        return $proposals;
    }

    /**
     * Rate delle fatture citate nella causale, per i soli contatti nominati.
     *
     * @param  array<OpenDue>  $dues
     * @return array<int, list<OpenDue>>  per contatto
     */
    public static function citedDues(BankMovement $movement, array $dues): array
    {
        $cited = [];

        foreach (self::named($movement, $dues) as $due) {
            if (InvoiceCitation::isCitedIn($movement->description, $due->number, $due->issuedOn->year)) {
                $cited[$due->contactId][] = $due;
            }
        }

        return $cited;
    }

    /**
     * @param  array<OpenDue>  $dues
     * @return list<OpenDue>
     */
    private static function cited(BankMovement $movement, array $dues): array
    {
        foreach (self::citedDues($movement, $dues) as $group) {
            $firsts = array_values(array_reduce($group, fn (array $firsts, OpenDue $due) => $firsts + [$due->invoiceId => $due], []));

            // Tutte le rate delle fatture citate, poi la prima di ognuna, poi una sola rata di una sola fattura
            $candidates = [$group, $firsts, ...(count($firsts) === 1 ? array_map(fn (OpenDue $due) => [$due], $group) : [])];

            foreach ($candidates as $candidate) {
                if (array_sum(array_map(fn (OpenDue $due) => $due->residualCents, $candidate)) === $movement->cents) {
                    return $candidate;
                }
            }
        }

        return [];
    }

    /**
     * @param  array<OpenDue>  $dues
     * @return list<OpenDue>
     */
    private static function sameAmount(BankMovement $movement, array $dues): array
    {
        $candidates = array_values(array_filter($dues, fn (OpenDue $due) => $due->residualCents === $movement->cents));

        if (count($candidates) > 1) {
            $candidates = self::named($movement, $candidates);
        }

        return count($candidates) === 1 ? $candidates : [];
    }

    /**
     * @param  array<OpenDue>  $dues
     * @return list<OpenDue>
     */
    private static function named(BankMovement $movement, array $dues): array
    {
        $text = PartyName::normalize($movement->description);
        $isNamed = [];

        return array_values(array_filter($dues, function (OpenDue $due) use ($text, &$isNamed): bool {
            return $isNamed[$due->contactId] ??= PartyName::normalizedAppearsIn($text, $due->normalizedName);
        }));
    }
}
