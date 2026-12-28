<?php

namespace App\Services\Treasury;

use App\Models\BankTransaction;
use App\Models\ExpenseCategoryRule;
use Illuminate\Support\Collection;

/**
 * Assegna le categorie alle uscite con le regole scritte nelle impostazioni.
 */
final class ExpenseCategorizer
{
    /** @var Collection<int, ExpenseCategoryRule>|null */
    private ?Collection $rules = null;

    public function categoryIdFor(string $description): ?int
    {
        $this->rules ??= ExpenseCategoryRule::query()->orderBy('position')->orderBy('id')->get();

        return $this->rules->first(fn (ExpenseCategoryRule $rule) => mb_stripos($description, $rule->contains) !== false)?->expense_category_id;
    }

    /** Applica le regole alle uscite senza categoria: quelle già assegnate, anche a mano, non cambiano */
    public function categorizeMissing(): int
    {
        $this->rules = null;
        $updated = 0;

        BankTransaction::query()->outgoing()
            ->where('is_internal_transfer', false)
            ->whereNull('expense_category_id')
            ->chunkById(500, function (Collection $transactions) use (&$updated): void {
                foreach ($transactions as $transaction) {
                    $categoryId = $this->categoryIdFor($transaction->description);

                    if ($categoryId !== null) {
                        $transaction->update(['expense_category_id' => $categoryId]);
                        $updated++;
                    }
                }
            });

        return $updated;
    }
}
