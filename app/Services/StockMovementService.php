<?php

namespace App\Services;

use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Point d'entrée unique pour faire bouger un stock ET le journaliser.
 * À appeler dans une transaction, sur un produit idéalement verrouillé (lockForUpdate).
 */
class StockMovementService
{
    /**
     * @param  float  $quantity  signé : positif = entrée, négatif = sortie
     * @param  array{reference?:string, source?:Model, unit_cost?:float|null, note?:string|null, user_id?:int|null}  $context
     */
    public function record(Product $product, float $quantity, string $type, array $context = []): StockMovement
    {
        $before = (float) $product->stock_quantity;

        $query = Product::withTrashed()->whereKey($product->id);
        $quantity >= 0
            ? $query->increment('stock_quantity', $quantity)
            : $query->decrement('stock_quantity', abs($quantity));

        // Relire la valeur réellement stockée (la colonne peut arrondir)
        $after = (float) Product::withTrashed()->whereKey($product->id)->value('stock_quantity');
        $product->stock_quantity = $after;
        $product->syncOriginalAttribute('stock_quantity');

        $source = $context['source'] ?? null;

        return StockMovement::create([
            'tenant_id'    => $product->tenant_id,
            'product_id'   => $product->id,
            'user_id'      => $context['user_id'] ?? Auth::id(),
            'type'         => $type,
            'quantity'     => $quantity,
            'stock_before' => $before,
            'stock_after'  => $after,
            'unit_cost'    => $context['unit_cost'] ?? null,
            'reference'    => $context['reference'] ?? null,
            'source_type'  => $source?->getMorphClass(),
            'source_id'    => $source?->getKey(),
            'note'         => $context['note'] ?? null,
        ]);
    }
}
