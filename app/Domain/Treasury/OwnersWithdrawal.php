<?php

namespace App\Domain\Treasury;

/**
 * Quanto deve guadagnare l'azienda perché i soci ricevano un certo importo netto, e il calcolo inverso.
 *
 * È una stima: aliquote e riserva sono parametri e il risultato va confermato dal commercialista.
 */
final readonly class OwnersWithdrawal
{
    /** Quota dell'utile da accantonare finché la riserva legale non è completa */
    private const RESERVE_SHARE = 0.2;

    /** Aliquote in punti base (26% = 2600), importi in centesimi */
    public function __construct(
        public int $owners,
        public int $netYearlyPerOwner,
        public int $vatRate,
        public int $taxRate,
        public int $withholdingRate,
        public int $missingReserve,
    ) {}

    /** Lo stesso prelievo senza imposte: serve solo da confronto, sugli utili prelevati le tasse si pagano */
    public function withoutTaxes(): self
    {
        return new self($this->owners, $this->netYearlyPerOwner, $this->vatRate, 0, 0, 0);
    }

    /** Uscite in più che nascono da entrate più alte: l'IVA incassata va versata */
    public function vatIn(int $incomeCents): int
    {
        return (int) round($incomeCents * $this->vatRate / (10000 + $this->vatRate));
    }

    /** @return array{net: int, withholding: int, reserve: int, taxes: int, required: int}  importi di un anno per tutti i soci */
    public function required(): array
    {
        $net = $this->owners * $this->netYearlyPerOwner;
        $dividends = $net / (1 - $this->withholdingRate / 10000);
        $reserve = min($dividends / (1 - self::RESERVE_SHARE) * self::RESERVE_SHARE, $this->missingReserve);
        $required = ($dividends + $reserve) / (1 - $this->taxRate / 10000);

        // Le parti si ricavano per differenza, così la loro somma è sempre il totale
        [$dividends, $reserve, $required] = array_map(fn (float $cents) => (int) round($cents), [$dividends, (float) $reserve, $required]);

        return [
            'net' => $net,
            'withholding' => $dividends - $net,
            'reserve' => $reserve,
            'taxes' => $required - $dividends - $reserve,
            'required' => $required,
        ];
    }

    /** Entrate mensili, IVA compresa, che servono con le uscite attuali */
    public function requiredMonthlyIncome(int $monthlyIncome, int $monthlyCosts): int
    {
        $missing = $this->required()['required'] / 12 - ($monthlyIncome - $monthlyCosts);

        return (int) round($monthlyIncome + $missing * (1 + $this->vatRate / 10000));
    }

    /** Netto per ogni socio che si ricava da una somma disponibile, tolte imposte, riserva e ritenuta */
    public function netPerOwnerFrom(int $availableCents): int
    {
        $profit = max($availableCents, 0) * (1 - $this->taxRate / 10000);
        $dividends = $profit - min($profit * self::RESERVE_SHARE, $this->missingReserve);

        return (int) floor(round($dividends * (1 - $this->withholdingRate / 10000) / $this->owners, 4));
    }
}
