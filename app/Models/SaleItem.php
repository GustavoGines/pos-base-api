<?php

namespace App\Models;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SaleItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'sale_id', 'product_id', 'is_temporary', 'product_name',
        'custom_description', 'custom_details', 'quantity',
        'unit_cost_price', 'unit_freight_cost', 'unit_price', 'subtotal',
        'iva_rate', 'iva_amount', 'net_amount',
    ];

    protected $casts = [
        'is_temporary' => 'boolean',
        'quantity' => 'decimal:3',
        'unit_cost_price' => 'decimal:2',
        'unit_freight_cost' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'iva_rate' => 'decimal:2',
        'iva_amount' => 'decimal:2',
        'net_amount' => 'decimal:2',
    ];

    public static function hasFreightCostColumn(?string $connection = null): bool
    {
        return SchemaSafeSoftDeletes::hasColumn('sale_items', 'unit_freight_cost', $connection);
    }

    protected static function booted(): void
    {
        static::saving(function (SaleItem $item) {
            if (! self::hasFreightCostColumn($item->getConnectionName())) {
                unset($item->attributes['unit_freight_cost']);
            }
        });
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function batchAllocations(): HasMany
    {
        return $this->hasMany(SaleItemBatchAllocation::class);
    }
}
