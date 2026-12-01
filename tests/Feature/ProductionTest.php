<?php

use App\Models\Bom;
use App\Models\Order;
use App\Models\Product;
use App\Models\Production;
use App\Models\StockMovement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// prodTenant / prodOwner / prodProduct : tests/Helpers.php

/**
 * Recette : 100 pains = 25 kg farine (450/kg) + 1 kg levure (2000/kg), sans perte.
 * OF en cours pour 200 pains → besoin 50 kg farine + 2 kg levure = 26 500 de coût.
 */
function prodSetup(int $farineStock = 100, int $painStock = 0, float $painCost = 0): array
{
    $tenant = prodTenant();
    $user   = prodOwner($tenant);

    $farine = prodProduct($tenant, ['name' => 'Farine', 'type' => 'material', 'unit' => 'kg', 'cost_price' => 450, 'stock_quantity' => $farineStock]);
    $levure = prodProduct($tenant, ['name' => 'Levure', 'type' => 'material', 'unit' => 'kg', 'cost_price' => 2000, 'stock_quantity' => 10]);
    $pain   = prodProduct($tenant, ['name' => 'Pain', 'selling_price' => 150, 'cost_price' => $painCost, 'stock_quantity' => $painStock]);

    $bom = Bom::create(['tenant_id' => $tenant->id, 'product_id' => $pain->id, 'quantity' => 100, 'waste_percentage' => 0]);
    $bom->items()->create(['ingredient_id' => $farine->id, 'quantity' => 25]);
    $bom->items()->create(['ingredient_id' => $levure->id, 'quantity' => 1]);

    $production = Production::create([
        'tenant_id'        => $tenant->id,
        'product_id'       => $pain->id,
        'bom_id'           => $bom->id,
        'user_id'          => $user->id,
        'reference'        => Production::generateReference($tenant->id),
        'planned_quantity' => 200,
        'status'           => 'in_progress',
        'started_at'       => now(),
    ]);

    return compact('tenant', 'user', 'farine', 'levure', 'pain', 'bom', 'production');
}

// ── Clôture d'un ordre de fabrication ───────────────────────────────────────

describe('Clôture de production', function () {
    it('bloque la clôture si le stock de matières est insuffisant', function () {
        $s = prodSetup(farineStock: 30);

        $resp = $this->actingAs($s['user'], 'sanctum')
            ->postJson("/api/v1/production/{$s['production']->id}/complete", ['actual_quantity' => 200]);

        $resp->assertStatus(422)->assertJsonPath('code', 'insufficient_stock');
        expect($resp->json('shortages.0.name'))->toBe('Farine');
        expect((float) $resp->json('shortages.0.missing'))->toBe(20.0);

        // Rien n'a bougé
        expect($s['farine']->fresh()->stock_quantity)->toBe(30);
        expect($s['pain']->fresh()->stock_quantity)->toBe(0);
        expect($s['production']->fresh()->status)->toBe('in_progress');
        expect(StockMovement::count())->toBe(0);
    });

    it('permet de forcer la clôture et le trace dans l\'historique', function () {
        $s = prodSetup(farineStock: 30);

        $this->actingAs($s['user'], 'sanctum')
            ->postJson("/api/v1/production/{$s['production']->id}/complete", ['actual_quantity' => 200, 'force' => true])
            ->assertOk();

        expect($s['farine']->fresh()->stock_quantity)->toBe(-20);
        expect($s['production']->fresh()->status)->toBe('completed');
        expect(StockMovement::whereNotNull('note')->count())->toBe(3);
    });

    it('déduit les matières, ajoute le produit fini et journalise chaque mouvement', function () {
        $s = prodSetup();

        $this->actingAs($s['user'], 'sanctum')
            ->postJson("/api/v1/production/{$s['production']->id}/complete", ['actual_quantity' => 200])
            ->assertOk();

        expect($s['farine']->fresh()->stock_quantity)->toBe(50);
        expect($s['levure']->fresh()->stock_quantity)->toBe(8);
        expect($s['pain']->fresh()->stock_quantity)->toBe(200);
        expect($s['production']->fresh()->total_cost)->toBe(26500.0);

        $out = StockMovement::where('product_id', $s['farine']->id)->first();
        expect($out->type)->toBe(StockMovement::TYPE_PRODUCTION_OUT);
        expect($out->quantity)->toBe(-50.0);
        expect($out->stock_before)->toBe(100.0);
        expect($out->stock_after)->toBe(50.0);
        expect($out->reference)->toBe($s['production']->reference);

        $in = StockMovement::where('product_id', $s['pain']->id)->first();
        expect($in->type)->toBe(StockMovement::TYPE_PRODUCTION_IN);
        expect($in->quantity)->toBe(200.0);
        expect($in->unit_cost)->toBe(132.5);
    });

    it('calcule un coût moyen pondéré avec le stock existant', function () {
        // 100 pains déjà en stock à 100 + 200 nouveaux pour 26 500 → (10 000 + 26 500) / 300
        $s = prodSetup(painStock: 100, painCost: 100);

        $this->actingAs($s['user'], 'sanctum')
            ->postJson("/api/v1/production/{$s['production']->id}/complete", ['actual_quantity' => 200])
            ->assertOk();

        expect($s['pain']->fresh()->cost_price)->toBe(121.67);
    });

    it('prend le coût du lot si le stock existant n\'a pas de coût connu', function () {
        $s = prodSetup(painStock: 50, painCost: 0);

        $this->actingAs($s['user'], 'sanctum')
            ->postJson("/api/v1/production/{$s['production']->id}/complete", ['actual_quantity' => 200])
            ->assertOk();

        expect($s['pain']->fresh()->cost_price)->toBe(132.5);
    });

    it('ne modifie pas le coût du produit fini pour un lot entièrement raté', function () {
        $s = prodSetup(painStock: 100, painCost: 100);

        $this->actingAs($s['user'], 'sanctum')
            ->postJson("/api/v1/production/{$s['production']->id}/complete", ['actual_quantity' => 0, 'waste_quantity' => 200])
            ->assertOk();

        expect($s['pain']->fresh()->cost_price)->toBe(100.0);
        expect($s['pain']->fresh()->stock_quantity)->toBe(100);
        expect($s['farine']->fresh()->stock_quantity)->toBe(50); // matières quand même consommées
        expect(StockMovement::where('product_id', $s['pain']->id)->count())->toBe(0);
    });

    it('refuse une seconde clôture', function () {
        $s = prodSetup();
        $url = "/api/v1/production/{$s['production']->id}/complete";

        $this->actingAs($s['user'], 'sanctum')->postJson($url, ['actual_quantity' => 200])->assertOk();
        $this->actingAs($s['user'], 'sanctum')->postJson($url, ['actual_quantity' => 200])->assertStatus(422);

        expect($s['pain']->fresh()->stock_quantity)->toBe(200);
    });

    it('bloque la clôture si un ingrédient a été mis à la corbeille', function () {
        $s = prodSetup();
        $s['levure']->delete();

        $this->actingAs($s['user'], 'sanctum')
            ->postJson("/api/v1/production/{$s['production']->id}/complete", ['actual_quantity' => 200, 'force' => true])
            ->assertStatus(422)
            ->assertJsonPath('code', 'missing_ingredients');
    });
});

describe('Vérification de disponibilité', function () {
    it('donne la quantité maximale fabricable', function () {
        $s = prodSetup(farineStock: 60); // farine : 60 / 25 × 100 = 240 ; levure : 10 / 1 × 100 = 1000

        $resp = $this->actingAs($s['user'], 'sanctum')
            ->postJson('/api/v1/production/check-availability', ['bom_id' => $s['bom']->id, 'quantity' => 300]);

        $resp->assertOk();
        expect($resp->json('data.can_produce'))->toBeFalse();
        expect((float) $resp->json('data.max_possible'))->toBe(240.0);
    });
});

describe('Historique des mouvements', function () {
    it('journalise une vente et son annulation', function () {
        $s = prodSetup(painStock: 10);
        $this->actingAs($s['user'], 'sanctum');

        $this->postJson('/api/v1/orders', [
            'items'    => [['product_id' => $s['pain']->id, 'quantity' => 3]],
            'payments' => [['method' => 'cash', 'amount' => 450]],
        ])->assertStatus(201);

        $order = Order::latest()->first();
        $sale = StockMovement::where('type', StockMovement::TYPE_SALE)->first();
        expect($sale->quantity)->toBe(-3.0);
        expect($sale->reference)->toBe($order->reference);
        expect($sale->source_id)->toBe($order->id);

        $this->deleteJson("/api/v1/orders/{$order->id}")->assertOk();
        expect(StockMovement::where('type', StockMovement::TYPE_SALE_CANCEL)->value('quantity'))->toBe(3.0);
        expect($s['pain']->fresh()->stock_quantity)->toBe(10);

        $this->getJson("/api/v1/products/{$s['pain']->id}/stock-movements")
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.data.0.type', StockMovement::TYPE_SALE_CANCEL);
    });
});

describe('Ventes regroupées par jour', function () {
    it('renvoie un total par jour hors ventes annulées, du plus récent au plus ancien', function () {
        $s = prodSetup(painStock: 10);
        $mk = fn ($ref, $amount, $date, $status = 'completed') => Order::create([
            'tenant_id' => $s['tenant']->id, 'user_id' => $s['user']->id, 'reference' => $ref,
            'status' => $status, 'payment_status' => 'paid', 'subtotal' => $amount,
            'total_amount' => $amount, 'paid_amount' => $amount,
        ])->forceFill(['created_at' => $date])->save();

        $mk('A', 1000, '2026-11-30 09:00:00');
        $mk('B', 2500, '2026-11-30 18:00:00');
        $mk('C', 9999, '2026-11-30 19:00:00', 'cancelled');
        $mk('D', 500,  '2026-11-28 10:00:00');

        $resp = $this->actingAs($s['user'], 'sanctum')->getJson('/api/v1/orders/days')->assertOk();

        expect($resp->json('days.0.date'))->toBe('2026-11-30');
        expect($resp->json('days.0.sales_count'))->toBe(2);
        expect((float) $resp->json('days.0.total_amount'))->toBe(3500.0);
        expect($resp->json('days.0.cancelled_count'))->toBe(1);
        expect($resp->json('days.1.date'))->toBe('2026-11-28');
        expect($resp->json('meta.total'))->toBe(2);
    });
});
