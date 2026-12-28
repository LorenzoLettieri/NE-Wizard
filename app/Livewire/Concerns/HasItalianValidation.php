<?php

namespace App\Livewire\Concerns;

/**
 * Messaggi di validazione in italiano per i form della Fatturazione: l'applicazione non ha i file di lingua.
 */
trait HasItalianValidation
{
    protected function messages(): array
    {
        return [
            'required' => 'Campo obbligatorio: :attribute.',
            'required_without' => 'Campo obbligatorio: :attribute.',
            'decimal' => 'Importo non valido (:attribute): usa al massimo due decimali.',
            'numeric' => 'Numero non valido: :attribute.',
            'integer' => 'Numero non valido: :attribute.',
            'min.numeric' => 'Il valore minimo è :min (:attribute).',
            'max.numeric' => 'Il valore massimo è :max (:attribute).',
            'max.string' => 'Testo troppo lungo (:attribute): massimo :max caratteri.',
            'size.string' => 'Il campo :attribute deve avere :size caratteri.',
            'date' => 'Data non valida: :attribute.',
            'date_format' => 'Data non valida: :attribute.',
            'before_or_equal' => 'La data non può essere nel futuro (:attribute).',
            'after_or_equal' => 'La data è precedente a quella della fattura (:attribute).',
            'in' => 'Valore non ammesso: :attribute.',
            'exists' => 'Valore non trovato: :attribute.',
            'email' => 'Indirizzo email non valido (:attribute).',
            'regex' => 'Formato non valido: :attribute.',
            'unique' => 'Valore già presente: :attribute.',
        ];
    }
}
