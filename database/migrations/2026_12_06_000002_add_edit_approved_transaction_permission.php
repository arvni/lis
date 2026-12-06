<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Editing an approved inventory transaction rewrites stock that has already
 * been booked, so it is a separate, higher permission than approving. The
 * seeder lists it too, but the seeder doesn't run on deploy. Admin and Store
 * Manager get it; anyone else is granted it by hand.
 */
return new class extends Migration
{
    private const PERMISSION = 'Inventory.Transactions.Edit Approved Transaction';

    public function up(): void
    {
        $permission = Permission::findOrCreate(self::PERMISSION, 'web');

        Role::query()
            ->whereIn('name', ['Admin', 'Store Manager'])
            ->where('guard_name', 'web')
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('name', self::PERMISSION)->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
