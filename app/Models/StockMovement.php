<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class StockMovement extends Model
{
    use \App\Models\Concerns\BelongsToTenant;
    public const TYPE_PRODUCTION_OUT = 'production_out';
    public const TYPE_PRODUCTION_IN  = 'production_in';
    public const TYPE_SALE           = 'sale';
    public const TYPE_SALE_CANCEL    = 'sale_cancel';
    public const TYPE_PURCHASE       = 'purchase';
    public const TYPE_INVENTORY      = 'inventory';

    protected $fillable = [
        'tenant_id', 'product_id', 'user_id', 'type', 'quantity',
        'stock_before', 'stock_after', 'unit_cost', 'reference',
        'source_type', 'source_id', 'note',
    ];

    protected $casts = [
        'quantity'     => 'float',
        'stock_before' => 'float',
        'stock_after'  => 'float',
        'unit_cost'    => 'float',
    ];

    public static function typeLabels(): array
    {
        return [
            self::TYPE_PRODUCTION_OUT => 'Consommation (fabrication)',
            self::TYPE_PRODUCTION_IN  => 'Entrée (fabrication)',
            self::TYPE_SALE           => 'Vente',
            self::TYPE_SALE_CANCEL    => 'Annulation de vente',
            self::TYPE_PURCHASE       => 'Réception fournisseur',
            self::TYPE_INVENTORY      => 'Ajustement d\'inventaire',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
