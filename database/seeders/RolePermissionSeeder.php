<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Seeds the initial Spatie roles and permissions for the Document Converter app.
 *
 * Roles:  owner, user   (all on the "web" guard)
 *
 * This seeder is IDEMPOTENT and safe to run repeatedly:
 *   - Permissions/roles are created with findOrCreate (no duplicates).
 *   - Role permissions are applied with syncPermissions (converges to the
 *     desired set every run, never stacks duplicates).
 *   - The Spatie permission cache is reset before and after seeding.
 *
 * It does NOT create or modify any user account — owner creation is handled
 * in a later authentication step.
 */
class RolePermissionSeeder extends Seeder
{
    /**
     * The guard all roles and permissions are registered under.
     * Matches the application's default auth guard (config/auth.php).
     */
    private const GUARD = 'web';

    /**
     * Permissions granted to the owner role.
     *
     * @var list<string>
     */
    private const OWNER_PERMISSIONS = [
        'view-admin-dashboard',
        'manage-users',
        'view-system-statistics',
        'view-all-conversion-history',
    ];

    /**
     * Permissions granted to the user role.
     *
     * @var list<string>
     */
    private const USER_PERMISSIONS = [
        'view-user-dashboard',
        'manage-own-profile',
        'view-own-conversion-history',
        'use-document-tools',
    ];

    public function run(): void
    {
        // Ensure we are not reading a stale permission cache.
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Create every permission on the web guard (idempotent).
        $allPermissions = array_merge(self::OWNER_PERMISSIONS, self::USER_PERMISSIONS);

        DB::transaction(function () use ($allPermissions) {
            foreach ($allPermissions as $permissionName) {
                Permission::findOrCreate($permissionName, self::GUARD);
            }

            // Create roles (idempotent) and converge their permission sets.
            $owner = Role::findOrCreate('owner', self::GUARD);
            $user  = Role::findOrCreate('user', self::GUARD);

            // syncPermissions replaces the role's permissions with exactly this
            // set, so repeated runs never create duplicate assignments.
            $owner->syncPermissions(self::OWNER_PERMISSIONS);
            $user->syncPermissions(self::USER_PERMISSIONS);
        });

        // Reset the cache again so the new state is visible immediately.
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
