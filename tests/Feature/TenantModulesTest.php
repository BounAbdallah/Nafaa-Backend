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
        $tenant->update(['pack_id' => $pack->id, 'settings' => ['enabled_modules' => ['dashboard', 'production']]]);

        expect($tenant->fresh()->effectiveModules())->toBe(['dashboard', 'production']);
    });

    it('ne restreint rien sans pack ni réglage', function () {
        expect(prodTenant()->effectiveModules())->toBeNull();
    });
});
