<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * [Ticket 301] Permesso di Shield della pagina 'Organizza menù' (HasPageShield su App\Filament\Pages\OrganizeMenu),
 * assegnato al ruolo super_admin: in questa app il Gate guarda solo i permessi dei ruoli (AuthServiceProvider),
 * quindi anche super_admin deve averlo. Agli altri ruoli si assegna dalla pagina Ruoli.
 */
return new class extends Migration
{
    private const PERMISSION = 'page_OrganizeMenu';

    public function up(): void
    {
        $permission = Permission::findOrCreate(self::PERMISSION, 'web');

        Role::query()
            ->where('name', 'super_admin')
            ->where('guard_name', 'web')
            ->first()
            ?->givePermissionTo($permission);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()
            ->where('name', self::PERMISSION)
            ->where('guard_name', 'web')
            ->delete();                                                                                     // role_has_permissions segue in cascata

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
