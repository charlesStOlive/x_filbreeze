<?php

use CharlesStOlive\FilamentPermissionManager\Support\IsolatedPanels;
use CharlesStOlive\FilamentPermissionManager\Support\SuperAdmin;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Le rôle des clients de l'espace EXT (docs/ESPACE-EXT.md de filament-tma) : tout ce que ce panel permet, et rien
 * d'autre. Le Super Admin y entre aussi, pour regarder.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permissions = collect(IsolatedPanels::permissions('ext'))
            ->map(fn (string $name): Permission => Permission::findOrCreate($name, 'web'));

        $role = Role::findOrCreate((string) config('filament-tma.hosted.role'), 'web');
        // `Role::create()` ignorerait en silence une colonne ajoutée par une migration du même lancement.
        $role->forceFill(['panel' => 'ext'])->save();
        $role->syncPermissions($permissions);

        Role::query()->where('name', SuperAdmin::role())->where('guard_name', 'web')->first()?->givePermissionTo('panels.ext.access');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Le rôle reste s'il est donné à quelqu'un. */
    public function down(): void
    {
        $role = Role::query()->where('name', (string) config('filament-tma.hosted.role'))->where('panel', 'ext')->first();

        if ($role !== null && $role->users()->doesntExist()) {
            $role->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
