<?php

namespace Tests\Feature\Billing;

use App\Support\Authorization\PermissionCatalog as P;

class BillingPermissionsTest extends BillingTestCase
{
    private const ALL = [P::FATTURE_ACCESS, P::FATTURE_EDIT, P::FATTURE_IMPORT, P::FATTURE_DELETE, P::FATTURE_EXPORT];

    public function test_admin_has_every_billing_permission(): void
    {
        $admin = $this->admin();

        foreach (self::ALL as $permission) {
            $this->assertTrue($admin->can($permission), $permission);
        }
    }

    public function test_default_roles_do_not_receive_billing_permissions(): void
    {
        foreach (P::defaultRolePermissions() as $role => $permissions) {
            $this->assertSame([], array_values(array_intersect($permissions, self::ALL)), $role);
        }
    }

    public function test_import_implies_edit_and_access(): void
    {
        $this->assertEqualsCanonicalizing(
            [P::FATTURE_ACCESS, P::FATTURE_EDIT, P::FATTURE_IMPORT],
            P::withImplied([P::FATTURE_IMPORT]),
        );
    }

    public function test_user_helpers_also_require_access(): void
    {
        $this->assertFalse($this->userWith(P::FATTURE_EDIT)->canEditInvoices());
        $this->assertFalse($this->userWith(P::FATTURE_ACCESS, P::FATTURE_IMPORT)->canImportInvoices());
        $this->assertTrue($this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT, P::FATTURE_IMPORT)->canImportInvoices());
    }
}
