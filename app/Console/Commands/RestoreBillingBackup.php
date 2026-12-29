<?php

namespace App\Console\Commands;

use App\Services\Billing\Backup\BackupFile;
use App\Services\Billing\Backup\BackupRestorer;
use App\Services\Billing\BillingException;
use Illuminate\Console\Command;

class RestoreBillingBackup extends Command
{
    protected $signature = 'fatturazione:ripristina {file : Copia .zip} {--force : Non chiede conferma}';

    protected $description = 'Sostituisce tutti i dati della Fatturazione con quelli di una copia';

    public function handle(BackupRestorer $restorer): int
    {
        try {
            $backup = BackupFile::open($this->argument('file'));
            $this->line('Copia del '.$backup->savedAt->timezone('Europe/Rome')->format('d/m/Y H:i'));
            $rows = $restorer->compare($backup);
            $this->table(['', 'Ora', 'Nella copia'], array_map(fn (string $label, array $row) => [$label, $row['now'], $row['copy']], array_keys($rows), $rows));

            if (! $this->option('force') && ! $this->confirm('Cancellare i dati attuali della Fatturazione e sostituirli con questi?')) {
                $this->line('Non è stato cambiato nulla.');

                return self::SUCCESS;
            }

            $restorer->restore($backup);
        } catch (BillingException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Copia ricaricata.');

        return self::SUCCESS;
    }
}
