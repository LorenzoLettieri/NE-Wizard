<?php

namespace App\Services\Billing\Backup;

use App\Services\Billing\BillingException;
use Illuminate\Support\Carbon;
use Throwable;
use ZipArchive;

/**
 * Una copia dei dati aperta in lettura e già controllata nella forma.
 */
final class BackupFile
{
    public const FORMAT = 'newizard-fatturazione';

    public const VERSION = 1;

    public const DATA = 'dati.json';

    public const ATTACHMENTS = 'allegati/';

    /** Oltre questa misura il JSON non entra in memoria */
    private const MAX_DATA_BYTES = 157286400;

    /**
     * @param  array<string, list<array<string, scalar|null>>>  $tables
     * @param  list<array{id: int, mediable_type: string, mediable_id: int, file_name: string, mime_type: ?string}>  $attachments
     */
    private function __construct(
        private readonly ZipArchive $zip,
        public readonly Carbon $savedAt,
        public readonly array $tables,
        public readonly array $attachments,
    ) {}

    public static function open(string $path): self
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true || ($zip->statName(self::DATA)['size'] ?? 0) === 0) {
            throw new BillingException('Questo file non è una copia dei dati della Fatturazione.');
        }

        if ($zip->statName(self::DATA)['size'] > self::MAX_DATA_BYTES) {
            throw new BillingException('La copia è troppo grande per essere letta.');
        }

        $data = json_decode((string) $zip->getFromName(self::DATA), true, 8);

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT) {
            throw new BillingException('Questo file non è una copia dei dati della Fatturazione.');
        }

        if (! is_int($data['version'] ?? null) || $data['version'] > self::VERSION) {
            throw new BillingException('La copia viene da una versione più recente di NEwizard: aggiorna il programma prima di ricaricarla.');
        }

        try {
            $savedAt = Carbon::parse($data['saved_at'] ?? throw new BillingException('Manca la data.'));

            return new self($zip, $savedAt, self::validTables($data['tables'] ?? null), self::validAttachments($data['attachments'] ?? null, $zip));
        } catch (Throwable $exception) {
            throw new BillingException('La copia è incompleta o danneggiata: non è stato cambiato nulla.', previous: $exception);
        }
    }

    /** @return resource */
    public function attachment(int $id)
    {
        return $this->zip->getStream(self::ATTACHMENTS.$id) ?: throw new BillingException('Un allegato della copia è danneggiato: non è stato cambiato nulla.');
    }

    /** @return array<string, list<array<string, scalar|null>>> */
    private static function validTables(mixed $tables): array
    {
        $valid = [];

        foreach (array_keys(ModuleTables::LABELS) as $table) {
            if (! is_array($tables[$table] ?? null)) {
                throw new BillingException("Manca la tabella {$table}.");
            }

            foreach ($tables[$table] as $row) {
                if (! is_array($row) || ! is_int($row['id'] ?? null) || array_filter($row, fn (mixed $value) => $value !== null && ! is_scalar($value)) !== []) {
                    throw new BillingException("Riga non valida nella tabella {$table}.");
                }
            }

            $valid[$table] = array_values($tables[$table]);
        }

        return $valid;
    }

    private static function validAttachments(mixed $attachments, ZipArchive $zip): array
    {
        if (! is_array($attachments)) {
            throw new BillingException('Manca l\'elenco degli allegati.');
        }

        foreach ($attachments as $file) {
            $isValid = is_array($file) && is_int($file['id'] ?? null) && is_int($file['mediable_id'] ?? null) && is_string($file['file_name'] ?? null)
                && isset(ModuleTables::MEDIA_DIRECTORIES[$file['mediable_type'] ?? '']) && $zip->locateName(self::ATTACHMENTS.$file['id']) !== false;

            if (! $isValid) {
                throw new BillingException('Allegato non valido.');
            }
        }

        return array_values($attachments);
    }
}
