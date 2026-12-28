<?php

namespace App\Services\Billing\Prototype;

/**
 * Esito dell'importazione: quanto c'era nella copia, quanto è stato scritto e che cosa è cambiato.
 */
final class PrototypeReport
{
    /** @var array<string, array{source: int, sourceCents: ?int, imported: int, importedCents: ?int}> */
    public array $rows = [];

    /** @var array<string, list<string>>  titolo => voci */
    public array $notes = [];

    public function source(string $label, int $count, ?int $cents = null): void
    {
        $this->rows[$label] = ['source' => $count, 'sourceCents' => $cents, 'imported' => 0, 'importedCents' => $cents === null ? null : 0];
    }

    public function imported(string $label, int $cents = 0): void
    {
        $this->rows[$label]['imported']++;

        if ($this->rows[$label]['importedCents'] !== null) {
            $this->rows[$label]['importedCents'] += $cents;
        }
    }

    public function note(string $title, string $text): void
    {
        $this->notes[$title][] = $text;
    }
}
