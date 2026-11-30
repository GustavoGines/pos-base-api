<?php

namespace App\Models;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use App\Services\BatchStockService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SupplierInvoiceItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'supplier_invoice_id',
        'product_id',
        'batch_id',
        'batch_code',
        'expiration_date',
        'quantity',
        'previous_cost',
        'previous_base_cost',
        'previous_freight_cost',
        'unit_cost',
        'freight_per_unit',
        'landed_unit_cost',
        'new_selling_price',
        'subtotal',
    ];

    protected $casts = [
        'quantity' => 'float',
        'previous_cost' => 'float',
        'previous_base_cost' => 'float',
        'previous_freight_cost' => 'float',
        'unit_cost' => 'float',
        'freight_per_unit' => 'float',
        'landed_unit_cost' => 'float',
        'new_selling_price' => 'float',
        'subtotal' => 'float',
        'expiration_date' => 'date:Y-m-d',
    ];

    public static function hasFreightBreakdownColumns(?string $connection = null): bool
    {
        return SchemaSafeSoftDeletes::hasColumn('supplier_invoice_items', 'freight_per_unit', $connection)
            && SchemaSafeSoftDeletes::hasColumn('supplier_invoice_items', 'landed_unit_cost', $connection)
            && SchemaSafeSoftDeletes::hasColumn('supplier_invoice_items', 'previous_base_cost', $connection)
            && SchemaSafeSoftDeletes::hasColumn('supplier_invoice_items', 'previous_freight_cost', $connection);
    }

    protected static function booted(): void
    {
        static::saving(function (SupplierInvoiceItem $item) {
            if (! BatchStockService::hasLotTrackingSchema()) {
                unset(
                    $item->attributes['batch_id'],
                    $item->attributes['batch_code'],
                    $item->attributes['expiration_date']
                );
            }
            if (! self::hasFreightBreakdownColumns($item->getConnectionName())) {
                unset(
                    $item->attributes['freight_per_unit'],
                    $item->attributes['landed_unit_cost'],
                    $item->attributes['previous_base_cost'],
                    $item->attributes['previous_freight_cost']
                );
            }
        });
    }

    public function invoice()
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id')->withTrashed();
    }

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function batch()
    {
        return $this->belongsTo(ProductBatch::class, 'batch_id');
    }
}
