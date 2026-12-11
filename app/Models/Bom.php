<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Bom extends Model
{
    use \App\Models\Concerns\BelongsToTenant;
    protected $fillable = [
        'tenant_id', 'product_id', 'name', 'quantity', 'waste_percentage', 'is_active'
    ];

    protected $casts = [
        'quantity' => 'float',
        'waste_percentage' => 'float',
        'is_active' => 'boolean',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BomItem::class);
    }
}
