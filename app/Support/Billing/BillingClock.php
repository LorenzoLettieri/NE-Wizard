<?php

namespace App\Support\Billing;

use Carbon\CarbonImmutable;

/**
 * "Oggi" per la Fatturazione: la data italiana. L'applicazione lavora in UTC, quindi tra mezzanotte
 * e le due today() darebbe ancora il giorno prima.
 */
final class BillingClock
{
    public static function today(): CarbonImmutable
    {
        // Mezzanotte UTC come le date dei modelli, così i confronti sono tra giorni e non tra ore
        return CarbonImmutable::parse(CarbonImmutable::now('Europe/Rome')->toDateString());
    }

    /** Giorno scritto come Y-m-d, nella stessa forma di today() */
    public static function day(?string $date): ?CarbonImmutable
    {
        return $date === null ? null : CarbonImmutable::parse($date);
    }
}
