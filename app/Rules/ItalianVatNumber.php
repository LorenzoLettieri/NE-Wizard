<?php

namespace App\Rules;

use App\Support\Billing\TaxIds;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ItalianVatNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! TaxIds::isValidItalianVat((string) TaxIds::vat($value))) {
            $fail('La partita IVA non è corretta: controlla le 11 cifre.');
        }
    }
}
