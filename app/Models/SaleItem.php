<?php

namespace App\Models;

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
        'unit_cost_price', 'unit_price', 'subtotal',
        'iva_rate', 'iva_amount', 'net_amount',
    ];

    protected $casts = [
        'is_temporary' => 'boolean',
        'quantity' => 'decimal:3',
        'unit_cost_price' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'iva_rate' => 'decimal:2',
        'iva_amount' => 'decimal:2',
        'net_amount' => 'decimal:2',
    ];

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
