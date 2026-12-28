<?php

namespace App\Services\Billing\Prototype;

use App\Services\Billing\BillingException;
use Carbon\CarbonImmutable;
use JsonException;

/**
 * Copia dei dati scaricata dal prototipo. Il file è scritto da un browser: ogni valore si controlla prima di usarlo.
 */
final class PrototypeBackup
{
    public const FORMAT = 'newizard-fatturazione-1';

    /** @param  array<string, mixed>  $data */
    private function __construct(private readonly array $data, private readonly array $pdfs, public readonly CarbonImmutable $savedOn) {}

    public static function read(string $path): self
    {
        $content = is_file($path) ? file_get_contents($path) : false;

        if ($content === false) {
            throw new BillingException('File non trovato o non leggibile.');
        }

        try {
            $json = json_decode($content, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BillingException('Il file non è un JSON valido.');
        }

        $savedOn = self::date(substr(self::text($json['del'] ?? null), 0, 10));

        if (! is_array($json) || ($json['formato'] ?? null) !== self::FORMAT || ! is_array($json['dati'] ?? null) || $savedOn === null) {
            throw new BillingException('Questo file non è una copia dei dati del prototipo.');
        }

        return new self($json['dati'], is_array($json['pdf'] ?? null) ? $json['pdf'] : [], $savedOn);
    }

    /** @return list<array<string, mixed>>  righe di un elenco, per esempio "em" o "bk.mv" */
    public function rows(string $key): array
    {
        return array_values(array_filter($this->map($key), 'is_array'));
    }

    /** @return array<array-key, mixed> */
    public function map(string $key): array
    {
        $value = data_get($this->data, $key);

        return is_array($value) ? $value : [];
    }

    public function value(string $key): string
    {
        return self::text(data_get($this->data, $key));
    }

    /** Contenuto di un PDF, o null se manca o non è un PDF */
    public function pdf(mixed $id): ?string
    {
        $content = base64_decode(self::text($this->pdfs[self::text($id)] ?? null), true);

        return is_string($content) && str_starts_with($content, '%PDF') ? $content : null;
    }

    public function pdfCount(): int
    {
        return count($this->pdfs);
    }

    public static function text(mixed $value, int $max = 65000): string
    {
        return is_scalar($value) && ! is_bool($value) ? mb_substr(trim((string) $value), 0, $max) : '';
    }

    public static function date(mixed $value): ?CarbonImmutable
    {
        return preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/', self::text($value), $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            ? CarbonImmutable::parse($parts[0])
            : null;
    }

    /** Il prototipo tiene quasi tutti gli importi già in centesimi */
    public static function cents(mixed $value): ?int
    {
        return is_int($value) || is_float($value) ? (int) round($value) : null;
    }

    /** Importi scritti a mano dall'utente: "1.200,50", "900" o "900.5" */
    public static function typedCents(mixed $value): ?int
    {
        $text = (string) preg_replace('/\s|€/u', '', self::text($value));

        if (str_contains($text, ',') || preg_match('/^-?[1-9]\d{0,2}(\.\d{3})+$/', $text) === 1) {
            $text = str_replace(['.', ','], ['', '.'], $text);
        }

        return preg_match('/^-?\d{1,10}(\.\d+)?$/', $text) === 1 ? (int) round((float) $text * 100) : null;
    }
}
