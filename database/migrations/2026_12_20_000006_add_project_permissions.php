<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permissions for projects. RoleAndPermissionSeeder lists them too, but the seeder doesn't run on
 * deploy, so they are created here. Admin holds every permission; other roles are granted by hand.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'Billing.Projects.List Projects',
        'Billing.Projects.View Project',
        'Billing.Projects.Create Project',
        'Billing.Projects.Edit Project',
        'Billing.Projects.Delete Project',
    ];

    public function up(): void
    {
        $admin = Role::query()->where('name', 'Admin')->where('guard_name', 'web')->first();
        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::findOrCreate($name, 'web');
            $admin?->givePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
