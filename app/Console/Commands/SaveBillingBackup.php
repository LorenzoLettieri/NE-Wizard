<?php

namespace App\Console\Commands;

use App\Services\Billing\Backup\BackupWriter;
use App\Services\Billing\BillingException;
use Illuminate\Console\Command;

class SaveBillingBackup extends Command
{
    protected $signature = 'fatturazione:copia {file : Dove scrivere la copia .zip}';

    protected $description = 'Salva una copia di tutti i dati della Fatturazione, allegati compresi';

    public function handle(BackupWriter $writer): int
    {
        $file = $this->argument('file');

        if (file_exists($file)) {
            $this->error('Il file esiste già: scegli un altro nome.');

            return self::FAILURE;
        }

        try {
            $result = $writer->write($file);
        } catch (BillingException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Copia salvata, con {$result['files']} allegati. Contiene IBAN e stipendi in chiaro: conservala in un posto sicuro.");

        if ($result['missing'] > 0) {
            $this->warn("Allegati non trovati sul disco: {$result['missing']}.");
        }

        return self::SUCCESS;
    }
}
