<?php

/**
 * Tests de non-régression issus de l'audit de sécurité pré-déploiement (déc. 2026).
 * Chaque bloc correspond à un constat SEC-xxx du rapport d'audit.
 * Ils échouaient avant correction et doivent rester verts.
 */

use App\Models\Bom;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Production;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ai\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach (['admin', 'employee', 'viewer', 'comptable'] as $role) {
        Role::findOrCreate($role, 'sanctum');
    }
});

/** Espace sans limite d'utilisateurs, pour isoler le contrôle d'accès de la limite du pack. */
function secTenant(): Tenant
{
    $tenant = prodTenant();
    $tenant->update(['plan' => 'entreprise']);
    return $tenant->fresh();
}

function secMember(Tenant $tenant, string $role = 'employee', ?array $perms = null): User
{
    $user = User::factory()->create([
        'tenant_id'          => $tenant->id,
        'email_verified_at'  => now(),
        'module_permissions' => $perms ?? User::defaultEmployeePermissions(),
    ]);
    Role::findOrCreate($role, 'sanctum');
    $user->assignRole($role);
    return $user;
}

function secCustomer(Tenant $tenant, array $attrs = []): Customer
{
    return Customer::create(array_merge([
        'tenant_id' => $tenant->id,
        'name'      => 'Client secret',
        'phone'     => '770000000',
        'email'     => 'client@victime.sn',
    ], $attrs));
}

// ── SEC-001 : escalade de privilèges dans l'équipe ──────────────────────────
describe('SEC-001 — gestion d\'équipe réservée aux admins', function () {
    it('interdit à un employé d\'inviter un administrateur', function () {
        $tenant   = secTenant();
        prodOwner($tenant);
        $employee = secMember($tenant, 'employee');

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/v1/team/invite', [
                'name' => 'Complice', 'email' => 'complice@example.com', 'role' => 'admin',
            ])->assertForbidden();

        expect(User::where('email', 'complice@example.com')->exists())->toBeFalse();
    });

    it('interdit à un lecteur de changer le rôle d\'un membre', function () {
        $tenant  = secTenant();
        $owner   = prodOwner($tenant);
        $viewer  = secMember($tenant, 'viewer', []);
        $other   = secMember($tenant, 'employee');

        $this->actingAs($viewer, 'sanctum')
            ->patchJson("/api/v1/team/members/{$other->id}/role", ['role' => 'admin'])
            ->assertForbidden();
        $this->actingAs($viewer, 'sanctum')
            ->patchJson("/api/v1/team/members/{$owner->id}/role", ['role' => 'viewer'])
            ->assertForbidden();

        expect($other->fresh()->hasRole('admin'))->toBeFalse();
        expect($owner->fresh()->hasRole('admin'))->toBeTrue();
    });

    it('interdit à un employé de retirer l\'administrateur de l\'espace', function () {
        $tenant   = secTenant();
        $owner    = prodOwner($tenant);
        $employee = secMember($tenant, 'employee');

        $this->actingAs($employee, 'sanctum')
            ->deleteJson("/api/v1/team/members/{$owner->id}")
            ->assertForbidden();

        expect($owner->fresh()->tenant_id)->toBe($tenant->id);
    });

    it('interdit de rétrograder le propriétaire de l\'espace', function () {
        $tenant = secTenant();
        $owner  = prodOwner($tenant);
        $admin2 = secMember($tenant, 'admin');

        $this->actingAs($admin2, 'sanctum')
            ->patchJson("/api/v1/team/members/{$owner->id}/role", ['role' => 'viewer'])
            ->assertStatus(422);

        expect($owner->fresh()->hasRole('admin'))->toBeTrue();
    });

    it('laisse un admin inviter un employé', function () {
        $tenant = secTenant();
        $owner  = prodOwner($tenant);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/team/invite', [
                'name' => 'Vendeur', 'email' => 'vendeur@example.com', 'role' => 'employee',
            ])->assertCreated();
    });
});

// ── SEC-002 : rattachement d'un compte plateforme à un espace ───────────────
describe('SEC-002 — un compte plateforme ne peut pas être invité dans un espace', function () {
    it('refuse d\'inviter le super admin et lui laisse son rôle', function () {
        Role::findOrCreate('super_admin', 'sanctum');
        $super = User::factory()->create(['email' => 'boss@qiwam.test', 'tenant_id' => null]);
        $super->assignRole('super_admin');

        $tenant = secTenant();
        $owner  = prodOwner($tenant);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/team/invite', [
                'name' => 'X', 'email' => 'boss@qiwam.test', 'role' => 'employee',
            ])->assertStatus(422);

        $super->refresh();
        expect($super->hasRole('super_admin'))->toBeTrue();
        expect($super->tenant_id)->toBeNull();
    });
});

// ── SEC-003 : production inter-espaces (stock d'un autre client) ────────────
describe('SEC-003 — recettes et fabrications limitées aux produits de l\'espace', function () {
    it('refuse une recette utilisant les produits d\'un autre espace', function () {
        $victim  = prodTenant();
        $vProd   = prodProduct($victim, ['name' => 'Farine victime', 'type' => 'material', 'stock_quantity' => 500]);

        $tenant  = prodTenant();
        $owner   = prodOwner($tenant);
        $mine    = prodProduct($tenant, ['name' => 'Pain']);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/production/boms', [
                'product_id' => $mine->id,
                'quantity'   => 1,
                'items'      => [['ingredient_id' => $vProd->id, 'quantity' => 100]],
            ])->assertStatus(422);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/production/boms', [
                'product_id' => $vProd->id,
                'quantity'   => 1,
                'items'      => [['ingredient_id' => $mine->id, 'quantity' => 1]],
            ])->assertStatus(422);
    });

    it('refuse un ordre de fabrication sur la recette ou le produit d\'un autre espace', function () {
        $victim = prodTenant();
        $vPain  = prodProduct($victim, ['name' => 'Pain victime']);
        $vBom   = Bom::create(['tenant_id' => $victim->id, 'product_id' => $vPain->id, 'quantity' => 1]);

        $tenant = prodTenant();
        $owner  = prodOwner($tenant);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/production', [
                'product_id' => $vPain->id, 'bom_id' => $vBom->id, 'planned_quantity' => 10,
            ])->assertStatus(422);

        expect(Production::count())->toBe(0);
    });

    it('ne touche jamais au stock d\'un autre espace à la clôture (défense en profondeur)', function () {
        $victim = prodTenant();
        $vFarine = prodProduct($victim, ['name' => 'Farine victime', 'type' => 'material', 'stock_quantity' => 500]);

        $tenant = prodTenant();
        $owner  = prodOwner($tenant);
        $pain   = prodProduct($tenant, ['name' => 'Pain']);
        // Données déjà corrompues en base (créées avant le correctif)
        $bom = Bom::create(['tenant_id' => $tenant->id, 'product_id' => $pain->id, 'quantity' => 1]);
        $bom->items()->create(['ingredient_id' => $vFarine->id, 'quantity' => 10]);
        $production = Production::create([
            'tenant_id' => $tenant->id, 'product_id' => $pain->id, 'bom_id' => $bom->id,
            'user_id' => $owner->id, 'reference' => 'OF-TEST', 'planned_quantity' => 1,
            'status' => 'in_progress', 'started_at' => now(),
        ]);

        $this->actingAs($owner, 'sanctum')
            ->postJson("/api/v1/production/{$production->id}/complete", ['actual_quantity' => 1]);

        expect((float) $vFarine->fresh()->stock_quantity)->toBe(500.0);
    });
});

// ── SEC-004 : rattachement d'un client d'un autre espace (fuite de données) ──
describe('SEC-004 — documents limités aux clients de l\'espace', function () {
    it('refuse un devis, un rendez-vous ou une vente pour le client d\'un autre espace', function () {
        $victim  = prodTenant();
        $vClient = secCustomer($victim);

        $tenant  = prodTenant();
        $owner   = prodOwner($tenant);
        $product = prodProduct($tenant, ['name' => 'Article', 'stock_quantity' => 10, 'selling_price' => 1000]);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/prestateur/quotes', [
                'title' => 'Devis', 'customer_id' => $vClient->id, 'issued_at' => now()->toDateString(),
            ])->assertStatus(422);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/prestateur/appointments', [
                'title' => 'RDV', 'customer_id' => $vClient->id,
                'start_at' => now()->addDay()->toDateTimeString(),
                'end_at'   => now()->addDay()->addHour()->toDateTimeString(),
            ])->assertStatus(422);

        $this->actingAs($owner, 'sanctum')
            ->postJson('/api/v1/orders', [
                'customer_id' => $vClient->id,
                'items'       => [['product_id' => $product->id, 'quantity' => 1]],
                'payments'    => [['method' => 'cash', 'amount' => 1000]],
            ])->assertStatus(422);

        $this->actingAs($owner, 'sanctum')->getJson('/api/v1/prestateur/quotes')
            ->assertDontSee('client@victime.sn');
    });
});

// ── SEC-005 : l'assistant IA respecte les permissions du membre ────────────
describe('SEC-005 — outils IA soumis aux permissions', function () {
    it('empêche un lecteur de créer un produit ou une dépense via l\'IA', function () {
        $tenant = prodTenant();
        prodOwner($tenant);
        $viewer = secMember($tenant, 'viewer', []);
        $this->actingAs($viewer, 'sanctum');

        $registry = app(ToolRegistry::class);
        $res = $registry->get('create_product')->execute(['name' => 'Produit pirate', 'selling_price' => 10]);
        expect($res['ok'] ?? $res['success'] ?? null)->toBeFalse();
        expect(Product::where('name', 'Produit pirate')->exists())->toBeFalse();

        $res = $registry->get('create_expense')->execute(['amount' => 50000, 'description' => 'Fausse dépense']);
        expect($res['ok'] ?? $res['success'] ?? null)->toBeFalse();
    });

    it('empêche un lecteur d\'importer un fichier produits', function () {
        $tenant = prodTenant();
        prodOwner($tenant);
        $viewer = secMember($tenant, 'viewer', []);

        $csv = \Illuminate\Http\UploadedFile::fake()->createWithContent('p.csv', "nom,prix\nProduit pirate,100\n");
        $this->actingAs($viewer, 'sanctum')
            ->post('/api/v1/ai/import-csv', ['file' => $csv, 'default_type' => 'product'], ['Accept' => 'application/json'])
            ->assertForbidden();
    });
});

// ── SEC-006 : remise supérieure au montant de la vente ──────────────────────
describe('SEC-006 — intégrité des montants de vente', function () {
    it('refuse une remise supérieure au sous-total', function () {
        $tenant   = prodTenant();
        prodOwner($tenant);
        $employee = secMember($tenant, 'employee');
        $product  = prodProduct($tenant, ['name' => 'Article', 'stock_quantity' => 10, 'selling_price' => 1000]);

        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/v1/orders', [
                'items'           => [['product_id' => $product->id, 'quantity' => 1]],
                'payments'        => [['method' => 'cash', 'amount' => 0]],
                'discount_amount' => 50000,
            ])->assertStatus(422);
    });
});

// ── SEC-008 : énumération des comptes via « mot de passe oublié » ───────────
it('SEC-008 — ne révèle pas si un e-mail existe', function () {
    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'inconnu@example.com'])
        ->assertOk();
});

// ── SEC-010 : journal d'activité plateforme cloisonné par pays ──────────────
it('SEC-010 — un admin pays ne voit pas le journal des autres pays', function () {
    Role::findOrCreate('country_admin', 'sanctum');
    $admin = User::factory()->create(['tenant_id' => null, 'country_code' => 'SN']);
    $admin->assignRole('country_admin');

    $gn = prodTenant();
    $gn->update(['settings' => ['country' => 'GN']]);
    \App\Models\ActivityLog::record($gn->id, 'login', null, null, ['marker' => 'guinee-secret']);

    $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/activity-logs')
        ->assertOk()
        ->assertDontSee('guinee-secret');
});

// ── SEC-013 : permissions de module appliquées en lecture et en écriture ────
describe('SEC-013 — permissions de module', function () {
    it('empêche un employé de lire fournisseurs, bons de commande et dépenses', function () {
        $tenant   = prodTenant();
        prodOwner($tenant);
        $employee = secMember($tenant, 'employee');

        $this->actingAs($employee, 'sanctum')->getJson('/api/v1/suppliers')->assertForbidden();
        $this->actingAs($employee, 'sanctum')->getJson('/api/v1/purchase-orders')->assertForbidden();
        $this->actingAs($employee, 'sanctum')->getJson('/api/v1/expenses')->assertForbidden();
    });

    it('laisse un employé utiliser la caisse (produits, clients, vente)', function () {
        $tenant   = prodTenant();
        prodOwner($tenant);
        $employee = secMember($tenant, 'employee');
        $product  = prodProduct($tenant, ['name' => 'Article', 'stock_quantity' => 5, 'selling_price' => 1000]);

        $this->actingAs($employee, 'sanctum')->getJson('/api/v1/products')->assertOk();
        $this->actingAs($employee, 'sanctum')->getJson('/api/v1/customers')->assertOk();
        $this->actingAs($employee, 'sanctum')->postJson('/api/v1/orders', [
            'items'    => [['product_id' => $product->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 1000]],
        ])->assertCreated();
    });

    it('donne au lecteur la consultation sans modification', function () {
        $tenant = prodTenant();
        prodOwner($tenant);
        $viewer = secMember($tenant, 'viewer', []);

        $this->actingAs($viewer, 'sanctum')->getJson('/api/v1/suppliers')->assertOk();
        $this->actingAs($viewer, 'sanctum')->postJson('/api/v1/categories', ['name' => 'Pirate'])->assertForbidden();
        $this->actingAs($viewer, 'sanctum')->postJson('/api/v1/prestateur/quotes', [
            'title' => 'Devis', 'issued_at' => now()->toDateString(),
        ])->assertForbidden();
    });

    it('applique les permissions par défaut du rôle quand aucune n\'est enregistrée', function () {
        $tenant   = prodTenant();
        $employee = secMember($tenant, 'employee', []);

        expect($employee->canDo('orders', 'create'))->toBeTrue();
        expect($employee->canDo('expenses', 'view'))->toBeFalse();
    });
});

// ── SEC-014 : expiration des jetons ─────────────────────────────────────────
it('SEC-014 — les jetons de connexion expirent', function () {
    expect(config('sanctum.expiration'))->not->toBeNull()->toBeGreaterThan(0);
});

// ── SEC-015 : changement d'e-mail ───────────────────────────────────────────
it('SEC-015 — changer d\'e-mail exige le mot de passe actuel', function () {
    $tenant = prodTenant();
    $owner  = prodOwner($tenant);
    $owner->update(['password' => 'MotDePasse123', 'email_verified_at' => now()]);

    $this->actingAs($owner, 'sanctum')->putJson('/api/v1/settings/profile', [
        'name' => $owner->name, 'email' => 'pirate@example.com',
    ])->assertStatus(422);
    expect($owner->fresh()->email)->not->toBe('pirate@example.com');

    $this->actingAs($owner, 'sanctum')->putJson('/api/v1/settings/profile', [
        'name' => $owner->name, 'email' => 'nouveau@example.com', 'current_password' => 'MotDePasse123',
    ])->assertOk();
    expect($owner->fresh()->email)->toBe('nouveau@example.com');
});

// ── SEC-016 : pays verrouillé ───────────────────────────────────────────────
it('SEC-016 — le pays d\'un espace ne peut plus être changé par le client', function () {
    $tenant = prodTenant();
    $tenant->update(['settings' => ['country' => 'SN']]);
    $owner  = prodOwner($tenant);
    $owner->update(['email_verified_at' => now()]);

    $this->actingAs($owner, 'sanctum')->post('/api/v1/settings/tenant', [
        'name' => 'Boutique', 'industry' => 'commerce', 'country' => 'GN',
    ], ['Accept' => 'application/json'])->assertOk();

    expect($tenant->fresh()->settings['country'])->toBe('SN');
});

// ── SEC-019 : HTML nettoyé ──────────────────────────────────────────────────
it('SEC-019 — le contenu des devis est nettoyé (scripts, liens javascript)', function () {
    $tenant = prodTenant();
    $owner  = prodOwner($tenant);

    $id = $this->actingAs($owner, 'sanctum')->postJson('/api/v1/prestateur/quotes', [
        'title'     => 'Devis',
        'issued_at' => now()->toDateString(),
        'content'   => '<p onclick="x()">Bonjour</p><script>alert(1)</script><a href="javascript:alert(1)">lien</a>',
    ])->assertCreated()->json('id');

    $content = \App\Models\Quote::withoutGlobalScopes()->find($id)->content;
    expect($content)->toContain('Bonjour')
        ->not->toContain('<script')
        ->not->toContain('onclick')
        ->not->toContain('javascript:');
});

// ── SEC-020 : abonnement push ───────────────────────────────────────────────
it('SEC-020 — refuse un abonnement push vers une adresse arbitraire', function () {
    $tenant = prodTenant();
    $owner  = prodOwner($tenant);
    $keys   = ['p256dh' => 'k', 'auth' => 'a'];

    $this->actingAs($owner, 'sanctum')->postJson('/api/v1/push/subscribe', [
        'endpoint' => 'http://169.254.169.254/latest/meta-data', 'keys' => $keys,
    ])->assertStatus(422);

    $this->actingAs($owner, 'sanctum')->postJson('/api/v1/push/subscribe', [
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc123', 'keys' => $keys,
    ])->assertOk();
});

// ── SEC-022 : isolation automatique par espace ──────────────────────────────
it('SEC-022 — un membre ne peut charger aucun enregistrement d\'un autre espace', function () {
    $victim  = prodTenant();
    $vProd   = prodProduct($victim, ['name' => 'Secret']);
    $vClient = secCustomer($victim);

    $tenant = prodTenant();
    $owner  = prodOwner($tenant);
    $this->actingAs($owner, 'sanctum');

    expect(Product::find($vProd->id))->toBeNull();
    expect(Customer::find($vClient->id))->toBeNull();
    $this->getJson("/api/v1/products/{$vProd->id}")->assertNotFound();
});
