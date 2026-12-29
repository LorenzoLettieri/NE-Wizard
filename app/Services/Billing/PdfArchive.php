<?php

namespace App\Services\Billing;

use App\Models\BankTransfer;
use App\Models\Invoice;
use App\Models\Media;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;
use Throwable;

/**
 * PDF di fatture e bonifici, tenuti fuori dalla cartella pubblica.
 *
 * I file vecchi si tolgono solo a salvataggio riuscito: un file rimasto è recuperabile, un documento senza il suo PDF no.
 */
final class PdfArchive
{
    private const DIRECTORIES = [
        Invoice::class => 'invoices_media',
        BankTransfer::class => 'bank_transfers_media',
    ];

    /** @var list<string> file scritti finora, da togliere se il salvataggio fallisce */
    private array $written = [];

    /**
     * Esegue il salvataggio in una transazione: se fallisce non resta nessun PDF senza documento.
     *
     * @template T
     *
     * @param  callable(self): T  $save
     * @return T
     */
    public static function transaction(callable $save): mixed
    {
        $archive = new self;

        try {
            return DB::transaction(fn () => $save($archive));
        } catch (Throwable $exception) {
            Storage::disk(Media::PRIVATE_DISK)->delete($archive->written);

            throw $exception;
        }
    }

    /** Conserva il PDF al posto di quello che c'era */
    public function put(Invoice|BankTransfer $owner, TemporaryUploadedFile $pdf, string $name): void
    {
        $path = $pdf->storeAs(self::DIRECTORIES[$owner::class], Str::random(40).'.pdf', Media::PRIVATE_DISK);

        if (! is_string($path) || $path === '') {
            throw new RuntimeException('Impossibile salvare il PDF.');
        }

        $this->written[] = $path;
        $old = $owner->media()->get();
        $owner->media()->delete();
        $owner->media()->create([
            'file_path' => $path,
            'file_name' => self::fileName($name),
            'mime_type' => 'application/pdf',
            'size' => $pdf->getSize(),
        ]);

        DB::afterCommit(fn () => self::removeFiles($old));
    }

    /** Elimina un documento con i suoi PDF */
    public static function deleteOwner(Invoice|BankTransfer $owner): void
    {
        $media = DB::transaction(function () use ($owner) {
            $media = $owner->media()->get();
            $owner->media()->delete();
            $owner->delete();

            return $media;
        });

        self::removeFiles($media);
    }

    private static function fileName(string $name): string
    {
        return mb_substr(trim((string) preg_replace('/[^\p{L}\d ._-]/u', '-', $name)), 0, 200).'.pdf';
    }

    /** @param  Collection<int, Media>  $media */
    private static function removeFiles(Collection $media): void
    {
        $media->each(function (Media $file): void {
            try {
                $file->deleteStoredFilesIfPresentOrFail();
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
