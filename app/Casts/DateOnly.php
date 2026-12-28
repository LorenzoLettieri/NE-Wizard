<?php

namespace App\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Data senza ora, salvata sempre come Y-m-d.
 *
 * Il cast "date" di Laravel su SQLite salva anche l'ora: i confronti sull'ultimo giorno di un periodo
 * darebbero risultati diversi nei test (SQLite) e in produzione (MySQL).
 *
 * @implements CastsAttributes<CarbonImmutable|null, mixed>
 */
final class DateOnly implements CastsAttributes, SerializesCastableAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return $value === null || $value === '' ? null : CarbonImmutable::parse(substr((string) $value, 0, 10));
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return match (true) {
            $value === null, $value === '' => null,
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            default => CarbonImmutable::parse((string) $value)->format('Y-m-d'),
        };
    }

    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value?->format('Y-m-d');
    }
}
