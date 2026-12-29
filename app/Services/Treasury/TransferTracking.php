<?php

namespace App\Services\Treasury;

use App\Models\BankTransaction;
use App\Models\BankTransfer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Dice quali bonifici archiviati devono ancora uscire dal conto.
 */
final class TransferTracking
{
    /** @var array{CarbonImmutable, CarbonImmutable}|null */
    private readonly ?array $coverage;

    public function __construct()
    {
        $first = BankTransaction::query()->min('booked_on');

        $this->coverage = $first === null ? null : [
            CarbonImmutable::parse($first)->startOfDay(),
            CarbonImmutable::parse(BankTransaction::query()->max('booked_on'))->startOfDay(),
        ];
    }

    /** @return array{CarbonImmutable, CarbonImmutable}|null  primo e ultimo movimento della banca caricato */
    public function coverage(): ?array
    {
        return $this->coverage;
    }

    public function isPending(BankTransfer $transfer): bool
    {
        if ($transfer->bank_transaction_id !== null || $this->coverage === null || $transfer->ordered_on->lt($this->coverage[0])) {
            return false;
        }

        // Una distinta che riporta già un esito è stata eseguita; senza stato decide la data dell'ultimo movimento
        return filled($transfer->bank_status)
            ? mb_stripos($transfer->bank_status, 'esito') === false
            : $transfer->ordered_on->gte($this->coverage[1]);
    }

    /** Ricevuta più vecchia dei movimenti caricati: non si può controllare in banca */
    public function isBeforeCoverage(BankTransfer $transfer): bool
    {
        return $transfer->bank_transaction_id === null && ($this->coverage === null || $transfer->ordered_on->lt($this->coverage[0]));
    }

    /** @return Collection<int, BankTransfer> */
    public function pending(): Collection
    {
        return BankTransfer::query()->whereNull('bank_transaction_id')->orderBy('ordered_on')->orderBy('id')->get()->toBase()->filter($this->isPending(...))->values();
    }
}
