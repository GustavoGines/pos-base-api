<?php

namespace Tests\Feature;

use App\Models\BusinessSetting;
use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\LicenseSyncService;
use Carbon\Carbon;
use Database\Seeders\ExpenseCategorySeeder;
use Database\Seeders\PaymentMethodSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesSignedLicenseServer;
use Tests\TestCase;

class DemoEnvironmentTest extends TestCase
{
    use FakesSignedLicenseServer;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-25 14:30:00', 'America/Argentina/Buenos_Aires'));
    }

    protected function tearDown(): void
    {
        $backupDir = storage_path('app/private/backups');
        if (is_dir($backupDir)) {
            foreach (['pre_demo_reset_*.sql', 'pre_clean_trial_*.sql'] as $pattern) {
                foreach (glob($backupDir.DIRECTORY_SEPARATOR.$pattern) ?: [] as $file) {
                    @unlink($file);
                }
            }
        }
        Carbon::setTestNow();
        Cache::flush();
        parent::tearDown();
    }

    public static function verticalProvider(): array
    {
        return [
            'retail' => ['retail'],
            'butcher' => ['butcher'],
            'hardware_store' => ['hardware_store'],
            'apparel' => ['apparel'],
            'tech' => ['tech'],
            'general' => ['general'],
        ];
    }

    private function seedActiveTrialLicense(string $businessType = 'retail'): User
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'pin' => Hash::make('1234'),
        ]);

        CashRegister::firstOrCreate(
            ['id' => 1],
            ['name' => 'Caja Principal', 'is_active' => true]
        );
        (new PaymentMethodSeeder)->run();
        (new ExpenseCategorySeeder)->run();

        $this->fakeSignedLicenseServer([
            'status' => 'active',
            'plan' => 'pro',
            'plan_type' => 'saas',
            'is_trial' => true,
            'business_type' => $businessType,
            'server_time' => now()->toIso8601String(),
            'expires_at' => now()->addDays(15)->endOfDay()->toIso8601String(),
            'features' => [
                'fast_pos' => true,
                'z_reports' => true,
                'multi_rubro' => true,
                'quotes_delivery_notes' => true,
                'hardware_calculator' => true,
            ],
        ]);

        app(LicenseSyncService::class)->activateManual('DEMO-KEY-12345');

        BusinessSetting::updateOrCreate(['key' => 'printer_paper_width'], ['value' => '80']);
        BusinessSetting::updateOrCreate(['key' => 'afip_environment'], ['value' => 'testing']);
        BusinessSetting::updateOrCreate(['key' => 'afip_point_of_sale'], ['value' => '5']);

        return $admin;
    }

    public function test_status_detects_fresh_empty_trial_store_and_dismiss_onboarding(): void
    {
        $admin = $this->seedActiveTrialLicense('retail');

        $statusRes = $this->actingAsAdmin($admin)->getJson('/api/system/demo/status');
        $statusRes->assertStatus(200)
            ->assertJson([
                'demo_mode_active' => false,
                'is_trial' => true,
                'is_fresh_empty_store' => true,
                'demo_onboarding_dismissed' => false,
                'business_type' => 'retail',
            ]);

        $dismissRes = $this->actingAsAdmin($admin)->postJson('/api/system/demo/dismiss-onboarding');
        $dismissRes->assertStatus(200)
            ->assertJsonPath('status.demo_onboarding_dismissed', true)
            ->assertJsonPath('status.is_fresh_empty_store', true);
    }

    #[DataProvider('verticalProvider')]
    public function test_vertical_seeds_cleanly_with_dynamic_dates_not_in_future(string $vertical): void
    {
        $admin = $this->seedActiveTrialLicense($vertical);

        $response = $this->actingAsAdmin($admin)->postJson('/api/system/demo/seed');
        $response->assertStatus(200)
            ->assertJsonPath('status.demo_mode_active', true)
            ->assertJsonPath('status.business_type', $vertical);

        $productCount = DB::table('products')->count();
        $saleCount = DB::table('sales')->count();
        $closedShifts = DB::table('cash_shifts')->where('status', 'closed')->count();
        $openShifts = DB::table('cash_shifts')->where('status', 'open')->count();
        $maxSaleCreatedAt = DB::table('sales')->max('created_at');

        $this->assertGreaterThanOrEqual(8, $productCount, "Vertical {$vertical} must seed products");
        $this->assertGreaterThanOrEqual(10, $saleCount, "Vertical {$vertical} must seed sales");
        $this->assertGreaterThanOrEqual(5, $closedShifts, "Vertical {$vertical} must seed historical Z shifts");
        $this->assertSame(1, $openShifts, "Vertical {$vertical} must leave 1 open shift");
        $this->assertNotNull($maxSaleCreatedAt);
        $this->assertLessThanOrEqual(
            now()->timestamp,
            Carbon::parse($maxSaleCreatedAt)->timestamp,
            "Vertical {$vertical} sales must never be in the future"
        );
        $this->assertSame(0, DB::table('electronic_invoices')->count());
        $this->assertSame(
            0,
            DB::table('products')->whereNotNull('price_wholesale')->orWhereNotNull('price_card')->count(),
            "Vertical {$vertical} demo products must leave fixed wholesale/card null so global % applies cleanly"
        );
        $barcodes = DB::table('products')->whereNotNull('barcode')->where('barcode', '!=', '')->pluck('barcode');
        foreach ($barcodes as $bc) {
            $this->assertMatchesRegularExpression(
                '/^\d{8,14}$/',
                (string) $bc,
                "Vertical {$vertical} barcode '{$bc}' must be strictly numeric"
            );
        }
    }

    public function test_seed_guards_reject_non_trial_non_admin_double_seed_and_non_empty_store(): void
    {
        $admin = $this->seedActiveTrialLicense('retail');
        $cashier = User::factory()->create(['role' => 'cashier', 'pin' => Hash::make('5678')]);

        // Cashier cannot seed
        $this->actingAsAdmin($cashier)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ADMIN_ONLY');

        // Non-trial cannot seed
        BusinessSetting::updateOrCreate(['key' => 'license_is_trial'], ['value' => '0']);
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'DEMO_ONLY_FOR_TRIALS');

        // Store with real product cannot seed
        BusinessSetting::updateOrCreate(['key' => 'license_is_trial'], ['value' => '1']);
        Product::create([
            'name' => 'Producto Real Propio',
            'internal_code' => 'REAL-001',
            'cost_price' => 100,
            'selling_price' => 200,
            'stock' => 5,
            'min_stock' => 1,
            'is_active' => true,
        ]);
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'STORE_NOT_EMPTY');

        // Clean product and seed legitimately -> second seed rejects with DEMO_ALREADY_ACTIVE
        DB::table('products')->delete();
        $this->actingAsAdmin($admin)->postJson('/api/system/demo/seed')->assertStatus(200);
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'DEMO_ALREADY_ACTIVE');
    }

    public function test_arca_invoicing_and_contingency_retry_are_blocked_in_both_testing_and_production_during_demo(): void
    {
        $admin = $this->seedActiveTrialLicense('retail');
        $this->actingAsAdmin($admin)->postJson('/api/system/demo/seed')->assertStatus(200);

        $sale = Sale::firstOrFail();

        foreach (['testing', 'production'] as $env) {
            BusinessSetting::updateOrCreate(['key' => 'afip_environment'], ['value' => $env]);

            $res = $this->actingAsAdmin($admin)
                ->postJson("/api/sales/{$sale->id}/invoice", ['voucher_type' => 11]);

            $res->assertStatus(403)
                ->assertJsonPath('error_code', 'DEMO_MODE_ARCA_BLOCKED')
                ->assertJsonPath('success', false);
        }

        $this->assertSame(0, DB::table('electronic_invoices')->count());

        $exitCode = Artisan::call('afip:retry-contingency');
        $this->assertSame(0, $exitCode);
    }

    public function test_settings_update_cannot_forge_demo_flags(): void
    {
        $admin = $this->seedActiveTrialLicense('retail');

        $this->actingAsAdmin($admin)
            ->putJson('/api/settings', [
                'demo_mode_active' => '1',
                'demo_seeded_at' => '2026-01-01T00:00:00Z',
                'demo_onboarding_dismissed' => '1',
                'is_fresh_empty_store' => '0',
                'store_name' => 'Kiosco Mi Barrio',
            ])
            ->assertStatus(200);

        $this->assertSame('0', BusinessSetting::where('key', 'demo_mode_active')->value('value') ?? '0');
        $this->assertNull(BusinessSetting::where('key', 'demo_seeded_at')->value('value'));
        $this->assertSame('Kiosco Mi Barrio', BusinessSetting::where('key', 'store_name')->value('value'));
    }

    public function test_reset_locks_reject_real_store_wrong_pin_bad_text_non_admin_and_fiscal_rows(): void
    {
        $admin = $this->seedActiveTrialLicense('retail');
        $cashier = User::factory()->create(['role' => 'cashier', 'pin' => Hash::make('9999')]);

        // Candado 1: real store without demo_mode_active
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/reset', [
                'admin_pin' => '1234',
                'confirmation_text' => 'LIMPIAR',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'DEMO_MODE_NOT_ACTIVE');

        // Seed demo
        $this->actingAsAdmin($admin)->postJson('/api/system/demo/seed')->assertStatus(200);

        // Candado 2a: non-admin
        $this->actingAsAdmin($cashier)
            ->postJson('/api/system/demo/reset', [
                'admin_pin' => '9999',
                'confirmation_text' => 'LIMPIAR',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ADMIN_ONLY');

        // Candado 2b: wrong confirmation text
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/reset', [
                'admin_pin' => '1234',
                'confirmation_text' => 'BORRAR',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_CONFIRMATION_TEXT');

        // Candado 2c: wrong admin PIN
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/reset', [
                'admin_pin' => '0000',
                'confirmation_text' => 'LIMPIAR',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'INVALID_ADMIN_PIN');

        // Candado 3: fiscal record inserted manually blocks reset
        $sale = Sale::firstOrFail();
        DB::table('electronic_invoices')->insert([
            'sale_id' => $sale->id,
            'voucher_type' => 11,
            'voucher_letter' => 'C',
            'point_of_sale' => 5,
            'voucher_number' => 1,
            'cae' => '74123456789012',
            'cae_expiration' => now()->addDays(10)->toDateString(),
            'doc_type' => 99,
            'doc_number' => '0',
            'net_amount' => 100,
            'iva_amount' => 0,
            'total_amount' => 100,
            'status' => 'authorized',
            'issued_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/reset', [
                'admin_pin' => '1234',
                'confirmation_text' => 'LIMPIAR',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'DEMO_RESET_BLOCKED_FISCAL_DATA');
    }

    public function test_reset_succeeds_even_after_early_conversion_to_paid_lifetime_and_preserves_base_config(): void
    {
        $admin = $this->seedActiveTrialLicense('butcher');
        $cashier = User::factory()->create(['role' => 'cashier', 'name' => 'Cajero Real']);

        $this->actingAsAdmin($admin)->postJson('/api/system/demo/seed')->assertStatus(200);

        $this->assertGreaterThan(0, DB::table('product_batches')->count());
        $this->assertGreaterThan(0, DB::table('sale_item_batch_allocations')->count());
        $this->assertGreaterThan(0, DB::table('third_party_checks')->count());

        // Simular conversión temprana del cliente a Lifetime pago antes de tocar "Limpiar"
        $observedBefore = BusinessSetting::where('key', 'license_max_observed_at')->value('value');
        BusinessSetting::updateOrCreate(['key' => 'license_is_trial'], ['value' => '0']);
        BusinessSetting::updateOrCreate(['key' => 'license_plan_type'], ['value' => 'lifetime']);

        $res = $this->actingAsAdmin($admin)->postJson('/api/system/demo/reset', [
            'admin_pin' => '1234',
            'confirmation_text' => 'limpiar',
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('result.cleaned', true)
            ->assertJsonPath('status.demo_mode_active', false)
            ->assertJsonPath('status.demo_onboarding_dismissed', true);

        $snapshotFile = $res->json('result.snapshot_file');
        $this->assertNotEmpty($snapshotFile);
        $this->assertFileExists(storage_path('app/private/backups/'.$snapshotFile));

        // Tablas operacionales en 0
        foreach ([
            'products',
            'sales',
            'sale_items',
            'sale_payments',
            'cash_shifts',
            'cash_movements',
            'customers',
            'customer_transactions',
            'suppliers',
            'supplier_invoices',
            'supplier_invoice_items',
            'product_batches',
            'sale_item_batch_allocations',
            'third_party_checks',
            'stock_movements',
            'offers',
            'quotes',
            'delivery_notes',
        ] as $table) {
            $this->assertSame(0, DB::table($table)->count(), "Table {$table} should be empty after demo reset");
        }

        // Entidades base preservadas y categorías de gasto re-sembradas
        $this->assertSame(2, User::count());
        $this->assertNotNull(User::find($cashier->id));
        $this->assertNotNull(CashRegister::find(1));
        $this->assertGreaterThan(0, PaymentMethod::count());
        $this->assertGreaterThan(0, ExpenseCategory::count());
        $this->assertSame('80', BusinessSetting::where('key', 'printer_paper_width')->value('value'));
        $this->assertSame('lifetime', BusinessSetting::where('key', 'license_plan_type')->value('value'));
        $this->assertSame($observedBefore, BusinessSetting::where('key', 'license_max_observed_at')->value('value'));
        $this->assertSame('0', BusinessSetting::where('key', 'license_clock_anchor_sale_id')->value('value'));
        $this->assertSame('0', BusinessSetting::where('key', 'license_clock_anchor_shift_id')->value('value'));
    }

    public function test_soft_deleted_products_with_stock_movements_do_not_block_fresh_empty_store_and_seed_purges_trash_topologically(): void
    {
        $admin = $this->seedActiveTrialLicense('hardware_store');

        $trashedProduct = Product::create([
            'name' => 'Producto Borrado Antes de Trial',
            'internal_code' => 'OLD-DEL-001',
            'cost_price' => 500,
            'selling_price' => 900,
            'stock' => 4,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        StockMovement::create([
            'product_id' => $trashedProduct->id,
            'user_id' => $admin->id,
            'type' => 'in',
            'quantity' => 4,
            'notes' => 'Carga inicial previa',
        ]);

        $trashedCustomer = Customer::create([
            'name' => 'Cliente En Papelera',
            'document_type' => 99,
            'document_number' => null,
            'balance' => 0,
        ]);

        $trashedSupplier = Supplier::create([
            'name' => 'Proveedor En Papelera',
            'balance' => 0,
            'is_active' => true,
        ]);

        $trashedProduct->delete();
        $trashedCustomer->delete();
        $trashedSupplier->delete();

        $this->actingAsAdmin($admin)
            ->getJson('/api/system/demo/status')
            ->assertStatus(200)
            ->assertJsonPath('is_fresh_empty_store', true)
            ->assertJsonPath('counts.products', 0)
            ->assertJsonPath('counts.trashed_products', 1);

        $settingsCheck = $this->actingAsAdmin($admin)
            ->getJson('/api/settings')
            ->assertStatus(200);
        $this->assertContains($settingsCheck->json('is_fresh_empty_store'), ['1', true]);

        // El seed purga los remanentes soft-deleted en orden topológico (stock_movements -> products) sin error FK 1451
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(200)
            ->assertJsonPath('status.demo_mode_active', true);

        $this->assertDatabaseMissing('products', ['id' => $trashedProduct->id]);
    }

    public function test_license_sync_transition_from_production_to_trial_resets_demo_onboarding_dismissed(): void
    {
        $admin = $this->seedActiveTrialLicense('hardware_store');

        BusinessSetting::updateOrCreate(['key' => 'license_is_trial'], ['value' => '0']);
        BusinessSetting::updateOrCreate(['key' => 'demo_onboarding_dismissed'], ['value' => '1']);
        BusinessSetting::updateOrCreate(['key' => 'demo_mode_active'], ['value' => '0']);

        $this->fakeSignedLicenseServer([
            'status' => 'active',
            'plan' => 'pro',
            'plan_type' => 'saas',
            'is_trial' => true,
            'business_type' => 'hardware_store',
            'server_time' => now()->toIso8601String(),
            'expires_at' => now()->addDays(30)->endOfDay()->toIso8601String(),
            'features' => [
                'fast_pos' => true,
                'z_reports' => true,
                'multi_rubro' => true,
            ],
        ]);

        app(LicenseSyncService::class)->syncHeartbeat();

        $this->assertSame('0', BusinessSetting::where('key', 'demo_onboarding_dismissed')->value('value'));

        $settingsRes = $this->actingAsAdmin($admin)
            ->getJson('/api/settings')
            ->assertStatus(200)
            ->assertJsonPath('license_is_trial', '1');

        $this->assertContains($settingsRes->json('demo_onboarding_dismissed'), ['0', false]);
        $this->assertContains($settingsRes->json('is_fresh_empty_store'), ['1', true]);
    }

    public function test_prepare_clean_trial_enforces_quadruple_locks_and_cleans_non_fiscal_previous_data_preserving_clock_watermark(): void
    {
        $admin = $this->seedActiveTrialLicense('hardware_store');
        $cashier = User::factory()->create(['role' => 'cashier', 'pin' => Hash::make('9999')]);

        $product = Product::create([
            'name' => 'Producto Previo Notebook',
            'internal_code' => 'NB-001',
            'cost_price' => 1000,
            'selling_price' => 1800,
            'stock' => 10,
            'min_stock' => 1,
            'is_active' => true,
        ]);

        $shift = $this->crearTurnoAbierto(5000.00, $admin);
        $sale = Sale::create([
            'cash_shift_id' => $shift->id,
            'user_id' => $admin->id,
            'total' => 1800,
            'status' => 'completed',
        ]);

        BusinessSetting::updateOrCreate(['key' => 'license_clock_anchor_sale_id'], ['value' => (string) $sale->id]);
        BusinessSetting::updateOrCreate(['key' => 'license_clock_anchor_shift_id'], ['value' => (string) $shift->id]);
        $observedBefore = BusinessSetting::where('key', 'license_max_observed_at')->value('value');

        // /api/system/demo/reset sigue estrictamente bloqueado si demo_mode_active == 0
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/reset', [
                'admin_pin' => '1234',
                'confirmation_text' => 'LIMPIAR',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'DEMO_MODE_NOT_ACTIVE');

        // Candado 1: sólo administradores
        $this->actingAsAdmin($cashier)
            ->postJson('/api/system/demo/prepare-clean-trial', [
                'admin_pin' => '9999',
                'confirmation_text' => 'REINICIAR PRUEBA',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'ADMIN_ONLY');

        // Candado 2: sólo licencias en Modo Prueba (license_is_trial == 1)
        BusinessSetting::updateOrCreate(['key' => 'license_is_trial'], ['value' => '0']);
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/prepare-clean-trial', [
                'admin_pin' => '1234',
                'confirmation_text' => 'REINICIAR PRUEBA',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'DEMO_ONLY_FOR_TRIALS');
        BusinessSetting::updateOrCreate(['key' => 'license_is_trial'], ['value' => '1']);

        // Candado 3a: frase exacta REINICIAR PRUEBA
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/prepare-clean-trial', [
                'admin_pin' => '1234',
                'confirmation_text' => 'LIMPIAR',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'INVALID_CONFIRMATION_TEXT');

        // Candado 3b: PIN de administrador válido
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/prepare-clean-trial', [
                'admin_pin' => '0000',
                'confirmation_text' => 'REINICIAR PRUEBA',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'INVALID_ADMIN_PIN');

        // Candado 4: bloqueo absoluto si existen comprobantes fiscales ARCA
        DB::table('electronic_invoices')->insert([
            'sale_id' => $sale->id,
            'voucher_type' => 11,
            'voucher_letter' => 'C',
            'point_of_sale' => 5,
            'voucher_number' => 1,
            'cae' => '74999999999999',
            'cae_expiration' => now()->addDays(10)->toDateString(),
            'doc_type' => 99,
            'doc_number' => '0',
            'net_amount' => 1800,
            'iva_amount' => 0,
            'total_amount' => 1800,
            'status' => 'authorized',
            'issued_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/prepare-clean-trial', [
                'admin_pin' => '1234',
                'confirmation_text' => 'REINICIAR PRUEBA',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'DEMO_RESET_BLOCKED_FISCAL_DATA');

        DB::table('electronic_invoices')->delete();

        // Ejecución legítima en Modo Prueba sin datos fiscales
        $res = $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/prepare-clean-trial', [
                'admin_pin' => '1234',
                'confirmation_text' => 'reiniciar prueba',
            ]);

        $res->assertStatus(200)
            ->assertJsonPath('result.cleaned', true)
            ->assertJsonPath('status.demo_mode_active', false)
            ->assertJsonPath('status.is_fresh_empty_store', true)
            ->assertJsonPath('status.demo_onboarding_dismissed', false);

        $snapshotFile = $res->json('result.snapshot_file');
        $this->assertStringStartsWith('pre_clean_trial_', (string) $snapshotFile);
        $this->assertFileExists(storage_path('app/private/backups/'.$snapshotFile));

        $this->assertSame(0, DB::table('products')->count());
        $this->assertSame(0, DB::table('sales')->count());
        $this->assertSame(0, DB::table('cash_shifts')->count());
        $this->assertSame(2, User::count());
        $this->assertSame($observedBefore, BusinessSetting::where('key', 'license_max_observed_at')->value('value'));
        $this->assertSame('0', BusinessSetting::where('key', 'license_clock_anchor_sale_id')->value('value'));
        $this->assertSame('0', BusinessSetting::where('key', 'license_clock_anchor_shift_id')->value('value'));
    }

    public function test_quotes_supplier_invoices_and_cash_movements_guard_empty_store_and_purge_trashed_records_before_seed(): void
    {
        $admin = $this->seedActiveTrialLicense('retail');

        // Caso 1: Presupuesto activo PRES-0001 bloquea carga demo en 1 clic (evita colisión 1062 y pérdida de datos)
        $quoteId = DB::table('quotes')->insertGetId([
            'quote_number' => 'PRES-0001',
            'status' => 'pending',
            'subtotal' => 5000,
            'total' => 5000,
            'customer_name' => 'Cliente Presupuesto',
            'valid_until' => now()->addDays(7)->toDateString(),
            'price_list' => 'base',
            'user_id' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)
            ->getJson('/api/settings')
            ->assertStatus(200)
            ->assertJsonPath('is_fresh_empty_store', '0');

        $this->actingAsAdmin($admin)
            ->getJson('/api/system/demo/status')
            ->assertStatus(200)
            ->assertJsonPath('is_fresh_empty_store', false);

        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'STORE_NOT_EMPTY');

        DB::table('quotes')->where('id', $quoteId)->delete();

        // Caso 2: Gasto de caja activo con producto en papelera tampoco debe borrarse en 1 clic sin PIN
        $trashedProduct = Product::create([
            'name' => 'Producto en Papelera',
            'internal_code' => 'TRASH-01',
            'cost_price' => 500,
            'selling_price' => 1000,
            'stock' => 1,
            'min_stock' => 0,
            'is_active' => true,
        ]);
        $trashedProduct->delete();

        $shift = $this->crearTurnoAbierto(1000.00, $admin);
        $movementId = DB::table('cash_movements')->insertGetId([
            'cash_shift_id' => $shift->id,
            'user_id' => $admin->id,
            'type' => 'expense',
            'category' => 'insumos',
            'amount' => 2500,
            'description' => 'Gasto real registrado en prueba',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAsAdmin($admin)
            ->getJson('/api/settings')
            ->assertStatus(200)
            ->assertJsonPath('is_fresh_empty_store', '0');

        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'STORE_NOT_EMPTY');

        // Caso 3: Al enviar el gasto también a la papelera, la tienda queda vacía de datos operativos activos y purga limpio al sembrar
        DB::table('cash_movements')->where('id', $movementId)->update(['deleted_at' => now()]);

        $this->actingAsAdmin($admin)
            ->getJson('/api/settings')
            ->assertStatus(200)
            ->assertJsonPath('is_fresh_empty_store', '1');

        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(200)
            ->assertJsonPath('status.demo_mode_active', true);
    }

    public function test_demo_mode_exposes_libro_iva_examples_without_creating_fiscal_rows_and_restores_tax_condition_on_reset(): void
    {
        $admin = $this->seedActiveTrialLicense('hardware_store');
        BusinessSetting::updateOrCreate(['key' => 'tax_condition'], ['value' => 'Responsable Monotributo']);

        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(200)
            ->assertJsonPath('status.demo_mode_active', true);

        // /api/settings refleja IVA Responsable Inscripto durante el Modo Demo
        $this->actingAsAdmin($admin)
            ->getJson('/api/settings')
            ->assertStatus(200)
            ->assertJsonPath('tax_condition', BusinessSetting::ISSUER_TAX_RESPONSABLE_INSCRIPTO)
            ->assertJsonPath('demo_mode_active', '1');

        // Libro IVA Ventas, Libro IVA Compras y Posición Mensual devuelven ejemplos reales sin tocar electronic_invoices
        $vatSalesRes = $this->actingAsAdmin($admin)
            ->getJson('/api/reports/vat-sales?start_date=2026-11-01&end_date=2026-11-30')
            ->assertStatus(200);

        $this->assertGreaterThanOrEqual(4, $vatSalesRes->json('summary.invoices_count'));
        $this->assertSame(1, $vatSalesRes->json('summary.credit_notes_count'));
        $this->assertGreaterThan(0, (float) $vatSalesRes->json('summary.total_iva'));
        $this->assertGreaterThan(0, (float) $vatSalesRes->json('summary.total_tributes'));
        $this->assertSame(0, DB::table('electronic_invoices')->count());

        $vatPosRes = $this->actingAsAdmin($admin)
            ->getJson('/api/reports/vat-position?month=11&year=2026')
            ->assertStatus(200);

        $this->assertGreaterThan(0, (float) $vatPosRes->json('sales.fiscal_debit'));
        $this->assertGreaterThan(0, (float) $vatPosRes->json('purchases.fiscal_credit'));

        // Al limpiar la Demo, se restaura la condición fiscal previa y Libro IVA Ventas vuelve a vacío
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/reset', [
                'admin_pin' => '1234',
                'confirmation_text' => 'LIMPIAR',
            ])
            ->assertStatus(200)
            ->assertJsonPath('result.cleaned', true);

        $this->actingAsAdmin($admin)
            ->getJson('/api/settings')
            ->assertStatus(200)
            ->assertJsonPath('tax_condition', 'Responsable Monotributo')
            ->assertJsonPath('demo_mode_active', '0');

        $this->actingAsAdmin($admin)
            ->getJson('/api/reports/vat-sales?start_date=2026-11-01&end_date=2026-11-30')
            ->assertStatus(200)
            ->assertJsonPath('summary.vouchers_count', 0);
    }

    #[DataProvider('verticalProvider')]
    public function test_hybrid_offline_webp_photos_rank_featured_items_at_top_of_pos_and_clean_up_on_reset(string $vertical): void
    {
        $admin = $this->seedActiveTrialLicense($vertical);

        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(200)
            ->assertJsonPath('status.demo_mode_active', true);

        $allProducts = Product::query()->get();
        $withPhotos = $allProducts->filter(fn (Product $p) => ! empty($p->image_path));
        $typographic = $allProducts->filter(fn (Product $p) => empty($p->image_path));

        $this->assertGreaterThanOrEqual(13, $withPhotos->count(), "Vertical {$vertical} should hydrate featured studio WebPs + Combo");
        $this->assertGreaterThanOrEqual(8, $typographic->count(), "Vertical {$vertical} should preserve ~40% typographic cards");

        $combo = $allProducts->firstWhere('is_combo', true);
        $this->assertNotNull($combo, "Vertical {$vertical} must include a featured Combo");
        $this->assertNotEmpty($combo->image_path, "Vertical {$vertical} Combo must have a studio photo");

        foreach ($withPhotos as $photoProd) {
            $this->assertStringStartsWith('products/demo/', (string) $photoProd->image_path);
            $this->assertFileExists(storage_path('app/public/'.$photoProd->image_path));
        }

        // Top 10 del listado POS (/api/catalog/products ordena por sales_count DESC) debe mostrar 100% tarjetas con foto
        $posRes = $this->actingAsAdmin($admin)
            ->getJson('/api/catalog/products?per_page=10')
            ->assertStatus(200);
        $rawList = $posRes->json('data') ?? $posRes->json();
        $topTen = collect($rawList)->take(10);
        $this->assertCount(10, $topTen);
        foreach ($topTen as $idx => $item) {
            $this->assertNotEmpty(
                $item['image_url'] ?? $item['image_path'] ?? null,
                "Top POS card #{$idx} ({$item['name']}) in {$vertical} must have a studio photo"
            );
        }

        // LIMPIAR elimina storage/app/public/products/demo pero conserva intacto resources/demo-assets
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/reset', [
                'admin_pin' => '1234',
                'confirmation_text' => 'LIMPIAR',
            ])
            ->assertStatus(200);

        $this->assertDirectoryDoesNotExist(storage_path('app/public/products/demo'));
        $this->assertDirectoryExists(resource_path('demo-assets/products/'.$vertical));

        // Re-seed funciona sin internet regenerando las fotos desde la semilla inmutable
        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(200);
        $this->assertGreaterThanOrEqual(13, Product::whereNotNull('image_path')->count());
    }

    public function test_polirrubro_seeds_all_secondary_business_types_with_coherent_brands_capabilities_and_sales(): void
    {
        $admin = $this->seedActiveTrialLicense('retail');
        BusinessSetting::updateOrCreate(
            ['key' => 'license_secondary_business_types'],
            ['value' => json_encode(['butcher', 'hardware_store', 'tech'])]
        );

        $this->actingAsAdmin($admin)
            ->postJson('/api/system/demo/seed')
            ->assertStatus(200)
            ->assertJsonPath('status.demo_mode_active', true);

        // 3 rubros secundarios x 5 ítems = 15 ítems SEC-* con marcas coherentes, F7 calc_config, pesables y servicio
        $secProducts = Product::where('internal_code', 'LIKE', 'SEC-%')->with('brand')->get();
        $this->assertCount(15, $secProducts);
        $this->assertGreaterThanOrEqual(9, $secProducts->whereNotNull('image_path')->count());
        $this->assertTrue($secProducts->contains(fn (Product $p) => $p->brand?->name === 'Frigorífico Guaraní'));
        $this->assertTrue($secProducts->contains(fn (Product $p) => $p->brand?->name === 'Alba'));
        $this->assertTrue($secProducts->contains(fn (Product $p) => $p->brand?->name === 'Samsung'));
        $this->assertTrue($secProducts->contains(fn (Product $p) => ! empty($p->calc_config)));
        $this->assertTrue($secProducts->contains(fn (Product $p) => (bool) $p->is_service === true));

        // Capacidad de remitos activada por incluir hardware_store como secundario + Presupuesto Polirrubro + Factura con flete
        $this->assertGreaterThan(0, DB::table('delivery_notes')->count());
        $this->assertTrue(DB::table('quotes')->where('notes', 'LIKE', '%Polirrubro%')->exists());
        $this->assertTrue(DB::table('supplier_invoices')->where('freight_amount', '>', 0)->exists());
        $invoicesA = DB::table('supplier_invoices')->where('voucher_letter', 'A')->get();
        foreach ($invoicesA as $inv) {
            $itemsSub = (float) DB::table('supplier_invoice_items')->where('supplier_invoice_id', $inv->id)->sum('subtotal');
            $commercialTotal = round($itemsSub + (float) $inv->freight_amount + (float) $inv->tax_amount - (float) $inv->discount_amount, 2);
            $fiscalTotal = round(
                (float) $inv->net_21 + (float) $inv->iva_21 + (float) $inv->net_105 + (float) $inv->iva_105
                + (float) $inv->net_27 + (float) $inv->iva_27 + (float) $inv->iva_perception + (float) $inv->iibb_perception
                + (float) $inv->non_taxed_amount + (float) $inv->exempt_amount + (float) $inv->internal_taxes,
                2
            );
            $this->assertEqualsWithDelta((float) $inv->amount, $commercialTotal, 0.05);
            $this->assertEqualsWithDelta((float) $inv->amount, $fiscalTotal, 0.05);
        }

        // Reporte de ganancia agrupado por rubro refleja ventas reales en el rubro principal y en los secundarios
        $profitRes = $this->actingAsAdmin($admin)
            ->getJson('/api/reports/sales-by-rubro?start_date=2026-11-01&end_date=2026-11-30')
            ->assertStatus(200);
        $profitGroups = $profitRes->json('data') ?? $profitRes->json();
        $this->assertGreaterThanOrEqual(2, count($profitGroups));
        $this->assertSame(0, DB::table('electronic_invoices')->count());
    }
}
