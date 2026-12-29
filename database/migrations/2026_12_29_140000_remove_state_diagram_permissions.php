<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/** Les schémas d'états des factures et des devis n'existent plus : leur droit « Outils de mise au point » non plus. */
return new class extends Migration
{
    public function up(): void
    {
        Permission::query()->whereIn('name', ['crm.invoice.debug', 'crm.quote.debug'])->get()->each->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Rien à rétablir : aucun écran n'utilise plus ces droits.
    }
};
