<?php

namespace Tests\Feature;

use App\Exports\ExpensesAnalysisExport;
use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\CashShift;
use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\Rubro;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceAudit;
use App\Models\User;
use App\Repositories\SalesAnalyticsRepository;
use App\Services\BarcodeService;
use App\Services\CashShiftService;
use App\Services\Reports\ReportExpenseService;
use Database\Seeders\PaymentMethodSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SupplierFreightAndImportV221Test extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('business_settings')->updateOrInsert(
            ['key' => 'app_plan'],
            ['value' => 'premium']
        );

        $this->admin = User::factory()->create([
            'name' => 'Admin v2.2.1',
            'role' => 'admin',
            'pin' => Hash::make('1234'),
        ]);

        Rubro::firstOrCreate(['name' => 'General'], ['is_system' => true]);
    }

    public function test_supplier_invoice_prorates_invoice_and_external_freight_into_landed_cost_and_batches_without_altering_debt_or_iva_and_reverts_cleanly(): void
    {
        $supplier = Supplier::create([
            'name' => 'Distribuidora Mayorista Sur SA',
            'cuit' => '30-71234567-9',
            'balance' => 0,
        ]);

        $prodStandard = Product::create([
            'name' => 'Aceite Girasol 1.5L',
            'internal_code' => 'ACE-01',
            'cost_price' => 1800,
            'base_cost_price' => 1700,
            'supplier_freight_cost' => 100,
            'supplier_freight_mode' => 'per_unit',
            'supplier_freight_raw_value' => 100,
            'selling_price' => 2700,
            'stock' => 5,
            'active' => true,
            'is_sold_by_weight' => false,
            'track_batches' => false,
        ]);

        $prodBatch = Product::create([
            'name' => 'Queso Cremoso Horma',
            'internal_code' => 'QUE-01',
            'cost_price' => 5000,
            'selling_price' => 7500,
            'stock' => 2,
            'active' => true,
            'is_sold_by_weight' => true,
            'unit_type' => 'kg',
            'track_batches' => true,
        ]);

        // Subtotales factura: Aceite 10 x $2.000 = $20.000 (50%) | Queso (2 lotes de 2kg x $5.000) = $20.000 (50%) -> Subtotal = $40.000
        // Flete en factura = $2.000 (entra en deuda del proveedor: total factura = $42.000)
        // Flete transporte externo = $4.000 (NO entra en deuda del proveedor ni IVA, pero suma al costo real)
        // Pool total flete a prorratear = $6.000 -> $3.000 a Aceite (+$300/u => $2.300) y $3.000 a Queso (+$750/kg => $5.750 en ambos lotes)
        $res = $this->actingAsAdmin($this->admin)->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'invoice',
            'invoice_number' => 'A-0002-00009911',
            'voucher_letter' => 'A',
            'point_of_sale' => 2,
            'voucher_number' => 9911,
            'net_21' => 34710.74,
            'iva_21' => 7289.26,
            'affects_vat_book' => true,
            'amount' => 42000,
            'freight_amount' => 2000,
            'prorate_freight' => true,
            'freight_proration_mode' => 'by_subtotal',
            'external_freight_amount' => 4000,
            'items' => [
                [
                    'product_id' => $prodStandard->id,
                    'quantity' => 10,
                    'unit_cost' => 2000,
                    'subtotal' => 20000,
                    'update_price' => true,
                    'new_selling_price' => 3450,
                ],
                [
                    'product_id' => $prodBatch->id,
                    'quantity' => 2,
                    'unit_cost' => 5000,
                    'subtotal' => 10000,
                    'update_price' => true,
                    'new_selling_price' => 8600,
                    'batch_code' => 'LOTE-FLETE-01',
                    'expiration_date' => now()->addDays(20)->format('Y-m-d'),
                ],
                [
                    'product_id' => $prodBatch->id,
                    'quantity' => 2,
                    'unit_cost' => 5000,
                    'subtotal' => 10000,
                    'update_price' => true,
                    'new_selling_price' => 8600,
                    'batch_code' => 'LOTE-FLETE-02',
                    'expiration_date' => now()->addDays(45)->format('Y-m-d'),
                ],
            ],
        ]);

        $res->assertSuccessful();
        $invoiceId = (int) ($res->json('id') ?? $res->json('data.id'));

        // Deuda con proveedor = $42.000 exactos (NO suma los $4.000 del transporte externo)
        $this->assertEquals(42000.0, (float) $supplier->fresh()->balance);

        // Costo y desglose persistido en productos = Costo Lista + Flete Repartido
        $freshStandard = $prodStandard->fresh();
        $this->assertEquals(2300.0, (float) $freshStandard->cost_price);
        $this->assertEquals(2000.0, (float) $freshStandard->base_cost_price);
        $this->assertEquals(300.0, (float) $freshStandard->supplier_freight_cost);
        $this->assertSame('invoice_prorated', $freshStandard->supplier_freight_mode);

        $freshBatch = $prodBatch->fresh();
        $this->assertEquals(5750.0, (float) $freshBatch->cost_price);
        $this->assertEquals(5000.0, (float) $freshBatch->base_cost_price);
        $this->assertEquals(750.0, (float) $freshBatch->supplier_freight_cost);

        // Ambos lotes FEFO reciben el costo real puesto en depósito ($5.750)
        $batch1 = ProductBatch::where('product_id', $prodBatch->id)->where('batch_code', 'LOTE-FLETE-01')->firstOrFail();
        $batch2 = ProductBatch::where('product_id', $prodBatch->id)->where('batch_code', 'LOTE-FLETE-02')->firstOrFail();
        $this->assertEquals(5750.0, (float) $batch1->unit_cost);
        $this->assertEquals(5750.0, (float) $batch2->unit_cost);

        $detail = $this->actingAsAdmin($this->admin)
            ->getJson("/api/supplier-invoices/{$invoiceId}")
            ->assertStatus(200);
        $detail->assertJsonPath('prorate_freight', true)
            ->assertJsonPath('freight_proration_mode', 'by_subtotal')
            ->assertJsonPath('external_freight_amount', 4000);

        $itemsPayload = collect($detail->json('items'));
        $this->assertCount(3, $itemsPayload);
        $aceiteItem = $itemsPayload->firstWhere('product_id', $prodStandard->id);
        $this->assertEquals(300.0, (float) $aceiteItem['freight_per_unit']);
        $this->assertEquals(2300.0, (float) $aceiteItem['landed_unit_cost']);

        // Al anular el comprobante (incluso con 2 lotes del mismo producto), revierte deuda a $0 y restaura costos y desgloses previos exactos
        $this->actingAsAdmin($this->admin)
            ->deleteJson("/api/supplier-invoices/{$invoiceId}", [
                'reason' => 'Prueba reversión limpia multi-lote de flete repartido',
            ])
            ->assertStatus(200);

        $this->assertEquals(0.0, (float) $supplier->fresh()->balance);
        $revertedStandard = $prodStandard->fresh();
        $this->assertEquals(1800.0, (float) $revertedStandard->cost_price);
        $this->assertEquals(1700.0, (float) $revertedStandard->base_cost_price);
        $this->assertEquals(100.0, (float) $revertedStandard->supplier_freight_cost);
        $this->assertEquals(5000.0, (float) $prodBatch->fresh()->cost_price);
        $this->assertNull($prodBatch->fresh()->supplier_freight_cost);
    }

    public function test_catalog_product_persists_freight_breakdown_preserves_on_selling_only_update_and_clears_when_cost_overridden_without_freight(): void
    {
        $createRes = $this->actingAsAdmin($this->admin)->postJson('/api/catalog/products', [
            'name' => 'Pintura Látex Exterior 20L',
            'cost_price' => 70000,
            'base_cost_price' => 67000,
            'supplier_freight_cost' => 3000,
            'supplier_freight_mode' => 'per_unit',
            'supplier_freight_raw_value' => 3000,
            'selling_price' => 93901.64,
            'stock' => 14,
            'active' => true,
            'is_sold_by_weight' => false,
            'unit_type' => 'un',
        ])->assertStatus(201);

        $productId = (int) $createRes->json('id');
        $product = Product::findOrFail($productId);
        $this->assertEquals(70000.0, (float) $product->cost_price);
        $this->assertEquals(67000.0, (float) $product->base_cost_price);
        $this->assertEquals(3000.0, (float) $product->supplier_freight_cost);

        // Si desde POS/Catálogo solo se actualiza el Precio de Venta sin mandar cost_price, el desglose de flete se conserva intacto
        $this->actingAsAdmin($this->admin)->putJson("/api/catalog/products/{$productId}", [
            'selling_price' => 98000,
        ])->assertStatus(200);

        $product->refresh();
        $this->assertEquals(98000.0, (float) $product->selling_price);
        $this->assertEquals(67000.0, (float) $product->base_cost_price);
        $this->assertEquals(3000.0, (float) $product->supplier_freight_cost);

        // Si el usuario cambia manualmente cost_price a $75.000 sin flete (o limpia el flete), el desglose obsoleto se borra
        $this->actingAsAdmin($this->admin)->putJson("/api/catalog/products/{$productId}", [
            'cost_price' => 75000,
        ])->assertStatus(200);

        $product->refresh();
        $this->assertEquals(75000.0, (float) $product->cost_price);
        $this->assertNull($product->base_cost_price);
        $this->assertNull($product->supplier_freight_cost);
    }

    public function test_excel_import_persists_freight_breakdown_preserves_on_unchanged_reimport_and_bulk_cost_scales_and_reverts_breakdown(): void
    {
        $csv = "codigo_interno,nombre,costo,precio,stock,activo\n"
            ."IMP-F01,Pintura Latex 4L,10000,,12,true\n"
            ."IMP-F02,Rodillo Lana 22cm,2000,3500,20,true\n";

        $file = UploadedFile::fake()->createWithContent('lista_proveedor.csv', $csv);

        $this->actingAsAdmin($this->admin)
            ->postJson('/api/catalog/products/import', [
                'file' => $file,
                'freight_percent' => 10,
                'default_margin_percent' => 50,
            ])
            ->assertStatus(200)
            ->assertJsonPath('created_count', 2);

        $p1 = Product::where('internal_code', 'IMP-F01')->firstOrFail();
        $this->assertEquals(11000.0, (float) $p1->cost_price);
        $this->assertEquals(10000.0, (float) $p1->base_cost_price);
        $this->assertEquals(1000.0, (float) $p1->supplier_freight_cost);
        $this->assertEquals(16500.0, (float) $p1->selling_price);

        // Re-importar el Excel exportado (costo ya es 11.000, freight_percent = 0) cambiando solo el nombre: preserva el desglose!
        $reimportCsv = "codigo_interno,nombre,costo,precio,stock,activo\n"
            ."IMP-F01,Pintura Latex 4L Lavable,11000,16500,15,true\n";
        $reimportFile = UploadedFile::fake()->createWithContent('reimport.csv', $reimportCsv);

        $this->actingAsAdmin($this->admin)
            ->postJson('/api/catalog/products/import', [
                'file' => $reimportFile,
                'freight_percent' => 0,
            ])
            ->assertStatus(200);

        $p1->refresh();
        $this->assertSame('Pintura Latex 4L Lavable', $p1->name);
        $this->assertEquals(10000.0, (float) $p1->base_cost_price);
        $this->assertEquals(1000.0, (float) $p1->supplier_freight_cost);

        // Aumento masivo del +20% sobre cost_price escala proporcionalmente base_cost_price (12.000) + supplier_freight_cost (1.200) = 13.200
        $preview = $this->actingAsAdmin($this->admin)->postJson('/api/catalog/products/bulk-price-preview', [
            'percentage' => 20,
            'rounding_rule' => 'none',
            'target_field' => 'cost_price',
            'product_ids' => [$p1->id],
        ])->assertStatus(200);
        $this->assertEquals(13200.0, (float) $preview->json('examples.0.new_price'));

        $this->actingAsAdmin($this->admin)->putJson('/api/catalog/products/bulk-price-update', [
            'percentage' => 20,
            'rounding_rule' => 'none',
            'target_field' => 'cost_price',
            'product_ids' => [$p1->id],
        ])->assertStatus(200);

        $p1->refresh();
        $this->assertEquals(13200.0, (float) $p1->cost_price);
        $this->assertEquals(12000.0, (float) $p1->base_cost_price);
        $this->assertEquals(1200.0, (float) $p1->supplier_freight_cost);

        // Revertir el aumento masivo restaura exactamente 10.000 + 1.000 = 11.000
        $historyId = (int) DB::table('bulk_price_histories')->latest('id')->value('id');
        $this->actingAsAdmin($this->admin)
            ->postJson("/api/catalog/bulk-price-history/{$historyId}/revert")
            ->assertStatus(200);

        $p1->refresh();
        $this->assertEquals(11000.0, (float) $p1->cost_price);
        $this->assertEquals(10000.0, (float) $p1->base_cost_price);
        $this->assertEquals(1000.0, (float) $p1->supplier_freight_cost);
    }

    public function test_freight_capitalized_cash_movement_deducts_z_shift_shows_in_expense_analysis_and_never_double_deducts_in_monthly_balance(): void
    {
        CashRegister::firstOrCreate(['id' => 1], ['name' => 'Caja Principal', 'is_active' => true]);
        (new PaymentMethodSeeder)->run();
        $cashMethod = PaymentMethod::where('code', 'cash')->firstOrFail();

        $shift = CashShift::create([
            'cash_register_id' => 1,
            'user_id' => $this->admin->id,
            'opening_balance' => 50000,
            'status' => 'open',
            'opened_at' => now()->subMinutes(20),
        ]);

        // 1. Registrar pago en efectivo al expreso ($4.000) como freight_capitalized + un gasto operativo real de Luz ($6.000)
        $this->actingAsAdmin($this->admin)->postJson('/api/cash-movements', [
            'type' => 'expense',
            'category' => 'freight_capitalized',
            'description' => 'Pago Expreso Río Negro',
            'payments' => [
                ['method' => 'cash', 'funding_source' => 'cash_register', 'amount' => 4000],
            ],
        ])->assertSuccessful();

        $serviciosCat = ExpenseCategory::create(['name' => 'Servicios', 'is_active' => true]);

        $this->actingAsAdmin($this->admin)->postJson('/api/cash-movements', [
            'type' => 'expense',
            'category' => 'Servicios',
            'expense_category_id' => $serviciosCat->id,
            'description' => 'Factura Luz Local',
            'payments' => [
                ['method' => 'cash', 'funding_source' => 'cash_register', 'amount' => 6000],
            ],
        ])->assertSuccessful();

        // 2. Vender un producto con costo $11.000 (Lista $10.000 + Flete $1.000) a $20.000 en efectivo
        $product = Product::create([
            'name' => 'Taladro Industrial',
            'internal_code' => 'TAL-01',
            'cost_price' => 11000,
            'base_cost_price' => 10000,
            'supplier_freight_cost' => 1000,
            'supplier_freight_mode' => 'per_unit',
            'selling_price' => 20000,
            'stock' => 5,
            'active' => true,
            'is_sold_by_weight' => false,
        ]);

        $this->actingAsAdmin($this->admin)->postJson('/api/pos/sales', [
            'cash_shift_id' => $shift->id,
            'status' => 'completed',
            'total' => 20000,
            'total_surcharge' => 0,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_price' => 20000,
                    'subtotal' => 20000,
                ],
            ],
            'payments' => [
                [
                    'payment_method_id' => $cashMethod->id,
                    'base_amount' => 20000,
                    'surcharge_amount' => 0,
                    'total_amount' => 20000,
                ],
            ],
        ])->assertSuccessful();

        // Arqueo Z: $50.000 apertura + $20.000 venta - $4.000 flete - $6.000 luz = $60.000 esperados en cajón
        $stats = app(CashShiftService::class)->calculateLiveTotals($shift->fresh());
        $this->assertEquals(60000.0, (float) $stats['expected_balance']);

        // Análisis de Gastos: con includeSuppliers=true muestra 'Flete / Transporte (Mercadería)' ($4.000) + 'Servicios' ($6.000) = $10.000
        $expService = app(ReportExpenseService::class);
        $withSuppliers = $expService->getAnalysis([
            'startDate' => now()->subDay()->toDateString(),
            'endDate' => now()->addDay()->toDateString(),
            'includeSuppliers' => true,
            'paymentMethod' => null,
            'minAmount' => null,
            'includeWithdrawals' => true,
            'cashRegisterId' => null,
        ]);
        $this->assertEquals(10000.0, (float) $withSuppliers['total_expenses']);
        $categoriesWith = collect($withSuppliers['by_category'])->pluck('amount', 'category');
        $this->assertEquals(4000.0, (float) $categoriesWith['Flete / Transporte (Mercadería)']);
        $this->assertEquals(6000.0, (float) $categoriesWith['Servicios']);

        // Con includeSuppliers=false oculta 'Flete / Transporte (Mercadería)' dejando solo Gastos Operativos puros ($6.000)
        $withoutSuppliers = $expService->getAnalysis([
            'startDate' => now()->subDay()->toDateString(),
            'endDate' => now()->addDay()->toDateString(),
            'includeSuppliers' => false,
            'paymentMethod' => null,
            'minAmount' => null,
            'includeWithdrawals' => true,
            'cashRegisterId' => null,
        ]);
        $this->assertEquals(6000.0, (float) $withoutSuppliers['total_expenses']);

        // Balance Mensual: NO descuenta dos veces los $4.000 de freight_capitalized!
        // Ingresos = $20.000 | Costo Mercadería = $11.000 (incl. $1.000 flete) | Gastos Operativos = $6.000 | Resultado Neto = $3.000
        $balance = app(SalesAnalyticsRepository::class)->getMonthlyBalance(
            now()->format('Y-m'),
            now()->format('Y-m')
        );
        $this->assertEquals(20000.0, (float) $balance['totals']['total_revenue']);
        $this->assertEquals(11000.0, (float) $balance['totals']['total_cost']);
        $this->assertEquals(1000.0, (float) $balance['totals']['total_freight_in_cost']);
        $this->assertEquals(6000.0, (float) $balance['totals']['total_expenses']);
        $this->assertEquals(3000.0, (float) $balance['totals']['total_profit']);
    }

    public function test_fefo_batch_sale_with_pos_supplier_freight_records_batch_cost_plus_freight_and_numeric_ean13(): void
    {
        // Validar EAN-13 estrictamente numérico incluso con PLU alfanumérico ('HW302', 'SEC-B01')
        $barcodeSvc = app(BarcodeService::class);
        $eanHw = $barcodeSvc->generateInternalEan13('HW302');
        $eanSec = $barcodeSvc->generateInternalEan13('SEC-B01');
        $this->assertMatchesRegularExpression('/^\d{13}$/', $eanHw);
        $this->assertMatchesRegularExpression('/^\d{13}$/', $eanSec);
        $this->assertNotSame($eanHw, $eanSec);

        CashRegister::firstOrCreate(['id' => 1], ['name' => 'Caja Principal', 'is_active' => true]);
        (new PaymentMethodSeeder)->run();
        $cashMethod = PaymentMethod::where('code', 'cash')->firstOrFail();

        $shift = CashShift::create([
            'cash_register_id' => 1,
            'user_id' => $this->admin->id,
            'opening_balance' => 10000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $batchProduct = Product::create([
            'name' => 'Membrana Asfáltica Loteada',
            'internal_code' => 'MEM-01',
            'cost_price' => 25000,
            'selling_price' => 40000,
            'stock' => 4,
            'active' => true,
            'is_sold_by_weight' => false,
            'track_batches' => true,
        ]);

        ProductBatch::create([
            'product_id' => $batchProduct->id,
            'batch_code' => 'LOTE-FEFO-1',
            'source_type' => ProductBatch::SOURCE_PURCHASE,
            'initial_quantity' => 4,
            'remaining_quantity' => 4,
            'unit_cost' => 24000, // Lote más viejo costó $24.000
            'status' => ProductBatch::STATUS_ACTIVE,
            'expiration_date' => now()->addDays(60),
        ]);

        // En POS se carga flete temporal +$2.000/u sobre costo catálogo ($25.000 -> custom_cost_price $27.000)
        // Al deducir el lote FEFO de $24.000, el costo real de esa venta debe ser $24.000 (FEFO) + $2.000 (flete POS) = $26.000!
        $saleRes = $this->actingAsAdmin($this->admin)->postJson('/api/pos/sales', [
            'cash_shift_id' => $shift->id,
            'status' => 'completed',
            'total' => 40000,
            'total_surcharge' => 0,
            'items' => [
                [
                    'product_id' => $batchProduct->id,
                    'quantity' => 1,
                    'unit_price' => 40000,
                    'subtotal' => 40000,
                    'custom_cost_price' => 27000,
                    'supplier_freight_per_unit' => 2000,
                ],
            ],
            'payments' => [
                [
                    'payment_method_id' => $cashMethod->id,
                    'base_amount' => 40000,
                    'surcharge_amount' => 0,
                    'total_amount' => 40000,
                ],
            ],
        ])->assertSuccessful();

        $saleId = (int) ($saleRes->json('sale.id') ?? $saleRes->json('id'));
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $saleId,
            'product_id' => $batchProduct->id,
            'unit_cost_price' => 26000.00,
            'unit_freight_cost' => 2000.00,
        ]);
    }

    public function test_zero_catalog_cost_with_isolated_pos_freight_does_not_fabricate_fake_margin_in_reports(): void
    {
        CashRegister::firstOrCreate(['id' => 1], ['name' => 'Caja Principal', 'is_active' => true]);
        (new PaymentMethodSeeder)->run();
        $cashMethod = PaymentMethod::where('code', 'cash')->firstOrFail();

        $shift = CashShift::create([
            'cash_register_id' => 1,
            'user_id' => $this->admin->id,
            'opening_balance' => 10000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $zeroCostProduct = Product::create([
            'name' => 'Artículo Sin Costo Cargado',
            'internal_code' => 'ZERO-01',
            'cost_price' => 0,
            'selling_price' => 20000,
            'stock' => 10,
            'active' => true,
            'is_sold_by_weight' => false,
        ]);

        $saleRes = $this->actingAsAdmin($this->admin)->postJson('/api/pos/sales', [
            'cash_shift_id' => $shift->id,
            'status' => 'completed',
            'total' => 20000,
            'total_surcharge' => 0,
            'items' => [
                [
                    'product_id' => $zeroCostProduct->id,
                    'quantity' => 1,
                    'unit_price' => 20000,
                    'subtotal' => 20000,
                    'custom_cost_price' => 1500,
                    'supplier_freight_per_unit' => 1500,
                ],
            ],
            'payments' => [
                [
                    'payment_method_id' => $cashMethod->id,
                    'base_amount' => 20000,
                    'surcharge_amount' => 0,
                    'total_amount' => 20000,
                ],
            ],
        ]);

        $saleRes->assertSuccessful();
        $saleId = (int) ($saleRes->json('sale.id') ?? $saleRes->json('id'));

        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $saleId,
            'product_id' => $zeroCostProduct->id,
            'unit_cost_price' => 0.00,
            'unit_freight_cost' => null,
        ]);

        $report = app(SalesAnalyticsRepository::class)->getProfitReport(
            now()->subDay()->format('Y-m-d'),
            now()->addDay()->format('Y-m-d'),
            'category'
        );

        $firstGroup = $report->first();
        $this->assertNotNull($firstGroup);
        $this->assertSame(0, $firstGroup['items_with_cost']);
        $this->assertEquals(0.0, (float) $firstGroup['total_profit']);
    }

    public function test_external_freight_atomic_payment_with_transfer_preserves_payment_method_and_links_invoice(): void
    {
        $supplier = Supplier::create([
            'name' => 'Proveedor Transporte Transferencia SA',
            'cuit' => '30-71998877-6',
            'balance' => 0,
        ]);

        $product = Product::create([
            'name' => 'Cemento Obra 50Kg',
            'internal_code' => 'CEM-TRF-01',
            'cost_price' => 8000,
            'selling_price' => 13500,
            'stock' => 10,
            'active' => true,
            'is_sold_by_weight' => false,
        ]);

        $res = $this->actingAsAdmin($this->admin)->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'invoice',
            'invoice_number' => 'A-0001-00009001',
            'amount' => 80000,
            'freight_amount' => 0,
            'prorate_freight' => false,
            'freight_proration_mode' => 'by_subtotal',
            'external_freight_amount' => 16000,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'transfer',
            'external_freight_funding_source' => 'owner_funds',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 10,
                    'unit_cost' => 8000,
                    'subtotal' => 80000,
                ],
            ],
        ])->assertSuccessful();

        $invoiceId = (int) $res->json('id');
        $invoice = SupplierInvoice::findOrFail($invoiceId);

        $this->assertNotNull($invoice->external_freight_cash_movement_id);
        $this->assertEquals(80000.0, (float) $supplier->fresh()->balance);

        $movement = CashMovement::findOrFail($invoice->external_freight_cash_movement_id);
        $this->assertSame('transfer', $movement->payment_method);
        $this->assertSame('owner_funds', $movement->funding_source);
        $this->assertSame('expense', $movement->type);
        $this->assertSame('freight_capitalized', $movement->category);
        $this->assertEquals(16000.0, (float) $movement->amount);
        $this->assertNull($movement->supplier_id);

        $product->refresh();
        $this->assertEquals(9600.0, (float) $product->cost_price);
        $this->assertEquals(8000.0, (float) $product->base_cost_price);
        $this->assertEquals(1600.0, (float) $product->supplier_freight_cost);
    }

    public function test_external_freight_cash_register_without_open_shift_or_ambiguous_multicaja_rejects_422_and_rolls_back_invoice(): void
    {
        CashRegister::firstOrCreate(['id' => 1], ['name' => 'Caja Principal', 'is_active' => true]);
        CashRegister::firstOrCreate(['id' => 2], ['name' => 'Caja 2', 'is_active' => true]);

        $supplier = Supplier::create([
            'name' => 'Proveedor Rollback Caja Cerrada',
            'cuit' => '30-71445566-1',
            'balance' => 0,
        ]);

        $product = Product::create([
            'name' => 'Pintura Látex 20L',
            'internal_code' => 'PIN-RBK-01',
            'cost_price' => 40000,
            'selling_price' => 65000,
            'stock' => 5,
            'active' => true,
            'is_sold_by_weight' => false,
        ]);

        // 1. Sin ningún turno de caja abierto -> 422 y rollback total (cero factura, cero deuda, cero stock alterado)
        $this->actingAsAdmin($this->admin)->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-NO-SHIFT-01',
            'amount' => 80000,
            'external_freight_amount' => 10000,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'cash',
            'external_freight_funding_source' => 'cash_register',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_cost' => 40000,
                    'subtotal' => 80000,
                ],
            ],
        ])->assertStatus(422);

        $this->assertSame(0, SupplierInvoice::withTrashed()->count());
        $this->assertSame(0, CashMovement::withTrashed()->count());
        $this->assertEquals(0.0, (float) $supplier->fresh()->balance);
        $this->assertEquals(5.0, (float) $product->fresh()->stock);
        $this->assertEquals(40000.0, (float) $product->fresh()->cost_price);

        // 2. Con 2 cajas abiertas simultáneamente sin indicar cash_shift_id ni cash_register_id -> 422 y rollback total
        CashShift::create([
            'cash_register_id' => 1,
            'user_id' => $this->admin->id,
            'opening_balance' => 25000,
            'status' => 'open',
            'opened_at' => now(),
        ]);
        CashShift::create([
            'cash_register_id' => 2,
            'user_id' => $this->admin->id,
            'opening_balance' => 25000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $this->actingAsAdmin($this->admin)->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-MULTICAJA-01',
            'amount' => 80000,
            'external_freight_amount' => 10000,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'cash',
            'external_freight_funding_source' => 'cash_register',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_cost' => 40000,
                    'subtotal' => 80000,
                ],
            ],
        ])->assertStatus(422);

        $this->assertSame(0, SupplierInvoice::withTrashed()->count());
        $this->assertSame(0, CashMovement::withTrashed()->count());
        $this->assertEquals(0.0, (float) $supplier->fresh()->balance);
    }

    public function test_external_freight_lifecycle_update_zeroing_void_no_phantom_z_and_trash_restore(): void
    {
        CashRegister::firstOrCreate(['id' => 1], ['name' => 'Caja Principal', 'is_active' => true]);

        $shift1 = CashShift::create([
            'cash_register_id' => 1,
            'user_id' => $this->admin->id,
            'opening_balance' => 50000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $supplier = Supplier::create([
            'name' => 'Proveedor Ciclo Completo Flete',
            'cuit' => '30-71001122-3',
            'balance' => 0,
        ]);

        $product = Product::create([
            'name' => 'Bolsa Cal Hidratada 25Kg',
            'internal_code' => 'CAL-CIC-01',
            'cost_price' => 4000,
            'selling_price' => 7500,
            'stock' => 10,
            'active' => true,
            'is_sold_by_weight' => false,
        ]);

        // 1. Alta con flete externo $12.000 pagado desde Efectivo Caja
        $createRes = $this->actingAsAdmin($this->admin)->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-CICLO-01',
            'amount' => 40000,
            'external_freight_amount' => 12000,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'cash',
            'external_freight_funding_source' => 'cash_register',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 10,
                    'unit_cost' => 4000,
                    'subtotal' => 40000,
                ],
            ],
        ])->assertSuccessful();

        $invoiceId = (int) $createRes->json('id');
        $shiftSvc = app(CashShiftService::class);
        $this->assertEquals(38000.0, (float) $shiftSvc->calculateLiveTotals($shift1)['expected_balance']);

        // 2. Edición subiendo el transporte externo a $15.000 -> actualiza el mismo movimiento sin duplicar
        $this->actingAsAdmin($this->admin)->putJson("/api/supplier-invoices/{$invoiceId}", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-CICLO-01',
            'amount' => 40000,
            'external_freight_amount' => 15000,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'cash',
            'external_freight_funding_source' => 'cash_register',
            'edit_reason' => 'Ajuste tarifa expreso',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 10,
                    'unit_cost' => 4000,
                    'subtotal' => 40000,
                ],
            ],
        ])->assertSuccessful();

        $this->assertSame(1, CashMovement::count());
        $this->assertEquals(35000.0, (float) $shiftSvc->calculateLiveTotals($shift1)['expected_balance']);

        // 3. Edición bajando transporte externo a $0 -> anula movimiento y limpia vínculo
        $this->actingAsAdmin($this->admin)->putJson("/api/supplier-invoices/{$invoiceId}", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-CICLO-01',
            'amount' => 40000,
            'external_freight_amount' => 0,
            'register_external_freight_payment' => false,
            'edit_reason' => 'Bonificación flete',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 10,
                    'unit_cost' => 4000,
                    'subtotal' => 40000,
                ],
            ],
        ])->assertSuccessful();

        $this->assertSame(0, CashMovement::count());
        $this->assertNull(SupplierInvoice::findOrFail($invoiceId)->external_freight_cash_movement_id);
        $this->assertEquals(50000.0, (float) $shiftSvc->calculateLiveTotals($shift1)['expected_balance']);

        // 4. Edición reactivando transporte externo de $10.000 en Efectivo Caja
        $this->actingAsAdmin($this->admin)->putJson("/api/supplier-invoices/{$invoiceId}", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-CICLO-01',
            'amount' => 40000,
            'external_freight_amount' => 10000,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'cash',
            'external_freight_funding_source' => 'cash_register',
            'edit_reason' => 'Recarga expreso real',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 10,
                    'unit_cost' => 4000,
                    'subtotal' => 40000,
                ],
            ],
        ])->assertSuccessful();

        $this->assertSame(1, CashMovement::count());
        $this->assertEquals(40000.0, (float) $shiftSvc->calculateLiveTotals($shift1)['expected_balance']);

        // 5. Anular / Enviar a Papelera -> CERO egreso fantasma en Caja Z y en Análisis de Gastos
        $this->actingAsAdmin($this->admin)
            ->deleteJson("/api/supplier-invoices/{$invoiceId}", ['reason' => 'Error de carga'])
            ->assertSuccessful();

        $this->assertSame(0, CashMovement::count());
        $this->assertEquals(50000.0, (float) $shiftSvc->calculateLiveTotals($shift1)['expected_balance']);
        $analysisAfterVoid = app(ReportExpenseService::class)->getAnalysis([
            'startDate' => now()->subDay()->toDateString(),
            'endDate' => now()->addDay()->toDateString(),
            'includeSuppliers' => true,
            'paymentMethod' => null,
            'minAmount' => null,
            'includeWithdrawals' => true,
            'cashRegisterId' => null,
        ]);
        $this->assertEquals(0.0, (float) $analysisAfterVoid['total_expenses']);

        // 6. Restaurar desde Papelera con el mismo turno abierto -> restaura el movimiento exacto sin duplicar
        $this->actingAsAdmin($this->admin)
            ->postJson("/api/trash/supplier_invoices/{$invoiceId}/restore")
            ->assertSuccessful();

        $this->assertSame(1, CashMovement::count());
        $this->assertEquals(40000.0, (float) $shiftSvc->calculateLiveTotals($shift1)['expected_balance']);

        // 7. Anular nuevamente, cerrar Turno #1 e intentar restaurar sin turno abierto (422) y luego con Turno #2 abierto
        $this->actingAsAdmin($this->admin)
            ->deleteJson("/api/supplier-invoices/{$invoiceId}", ['reason' => 'Revisión previa a cierre'])
            ->assertSuccessful();
        $closedShift1 = $shiftSvc->closeShift($shift1->id, 50000.0, $this->admin->id);
        $this->assertSame('closed', $closedShift1->status);

        $this->actingAsAdmin($this->admin)
            ->postJson("/api/supplier-invoices/{$invoiceId}/restore")
            ->assertStatus(422);
        $this->assertTrue(SupplierInvoice::withTrashed()->findOrFail($invoiceId)->trashed());

        $shift2 = CashShift::create([
            'cash_register_id' => 1,
            'user_id' => $this->admin->id,
            'opening_balance' => 30000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $this->actingAsAdmin($this->admin)
            ->postJson("/api/trash/supplier_invoices/{$invoiceId}/restore")
            ->assertSuccessful();

        $this->assertSame(1, CashMovement::count());
        $this->assertEquals(50000.0, (float) $closedShift1->fresh()->expected_balance);
        $this->assertEquals(20000.0, (float) $shiftSvc->calculateLiveTotals($shift2)['expected_balance']);
    }

    public function test_fefo_sale_clamps_unit_freight_cost_to_consumed_batch_plus_pos_freight(): void
    {
        CashRegister::firstOrCreate(['id' => 1], ['name' => 'Caja Principal', 'is_active' => true]);
        (new PaymentMethodSeeder)->run();
        $cashMethod = PaymentMethod::where('code', 'cash')->firstOrFail();

        $shift = CashShift::create([
            'cash_register_id' => 1,
            'user_id' => $this->admin->id,
            'opening_balance' => 20000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $supplier = Supplier::create([
            'name' => 'Lácteos FEFO SRL',
            'cuit' => '30-71556677-8',
            'balance' => 0,
        ]);

        $product = Product::create([
            'name' => 'Queso Tybo Horma',
            'internal_code' => 'TYB-FEFO-01',
            'cost_price' => 10000,
            'selling_price' => 22000,
            'stock' => 0,
            'active' => true,
            'is_sold_by_weight' => false,
            'track_batches' => true,
        ]);

        // Compra #1 (Lote viejo SIN flete: costo $10.000, vence en 10 días)
        $this->actingAsAdmin($this->admin)->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-FEFO-1',
            'amount' => 20000,
            'external_freight_amount' => 0,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_cost' => 10000,
                    'subtotal' => 20000,
                    'batch_code' => 'LOT-OLD-NOFREIGHT',
                    'expiration_date' => now()->addDays(10)->toDateString(),
                ],
            ],
        ])->assertSuccessful();

        // Compra #2 (Lote nuevo CON $3.000/u de flete: costo $15.000, vence en 30 días)
        $this->actingAsAdmin($this->admin)->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-FEFO-2',
            'amount' => 24000,
            'external_freight_amount' => 6000,
            'freight_proration_mode' => 'by_quantity',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_cost' => 12000,
                    'subtotal' => 24000,
                    'batch_code' => 'LOT-NEW-FREIGHT',
                    'expiration_date' => now()->addDays(30)->toDateString(),
                ],
            ],
        ])->assertSuccessful();

        $product->refresh();
        $this->assertEquals(15000.0, (float) $product->cost_price);
        $this->assertEquals(3000.0, (float) $product->supplier_freight_cost);

        // Venta #1: 1 u. consume exclusivamente LOT-OLD-NOFREIGHT ($10.000, flete $0) -> unit_freight_cost debe ser NULL, NO $3.000
        $sale1 = $this->actingAsAdmin($this->admin)->postJson('/api/pos/sales', [
            'cash_shift_id' => $shift->id,
            'status' => 'completed',
            'total' => 22000,
            'total_surcharge' => 0,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 1,
                    'unit_price' => 22000,
                    'subtotal' => 22000,
                ],
            ],
            'payments' => [
                [
                    'payment_method_id' => $cashMethod->id,
                    'base_amount' => 22000,
                    'surcharge_amount' => 0,
                    'total_amount' => 22000,
                ],
            ],
        ])->assertSuccessful();

        $sale1Id = (int) ($sale1->json('sale.id') ?? $sale1->json('id'));
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale1Id,
            'product_id' => $product->id,
            'unit_cost_price' => 10000.00,
            'unit_freight_cost' => null,
        ]);

        // Venta #2: 2 u. consumen 1 u. de LOT-OLD ($10.000, flete $0) + 1 u. de LOT-NEW ($15.000, flete $3.000) + $500/u flete POS
        // Costo ponderado = (10.000 + 15.000)/2 + 500 = $13.000; Flete ponderado = (0 + 3.000)/2 + 500 = $2.000
        $sale2 = $this->actingAsAdmin($this->admin)->postJson('/api/pos/sales', [
            'cash_shift_id' => $shift->id,
            'status' => 'completed',
            'total' => 44000,
            'total_surcharge' => 0,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_price' => 22000,
                    'subtotal' => 44000,
                    'custom_cost_price' => 15500, // cost_price catálogo ($15.000) + $500 POS
                    'supplier_freight_per_unit' => 500,
                ],
            ],
            'payments' => [
                [
                    'payment_method_id' => $cashMethod->id,
                    'base_amount' => 44000,
                    'surcharge_amount' => 0,
                    'total_amount' => 44000,
                ],
            ],
        ])->assertSuccessful();

        $sale2Id = (int) ($sale2->json('sale.id') ?? $sale2->json('id'));
        $this->assertDatabaseHas('sale_items', [
            'sale_id' => $sale2Id,
            'product_id' => $product->id,
            'unit_cost_price' => 13000.00,
            'unit_freight_cost' => 2000.00,
        ]);
    }

    public function test_expenses_analysis_export_filters_owner_funds_and_card_in_parity_with_service(): void
    {
        CashMovement::create([
            'cash_shift_id' => null,
            'user_id' => $this->admin->id,
            'amount' => 14500,
            'payment_method' => 'cash',
            'funding_source' => 'owner_funds',
            'type' => 'expense',
            'category' => 'freight_capitalized',
            'description' => 'Flete pagado con Fondos Propios',
        ]);

        CashMovement::create([
            'cash_shift_id' => null,
            'user_id' => $this->admin->id,
            'amount' => 8200,
            'payment_method' => 'card',
            'funding_source' => 'owner_funds',
            'type' => 'expense',
            'category' => 'Insumos',
            'description' => 'Gasto con tarjeta corporativa',
        ]);

        $today = now()->toDateString();

        $ownerExportRows = (new ExpensesAnalysisExport($today, $today, true, 'fondos_propios', null, true))->collection();
        $this->assertCount(2, $ownerExportRows);
        $freightRow = $ownerExportRows->firstWhere('category_name', 'Flete / Transporte (Mercadería)');
        $this->assertNotNull($freightRow);
        $this->assertEquals(14500.0, (float) $freightRow->total_amount);

        $cardExportRows = (new ExpensesAnalysisExport($today, $today, true, 'tarjeta', null, true))->collection();
        $this->assertCount(1, $cardExportRows);
        $this->assertEquals(8200.0, (float) $cardExportRows->first()->total_amount);
    }

    public function test_multi_lot_supplier_invoice_update_preserves_distinct_lots_in_changes_summary(): void
    {
        $supplier = Supplier::create([
            'name' => 'Molinos MultiLote SA',
            'cuit' => '30-71889900-2',
            'balance' => 0,
        ]);

        $product = Product::create([
            'name' => 'Harina 0000 1kg',
            'internal_code' => 'HAR-ML-01',
            'cost_price' => 1000,
            'selling_price' => 1700,
            'stock' => 0,
            'active' => true,
            'is_sold_by_weight' => false,
            'track_batches' => true,
        ]);

        // Alta con 2 lotes del MISMO product_id: LOTE-A (10 u. a $1.000) y LOTE-B (5 u. a $1.100)
        $createRes = $this->actingAsAdmin($this->admin)->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-ML-01',
            'amount' => 15500,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 10,
                    'unit_cost' => 1000,
                    'subtotal' => 10000,
                    'batch_code' => 'LOTE-A',
                    'expiration_date' => now()->addDays(20)->toDateString(),
                ],
                [
                    'product_id' => $product->id,
                    'quantity' => 5,
                    'unit_cost' => 1100,
                    'subtotal' => 5500,
                    'batch_code' => 'LOTE-B',
                    'expiration_date' => now()->addDays(45)->toDateString(),
                ],
            ],
        ])->assertSuccessful();

        $invoiceId = (int) $createRes->json('id');

        // Editar modificando LOTE-A (10 -> 12 u.) y LOTE-B ($1.100 -> $1.200): ningún lote debe pisar al otro
        $this->actingAsAdmin($this->admin)->putJson("/api/supplier-invoices/{$invoiceId}", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-ML-01',
            'amount' => 18000,
            'edit_reason' => 'Ajuste por conteo de ambos lotes',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 12,
                    'unit_cost' => 1000,
                    'subtotal' => 12000,
                    'batch_code' => 'LOTE-A',
                    'expiration_date' => now()->addDays(20)->toDateString(),
                ],
                [
                    'product_id' => $product->id,
                    'quantity' => 5,
                    'unit_cost' => 1200,
                    'subtotal' => 6000,
                    'batch_code' => 'LOTE-B',
                    'expiration_date' => now()->addDays(45)->toDateString(),
                ],
            ],
        ])->assertSuccessful();

        $audit = SupplierInvoiceAudit::where('supplier_invoice_id', $invoiceId)
            ->where('action', 'updated')
            ->latest('id')
            ->firstOrFail();

        $fields = collect($audit->changes_summary)->keyBy('field');
        $this->assertTrue($fields->has('Artículo: Harina 0000 1kg (Lote LOTE-A)'));
        $this->assertTrue($fields->has('Artículo: Harina 0000 1kg (Lote LOTE-B)'));
        $this->assertStringContainsString('12 u.', $fields['Artículo: Harina 0000 1kg (Lote LOTE-A)']['new']);
        $this->assertStringContainsString('1.200,00', $fields['Artículo: Harina 0000 1kg (Lote LOTE-B)']['new']);
    }

    public function test_closed_shift_and_multicaja_freight_anchoring_on_invoice_update(): void
    {
        CashRegister::firstOrCreate(['id' => 1], ['name' => 'Caja 1', 'is_active' => true]);
        CashRegister::firstOrCreate(['id' => 2], ['name' => 'Caja 2', 'is_active' => true]);

        $supplier = Supplier::create([
            'name' => 'Expreso Anclado SA',
            'cuit' => '30-71889900-1',
            'balance' => 0,
        ]);

        $product = Product::create([
            'name' => 'Pintura Látex 20L',
            'internal_code' => 'LAT-20L-ANC',
            'cost_price' => 20000,
            'selling_price' => 35000,
            'stock' => 0,
            'active' => true,
            'is_sold_by_weight' => false,
        ]);

        $shift1 = CashShift::create([
            'cash_register_id' => 1,
            'user_id' => $this->admin->id,
            'opening_balance' => 50000,
            'status' => 'open',
            'opened_at' => now()->subHours(5),
        ]);

        $shiftSvc = app(CashShiftService::class);

        // Parte A: Crear comprobante en Turno #1 con flete externo pagado por Efectivo Caja ($10.000)
        $resA = $this->actingAsAdmin($this->admin)->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-Z-01',
            'amount' => 40000,
            'external_freight_amount' => 10000,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'cash',
            'external_freight_funding_source' => 'cash_register',
            'external_freight_cash_shift_id' => $shift1->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_cost' => 20000,
                    'subtotal' => 40000,
                ],
            ],
        ])->assertSuccessful();

        $invAId = (int) $resA->json('id');
        $movAId = (int) SupplierInvoice::findOrFail($invAId)->external_freight_cash_movement_id;
        $this->assertGreaterThan(0, $movAId);

        // Cerrar Turno #1 ($50.000 - $10.000 = $40.000) y abrir Turno #2 ($30.000)
        $closedShift1 = $shiftSvc->closeShift($shift1->id, 40000.0, $this->admin->id);
        $this->assertEquals(40000.0, (float) $closedShift1->expected_balance);

        $shift2 = CashShift::create([
            'cash_register_id' => 1,
            'user_id' => $this->admin->id,
            'opening_balance' => 30000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        // Editar metadatos/PVP del comprobante sin alterar el flete (aun enviando shift_id ambiental del Turno #2) -> 200 OK
        $this->actingAsAdmin($this->admin)->putJson("/api/supplier-invoices/{$invAId}", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-Z-01-CORR',
            'description' => 'Corrección de número de remito',
            'amount' => 40000,
            'external_freight_amount' => 10000,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'cash',
            'external_freight_funding_source' => 'cash_register',
            'external_freight_cash_shift_id' => $shift2->id,
            'external_freight_cash_register_id' => 1,
            'edit_reason' => 'Error tipográfico en nro remito',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_cost' => 20000,
                    'subtotal' => 40000,
                    'update_price' => true,
                    'new_selling_price' => 38000,
                ],
            ],
        ])->assertSuccessful();

        $movA = CashMovement::findOrFail($movAId);
        $this->assertSame($shift1->id, (int) $movA->cash_shift_id);
        $this->assertSame('REM-Z-01-CORR', $movA->receipt_number);
        $this->assertEquals(40000.0, (float) $closedShift1->fresh()->expected_balance);
        $this->assertEquals(30000.0, (float) $shiftSvc->calculateLiveTotals($shift2)['expected_balance']);

        // Intentar alterar el monto del flete sobre ese mismo turno cerrado -> 422 estricto
        $this->actingAsAdmin($this->admin)->putJson("/api/supplier-invoices/{$invAId}", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-Z-01-CORR',
            'amount' => 40000,
            'external_freight_amount' => 12000,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'cash',
            'external_freight_funding_source' => 'cash_register',
            'external_freight_cash_shift_id' => $shift2->id,
            'edit_reason' => 'Intento inválido sobre Arqueo Z cerrado',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_cost' => 20000,
                    'subtotal' => 40000,
                ],
            ],
        ])->assertStatus(422);

        $this->assertEquals(10000.0, (float) SupplierInvoice::findOrFail($invAId)->external_freight_amount);

        // Parte B: Multi-Caja (Turno abierto en Caja 2 y Turno abierto en Caja 1)
        $shiftCaja2 = CashShift::create([
            'cash_register_id' => 2,
            'user_id' => $this->admin->id,
            'opening_balance' => 60000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $resB = $this->actingAsAdmin($this->admin)->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-CAJA2-01',
            'amount' => 40000,
            'external_freight_amount' => 8000,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'cash',
            'external_freight_funding_source' => 'cash_register',
            'external_freight_cash_shift_id' => $shiftCaja2->id,
            'external_freight_cash_register_id' => 2,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_cost' => 20000,
                    'subtotal' => 40000,
                ],
            ],
        ])->assertSuccessful();

        $invBId = (int) $resB->json('id');
        $movBId = (int) SupplierInvoice::findOrFail($invBId)->external_freight_cash_movement_id;
        $this->assertEquals(52000.0, (float) $shiftSvc->calculateLiveTotals($shiftCaja2)['expected_balance']);
        $this->assertEquals(30000.0, (float) $shiftSvc->calculateLiveTotals($shift2)['expected_balance']);

        // Editar desde Caja 1 (enviando shift_id ambiental de Caja 1) ajustando monto de flete ($8.000 -> $9.500):
        // el movimiento debe permanecer anclado en Caja 2 sin migrar a Caja 1.
        $this->actingAsAdmin($this->admin)->putJson("/api/supplier-invoices/{$invBId}", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-CAJA2-01-EDIT',
            'amount' => 40000,
            'external_freight_amount' => 9500,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'cash',
            'external_freight_funding_source' => 'cash_register',
            'external_freight_cash_shift_id' => $shift2->id,
            'external_freight_cash_register_id' => 1,
            'edit_reason' => 'Ajuste monto guía expreso desde PC Admin',
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_cost' => 20000,
                    'subtotal' => 40000,
                ],
            ],
        ])->assertSuccessful();

        $movB = CashMovement::findOrFail($movBId);
        $this->assertSame($shiftCaja2->id, (int) $movB->cash_shift_id);
        $this->assertEquals(9500.0, (float) $movB->amount);
        $this->assertEquals(50500.0, (float) $shiftSvc->calculateLiveTotals($shiftCaja2)['expected_balance']);
        $this->assertEquals(30000.0, (float) $shiftSvc->calculateLiveTotals($shift2)['expected_balance']);
    }

    public function test_manual_cash_movement_void_unlinks_invoice_and_never_resurrects_on_restore(): void
    {
        CashRegister::firstOrCreate(['id' => 1], ['name' => 'Caja Principal', 'is_active' => true]);

        $shift = CashShift::create([
            'cash_register_id' => 1,
            'user_id' => $this->admin->id,
            'opening_balance' => 50000,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        $supplier = Supplier::create([
            'name' => 'Distribuidora Desvinculada SRL',
            'cuit' => '30-71223344-9',
            'balance' => 0,
        ]);

        $product = Product::create([
            'name' => 'Membrana Asfáltica 4mm',
            'internal_code' => 'MEM-4MM-01',
            'cost_price' => 15000,
            'selling_price' => 28000,
            'stock' => 0,
            'active' => true,
            'is_sold_by_weight' => false,
        ]);

        $shiftSvc = app(CashShiftService::class);

        $createRes = $this->actingAsAdmin($this->admin)->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'delivery_note',
            'invoice_number' => 'REM-VOID-MOV-01',
            'amount' => 30000,
            'external_freight_amount' => 6000,
            'register_external_freight_payment' => true,
            'external_freight_payment_method' => 'cash',
            'external_freight_funding_source' => 'cash_register',
            'external_freight_cash_shift_id' => $shift->id,
            'items' => [
                [
                    'product_id' => $product->id,
                    'quantity' => 2,
                    'unit_cost' => 15000,
                    'subtotal' => 30000,
                ],
            ],
        ])->assertSuccessful();

        $invoiceId = (int) $createRes->json('id');
        $movId = (int) SupplierInvoice::findOrFail($invoiceId)->external_freight_cash_movement_id;
        $this->assertGreaterThan(0, $movId);
        $this->assertEquals(44000.0, (float) $shiftSvc->calculateLiveTotals($shift)['expected_balance']);

        // 1. Anular manualmente el egreso desde el módulo de Caja
        $this->actingAsAdmin($this->admin)
            ->deleteJson("/api/cash-movements/{$movId}")
            ->assertSuccessful();

        $this->assertSame(0, CashMovement::count());
        $this->assertNull(SupplierInvoice::findOrFail($invoiceId)->external_freight_cash_movement_id);
        $this->assertEquals(50000.0, (float) $shiftSvc->calculateLiveTotals($shift)['expected_balance']);

        // 2. Anular el comprobante y restaurarlo desde Papelera -> jamás debe resucitar el movimiento anulado manualmente
        $this->actingAsAdmin($this->admin)
            ->deleteJson("/api/supplier-invoices/{$invoiceId}", ['reason' => 'Prueba papelera'])
            ->assertSuccessful();

        $this->actingAsAdmin($this->admin)
            ->postJson("/api/trash/supplier_invoices/{$invoiceId}/restore")
            ->assertSuccessful();

        $this->assertSame(0, CashMovement::count());
        $this->assertNull(SupplierInvoice::findOrFail($invoiceId)->external_freight_cash_movement_id);
        $this->assertEquals(50000.0, (float) $shiftSvc->calculateLiveTotals($shift)['expected_balance']);
    }
}
