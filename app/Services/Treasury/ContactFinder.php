<?php

namespace App\Services\Treasury;

use App\Domain\Treasury\DetectedContact;
use App\Domain\Treasury\PartyName;
use App\Models\BankAccount;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Support\Billing\Iban;
use Illuminate\Support\Collection;

/**
 * Ritrova in rubrica i nomi scritti dalla banca e riconosce quelli che mancano.
 */
final class ContactFinder
{
    /** @var Collection<int, BillingContact>|null */
    private ?Collection $contacts = null;

    /** @var array<string, true>|null */
    private ?array $ownIbans = null;

    /** L'IBAN vale più del nome, ma non se è di un nostro conto: in quel caso la ricevuta è sbagliata */
    public function find(?string $iban, string $name): ?BillingContact
    {
        $hash = $this->isOwnIban($iban) ? null : Iban::hash($iban);

        return ($hash === null ? null : $this->contacts()->firstWhere('iban_hash', $hash))
            ?? $this->contacts()->first(fn (BillingContact $contact) => PartyName::same($contact->name, $name));
    }

    /** Un contatto appena creato vale anche per i nomi che si cercano dopo */
    public function remember(BillingContact $contact): void
    {
        $this->contacts()->push($contact);
    }

    public function isOwnIban(?string $iban): bool
    {
        $this->ownIbans ??= array_fill_keys(array_filter([
            BillingSetting::current()->iban_hash,
            ...BankAccount::query()->pluck('iban_hash')->all(),
        ]), true);

        return isset($this->ownIbans[Iban::hash($iban) ?? '']);
    }

    /** Le distinte della banca riportano il conto da cui parte il bonifico: è nostro */
    public function rememberOwnIban(?string $iban): void
    {
        if ($iban === null || $this->isOwnIban($iban)) {
            return;
        }

        $account = BankAccount::query()->whereNull('iban_hash')->orderBy('id')->first() ?? new BankAccount(['name' => 'Conto '.substr($iban, -4)]);
        $account->fill(['iban' => $iban])->save();
        $this->ownIbans[Iban::hash($iban)] = true;
    }

    /**
     * Divide i contatti dei documenti tra nuovi e già in rubrica, senza ripetizioni e senza la nostra azienda.
     *
     * @param  list<DetectedContact>  $detected
     * @return array{new: list<DetectedContact>, known: list<array{BillingContact, DetectedContact}>}
     */
    public function compare(array $detected): array
    {
        $company = (string) BillingSetting::current()->company_name;
        $unique = [];

        foreach ($detected as $contact) {
            if ($company !== '' && PartyName::similar($contact->name, $company)) {
                continue;
            }

            foreach ($unique as $index => $other) {
                if (($contact->iban !== null && $contact->iban === $other->iban) || PartyName::similar($contact->name, $other->name)) {
                    $unique[$index] = $other->mergedWith($contact);

                    continue 2;
                }
            }

            $unique[] = $contact;
        }

        $result = ['new' => [], 'known' => []];

        foreach ($unique as $contact) {
            $known = $this->known($contact);
            $known === null ? $result['new'][] = $contact : $result['known'][] = [$known, $contact];
        }

        return $result;
    }

    private function known(DetectedContact $contact): ?BillingContact
    {
        $hash = Iban::hash($contact->iban);

        return $this->contacts()->first(fn (BillingContact $known) => ($hash !== null && $known->iban_hash === $hash)
            || PartyName::similar($known->name, $contact->name)
            // La banca aggiunge spesso la città o la filiale dopo il nome del cliente
            || ($contact->role === 'cliente' && PartyName::appearsIn($contact->name, $known->name)));
    }

    /** @return Collection<int, BillingContact> */
    private function contacts(): Collection
    {
        return $this->contacts ??= BillingContact::query()->orderBy('id')->get();
    }
}
