<?php

namespace App\Models;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Offer extends Model
{
    use HasFactory, SchemaSafeSoftDeletes;

    protected $fillable = [
        'name',
        'description',
        'type',
        'discount_percentage',
        'discount_amount',
        'period_type',
        'days_of_week',
        'start_date',
        'end_date',
        'is_active',
        'deleted_by_id',
    ];

    protected $casts = [
        'discount_percentage' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'days_of_week' => 'array',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
        'is_active' => 'boolean',
    ];

    protected $appends = [
        'status',
    ];

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'offer_products')
            ->withPivot('special_price')
            ->withTimestamps();
    }

    public function allProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'offer_products')
            ->withTrashed()
            ->withPivot('special_price')
            ->withTimestamps();
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by_id')->withoutGlobalScope('visible')->withTrashed();
    }

    /**
     * Accesor para calcular el estado unificado de la oferta.
     * Precedencia mutuamente excluyente:
     * 1. expired: end_date < now (vencida por fecha sin importar is_active)
     * 2. paused: is_active == false (y vigencia no vencida)
     * 3. scheduled: is_active == true y start_date > now
     * 4. active: is_active == true y dentro de fecha vigente
     */
    public function getStatusAttribute(): string
    {
        $now = Carbon::now();

        if ($this->end_date && $this->end_date->lt($now)) {
            return 'expired';
        }

        if (! $this->is_active) {
            return 'paused';
        }

        if ($this->start_date && $this->start_date->gt($now)) {
            return 'scheduled';
        }

        return 'active';
    }

    /**
     * Scope para filtrar por estado unificado (mutuamente excluyente).
     */
    public function scopeByStatus($query, ?string $status)
    {
        if (! $status || $status === 'all') {
            return $query;
        }

        $now = Carbon::now();

        return match ($status) {
            'active' => $query->where('is_active', true)
                ->where(function ($q) use ($now) {
                    $q->whereNull('start_date')->orWhere('start_date', '<=', $now);
                })
                ->where(function ($q) use ($now) {
                    $q->whereNull('end_date')->orWhere('end_date', '>=', $now);
                }),
            'expired' => $query->whereNotNull('end_date')->where('end_date', '<', $now),
            'scheduled' => $query->where('is_active', true)
                ->whereNotNull('start_date')
                ->where('start_date', '>', $now)
                ->where(function ($q) use ($now) {
                    $q->whereNull('end_date')->orWhere('end_date', '>=', $now);
                }),
            'paused' => $query->where('is_active', false)
                ->where(function ($q) use ($now) {
                    $q->whereNull('end_date')->orWhere('end_date', '>=', $now);
                }),
            default => $query,
        };
    }

    /**
     * Scope para filtrar ofertas actualmente vigentes por fecha y estado activo.
     */
    public function scopeActive($query)
    {
        $now = Carbon::now();

        return $query->where('is_active', true)
            ->where(function ($q) use ($now) {
                $q->whereNull('start_date')->orWhere('start_date', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('end_date')->orWhere('end_date', '>=', $now);
            });
    }

    /**
     * Verifica si la oferta aplica para el día de hoy según días de la semana configurados.
     */
    public function isCurrentDayValid(): bool
    {
        if (empty($this->days_of_week)) {
            return true;
        }

        $currentDayName = strtolower(Carbon::now()->format('l')); // ej: monday, tuesday

        return in_array($currentDayName, array_map('strtolower', $this->days_of_week));
    }
}
