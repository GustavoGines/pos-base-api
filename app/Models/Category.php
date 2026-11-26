<?php

namespace App\Models;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    use HasFactory, SchemaSafeSoftDeletes;

    protected $fillable = [
        'name',
        'description',
        'rubro_id',
        'deleted_by_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (Category $category) {
            if (empty($category->rubro_id)) {
                $defaultId = Rubro::where('is_system', true)->value('id') ?? Rubro::value('id');
                if ($defaultId) {
                    $category->rubro_id = $defaultId;
                }
            }
        });
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function rubro(): BelongsTo
    {
        return $this->belongsTo(Rubro::class)->withTrashed();
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by_id')->withoutGlobalScope('visible')->withTrashed();
    }
}
