<?php

namespace Tests\Feature\Billing;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Base dei test della Fatturazione: ruoli pronti, data fissa e utenti con permessi precisi.
 */
abstract class BillingTestCase extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        // Mezzogiorno a Roma: le scadenze non dipendono dal giorno in cui girano i test
        Carbon::setTestNow(Carbon::parse('2026-12-28 12:00', 'Europe/Rome'));
    }

    protected function userWith(string ...$permissions): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        return $user;
    }

    protected function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        return $user;
    }
}
