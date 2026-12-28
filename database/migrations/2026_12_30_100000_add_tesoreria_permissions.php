<?php

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Crea i permessi della Tesoreria e li dà al super admin.
 * Gli altri ruoli li ricevono dalla gestione ruoli.
 */
return new class extends Migration
{
    public function up(): void
    {
        PermissionCatalog::sync();
    }

    public function down(): void
    {
        Permission::whereIn('name', [
            PermissionCatalog::TESORERIA_ACCESS,
            PermissionCatalog::TESORERIA_EDIT,
            PermissionCatalog::TESORERIA_SOCI,
        ])->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
