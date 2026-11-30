<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tablas operativas y de catálogo cubiertas por la Papelera de Reciclaje Empresarial.
     *
     * @var array<int, string>
     */
    private const SOFT_DELETABLE_TABLES = [
        'customers',
        'products',
        'suppliers',
        'supplier_invoices',
        'cash_movements',
        'cash_registers',
        'expense_categories',
        'categories',
        'brands',
        'rubros',
        'offers',
        'quotes',
        'users',
        'payment_methods',
    ];

    /**
     * Tablas que registran el usuario actor de la baja lógica (`deleted_by_id`).
     * (`supplier_invoices` ya posee `deleted_by_id` y `cash_movements` usa `deleted_by`).
     *
     * @var array<int, string>
     */
    private const DELETED_BY_ID_TABLES = [
        'customers',
        'products',
        'suppliers',
        'cash_registers',
        'expense_categories',
        'categories',
        'brands',
        'rubros',
        'offers',
        'quotes',
        'users',
        'payment_methods',
    ];

    /**
     * Índices físicos UNIQUE que bloqueaban recrear registros activos cuando existía un homónimo en Papelera.
     * Se reemplazan de forma 100% idempotente (MySQL 8.0.30 / 8.4.3 / SQLite) por índices simples,
     * delegando la unicidad activa (`WHERE deleted_at IS NULL`) a FormRequests y TrashService.
     *
     * @var array<int, array{table: string, column: string, unique_index: string, normal_index: string}>
     */
    private const UNIQUE_TO_NON_UNIQUE_INDEXES = [
        [
            'table' => 'suppliers',
            'column' => 'cuit',
            'unique_index' => 'suppliers_cuit_unique',
            'normal_index' => 'suppliers_cuit_index',
        ],
        [
            'table' => 'rubros',
            'column' => 'name',
            'unique_index' => 'rubros_name_unique',
            'normal_index' => 'rubros_name_index',
        ],
        [
            'table' => 'payment_methods',
            'column' => 'code',
            'unique_index' => 'payment_methods_code_unique',
            'normal_index' => 'payment_methods_code_index',
        ],
        [
            'table' => 'users',
            'column' => 'email',
            'unique_index' => 'users_email_unique',
            'normal_index' => 'users_email_index',
        ],
        [
            'table' => 'categories',
            'column' => 'name',
            'unique_index' => 'categories_name_unique',
            'normal_index' => 'categories_name_index',
        ],
        [
            'table' => 'brands',
            'column' => 'name',
            'unique_index' => 'brands_name_unique',
            'normal_index' => 'brands_name_index',
        ],
    ];

    public function up(): void
    {
        foreach (self::SOFT_DELETABLE_TABLES as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $needsDeletedAt = ! Schema::hasColumn($tableName, 'deleted_at');
            $needsDeletedById = in_array($tableName, self::DELETED_BY_ID_TABLES, true)
                && ! Schema::hasColumn($tableName, 'deleted_by_id');
            $needsPinLookup = $tableName === 'users' && ! Schema::hasColumn('users', 'pin_lookup');

            if (! $needsDeletedAt && ! $needsDeletedById && ! $needsPinLookup) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($needsDeletedAt, $needsDeletedById, $needsPinLookup) {
                if ($needsPinLookup) {
                    $table->string('pin_lookup', 64)->nullable()->index();
                }
                if ($needsDeletedById) {
                    $table->unsignedBigInteger('deleted_by_id')->nullable()->index();
                }
                if ($needsDeletedAt) {
                    $table->softDeletes();
                }
            });
        }

        foreach (self::UNIQUE_TO_NON_UNIQUE_INDEXES as $spec) {
            $tableName = $spec['table'];
            $column = $spec['column'];
            $uniqueIdx = $spec['unique_index'];
            $normalIdx = $spec['normal_index'];

            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, $column)) {
                continue;
            }

            $hasUnique = Schema::hasIndex($tableName, $uniqueIdx);
            if ($hasUnique) {
                Schema::table($tableName, function (Blueprint $table) use ($uniqueIdx) {
                    $table->dropUnique($uniqueIdx);
                });
            }

            $hasNormal = Schema::hasIndex($tableName, $normalIdx);
            if (! $hasNormal) {
                Schema::table($tableName, function (Blueprint $table) use ($column, $normalIdx) {
                    $table->index($column, $normalIdx);
                });
            }
        }
    }

    public function down(): void
    {
        // Reversión no destructiva para preservar historial en instalaciones productivas.
    }
};
