<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (! Schema::hasColumn('products', 'base_cost_price')) {
                    $table->decimal('base_cost_price', 12, 2)->nullable()->after('cost_price');
                }
                if (! Schema::hasColumn('products', 'supplier_freight_cost')) {
                    $table->decimal('supplier_freight_cost', 12, 2)->nullable()->after('base_cost_price');
                }
                if (! Schema::hasColumn('products', 'supplier_freight_mode')) {
                    $table->string('supplier_freight_mode', 24)->nullable()->after('supplier_freight_cost');
                }
                if (! Schema::hasColumn('products', 'supplier_freight_raw_value')) {
                    $table->decimal('supplier_freight_raw_value', 12, 2)->nullable()->after('supplier_freight_mode');
                }
            });
        }

        if (Schema::hasTable('supplier_invoices')) {
            Schema::table('supplier_invoices', function (Blueprint $table) {
                if (! Schema::hasColumn('supplier_invoices', 'prorate_freight')) {
                    $table->boolean('prorate_freight')->default(false)->after('freight_amount');
                }
                if (! Schema::hasColumn('supplier_invoices', 'freight_proration_mode')) {
                    $table->string('freight_proration_mode', 20)->default('by_subtotal')->after('prorate_freight');
                }
                if (! Schema::hasColumn('supplier_invoices', 'external_freight_amount')) {
                    $table->decimal('external_freight_amount', 12, 2)->default(0)->after('freight_proration_mode');
                }
                if (! Schema::hasColumn('supplier_invoices', 'external_freight_cash_movement_id')) {
                    $table->unsignedBigInteger('external_freight_cash_movement_id')
                        ->nullable()
                        ->index('idx_supp_inv_ext_freight_mov')
                        ->after('external_freight_amount');
                }
            });
        }

        if (Schema::hasTable('supplier_invoice_items')) {
            Schema::table('supplier_invoice_items', function (Blueprint $table) {
                if (! Schema::hasColumn('supplier_invoice_items', 'freight_per_unit')) {
                    $table->decimal('freight_per_unit', 12, 2)->default(0)->after('unit_cost');
                }
                if (! Schema::hasColumn('supplier_invoice_items', 'landed_unit_cost')) {
                    $table->decimal('landed_unit_cost', 12, 2)->nullable()->after('freight_per_unit');
                }
                if (! Schema::hasColumn('supplier_invoice_items', 'previous_base_cost')) {
                    $table->decimal('previous_base_cost', 12, 2)->nullable()->after('previous_cost');
                }
                if (! Schema::hasColumn('supplier_invoice_items', 'previous_freight_cost')) {
                    $table->decimal('previous_freight_cost', 12, 2)->nullable()->after('previous_base_cost');
                }
            });
        }

        if (Schema::hasTable('sale_items')) {
            Schema::table('sale_items', function (Blueprint $table) {
                if (! Schema::hasColumn('sale_items', 'unit_freight_cost')) {
                    $table->decimal('unit_freight_cost', 12, 2)->nullable()->after('unit_cost_price');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sale_items') && Schema::hasColumn('sale_items', 'unit_freight_cost')) {
            Schema::table('sale_items', function (Blueprint $table) {
                $table->dropColumn('unit_freight_cost');
            });
        }

        if (Schema::hasTable('supplier_invoice_items')) {
            $dropItems = array_values(array_filter(
                ['freight_per_unit', 'landed_unit_cost', 'previous_base_cost', 'previous_freight_cost'],
                fn (string $col) => Schema::hasColumn('supplier_invoice_items', $col)
            ));
            if (! empty($dropItems)) {
                Schema::table('supplier_invoice_items', function (Blueprint $table) use ($dropItems) {
                    $table->dropColumn($dropItems);
                });
            }
        }

        if (Schema::hasTable('supplier_invoices')) {
            if (Schema::hasIndex('supplier_invoices', 'idx_supp_inv_ext_freight_mov')) {
                Schema::table('supplier_invoices', function (Blueprint $table) {
                    $table->dropIndex('idx_supp_inv_ext_freight_mov');
                });
            }
            $dropInvoices = array_values(array_filter(
                [
                    'prorate_freight',
                    'freight_proration_mode',
                    'external_freight_amount',
                    'external_freight_cash_movement_id',
                ],
                fn (string $col) => Schema::hasColumn('supplier_invoices', $col)
            ));
            if (! empty($dropInvoices)) {
                Schema::table('supplier_invoices', function (Blueprint $table) use ($dropInvoices) {
                    $table->dropColumn($dropInvoices);
                });
            }
        }

        if (Schema::hasTable('products')) {
            $dropProducts = array_values(array_filter(
                ['base_cost_price', 'supplier_freight_cost', 'supplier_freight_mode', 'supplier_freight_raw_value'],
                fn (string $col) => Schema::hasColumn('products', $col)
            ));
            if (! empty($dropProducts)) {
                Schema::table('products', function (Blueprint $table) use ($dropProducts) {
                    $table->dropColumn($dropProducts);
                });
            }
        }
    }
};
