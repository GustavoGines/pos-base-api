<?php

namespace Database\Seeders;

use App\Models\PaymentMethod;
use Illuminate\Database\Seeder;

class PaymentMethodSeeder extends Seeder
{
    public function run(): void
    {
        $methods = [
            [
                'name' => 'Efectivo',
                'code' => 'cash',
                'surcharge_type' => 'none',
                'surcharge_value' => 0,
                'is_cash' => true,
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'name' => 'Tarjeta Débito',
                'code' => 'card_debit',
                'surcharge_type' => 'none',
                'surcharge_value' => 0,
                'is_cash' => false,
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'name' => 'Tarjeta Crédito',
                'code' => 'card_credit',
                'surcharge_type' => 'percent',
                'surcharge_value' => 15,
                'is_cash' => false,
                'is_active' => true,
                'sort_order' => 3,
            ],
            [
                'name' => 'Transferencia',
                'code' => 'transfer',
                'surcharge_type' => 'none',
                'surcharge_value' => 0,
                'is_cash' => false,
                'is_active' => true,
                'sort_order' => 4,
            ],
            [
                'name' => 'Cuenta Corriente',
                'code' => 'cuenta_corriente',
                'surcharge_type' => 'none',
                'surcharge_value' => 0,
                'is_cash' => false,
                'is_active' => true,
                'sort_order' => 5,
            ],
            [
                'name' => 'Mercado Pago QR',
                'code' => 'mercadopago_qr',
                'surcharge_type' => 'none',
                'surcharge_value' => 0,
                'is_cash' => false,
                'is_active' => true,
                'sort_order' => 6,
            ],
            [
                'name' => 'Mercado Pago Point',
                'code' => 'mercadopago_point',
                'surcharge_type' => 'none',
                'surcharge_value' => 0,
                'is_cash' => false,
                'is_active' => true,
                'sort_order' => 7,
            ],
        ];

        foreach ($methods as $method) {
            $existing = PaymentMethod::withTrashed()->where('code', $method['code'])->first();
            if ($existing) {
                if ($existing->trashed()) {
                    $existing->restore();
                    $existing->update(['is_active' => true]);
                }
            } else {
                PaymentMethod::create($method);
            }
        }
    }
}
