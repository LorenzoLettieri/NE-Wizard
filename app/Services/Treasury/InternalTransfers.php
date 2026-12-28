<?php

namespace App\Services\Treasury;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\PartyName;
use App\Models\BankAccount;
use App\Models\BankStatement;
use App\Models\BankTransaction;
use App\Models\BillingSetting;

/**
 * Riconosce i giri tra conti propri: spostano denaro ma non sono né incassi né costi.
 */
final class InternalTransfers
{
    public function mark(BankStatement $statement): int
    {
        $company = (string) BillingSetting::current()->company_name;
        $ibans = BankAccount::query()->whereNotNull('iban')->get()->pluck('iban', 'id');
        $marked = 0;

        foreach ($statement->transactions()->where('is_internal_transfer', false)->orderBy('id')->get() as $transaction) {
            // Può averlo già segnato il suo gemello, in un giro precedente di questo ciclo
            if ($transaction->refresh()->is_internal_transfer) {
                continue;
            }

            // L'IBAN di un altro nostro conto basta: l'altra metà può non essere ancora stata importata
            $namesOtherAccount = $this->containsIban($transaction, $ibans->except($transaction->bank_account_id)->all());
            $twin = BankTransaction::query()
                ->where('booked_on', $transaction->booked_on->toDateString())
                ->where('amount', Cents::toDecimal(-$transaction->cents()))
                ->where('is_internal_transfer', false)
                ->orderByRaw('bank_account_id = ?', [$transaction->bank_account_id])
                ->orderBy('id')
                ->first();
            $namesUs = $twin !== null && $company !== ''
                && (PartyName::appearsIn($transaction->description, $company) || PartyName::appearsIn($twin->description, $company));

            if (! $namesOtherAccount && ! $namesUs) {
                continue;
            }

            foreach (array_filter([$transaction, $twin]) as $movement) {
                $movement->update(['is_internal_transfer' => true, 'expense_category_id' => null]);
                $marked++;
            }
        }

        return $marked;
    }

    /** @param  array<int, string>  $ibans */
    private function containsIban(BankTransaction $transaction, array $ibans): bool
    {
        $text = strtoupper((string) preg_replace('/\s+/', '', $transaction->description));

        foreach ($ibans as $iban) {
            if (str_contains($text, $iban)) {
                return true;
            }
        }

        return false;
    }
}
