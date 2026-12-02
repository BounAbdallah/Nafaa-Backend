<?php

namespace App\Http\Controllers\Api\V1\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\StockMovementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Inventaire physique :
 *  1. création → photo du stock enregistré (expected_quantity) des produits concernés
 *  2. comptage → saisie des quantités réellement présentes (brouillon, modifiable)
 *  3. validation (admin) → le stock des produits comptés devient la quantité comptée,
 *     chaque écart est journalisé (mouvement « inventory »). Les produits non comptés ne bougent pas.
 */
class InventoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->canDo('products', 'view'), 403, 'Permission refusée.');

        $inventories = Inventory::where('tenant_id', $request->user()->tenant_id)
            ->with(['user:id,name', 'validator:id,name', 'category:id,name'])
            ->withCount([
                'items',
                'items as counted_count' => fn ($q) => $q->whereNotNull('counted_quantity'),
                'items as discrepancies_count' => fn ($q) => $q->whereNotNull('counted_quantity')
                    ->whereColumn('counted_quantity', '!=', 'expected_quantity'),
            ])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->latest('id')
            ->paginate(min((int) $request->get('per_page', 15), 50));

        return response()->json(['success' => true, 'data' => $inventories]);
    }

    /**
     * Valorisation du stock en temps réel (calculée à la volée en SQL) :
     * valeur au prix d'achat, au prix de vente, marge potentielle, ventilation par catégorie.
     * Les stocks négatifs ne sont pas valorisés.
     */
    public function valuation(Request $request): JsonResponse
    {
        abort_unless($request->user()->isTenantAdmin(), 403, 'Accès réservé aux administrateurs.');
        $tenantId = $request->user()->tenant_id;

        $base = fn () => Product::where('products.tenant_id', $tenantId)
            ->whereIn('products.type', ['product', 'material']);

        $positive = 'CASE WHEN products.stock_quantity > 0 THEN products.stock_quantity ELSE 0 END';

        $totals = $base()
            ->selectRaw("COALESCE(SUM($positive * products.cost_price), 0) as value_cost")
            ->selectRaw("COALESCE(SUM($positive * products.selling_price), 0) as value_selling")
            ->selectRaw("COALESCE(SUM($positive), 0) as units")
            ->selectRaw('SUM(CASE WHEN products.stock_quantity > 0 THEN 1 ELSE 0 END) as in_stock_count')
            ->selectRaw('SUM(CASE WHEN products.stock_quantity <= 0 THEN 1 ELSE 0 END) as out_of_stock_count')
            ->selectRaw('SUM(CASE WHEN products.stock_quantity > 0 AND products.stock_quantity <= products.stock_alert THEN 1 ELSE 0 END) as low_stock_count')
            ->selectRaw('SUM(CASE WHEN products.stock_quantity < 0 THEN 1 ELSE 0 END) as negative_count')
            ->selectRaw("SUM(CASE WHEN products.stock_quantity > 0 AND (products.cost_price IS NULL OR products.cost_price = 0) THEN 1 ELSE 0 END) as missing_cost_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN products.type = 'material' THEN $positive * products.cost_price ELSE 0 END), 0) as materials_value")
            ->first();

        $byCategory = $base()
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('products.stock_quantity', '>', 0)
            ->groupBy('products.category_id', 'categories.name')
            ->selectRaw('products.category_id, categories.name as category')
            ->selectRaw('SUM(products.stock_quantity * products.cost_price) as value_cost')
            ->selectRaw('SUM(products.stock_quantity * products.selling_price) as value_selling')
            ->selectRaw('COUNT(*) as products_count')
            ->orderByDesc('value_cost')
            ->get();

        $topProducts = $base()
            ->where('stock_quantity', '>', 0)
            ->orderByRaw('stock_quantity * cost_price DESC')
            ->limit(5)
            ->get(['id', 'name', 'unit', 'stock_quantity', 'cost_price'])
            ->map(fn ($p) => [
                'id'         => $p->id,
                'name'       => $p->name,
                'unit'       => $p->unit,
                'quantity'   => (float) $p->stock_quantity,
                'value_cost' => round((float) $p->stock_quantity * (float) $p->cost_price, 2),
            ]);

        $valueCost = (float) $totals->value_cost;
        $valueSelling = (float) $totals->value_selling;

        return response()->json([
            'success' => true,
            'data' => [
                'value_cost'         => round($valueCost, 2),
                'value_selling'      => round($valueSelling, 2),
                'potential_margin'   => round($valueSelling - $valueCost, 2),
                'materials_value'    => round((float) $totals->materials_value, 2),
                'units'              => (float) $totals->units,
                'in_stock_count'     => (int) $totals->in_stock_count,
                'out_of_stock_count' => (int) $totals->out_of_stock_count,
                'low_stock_count'    => (int) $totals->low_stock_count,
                'negative_count'     => (int) $totals->negative_count,
                'missing_cost_count' => (int) $totals->missing_cost_count,
                'by_category'        => $byCategory->map(fn ($c) => [
                    'category'       => $c->category ?? 'Sans catégorie',
                    'value_cost'     => round((float) $c->value_cost, 2),
                    'value_selling'  => round((float) $c->value_selling, 2),
                    'products_count' => (int) $c->products_count,
                ]),
                'top_products'       => $topProducts,
                'computed_at'        => now()->toIso8601String(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->canDo('products', 'edit'), 403, 'Permission refusée : lancer un inventaire.');

        $data = $request->validate([
            'scope'       => ['required', Rule::in(['all', 'category'])],
            'category_id' => [
                'required_if:scope,category', 'nullable',
                Rule::exists('categories', 'id')->where('tenant_id', $user->tenant_id),
            ],
            'note'        => 'nullable|string|max:1000',
        ]);

        if (Inventory::where('tenant_id', $user->tenant_id)->where('status', 'draft')->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Un inventaire est déjà en cours. Validez-le ou annulez-le avant d\'en lancer un nouveau.',
            ], 422);
        }

        $products = Product::where('tenant_id', $user->tenant_id)
            ->whereIn('type', ['product', 'material'])
            ->where('is_active', true)
            ->when($data['scope'] === 'category', fn ($q) => $q->where('category_id', $data['category_id']))
            ->orderBy('name')
            ->get(['id', 'stock_quantity', 'cost_price']);

        if ($products->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'Aucun produit à inventorier dans cette sélection.'], 422);
        }

        $inventory = DB::transaction(function () use ($user, $data, $products) {
            $inventory = Inventory::create([
                'tenant_id'   => $user->tenant_id,
                'user_id'     => $user->id,
                'reference'   => Inventory::generateReference($user->tenant_id),
                'scope'       => $data['scope'],
                'category_id' => $data['scope'] === 'category' ? $data['category_id'] : null,
                'note'        => $data['note'] ?? null,
            ]);

            $now = now();
            $inventory->items()->insert($products->map(fn ($p) => [
                'inventory_id'      => $inventory->id,
                'product_id'        => $p->id,
                'expected_quantity' => (float) $p->stock_quantity,
                'unit_cost'         => (float) $p->cost_price,
                'created_at'        => $now,
                'updated_at'        => $now,
            ])->all());

            return $inventory;
        });

        return response()->json([
            'success' => true,
            'message' => 'Inventaire lancé.',
            'data'    => $this->payload($inventory),
        ], 201);
    }

    public function show(Request $request, Inventory $inventory): JsonResponse
    {
        $this->authorizeTenant($request, $inventory);
        abort_unless($request->user()->canDo('products', 'view'), 403, 'Permission refusée.');

        return response()->json(['success' => true, 'data' => $this->payload($inventory)]);
    }

    /** Enregistre les quantités comptées (brouillon). counted_quantity = null remet la ligne à « non compté ». */
    public function updateItems(Request $request, Inventory $inventory): JsonResponse
    {
        $this->authorizeTenant($request, $inventory);
        abort_unless($request->user()->canDo('products', 'edit'), 403, 'Permission refusée : saisir un comptage.');
        abort_unless($inventory->isDraft(), 422, 'Cet inventaire n\'est plus modifiable.');

        $data = $request->validate([
            'items'                    => 'required|array|min:1|max:500',
            'items.*.id'               => 'required|integer',
            'items.*.counted_quantity' => 'nullable|numeric|min:0',
            'items.*.note'             => 'nullable|string|max:255',
        ]);

        DB::transaction(function () use ($inventory, $data) {
            $items = $inventory->items()->whereIn('id', collect($data['items'])->pluck('id'))->get()->keyBy('id');
            foreach ($data['items'] as $row) {
                $item = $items->get($row['id']);
                if (!$item) continue;
                $item->counted_quantity = $row['counted_quantity'];
                if (array_key_exists('note', $row)) $item->note = $row['note'];
                $item->save();
            }
            $inventory->touch();
        });

        return response()->json(['success' => true, 'message' => 'Comptage enregistré.']);
    }

    public function validateInventory(Request $request, Inventory $inventory): JsonResponse
    {
        $this->authorizeTenant($request, $inventory);
        abort_unless($request->user()->isTenantAdmin(), 403, 'Seul un administrateur peut valider un inventaire.');

        $result = DB::transaction(function () use ($request, $inventory) {
            $inventory = Inventory::lockForUpdate()->findOrFail($inventory->id);
            if (!$inventory->isDraft()) {
                abort(response()->json(['success' => false, 'message' => 'Cet inventaire est déjà validé ou annulé.'], 422));
            }

            $items = $inventory->items()->whereNotNull('counted_quantity')->get();
            if ($items->isEmpty()) {
                abort(response()->json(['success' => false, 'message' => 'Aucun produit compté : saisissez au moins une quantité.'], 422));
            }

            $products = Product::withTrashed()
                ->whereIn('id', $items->pluck('product_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $movements = app(StockMovementService::class);
            $adjusted = 0;

            foreach ($items as $item) {
                $product = $products->get($item->product_id);
                if (!$product) continue;

                $current = (float) $product->stock_quantity;
                $adjustment = round($item->counted_quantity - $current, 3);

                if ($adjustment != 0) {
                    $movements->record($product, $adjustment, StockMovement::TYPE_INVENTORY, [
                        'reference' => $inventory->reference,
                        'source'    => $inventory,
                        'unit_cost' => (float) $product->cost_price,
                        'note'      => $item->note,
                    ]);
                    $adjusted++;
                }

                $item->update(['stock_at_validation' => $current, 'adjustment' => $adjustment]);
            }

            $inventory->update([
                'status'       => 'validated',
                'validated_by' => $request->user()->id,
                'validated_at' => now(),
            ]);

            return ['inventory' => $inventory, 'adjusted' => $adjusted];
        });

        return response()->json([
            'success' => true,
            'message' => $result['adjusted'] > 0
                ? "Inventaire validé : {$result['adjusted']} produit(s) ajusté(s)."
                : 'Inventaire validé : aucun écart, le stock était juste.',
            'data'    => $this->payload($result['inventory']),
        ]);
    }

    public function cancel(Request $request, Inventory $inventory): JsonResponse
    {
        $this->authorizeTenant($request, $inventory);
        abort_unless($request->user()->isTenantAdmin(), 403, 'Seul un administrateur peut annuler un inventaire.');
        abort_unless($inventory->isDraft(), 422, 'Seul un inventaire en cours peut être annulé.');

        $inventory->update(['status' => 'cancelled']);

        return response()->json(['success' => true, 'message' => 'Inventaire annulé. Le stock n\'a pas été modifié.']);
    }

    private function payload(Inventory $inventory): array
    {
        $inventory->load([
            'user:id,name', 'validator:id,name', 'category:id,name',
            'items.product:id,name,sku,unit,stock_quantity,category_id,deleted_at',
            'items.product.category:id,name',
        ]);

        $items = $inventory->items->sortBy(fn ($i) => mb_strtolower($i->product?->name ?? ''))->values();
        $counted = $items->whereNotNull('counted_quantity');

        return [
            'id'           => $inventory->id,
            'reference'    => $inventory->reference,
            'status'       => $inventory->status,
            'scope'        => $inventory->scope,
            'category'     => $inventory->category?->only(['id', 'name']),
            'note'         => $inventory->note,
            'user'         => $inventory->user?->name,
            'validator'    => $inventory->validator?->name,
            'created_at'   => $inventory->created_at?->toIso8601String(),
            'validated_at' => $inventory->validated_at?->toIso8601String(),
            'summary'      => [
                'items_count'         => $items->count(),
                'counted_count'       => $counted->count(),
                'discrepancies_count' => $counted->filter(fn ($i) => $i->counted_quantity != $i->expected_quantity)->count(),
                'value_gap'           => round($counted->sum(fn ($i) => ($i->counted_quantity - $i->expected_quantity) * $i->unit_cost), 2),
            ],
            'items' => $items->map(fn ($i) => [
                'id'                  => $i->id,
                'product_id'          => $i->product_id,
                'name'                => $i->product?->name,
                'sku'                 => $i->product?->sku,
                'unit'                => $i->product?->unit,
                'category'            => $i->product?->category?->name,
                'expected_quantity'   => $i->expected_quantity,
                'counted_quantity'    => $i->counted_quantity,
                'current_stock'       => $i->product ? (float) $i->product->stock_quantity : null,
                'stock_at_validation' => $i->stock_at_validation,
                'adjustment'          => $i->adjustment,
                'unit_cost'           => $i->unit_cost,
                'note'                => $i->note,
            ]),
        ];
    }

    private function authorizeTenant(Request $request, Inventory $inventory): void
    {
        abort_if($inventory->tenant_id !== $request->user()->tenant_id, 403);
    }
}
