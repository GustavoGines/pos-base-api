<?php

namespace App\Models;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Quote extends Model
{
    use HasFactory, SchemaSafeSoftDeletes;

    protected $fillable = [
        'quote_number', 'status', 'subtotal', 'total',
        'notes', 'customer_name', 'customer_phone',
        'valid_until', 'user_id', 'price_list', 'deleted_by_id',
    ];

    protected $casts = [
        'subtotal' => 'decimal:2',
        'total' => 'decimal:2',
        'valid_until' => 'date',
    ];

    public function items()
    {
        return $this->hasMany(QuoteItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withoutGlobalScope('visible')->withTrashed();
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by_id')->withoutGlobalScope('visible')->withTrashed();
    }

    /**
     * Genera el próximo número de presupuesto (PRES-XXXX), considerando también
     * los presupuestos en Papelera (`withTrashed()`) para evitar colisiones de correlatividad.
     */
    public static function nextQuoteNumber(): string
    {
        $last = static::withTrashed()->orderByDesc('id')->lockForUpdate()->value('quote_number');
        if (! $last) {
            return 'PRES-0001';
        }
        if (preg_match('/(\d+)$/', $last, $matches)) {
            $num = (int) $matches[1];
            $len = max(4, strlen($matches[1]));
            $prefix = substr($last, 0, -strlen($matches[1]));
            $candidate = $prefix.str_pad((string) ($num + 1), $len, '0', STR_PAD_LEFT);
            while (static::withTrashed()->where('quote_number', $candidate)->exists()) {
                $num++;
                $candidate = $prefix.str_pad((string) ($num + 1), $len, '0', STR_PAD_LEFT);
            }

            return $candidate;
        }

        $num = 1;
        $candidate = 'PRES-0001';
        while (static::withTrashed()->where('quote_number', $candidate)->exists()) {
            $num++;
            $candidate = 'PRES-'.str_pad((string) $num, 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }
}
