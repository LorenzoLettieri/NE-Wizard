<?php

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Crea i permessi della Fatturazione e li dà al super admin.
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
            PermissionCatalog::FATTURE_ACCESS,
            PermissionCatalog::FATTURE_EDIT,
            PermissionCatalog::FATTURE_IMPORT,
            PermissionCatalog::FATTURE_DELETE,
            PermissionCatalog::FATTURE_EXPORT,
        ])->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
