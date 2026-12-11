<?php

namespace App\Http\Controllers\Api\V1\Production;

use App\Http\Controllers\Controller;
use App\Models\Production;
use App\Models\Bom;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\StockMovementService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class ProductionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        $productions = Production::where('tenant_id', $tenantId)
            ->with(['product:id,name,unit', 'bom:id,name', 'user:id,name'])
            ->latest()
            ->paginate(min(100, (int) $request->get('per_page', 15)));

        return response()->json([
            'success' => true,
            'data' => $productions
        ]);
    }

    public function show(Request $request, Production $production): JsonResponse
    {
        $this->authorizeTenant($request, $production);
        
        return response()->json([
            'success' => true,
            'data' => $production->load(['product', 'bom.items.ingredient', 'user', 'stockMovements.product:id,name,unit'])
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;
        
        $validated = $request->validate([
            // SEC-003 : produit et recette doivent appartenir à l'espace courant
            'product_id' => ['required', Rule::exists('products', 'id')->where('tenant_id', $tenantId)],
            'bom_id' => ['required', Rule::exists('boms', 'id')->where('tenant_id', $tenantId)],
            'planned_quantity' => 'required|numeric|min:0.001',
            'batch_number' => 'nullable|string|max:100',
        ]);

        $production = Production::create([
            'tenant_id' => $tenantId,
            'product_id' => $validated['product_id'],
            'bom_id' => $validated['bom_id'],
            'user_id' => Auth::id(),
            'reference' => Production::generateReference($tenantId),
            'batch_number' => $validated['batch_number'] ?? ('BATCH-' . date('YmdHis')),
            'planned_quantity' => $validated['planned_quantity'],
            'status' => 'pending',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Ordre de production créé',
            'data' => $production->load(['product', 'bom'])
        ], 201);
    }

    public function start(Request $request, Production $production): JsonResponse
    {
        $this->authorizeTenant($request, $production);
        
        if ($production->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'Impossible de lancer cette production.'], 422);
        }

        $production->update([
            'status' => 'in_progress',
            'started_at' => Carbon::now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Production lancée',
            'data' => $production
        ]);
    }

    public function complete(Request $request, Production $production): JsonResponse
    {
        $this->authorizeTenant($request, $production);

        $validated = $request->validate([
            'actual_quantity' => 'required|numeric|min:0',
            'waste_quantity' => 'nullable|numeric|min:0',
            'expiry_date' => 'nullable|date|after:today',
            'force' => 'nullable|boolean', // clôturer malgré un stock de matières insuffisant
        ]);
        $force = (bool) ($validated['force'] ?? false);

        $result = DB::transaction(function () use ($production, $validated, $force) {
            // Verrou sur l'OF : empêche une double clôture simultanée
            $production = Production::lockForUpdate()->findOrFail($production->id);
            if ($production->status !== 'in_progress') {
                abort(response()->json(['success' => false, 'message' => 'La production doit être en cours pour être clôturée.'], 422));
            }

            $bom = $production->bom()->with('items')->firstOrFail();
            $needs = $this->computeNeeds($bom, $production->planned_quantity);

            // Verrouiller les ingrédients (ordre d'id constant pour éviter les interblocages)
            $ingredients = Product::withTrashed()
                ->where('tenant_id', $production->tenant_id) // jamais le stock d'un autre espace
                ->whereIn('id', array_keys($needs))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // 1. Contrôle du stock au moment de la clôture
            $missing = [];
            $shortages = [];
            foreach ($needs as $ingredientId => $required) {
                $ingredient = $ingredients->get($ingredientId);
                if (!$ingredient || $ingredient->trashed()) {
                    $missing[] = $ingredient?->name ?? "#{$ingredientId}";
                    continue;
                }
                if ((float) $ingredient->stock_quantity < $required) {
                    $shortages[] = [
                        'ingredient_id' => $ingredient->id,
                        'name' => $ingredient->name,
                        'unit' => $ingredient->unit,
                        'required' => round($required, 3),
                        'available' => (float) $ingredient->stock_quantity,
                        'missing' => round($required - (float) $ingredient->stock_quantity, 3),
                    ];
                }
            }

            if ($missing) {
                abort(response()->json([
                    'success' => false,
                    'code' => 'missing_ingredients',
                    'message' => 'Ingrédient(s) supprimé(s) dans la recette : ' . implode(', ', $missing) . '. Corrigez la recette avant de clôturer.',
                ], 422));
            }

            if ($shortages && !$force) {
                abort(response()->json([
                    'success' => false,
                    'code' => 'insufficient_stock',
                    'message' => 'Stock de matières insuffisant pour clôturer cette production.',
                    'shortages' => $shortages,
                ], 422));
            }

            $movements = app(StockMovementService::class);
            $note = $shortages ? 'Clôture forcée malgré un stock insuffisant' : null;

            // 2. Consommation des ingrédients (journalisée)
            $totalCost = 0;
            foreach ($needs as $ingredientId => $required) {
                $ingredient = $ingredients->get($ingredientId);
                $totalCost += $required * (float) $ingredient->cost_price;

                $movements->record($ingredient, -$required, StockMovement::TYPE_PRODUCTION_OUT, [
                    'reference' => $production->reference,
                    'source' => $production,
                    'unit_cost' => (float) $ingredient->cost_price,
                    'note' => $note,
                ]);
            }

            // 3. Entrée du produit fini + coût moyen pondéré
            $product = Product::withTrashed()->where('tenant_id', $production->tenant_id)
                ->lockForUpdate()->findOrFail($production->product_id);
            $actualQty = (float) $validated['actual_quantity'];

            if ($actualQty > 0) {
                $lotUnitCost = $totalCost / $actualQty;
                $oldStock = max(0, (float) $product->stock_quantity);
                $oldCost = (float) $product->cost_price;

                // Si l'ancien stock n'a pas de coût connu, on prend directement le coût du lot
                $newCostPrice = ($oldStock > 0 && $oldCost > 0)
                    ? (($oldStock * $oldCost) + $totalCost) / ($oldStock + $actualQty)
                    : $lotUnitCost;

                $movements->record($product, $actualQty, StockMovement::TYPE_PRODUCTION_IN, [
                    'reference' => $production->reference,
                    'source' => $production,
                    'unit_cost' => round($lotUnitCost, 2),
                    'note' => $note,
                ]);

                $product->update(['cost_price' => round($newCostPrice, 2)]);
            }

            // 4. Mise à jour de l'OF
            $production->update([
                'status' => 'completed',
                'actual_quantity' => $actualQty,
                'waste_quantity' => $validated['waste_quantity'] ?? 0,
                'expiry_date' => $validated['expiry_date'] ?? null,
                'total_cost' => $totalCost,
                'completed_at' => Carbon::now(),
            ]);

            return ['production' => $production, 'forced' => (bool) $shortages];
        });

        return response()->json([
            'success' => true,
            'message' => $result['forced']
                ? 'Production clôturée (forcée) — certains stocks de matières sont désormais négatifs.'
                : 'Production terminée et stocks mis à jour',
            'data' => $result['production'],
        ]);
    }

    public function cancel(Request $request, Production $production): JsonResponse
    {
        $this->authorizeTenant($request, $production);
        
        if (in_array($production->status, ['completed', 'cancelled'])) {
            return response()->json(['success' => false, 'message' => 'Impossible d\'annuler une production terminée ou déjà annulée.'], 422);
        }

        $production->update(['status' => 'cancelled']);

        return response()->json([
            'success' => true,
            'message' => 'Production annulée'
        ]);
    }

    public function checkAvailability(Request $request): JsonResponse
    {
        $request->validate([
            'bom_id' => 'required|exists:boms,id',
            'quantity' => 'required|numeric|min:0.001',
        ]);

        $bom = Bom::with('items.ingredient')->findOrFail($request->bom_id);
        $this->authorizeTenant($request, $bom);

        $needs = $this->computeNeeds($bom, (float) $request->quantity);
        $wasteFactor = 1 + ($bom->waste_percentage / 100);
        $ingredients = $bom->items->pluck('ingredient', 'ingredient_id');

        $availability = [];
        $canProduce = true;
        $maxPossible = null;

        foreach ($needs as $ingredientId => $required) {
            $ingredient = $ingredients->get($ingredientId);
            $deleted = !$ingredient || $ingredient->trashed();
            $available = $deleted ? 0 : (float) $ingredient->stock_quantity;

            // Quantité de base consommée par recette pour cet ingrédient (mêmes lignes cumulées)
            $perBom = $bom->items->where('ingredient_id', $ingredientId)->sum('quantity') * $wasteFactor;
            $possible = $perBom > 0 ? max(0, $available / $perBom) * $bom->quantity : 0;
            $maxPossible = $maxPossible === null ? $possible : min($maxPossible, $possible);

            $sufficient = !$deleted && $available >= $required;
            if (!$sufficient) $canProduce = false;

            $availability[] = [
                'ingredient_id' => $ingredientId,
                'name' => $ingredient?->name ?? "#{$ingredientId}",
                'required' => round($required, 3),
                'available' => $available,
                'sufficient' => $sufficient,
                'deleted' => $deleted,
                'unit' => $ingredient?->unit,
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'can_produce' => $canProduce,
                'max_possible' => floor(($maxPossible ?? 0) * 1000) / 1000,
                'details' => $availability
            ]
        ]);
    }

    /**
     * Quantité à consommer par ingrédient pour produire $quantity (perte incluse).
     * Les lignes d'un même ingrédient sont cumulées.
     *
     * @return array<int, float> ingredient_id => quantité requise
     */
    private function computeNeeds(Bom $bom, float $quantity): array
    {
        $ratio = $quantity / $bom->quantity;
        $wasteFactor = 1 + ($bom->waste_percentage / 100);

        $needs = [];
        foreach ($bom->items as $item) {
            $needs[$item->ingredient_id] = ($needs[$item->ingredient_id] ?? 0) + $item->quantity * $ratio * $wasteFactor;
        }

        return $needs;
    }

    public function downloadReport(Request $request, Production $production)
    {
        $this->authorizeTenant($request, $production);
        
        $production->load(['product', 'bom.items.ingredient', 'user']);
        
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdfs.production-report', [
            'production' => $production,
            'tenant' => $request->user()->tenant
        ]);

        return $pdf->download("Rapport_Production_{$production->reference}.pdf");
    }

    private function authorizeTenant(Request $request, $model): void
    {
        abort_if($model->tenant_id !== $request->user()->tenant_id, 403);
    }
}
