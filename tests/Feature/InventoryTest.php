<?php

use App\Models\Category;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// prodTenant / prodOwner / prodProduct : tests/Helpers.php

function invSetup(): array
{
    $tenant = prodTenant();
    $owner  = prodOwner($tenant);
    $cat    = Category::create(['tenant_id' => $tenant->id, 'name' => 'Boissons', 'slug' => 'boissons-' . uniqid()]);

    $coca    = prodProduct($tenant, ['name' => 'Coca', 'stock_quantity' => 20, 'cost_price' => 300, 'category_id' => $cat->id]);
    $fanta   = prodProduct($tenant, ['name' => 'Fanta', 'stock_quantity' => 10, 'cost_price' => 250, 'category_id' => $cat->id]);
    $riz     = prodProduct($tenant, ['name' => 'Riz', 'type' => 'material', 'stock_quantity' => 50, 'cost_price' => 400]);
    $service = prodProduct($tenant, ['name' => 'Livraison', 'type' => 'service', 'stock_quantity' => 0]);

    return compact('tenant', 'owner', 'cat', 'coca', 'fanta', 'riz', 'service');
}

function invItem(array $inv, $product): ?array
{
    return collect($inv['items'])->firstWhere('product_id', $product->id);
}

describe('Inventaire', function () {
    it('lance un inventaire complet sans les services, avec le stock attendu figé', function () {
        $s = invSetup();
        $resp = $this->actingAs($s['owner'], 'sanctum')->postJson('/api/v1/inventories', ['scope' => 'all'])->assertStatus(201);

        expect($resp->json('data.summary.items_count'))->toBe(3);
        expect($resp->json('data.reference'))->toStartWith('INV-');
        expect((float) invItem($resp->json('data'), $s['coca'])['expected_quantity'])->toBe(20.0);
        expect(invItem($resp->json('data'), $s['service']))->toBeNull();
    });

    it('limite l\'inventaire à une catégorie', function () {
        $s = invSetup();
        $resp = $this->actingAs($s['owner'], 'sanctum')
            ->postJson('/api/v1/inventories', ['scope' => 'category', 'category_id' => $s['cat']->id])
            ->assertStatus(201);

        expect($resp->json('data.summary.items_count'))->toBe(2);
    });

    it('refuse un deuxième inventaire tant qu\'un autre est en cours', function () {
        $s = invSetup();
        $this->actingAs($s['owner'], 'sanctum');
        $this->postJson('/api/v1/inventories', ['scope' => 'all'])->assertStatus(201);
        $this->postJson('/api/v1/inventories', ['scope' => 'all'])->assertStatus(422);
    });

    it('valide : le stock devient la quantité comptée, les non-comptés ne bougent pas, les écarts sont journalisés', function () {
        $s = invSetup();
        $this->actingAs($s['owner'], 'sanctum');
        $inv = $this->postJson('/api/v1/inventories', ['scope' => 'all'])->json('data');

        $this->patchJson("/api/v1/inventories/{$inv['id']}/items", ['items' => [
            ['id' => invItem($inv, $s['coca'])['id'],  'counted_quantity' => 17, 'note' => 'casse'],
            ['id' => invItem($inv, $s['fanta'])['id'], 'counted_quantity' => 10],
        ]])->assertOk();

        $show = $this->getJson("/api/v1/inventories/{$inv['id']}")->json('data');
        expect($show['summary']['counted_count'])->toBe(2);
        expect($show['summary']['discrepancies_count'])->toBe(1);
        expect((float) $show['summary']['value_gap'])->toBe(-900.0);

        $this->postJson("/api/v1/inventories/{$inv['id']}/validate")->assertOk();

        expect($s['coca']->fresh()->stock_quantity)->toBe(17);
        expect($s['fanta']->fresh()->stock_quantity)->toBe(10);
        expect($s['riz']->fresh()->stock_quantity)->toBe(50); // non compté

        $movement = StockMovement::where('type', StockMovement::TYPE_INVENTORY)->sole();
        expect($movement->product_id)->toBe($s['coca']->id);
        expect($movement->quantity)->toBe(-3.0);
        expect($movement->reference)->toBe($inv['reference']);
        expect($movement->note)->toBe('casse');

        expect(Inventory::find($inv['id'])->status)->toBe('validated');
        $this->patchJson("/api/v1/inventories/{$inv['id']}/items", ['items' => [
            ['id' => invItem($inv, $s['riz'])['id'], 'counted_quantity' => 1],
        ]])->assertStatus(422);
    });

    it('ajuste par rapport au stock du moment de la validation (vente pendant le comptage)', function () {
        $s = invSetup();
        $this->actingAs($s['owner'], 'sanctum');
        $inv = $this->postJson('/api/v1/inventories', ['scope' => 'all'])->json('data');

        // Une vente de 2 Coca pendant le comptage : stock 20 → 18
        $this->postJson('/api/v1/orders', [
            'items' => [['product_id' => $s['coca']->id, 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'amount' => 2000]],
        ])->assertStatus(201);

        $this->patchJson("/api/v1/inventories/{$inv['id']}/items", ['items' => [
            ['id' => invItem($inv, $s['coca'])['id'], 'counted_quantity' => 18],
        ]])->assertOk();
        $this->postJson("/api/v1/inventories/{$inv['id']}/validate")->assertOk();

        expect($s['coca']->fresh()->stock_quantity)->toBe(18);
        expect(StockMovement::where('type', StockMovement::TYPE_INVENTORY)->count())->toBe(0);
    });

    it('refuse la validation sans aucun comptage, puis permet l\'annulation sans toucher au stock', function () {
        $s = invSetup();
        $this->actingAs($s['owner'], 'sanctum');
        $inv = $this->postJson('/api/v1/inventories', ['scope' => 'all'])->json('data');

        $this->postJson("/api/v1/inventories/{$inv['id']}/validate")->assertStatus(422);
        $this->postJson("/api/v1/inventories/{$inv['id']}/cancel")->assertOk();

        expect(Inventory::find($inv['id'])->status)->toBe('cancelled');
        expect($s['coca']->fresh()->stock_quantity)->toBe(20);
        $this->postJson('/api/v1/inventories', ['scope' => 'all'])->assertStatus(201);
    });

    it('interdit l\'accès à l\'inventaire d\'un autre espace', function () {
        $s = invSetup();
        $inv = $this->actingAs($s['owner'], 'sanctum')->postJson('/api/v1/inventories', ['scope' => 'all'])->json('data');

        $other = prodOwner(prodTenant());
        $this->actingAs($other, 'sanctum')->getJson("/api/v1/inventories/{$inv['id']}")->assertNotFound(); // isolation par espace : la ressource n'existe pas pour lui (SEC-022)
    });
});

describe('Valorisation du stock', function () {
    it('calcule la valeur au prix d\'achat et de vente, sans les services ni les stocks négatifs', function () {
        $s = invSetup(); // Coca 20 × 300, Fanta 10 × 250, Riz (matière) 50 × 400
        $s['coca']->update(['selling_price' => 500]);
        $s['fanta']->update(['selling_price' => 400]);
        prodProduct($s['tenant'], ['name' => 'Négatif', 'stock_quantity' => -4, 'cost_price' => 1000]);

        $resp = $this->actingAs($s['owner'], 'sanctum')->getJson('/api/v1/inventories/valuation')->assertOk();

        expect((float) $resp->json('data.value_cost'))->toBe(6000.0 + 2500.0 + 20000.0);
        expect((float) $resp->json('data.value_selling'))->toBe(10000.0 + 4000.0);
        expect((float) $resp->json('data.materials_value'))->toBe(20000.0);
        expect($resp->json('data.negative_count'))->toBe(1);
        expect($resp->json('data.in_stock_count'))->toBe(3);
        expect($resp->json('data.by_category.0.category'))->toBe('Sans catégorie'); // Riz 20 000
        expect($resp->json('data.top_products.0.name'))->toBe('Riz');
    });
});
