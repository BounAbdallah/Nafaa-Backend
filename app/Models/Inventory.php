<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Inventory extends Model
{
    use \App\Models\Concerns\BelongsToTenant;
    protected $fillable = [
        'tenant_id', 'user_id', 'validated_by', 'reference', 'status',
        'scope', 'category_id', 'note', 'validated_at',
    ];

    protected $casts = [
        'validated_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public static function generateReference(int $tenantId): string
    {
        $prefix = 'INV-' . date('Ymd') . '-';
        $last = self::where('tenant_id', $tenantId)
            ->where('reference', 'like', "{$prefix}%")
            ->orderByDesc('reference')
            ->value('reference');

        $number = $last ? ((int) substr($last, -3)) + 1 : 1;
        return $prefix . str_pad($number, 3, '0', STR_PAD_LEFT);
    }
}
