<?php

use App\Models\Pack;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('Modules de l\'abonnement', function () {
    it('renvoie les modules du pack quand aucun réglage n\'existe', function () {
        $pack = Pack::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 5000, 'period' => 'monthly', 'features' => ['dashboard', 'pos', 'orders']]);
        $tenant = prodTenant();
        $tenant->update(['pack_id' => $pack->id]);
        $user = prodOwner($tenant);

        $r = $this->actingAs($user, 'sanctum')->getJson('/api/v1/auth/me');
        $r->assertOk()->assertJsonPath('data.user.tenant.enabled_modules', ['dashboard', 'pos', 'orders']);
    });

    it('donne la priorité aux modules activés par le Super Admin', function () {
        $pack = Pack::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 5000, 'period' => 'monthly', 'features' => ['dashboard', 'pos']]);
        $tenant = prodTenant();
        $tenant->update(['pack_id' => $pack->id, 'settings' => ['enabled_modules' => ['dashboard', 'production'], 'modules_override' => true]]);

        expect($tenant->fresh()->effectiveModules())->toBe(['dashboard', 'production']);
    });

    it('ignore une ancienne copie des modules et suit le pack en direct', function () {
        $pack = Pack::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 5000, 'period' => 'monthly', 'features' => ['dashboard', 'pos', 'production'], 'addons' => ['credit']]);
        $tenant = prodTenant();
        $tenant->update(['pack_id' => $pack->id, 'settings' => ['enabled_modules' => ['dashboard', 'pos', 'production'], 'features' => ['credit', 'accounting']]]);

        // L'admin retire la production et le crédit du pack
        $pack->update(['features' => ['dashboard', 'pos'], 'addons' => []]);

        $fresh = $tenant->fresh();
        expect($fresh->effectiveModules())->toBe(['dashboard', 'pos'])
            ->and($fresh->effectiveFeatures())->toBe([])
            ->and($fresh->hasFeature('accounting'))->toBeFalse();
    });

    it('expose les fonctionnalités effectives dans /auth/me', function () {
        $pack = Pack::create(['name' => 'Pro', 'slug' => 'pro', 'price' => 5000, 'period' => 'monthly', 'features' => ['dashboard'], 'addons' => ['credit']]);
        $tenant = prodTenant();
        $tenant->update(['pack_id' => $pack->id]);

        $this->actingAs(prodOwner($tenant), 'sanctum')->getJson('/api/v1/auth/me')
            ->assertOk()->assertJsonPath('data.user.tenant.features', ['credit']);
    });

    it('ne restreint rien sans pack ni réglage', function () {
        expect(prodTenant()->effectiveModules())->toBeNull();
    });

    it('reconnaît le crédit et la comptabilité cochés parmi les modules du pack', function () {
        $pack = Pack::create(['name' => 'Ent', 'slug' => 'ent', 'price' => 5000, 'period' => 'monthly', 'features' => ['dashboard', 'accounting', 'credit']]);
        $tenant = prodTenant();
        $tenant->update(['pack_id' => $pack->id]);

        expect($tenant->fresh()->effectiveFeatures())->toEqualCanonicalizing(['accounting', 'credit']);
    });
});
