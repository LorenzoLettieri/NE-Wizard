<?php

namespace App\Rules;

use App\Support\Billing\Iban;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidIban implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Iban::isValid((string) Iban::normalize($value))) {
            $fail('L\'IBAN non è valido: controlla le cifre.');
        }
    }
}
