<?php

namespace App\Services\Billing\Backup;

use App\Models\Media;
use App\Services\Billing\BillingException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Copia dei dati della Fatturazione in un solo file ZIP: le tabelle in JSON e gli allegati.
 *
 * Gli IBAN sono in chiaro: cifrati con la chiave di questo server, una copia ricaricata altrove li perderebbe.
 */
final class BackupWriter
{
    /** @return array{files: int, missing: int}  allegati copiati e allegati che sul disco non ci sono più */
    public function write(string $path): array
    {
        // Una sola transazione: tutte le tabelle sono fotografate nello stesso istante
        [$tables, $media] = DB::transaction(fn () => [$this->tables(), Media::query()->whereIn('mediable_type', array_keys(ModuleTables::MEDIA_DIRECTORIES))->orderBy('id')->get()]);

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new BillingException('Non riesco a creare il file della copia sul server.');
        }

        $attachments = [];
        $missing = 0;

        foreach ($media as $file) {
            $disk = collect([Media::PRIVATE_DISK, Media::LEGACY_PUBLIC_DISK])->first(fn (string $name) => Storage::disk($name)->exists($file->file_path));

            if ($disk === null) {
                $missing++;

                continue;
            }

            $entry = BackupFile::ATTACHMENTS.$file->id;
            $zip->addFile(Storage::disk($disk)->path($file->file_path), $entry);
            // PDF e immagini sono già compressi: comprimerli di nuovo costa tempo e non toglie niente
            $zip->setCompressionName($entry, ZipArchive::CM_STORE);
            $attachments[] = ['id' => $file->id] + $file->only(['mediable_type', 'mediable_id', 'file_name', 'mime_type', 'size']);
        }

        $zip->addFromString(BackupFile::DATA, json_encode([
            'format' => BackupFile::FORMAT,
            'version' => BackupFile::VERSION,
            'saved_at' => now()->toIso8601String(),
            'tables' => $tables,
            'attachments' => $attachments,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        // I file si leggono solo ora: se uno sparisce nel frattempo la copia non è valida
        if (! $zip->close()) {
            throw new BillingException('Non riesco a scrivere la copia: controlla lo spazio sul disco del server e riprova.');
        }

        return ['files' => count($attachments), 'missing' => $missing];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function tables(): array
    {
        $tables = [];

        foreach (array_keys(ModuleTables::LABELS) as $table) {
            $rows = DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();

            if (in_array($table, ModuleTables::WITH_IBAN, true)) {
                $rows = array_map($this->withPlainIban(...), $rows);
            }

            $tables[$table] = $rows;
        }

        return $tables;
    }

    private function withPlainIban(array $row): array
    {
        unset($row['iban_hash']);

        try {
            $row['iban'] = $row['iban'] === null ? null : Crypt::decryptString($row['iban']);
        } catch (DecryptException) {
            throw new BillingException('Gli IBAN non si possono leggere: la chiave APP_KEY di questo server non è quella con cui sono stati salvati.');
        }

        return $row;
    }
}
