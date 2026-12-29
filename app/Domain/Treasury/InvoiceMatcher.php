<?php

namespace App\Domain\Treasury;

/**
 * Riconosce quali rate paga ogni bonifico ricevuto.
 *
 * Certe: la causale cita una o più fatture e gli importi danno la somma ricevuta.
 * Probabili: nessuna fattura citata e una sola rata con quell'importo. Nel dubbio non propone nulla.
 */
final class InvoiceMatcher
{
    /**
     * @param  list<BankMovement>  $movements
     * @param  list<OpenDue>  $dues
     * @return array<int, list<int>> id del movimento => id delle rate
     */
    public static function propose(array $movements, array $dues, bool $onlyCited = false): array
    {
        $proposals = [];
        $used = [];

        // Prima tutte le certe: una rata citata per numero non deve finire in una proposta per importo
        foreach ($onlyCited ? [true] : [true, false] as $isCited) {
            foreach ($movements as $movement) {
                if (isset($proposals[$movement->id])) {
                    continue;
                }

                $available = array_values(array_filter($dues, fn (OpenDue $due) => ! isset($used[$due->id]) && $due->issuedOn->lte($movement->bookedOn)));

                foreach ($isCited ? self::cited($movement, $available) : self::sameAmount($movement, $available) as $due) {
                    $proposals[$movement->id][] = $due->id;
                    $used[$due->id] = true;
                }
            }
        }

        return $proposals;
    }

    /**
     * @param  list<OpenDue>  $dues
     * @return list<OpenDue>
     */
    private static function cited(BankMovement $movement, array $dues): array
    {
        $cited = array_values(array_filter($dues, fn (OpenDue $due) => InvoiceCitation::isCitedIn($movement->description, $due->number, $due->issuedOn->year)));
        $named = self::named($movement, $cited);

        // Chi paga può scrivere un nome diverso da quello in rubrica: il numero e l'importo esatto bastano
        foreach ([$named, $cited] as $group) {
            $firsts = array_values(array_reduce($group, fn (array $firsts, OpenDue $due) => $firsts + [$due->invoiceId => $due], []));

            // Tutte le rate delle fatture citate, poi la prima di ognuna, poi una sola rata di una sola fattura
            $candidates = [$group, $firsts, ...(count($firsts) === 1 ? array_map(fn (OpenDue $due) => [$due], $group) : [])];

            foreach ($candidates as $candidate) {
                if ($candidate !== [] && array_sum(array_map(fn (OpenDue $due) => $due->residualCents, $candidate)) === $movement->cents) {
                    return $candidate;
                }
            }
        }

        return [];
    }

    /**
     * @param  list<OpenDue>  $dues
     * @return list<OpenDue>
     */
    private static function sameAmount(BankMovement $movement, array $dues): array
    {
        // Cita una fattura che non c'è o con un altro importo: sceglierne una diversa sarebbe un errore
        if (InvoiceCitation::numbersIn($movement->description) !== []) {
            return [];
        }

        $candidates = array_values(array_filter($dues, fn (OpenDue $due) => $due->residualCents === $movement->cents));

        if (count($candidates) > 1) {
            $candidates = self::named($movement, $candidates);
        }

        return count($candidates) === 1 ? $candidates : [];
    }

    /**
     * @param  list<OpenDue>  $dues
     * @return list<OpenDue>
     */
    private static function named(BankMovement $movement, array $dues): array
    {
        $text = PartyName::normalize($movement->description);

        return array_values(array_filter($dues, fn (OpenDue $due) => PartyName::normalizedAppearsIn($text, $due->normalizedName)));
    }
}
