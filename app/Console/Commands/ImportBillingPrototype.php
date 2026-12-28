<?php

namespace App\Console\Commands;

use App\Domain\Billing\Cents;
use App\Services\Billing\BillingException;
use App\Services\Billing\Prototype\PrototypeBackup;
use App\Services\Billing\Prototype\PrototypeImport;
use Illuminate\Console\Command;

class ImportBillingPrototype extends Command
{
    protected $signature = 'fatturazione:import-prototype {file : Copia .json scaricata dal prototipo} {--dry-run : Mostra il riepilogo senza scrivere nulla}';

    protected $description = 'Importa nella Fatturazione i dati raccolti con il prototipo';

    public function handle(PrototypeImport $import): int
    {
        $dryRun = (bool) $this->option('dry-run');

        try {
            $backup = PrototypeBackup::read($this->argument('file'));
            $report = $import->run($backup, $dryRun);
        } catch (BillingException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $euro = fn (?int $cents) => $cents === null ? '' : str_replace("\u{00A0}", ' ', Cents::format($cents));

        $this->line('Copia del '.$backup->savedOn->format('d/m/Y'));
        $this->table(['', 'Nella copia', 'Importati', 'Totale nella copia', 'Totale importato', ''], array_map(fn (string $label, array $row) => [
            $label,
            $row['source'],
            $row['imported'],
            $euro($row['sourceCents']),
            $euro($row['importedCents']),
            $row['source'] === $row['imported'] && $row['sourceCents'] === $row['importedCents'] ? 'uguali' : 'DIVERSI',
        ], array_keys($report->rows), $report->rows));

        foreach ($report->notes as $title => $notes) {
            $this->newLine();
            $this->warn("{$title} (".count($notes).')');
            array_map(fn (string $note) => $this->line("  - {$note}"), $notes);
        }

        $this->newLine();
        $this->info($dryRun
            ? 'Prova completata: non è stato scritto nulla.'
            : 'Importazione completata. Elimina il file dal server: contiene IBAN e stipendi.');

        return self::SUCCESS;
    }
}
