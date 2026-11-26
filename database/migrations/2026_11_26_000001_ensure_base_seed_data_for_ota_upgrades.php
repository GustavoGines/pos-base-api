<?php

use App\Models\Rubro;
use Database\Seeders\ExpenseCategorySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Garantiza de forma idempotente los datos base requeridos por instalaciones que
     * actualizan por OTA desde v1.8.5 o por Parche desde v1.4.4+, sin interferir con
     * suites de pruebas que usan RefreshDatabase.
     */
    public function up(): void
    {
        $now = now();

        // 1. Sembrar categorías de gasto base únicamente si la tabla existe y está completamente vacía
        if (Schema::hasTable('expense_categories') && DB::table('expense_categories')->count() === 0) {
            $rows = [];
            foreach (ExpenseCategorySeeder::DEFAULT_CATEGORIES as $name) {
                $rows[] = [
                    'name' => $name,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            DB::table('expense_categories')->insert($rows);
        }

        // 2. Asegurar claves base de IIBB únicamente en bases ya inicializadas (no contaminar RefreshDatabase vacío)
        if (Schema::hasTable('business_settings') && DB::table('business_settings')->exists()) {
            $defaults = [
                'is_iibb_perception_agent' => '0',
                'default_iibb_perception_rate' => '0.00',
            ];
            foreach ($defaults as $key => $value) {
                if (! DB::table('business_settings')->where('key', $key)->exists()) {
                    DB::table('business_settings')->insert([
                        'key' => $key,
                        'value' => $value,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }

        // 3. Rellenar vertical_type del rubro principal del sistema si quedó en NULL tras migrar desde v1.8.5
        if (Schema::hasTable('rubros') && Schema::hasColumn('rubros', 'vertical_type')) {
            $primaryVertical = 'retail';
            if (Schema::hasTable('business_settings')) {
                $rawType = strtolower(trim((string) (
                    DB::table('business_settings')->where('key', 'license_business_type')->value('value')
                    ?? DB::table('business_settings')->where('key', 'business_type')->value('value')
                    ?? 'retail'
                )));
                if (in_array($rawType, Rubro::VALID_VERTICAL_TYPES, true)) {
                    $primaryVertical = $rawType;
                }
            }

            DB::table('rubros')
                ->where('is_system', true)
                ->where(function ($q) {
                    $q->whereNull('vertical_type')
                        ->orWhere('vertical_type', '');
                })
                ->update([
                    'vertical_type' => $primaryVertical,
                    'updated_at' => $now,
                ]);
        }
    }

    public function down(): void
    {
        // No destructivo por seguridad de datos operativos del comercio.
    }
};
