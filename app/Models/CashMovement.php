<?php

namespace App\Models;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use Illuminate\Database\Eloquent\Model;

class CashMovement extends Model
{
    use SchemaSafeSoftDeletes;

    protected $fillable = [
        'cash_shift_id',
        'user_id',
        'authorized_by',
        'deleted_by',
        'supplier_id',
        'check_id',
        'amount',
        'payment_method',
        'funding_source',
        'type',
        'category',
        'expense_category_id',
        'receipt_file_url',
        'description',
        'receipt_number',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    /**
     * Retrocompatibilidad v1.8.5: si cash_shift_id es NULL en BD (movimiento fuera de turno),
     * exponer 0 como entero en JSON para evitar FormatException en clientes legacy que hacen int.parse().
     */
    public function toArray(): array
    {
        $array = parent::toArray();
        if (array_key_exists('cash_shift_id', $array) && $array['cash_shift_id'] === null) {
            $array['cash_shift_id'] = 0;
        }
        if (! isset($array['funding_source']) || $array['funding_source'] === '') {
            $array['funding_source'] = ($array['payment_method'] ?? '') === 'owner_funds'
                ? 'owner_funds'
                : 'cash_register';
        }

        return $array;
    }

    public function cashShift()
    {
        return $this->belongsTo(CashShift::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class)->withoutGlobalScope('visible')->withTrashed();
    }

    public function authorizer()
    {
        return $this->belongsTo(User::class, 'authorized_by')->withoutGlobalScope('visible')->withTrashed();
    }

    public function deletedBy()
    {
        return $this->belongsTo(User::class, 'deleted_by')->withoutGlobalScope('visible')->withTrashed();
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function check()
    {
        return $this->belongsTo(ThirdPartyCheck::class, 'check_id');
    }

    public function expenseCategory()
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id')->withTrashed();
    }
}
