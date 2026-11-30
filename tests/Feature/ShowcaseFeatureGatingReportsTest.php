<?php

namespace Tests\Feature;

use App\Models\BusinessSetting;
use App\Models\CashMovement;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ShowcaseFeatureGatingReportsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->actingAsAdmin($this->admin);
    }

    private function configureBasicLicense(): void
    {
        BusinessSetting::updateOrCreate(['key' => 'app_plan'], ['value' => 'basic']);
        BusinessSetting::updateOrCreate(
            ['key' => 'license_features_dict'],
            ['value' => json_encode([
                'fast_pos' => true,
                'z_reports' => true,
                'mercadopago_qr' => true,
                'arca_afip' => true,
                'mobile_app' => true,
                'advanced_reports' => false,
                'suppliers' => false,
                'expenses' => false,
                'current_accounts' => false,
                'multi_rubro' => false,
            ])]
        );
    }

    private function configurePremiumLicense(): void
    {
        BusinessSetting::updateOrCreate(['key' => 'app_plan'], ['value' => 'premium']);
        BusinessSetting::updateOrCreate(
            ['key' => 'license_features_dict'],
            ['value' => json_encode([
                'fast_pos' => true,
                'z_reports' => true,
                'mercadopago_qr' => true,
                'arca_afip' => true,
                'mobile_app' => true,
                'advanced_reports' => true,
                'suppliers' => true,
                'expenses' => true,
                'current_accounts' => true,
                'multi_rubro' => true,
            ])]
        );
    }

    public function test_basic_plan_allows_general_reports_monthly_balance_and_vat_sales_including_exports(): void
    {
        $this->configureBasicLicense();

        $allowedEndpoints = [
            '/api/reports/sales-by-category?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/sales-by-category/export?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/sales-by-category/pdf?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/sales-by-brand?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/monthly-balance?start_month=2026-11&end_month=2026-11',
            '/api/reports/monthly-balance/export?start_month=2026-11&end_month=2026-11',
            '/api/reports/monthly-balance/pdf?start_month=2026-11&end_month=2026-11',
            '/api/reports/vat-sales?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/vat-sales/export?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/vat-sales/pdf?start_date=2026-11-01&end_date=2026-11-30',
        ];

        foreach ($allowedEndpoints as $uri) {
            $this->get($uri)->assertStatus(200);
        }
    }

    public function test_basic_plan_blocks_premium_module_reports_and_vat_purchases_position(): void
    {
        $this->configureBasicLicense();

        $multiRubroRoutes = [
            '/api/reports/sales-by-rubro?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/sales-by-rubro/export?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/sales-by-rubro/pdf?start_date=2026-11-01&end_date=2026-11-30',
        ];

        foreach ($multiRubroRoutes as $uri) {
            $this->getJson($uri)
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'FEATURE_NOT_LICENSED')
                ->assertJsonPath('required', 'multi_rubro');
        }

        $supplierGatedRoutes = [
            '/api/reports/vat-purchases?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/vat-purchases/export?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/vat-purchases/pdf?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/vat-position?month=11&year=2026',
        ];

        foreach ($supplierGatedRoutes as $uri) {
            $this->getJson($uri)
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'FEATURE_NOT_LICENSED')
                ->assertJsonPath('required', 'suppliers');
        }

        foreach ([
            '/api/reports/expenses-analysis?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/expenses-analysis/export?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/expenses-analysis/pdf?start_date=2026-11-01&end_date=2026-11-30',
        ] as $uri) {
            $this->getJson($uri)
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'FEATURE_NOT_LICENSED')
                ->assertJsonPath('required', 'expenses');
        }

        $this->getJson('/api/reports/internal-consumption?start_date=2026-11-01&end_date=2026-11-30')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'FEATURE_NOT_LICENSED')
            ->assertJsonPath('required', 'current_accounts');
    }

    public function test_premium_plan_allows_all_reports_exports_and_vat_endpoints(): void
    {
        $this->configurePremiumLicense();

        $endpoints = [
            '/api/reports/sales-by-category/export?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/sales-by-category/pdf?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/monthly-balance?start_month=2026-11&end_month=2026-11',
            '/api/reports/monthly-balance/export?start_month=2026-11&end_month=2026-11',
            '/api/reports/monthly-balance/pdf?start_month=2026-11&end_month=2026-11',
            '/api/reports/vat-sales/export?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/vat-sales/pdf?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/vat-purchases?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/vat-purchases/export?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/vat-purchases/pdf?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/vat-position?month=11&year=2026',
            '/api/reports/expenses-analysis?start_date=2026-11-01&end_date=2026-11-30',
            '/api/reports/internal-consumption?start_date=2026-11-01&end_date=2026-11-30',
        ];

        foreach ($endpoints as $uri) {
            $this->get($uri)->assertStatus(200);
        }
    }

    public function test_basic_plan_blocks_cash_movements_and_delivery_notes_while_allowing_close_shift_and_sale_void(): void
    {
        $this->configureBasicLicense();
        $this->admin->update(['pin' => Hash::make('1234')]);

        $shift = $this->crearTurnoAbierto(1000.00, $this->admin);
        $cashMethod = $this->crearMetodoEfectivo();
        $product = Product::create([
            'name' => 'Producto Básico Test',
            'internal_code' => 'BAS-001',
            'cost_price' => 50,
            'selling_price' => 100,
            'stock' => 20,
        ]);

        // 1. Billetera / Movimientos de Caja bloqueados con 403 en Básico
        $this->getJson('/api/cash-movements')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'FEATURE_NOT_LICENSED')
            ->assertJsonPath('required', 'expenses');

        $this->postJson('/api/cash-movements', [
            'type' => 'expense',
            'description' => 'Compra de artículos de limpieza',
            'payments' => [
                ['amount' => 100, 'payment_method' => 'cash'],
            ],
        ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'FEATURE_NOT_LICENSED')
            ->assertJsonPath('required', 'expenses');

        // 2. Remitos / Logística bloqueados con 403 en Básico Retail
        $this->getJson('/api/delivery-notes')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'FEATURE_NOT_LICENSED')
            ->assertJsonPath('required', 'logistics');

        // 3. Procesar venta, anular venta y cerrar turno (Cierre Z) siguen operando en Básico sin 403
        $saleResp = $this->postJson('/api/pos/sales', [
            'cash_shift_id' => $shift->id,
            'total' => 200,
            'total_surcharge' => 0,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_price' => 100,
                    'subtotal' => 200,
                ],
            ],
            'payments' => [
                [
                    'payment_method_id' => $cashMethod->id,
                    'base_amount' => 200,
                    'surcharge_amount' => 0,
                    'total_amount' => 200,
                ],
            ],
        ])->assertCreated();

        $saleId = $saleResp->json('sale.id');

        $this->postJson("/api/sales/{$saleId}/void", [
            'reason' => 'Anulación de prueba Plan Básico',
        ])->assertStatus(200);

        $this->postJson("/api/shifts/{$shift->id}/close", [
            'actual_balance' => 1000.00,
            'pin' => '1234',
        ])->assertStatus(200);
    }

    public function test_basic_hardware_store_allows_delivery_notes_while_blocking_cash_movements(): void
    {
        BusinessSetting::updateOrCreate(['key' => 'app_plan'], ['value' => 'basic']);
        BusinessSetting::updateOrCreate(['key' => 'license_business_type'], ['value' => 'hardware_store']);
        BusinessSetting::updateOrCreate(
            ['key' => 'license_features_dict'],
            ['value' => json_encode([
                'fast_pos' => true,
                'z_reports' => true,
                'quotes' => true,
                'logistics' => true,
                'multiple_prices' => true,
                'expenses' => false,
                'suppliers' => false,
                'current_accounts' => false,
                'advanced_reports' => false,
            ])]
        );

        $this->getJson('/api/delivery-notes')->assertStatus(200);
        $this->getJson('/api/cash-movements')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'FEATURE_NOT_LICENSED')
            ->assertJsonPath('required', 'expenses');
    }

    public function test_monthly_balance_segments_basic_gross_profit_vs_premium_operating_expenses_without_cache_collision(): void
    {
        $shift = $this->crearTurnoAbierto(1000.00, $this->admin);
        $cashMethod = $this->crearMetodoEfectivo();
        $product = Product::create([
            'name' => 'Taladro Percutor',
            'internal_code' => 'FER-900',
            'cost_price' => 600,
            'selling_price' => 1000,
            'stock' => 10,
        ]);

        $this->configurePremiumLicense();
        $this->postJson('/api/pos/sales', [
            'cash_shift_id' => $shift->id,
            'total' => 2000,
            'total_surcharge' => 0,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_price' => 1000,
                    'subtotal' => 2000,
                ],
            ],
            'payments' => [
                [
                    'payment_method_id' => $cashMethod->id,
                    'base_amount' => 2000,
                    'surcharge_amount' => 0,
                    'total_amount' => 2000,
                ],
            ],
        ])->assertCreated();

        CashMovement::create([
            'cash_shift_id' => $shift->id,
            'user_id' => $this->admin->id,
            'amount' => 300,
            'payment_method' => 'cash',
            'funding_source' => 'cash_register',
            'type' => 'expense',
            'category' => 'Servicios',
            'description' => 'Factura de luz local',
        ]);

        $ym = now()->format('Y-m');

        // 1. En Plan Básico (expenses = false): muestra Ganancia Bruta Real sin descontar gastos operativos
        $this->configureBasicLicense();
        $basicRes = $this->getJson("/api/reports/monthly-balance?start_month={$ym}&end_month={$ym}")
            ->assertStatus(200)
            ->assertJsonPath('expenses_included', false);

        $this->assertEquals(2000.0, (float) $basicRes->json('totals.total_revenue'));
        $this->assertEquals(1200.0, (float) $basicRes->json('totals.total_cost'));
        $this->assertEquals(800.0, (float) $basicRes->json('totals.gross_profit'));
        $this->assertEquals(0.0, (float) $basicRes->json('totals.total_expenses'));
        $this->assertEquals(1200.0, (float) $basicRes->json('totals.total_outflows'));
        $this->assertEquals(800.0, (float) $basicRes->json('totals.total_profit'));

        $this->get("/api/reports/monthly-balance/export?start_month={$ym}&end_month={$ym}")->assertStatus(200);
        $this->get("/api/reports/monthly-balance/pdf?start_month={$ym}&end_month={$ym}")->assertStatus(200);

        // 2. En Plan Premium (expenses = true): sin flush manual, la clave exp1 separa caché y descuenta gastos
        $this->configurePremiumLicense();
        $premiumRes = $this->getJson("/api/reports/monthly-balance?start_month={$ym}&end_month={$ym}")
            ->assertStatus(200)
            ->assertJsonPath('expenses_included', true);

        $this->assertEquals(2000.0, (float) $premiumRes->json('totals.total_revenue'));
        $this->assertEquals(1200.0, (float) $premiumRes->json('totals.total_cost'));
        $this->assertEquals(800.0, (float) $premiumRes->json('totals.gross_profit'));
        $this->assertEquals(300.0, (float) $premiumRes->json('totals.total_expenses'));
        $this->assertEquals(1500.0, (float) $premiumRes->json('totals.total_outflows'));
        $this->assertEquals(500.0, (float) $premiumRes->json('totals.total_profit'));

        $this->get("/api/reports/monthly-balance/export?start_month={$ym}&end_month={$ym}")->assertStatus(200);
        $this->get("/api/reports/monthly-balance/pdf?start_month={$ym}&end_month={$ym}")->assertStatus(200);
    }
}
