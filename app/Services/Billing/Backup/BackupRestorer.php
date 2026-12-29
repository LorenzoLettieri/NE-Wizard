<?php

namespace App\Services\Billing\Backup;

use App\Models\Media;
use App\Services\Billing\BillingException;
use App\Support\Billing\Iban;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sostituisce tutti i dati della Fatturazione con quelli di una copia. O tutto o niente: con un errore
 * resta quello che c'era. Il resto di NEwizard non viene toccato.
 */
final class BackupRestorer
{
    private const CHUNK = 200;

    /** @return array<string, array{copy: int, now: int}>  nome da mostrare => righe nella copia e righe attuali */
    public function compare(BackupFile $backup): array
    {
        $rows = [];

        foreach (array_filter(ModuleTables::LABELS) as $table => $label) {
            $rows[$label] = ['copy' => count($backup->tables[$table]), 'now' => DB::table($table)->count()];
        }

        return $rows + ['Allegati' => ['copy' => count($backup->attachments), 'now' => $this->moduleMedia()->count()]];
    }

    public function restore(BackupFile $backup): void
    {
        $written = [];

        try {
            $this->replaceWith(function () use ($backup, &$written): void {
                $later = [];

                foreach ($backup->tables as $table => $rows) {
                    $later[$table] = $this->insert($table, $rows);
                }

                foreach (array_filter($later) as $table => $rows) {
                    foreach ($rows as $id => $references) {
                        DB::table($table)->where('id', $id)->update($references);
                    }
                }

                $this->restoreAttachments($backup, $written);
            });
        } catch (Throwable $exception) {
            Storage::disk(Media::PRIVATE_DISK)->delete($written);

            if ($exception instanceof QueryException) {
                // La query completa conterrebbe i movimenti della banca: nel log basta il motivo
                Log::error('Copia della Fatturazione non ricaricata', ['error' => $exception->getPrevious()?->getMessage()]);

                throw new BillingException('La copia contiene dati che non si possono salvare: non è stato cambiato nulla.', previous: $exception);
            }

            throw $exception;
        }
    }

    /**
     * Svuota la Fatturazione e la riempie di nuovo, tutto in una transazione.
     *
     * @param  callable(): void  $fill
     * @param  list<string>  $keep  tabelle da non svuotare
     */
    public function replaceWith(callable $fill, array $keep = []): void
    {
        $oldFiles = DB::transaction(function () use ($fill, $keep): Collection {
            $oldFiles = $this->moduleMedia()->get();
            $this->moduleMedia()->delete();

            foreach (array_reverse(array_diff(array_keys(ModuleTables::LABELS), $keep)) as $table) {
                DB::table($table)->delete();
            }

            $fill();

            return $oldFiles;
        });

        // I file di prima si tolgono solo a sostituzione riuscita
        $oldFiles->each(function (Media $file): void {
            try {
                $file->deleteStoredFilesIfPresentOrFail();
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * @param  list<array<string, scalar|null>>  $rows
     * @return array<int, array<string, int>> rimandi da scrivere quando ci sono tutte le tabelle
     */
    private function insert(string $table, array $rows): array
    {
        // Una copia vecchia può avere colonne tolte nel frattempo; quelle nuove prendono il loro valore iniziale
        $columns = array_flip(Schema::getColumnListing($table));
        $references = array_intersect_key(ModuleTables::OUTSIDE_REFERENCES, $columns);
        $existing = array_map(fn (string $outside) => array_flip(DB::table($outside)->pluck('id')->all()), $references);
        $later = [];

        foreach ($rows as &$row) {
            $row = array_intersect_key($row, $columns);

            foreach ($existing as $column => $ids) {
                $row[$column] = isset($row[$column], $ids[$row[$column]]) ? $row[$column] : null;
            }

            if (in_array($table, ModuleTables::WITH_IBAN, true)) {
                $iban = Iban::normalize((string) ($row['iban'] ?? ''));
                $row['iban'] = $iban === null ? null : Crypt::encryptString($iban);
                $row['iban_hash'] = Iban::hash($iban);
            }

            // Una nota di credito può rimandare a una fattura scritta dopo di lei, una ricevuta al suo bonifico
            if ($table === 'invoices') {
                $references = array_filter(array_intersect_key($row, ['credited_invoice_id' => 1, 'bank_transfer_id' => 1]));
                $row = array_fill_keys(array_keys($references), null) + $row;
                $later[$row['id']] = $references;
            }
        }

        unset($row);

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table($table)->insert($chunk);
        }

        return array_filter($later);
    }

    /** @param  list<string>  $written  file scritti finora, da togliere se qualcosa va storto */
    private function restoreAttachments(BackupFile $backup, array &$written): void
    {
        $disk = Storage::disk(Media::PRIVATE_DISK);

        foreach ($backup->attachments as $file) {
            // Il nome sul disco è nuovo: quello scritto nella copia non deve decidere dove si scrive
            $path = ModuleTables::MEDIA_DIRECTORIES[$file['mediable_type']].'/'.Str::random(40).$this->extension($file['file_name']);
            $written[] = $path;
            $stream = $backup->attachment($file['id']);

            try {
                if (! $disk->writeStream($path, $stream)) {
                    throw new BillingException('Non riesco a salvare gli allegati: controlla lo spazio sul disco del server. Non è stato cambiato nulla.');
                }
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            // L'id è nuovo: la tabella degli allegati è comune a tutto NEwizard
            Media::create([
                'mediable_type' => $file['mediable_type'],
                'mediable_id' => $file['mediable_id'],
                'file_path' => $path,
                'file_name' => mb_substr($file['file_name'], 0, 255),
                'mime_type' => $disk->mimeType($path) ?: 'application/octet-stream',
                'size' => $disk->size($path),
            ]);
        }
    }

    private function extension(string $fileName): string
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return preg_match('/^[a-z0-9]{1,8}$/', $extension) === 1 ? '.'.$extension : '';
    }

    private function moduleMedia()
    {
        return Media::query()->whereIn('mediable_type', array_keys(ModuleTables::MEDIA_DIRECTORIES));
    }
}
