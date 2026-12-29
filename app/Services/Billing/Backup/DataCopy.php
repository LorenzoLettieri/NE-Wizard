<?php

namespace App\Services\Billing\Backup;

use App\Models\Invoice;
use App\Services\Billing\BillingException;
use App\Services\Billing\Prototype\PrototypeBackup;
use App\Services\Billing\Prototype\PrototypeImport;
use Carbon\CarbonImmutable;

/**
 * Una copia dei dati da ricaricare: quella salvata da NEwizard (.zip) o quella del prototipo (.json).
 */
final readonly class DataCopy
{
    private function __construct(private BackupFile|PrototypeBackup $copy) {}

    public static function open(string $path): self
    {
        $isZip = is_file($path) && file_get_contents($path, length: 2) === 'PK';

        return new self($isZip ? BackupFile::open($path) : PrototypeBackup::read($path));
    }

    public function savedOn(): CarbonImmutable
    {
        return $this->copy instanceof BackupFile ? $this->copy->savedAt->toImmutable()->timezone('Europe/Rome') : $this->copy->savedOn;
    }

    /** @return array<string, int>  che cosa contiene, con i nomi da mostrare */
    public function contents(): array
    {
        if ($this->copy instanceof PrototypeBackup) {
            return [
                'contatti' => count($this->copy->rows('rub')),
                'movimenti della banca' => count($this->copy->rows('bk.mv')),
                'bonifici' => count($this->copy->rows('bon')),
                'fatture ricevute' => count($this->copy->rows('ri')),
                'fatture emesse' => count($this->copy->rows('em')),
                'PDF' => $this->copy->pdfCount(),
            ];
        }

        $directions = array_count_values(array_column($this->copy->tables['invoices'], 'direction'));

        return [
            'contatti' => count($this->copy->tables['billing_contacts']),
            'movimenti della banca' => count($this->copy->tables['bank_transactions']),
            'bonifici' => count($this->copy->tables['bank_transfers']),
            'fatture ricevute' => $directions[Invoice::RECEIVED] ?? 0,
            'fatture emesse' => $directions[Invoice::ISSUED] ?? 0,
            'PDF' => count($this->copy->attachments),
        ];
    }

    /**
     * Sostituisce tutti i dati della Fatturazione. O tutto o niente.
     *
     * @return list<string> che cosa controllare: ciò che dal prototipo non è passato così com'era
     *
     * @throws BillingException
     */
    public function restore(BackupRestorer $restorer, PrototypeImport $prototype): array
    {
        if ($this->copy instanceof BackupFile) {
            $restorer->restore($this->copy);

            return [];
        }

        $report = null;
        // I tipi di spesa e le parole che li riconoscono non fanno parte della copia del prototipo
        $restorer->replaceWith(function () use ($prototype, &$report): void {
            $report = $prototype->run($this->copy, dryRun: false);
        }, keep: ['expense_categories', 'expense_category_rules']);

        $notes = [];

        foreach ($report->rows as $label => $row) {
            if ($row['imported'] < $row['source']) {
                $notes[] = "{$label}: ".($row['source'] - $row['imported']).' non caricati.';
            }
        }

        foreach ($report->notes as $title => $items) {
            $notes[] = "{$title}: ".implode('; ', array_slice($items, 0, 5)).(count($items) > 5 ? ' e altri '.(count($items) - 5) : '').'.';
        }

        return $notes;
    }
}
