<?php

namespace App\Models;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends Model
{
    use HasFactory, SchemaSafeSoftDeletes;

    protected $fillable = [
        'name',
        'cuit',
        'tax_category',
        'contact_name',
        'phone',
        'email',
        'address',
        'balance',
        'is_active',
        'deleted_by_id',
    ];

    protected $casts = [
        'balance' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by_id')->withoutGlobalScope('visible')->withTrashed();
    }
}
