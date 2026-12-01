<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryItem extends Model
{
    protected $fillable = [
        'inventory_id', 'product_id', 'expected_quantity', 'counted_quantity',
        'stock_at_validation', 'adjustment', 'unit_cost', 'note',
    ];

    protected $casts = [
        'expected_quantity'   => 'float',
        'counted_quantity'    => 'float',
        'stock_at_validation' => 'float',
        'adjustment'          => 'float',
        'unit_cost'           => 'float',
    ];

    public function inventory(): BelongsTo
    {
        return $this->belongsTo(Inventory::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
