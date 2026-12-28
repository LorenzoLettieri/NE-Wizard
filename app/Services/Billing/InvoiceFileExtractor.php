<?php

namespace App\Services\Billing;

use ZipArchive;

/**
 * Apre i file scaricati dall'Agenzia delle Entrate (XML, P7M e ZIP, anche annidati) e restituisce gli XML.
 *
 * I limiti si applicano ai byte estratti davvero: le dimensioni dichiarate da un archivio possono essere false.
 */
final class InvoiceFileExtractor
{
    private int $files = 0;

    private int $bytes = 0;

    /** @var list<array{name: string, xml: string}> */
    private array $documents = [];

    /** @var list<array{file: string, reason: string}> */
    private array $problems = [];

    private int $ignored = 0;

    public function __construct(
        private readonly int $maxFiles = 2000,
        private readonly int $maxFileBytes = 20 * 1024 * 1024,
        private readonly int $maxTotalBytes = 200 * 1024 * 1024,
        private readonly int $maxDepth = 2,
    ) {}

    /**
     * @param  list<array{path: string, name: string}>  $uploads
     * @return array{documents: list<array{name: string, xml: string}>, problems: list<array{file: string, reason: string}>, ignored: int}
     */
    public function extract(array $uploads): array
    {
        [$this->files, $this->bytes, $this->documents, $this->problems, $this->ignored] = [0, 0, [], [], 0];

        foreach ($uploads as $upload) {
            if ($this->isZip((string) file_get_contents($upload['path'], length: 4))) {
                $this->readZip($upload['path'], $upload['name'], 1);

                continue;
            }

            $this->readDocument($upload['name'], $this->readStream(fopen($upload['path'], 'rb'), $upload['name']));
        }

        return ['documents' => $this->documents, 'problems' => $this->problems, 'ignored' => $this->ignored];
    }

    private function readZip(string $path, string $name, int $depth): void
    {
        if ($depth > $this->maxDepth) {
            $this->problem($name, 'Troppi archivi uno dentro l\'altro.');

            return;
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            $this->problem($name, 'Archivio ZIP illeggibile.');

            return;
        }

        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = (string) $zip->getNameIndex($index);

                if (str_ends_with($entry, '/') || $this->isMetadata($entry)) {
                    continue;
                }

                $label = $name.' / '.basename($entry);
                $stream = $zip->getStreamIndex($index);

                if ($stream === false) {
                    $this->problem($label, 'File illeggibile o protetto da password.');

                    continue;
                }

                $content = $this->readStream($stream, $label);

                if ($content !== null && $this->isZip($content)) {
                    $this->withTempFile($content, fn (string $nested) => $this->readZip($nested, $label, $depth + 1));

                    continue;
                }

                $this->readDocument($label, $content);
            }
        } finally {
            $zip->close();
        }
    }

    private function readDocument(string $name, ?string $content): void
    {
        if ($content === null) {
            return;
        }

        if (! $this->looksLikeXml($content)) {
            $isSigned = (bool) preg_match('/\.p7m$/i', $name) || str_starts_with($content, "\x30");

            if (! $isSigned) {
                // PDF e altri allegati che accompagnano le fatture
                $this->ignored++;

                return;
            }

            $content = $this->unwrapSignature($content);

            if ($content === null) {
                $this->problem($name, 'Firma digitale illeggibile: non è stato possibile estrarre l\'XML.');

                return;
            }
        }

        $this->documents[] = ['name' => $name, 'xml' => $content];
    }

    /** Estrae il contenuto di un P7M senza convalidare la firma; alcune fatture sono firmate due volte */
    private function unwrapSignature(string $content): ?string
    {
        for ($round = 0; $round < 3; $round++) {
            if (! str_starts_with($content, "\x30")) {
                $decoded = base64_decode((string) preg_replace('/-----[^-]+-----|\s+/', '', $content), true);

                if ($decoded === false || ! str_starts_with($decoded, "\x30")) {
                    return null;
                }

                $content = $decoded;
            }

            $extracted = $this->withTempFile($content, function (string $input): ?string {
                return $this->withTempFile('', function (string $output) use ($input): ?string {
                    // BINARY: senza, OpenSSL riscrive gli a capo e su Windows la lettura fallisce
                    $result = openssl_cms_verify($input, OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_BINARY, null, [], null, $output, null, null, OPENSSL_ENCODING_DER);

                    // Svuota la coda degli errori: resterebbero per il prossimo uso di OpenSSL
                    while (openssl_error_string() !== false);

                    $xml = $result === true ? (string) file_get_contents($output) : '';

                    return $xml === '' ? null : $xml;
                });
            });

            if ($extracted === null) {
                return null;
            }

            if ($this->looksLikeXml($extracted)) {
                return $extracted;
            }

            $content = $extracted;
        }

        return null;
    }

    /** @param  resource  $stream */
    private function readStream($stream, string $name): ?string
    {
        $content = '';

        try {
            if (++$this->files > $this->maxFiles) {
                throw new BillingException("Troppi file: se ne possono importare al massimo {$this->maxFiles} per volta.");
            }

            while (! feof($stream)) {
                $chunk = fread($stream, 65536);

                if ($chunk === false) {
                    $this->problem($name, 'File illeggibile.');

                    return null;
                }

                $content .= $chunk;
                $this->bytes += strlen($chunk);

                if ($this->bytes > $this->maxTotalBytes) {
                    throw new BillingException('I file estratti sono troppo grandi: dividi l\'importazione in più parti.');
                }

                if (strlen($content) > $this->maxFileBytes) {
                    $this->problem($name, 'File troppo grande.');

                    return null;
                }
            }
        } finally {
            fclose($stream);
        }

        return $content;
    }

    /**
     * @template T
     *
     * @param  callable(string): T  $callback
     * @return T
     */
    private function withTempFile(string $content, callable $callback): mixed
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'fattura');

        try {
            file_put_contents($path, $content);

            return $callback($path);
        } finally {
            @unlink($path);
        }
    }

    private function isZip(string $content): bool
    {
        return str_starts_with($content, "PK\x03\x04") || str_starts_with($content, "PK\x05\x06");
    }

    private function looksLikeXml(string $content): bool
    {
        $start = substr($content, 0, 200);

        // UTF-16: i caratteri hanno un byte nullo in mezzo
        return str_starts_with(ltrim(str_replace(["\xEF\xBB\xBF", "\xFF\xFE", "\xFE\xFF", "\0"], '', $start)), '<');
    }

    /** L'Agenzia affianca a ogni fattura un file di metadati, che non è una fattura */
    private function isMetadata(string $entry): bool
    {
        return (bool) preg_match('/(metadato|_MT_\d+)\.xml$/i', $entry) || str_contains($entry, '__MACOSX/');
    }

    private function problem(string $file, string $reason): void
    {
        $this->problems[] = ['file' => $file, 'reason' => $reason];
    }
}
