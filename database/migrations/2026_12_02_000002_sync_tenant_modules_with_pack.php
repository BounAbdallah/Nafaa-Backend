<?php

use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;

/**
 * Aligne la copie des modules enregistrée dans chaque espace sur son pack.
 * Les anciennes copies (toutes les fonctionnalités) étaient encore lues par
 * les interfaces restées en cache chez les commerçants.
 * Les espaces sans pack ou avec un réglage manuel du Super Admin ne changent pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Tenant::with('pack')->whereNotNull('pack_id')->chunkById(100, function ($tenants) {
            foreach ($tenants as $tenant) {
                $settings = $tenant->settings ?? [];
                if (! empty($settings['modules_override']) || ! $tenant->pack) {
                    continue;
                }

                $settings['enabled_modules'] = $tenant->effectiveModules();
                if (empty($settings['features_override'])) {
                    $settings['features'] = $tenant->effectiveFeatures();
                }

                $tenant->settings = $settings;
                $tenant->saveQuietly();
            }
        });
    }

    public function down(): void
    {
        // Données : pas de retour arrière (les anciennes copies étaient erronées)
    }
};
