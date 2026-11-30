<?php

namespace App\Models;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    use HasFactory, SchemaSafeSoftDeletes;

    protected $fillable = ['name', 'is_active', 'deleted_by_id'];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function cashMovements(): HasMany
    {
        return $this->hasMany(CashMovement::class, 'expense_category_id');
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by_id')->withoutGlobalScope('visible')->withTrashed();
    }
}
