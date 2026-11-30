<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\BulkPriceHistory;
use App\Models\BulkPriceHistoryItem;
use App\Models\BusinessSetting;
use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\CashShift;
use App\Models\Category;
use App\Models\Concerns\SchemaSafeSoftDeletes;
use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\ExpenseCategory;
use App\Models\Offer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Rubro;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use Database\Seeders\UserSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TrashTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create([
            'role' => 'admin',
            'pin' => Hash::make('1234'),
            'pin_lookup' => User::computePinLookup('1234'),
        ]);
        $this->actingAsAdmin($this->admin);
    }

    public function test_tr01_list_trashed_products()
    {
        $product1 = Product::create(['name' => 'P1', 'internal_code' => 'T01', 'cost_price' => 10, 'selling_price' => 20]);
        Product::create(['name' => 'P2', 'internal_code' => 'T02', 'cost_price' => 10, 'selling_price' => 20]);

        $product1->delete();

        $response = $this->getJson('/api/trash/products');
        $response->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $product1->id)
            ->assertJsonPath('data.0.can_force_delete', true)
            ->assertJsonPath('data.0.can_restore', true);
    }

    public function test_tr02_restore_product()
    {
        $product = Product::create(['name' => 'P1', 'internal_code' => 'T03', 'cost_price' => 10, 'selling_price' => 20]);
        $product->delete();

        $this->assertSoftDeleted('products', ['id' => $product->id]);

        $response = $this->postJson("/api/trash/products/{$product->id}/restore");
        $response->assertStatus(200);

        $this->assertNotSoftDeleted('products', ['id' => $product->id]);
    }

    public function test_tr03_force_delete_product()
    {
        $product = Product::create(['name' => 'P1', 'internal_code' => 'T04', 'cost_price' => 10, 'selling_price' => 20]);
        $product->delete();

        $response = $this->deleteJson("/api/trash/products/{$product->id}/force");
        $response->assertStatus(200);

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_tr04_restore_customer()
    {
        $customer = Customer::create(['name' => 'C1', 'document_number' => '99912']);
        $customer->delete();

        $this->assertSoftDeleted('customers', ['id' => $customer->id]);

        $response = $this->postJson("/api/trash/customers/{$customer->id}/restore");
        $response->assertStatus(200);

        $this->assertNotSoftDeleted('customers', ['id' => $customer->id]);
    }

    public function test_tr05_restore_customer_allows_multiple_null_documents_but_blocks_active_duplicate_dni()
    {
        Customer::create(['name' => 'Activo Sin Doc', 'document_number' => null]);

        $trashedSinDoc = Customer::create(['name' => 'Borrado Sin Doc', 'document_number' => null]);
        $trashedSinDoc->delete();

        $this->postJson("/api/trash/customers/{$trashedSinDoc->id}/restore")
            ->assertStatus(200);
        $this->assertNotSoftDeleted('customers', ['id' => $trashedSinDoc->id]);

        $activeWithDni = Customer::create(['name' => 'Activo Con DNI', 'document_number' => '38452190']);
        $trashedSameDni = Customer::create(['name' => 'Duplicado Borrado', 'document_number' => '38452190']);
        $trashedSameDni->delete();

        $this->postJson("/api/trash/customers/{$trashedSameDni->id}/restore")
            ->assertStatus(422);
        $this->assertSoftDeleted('customers', ['id' => $trashedSameDni->id]);
        $this->assertNotSoftDeleted('customers', ['id' => $activeWithDni->id]);
    }

    public function test_tr06_summary_counts_all_14_categories_and_excludes_cash_movements_from_restorable_total()
    {
        $product = Product::create(['name' => 'Prod Sum', 'internal_code' => 'SUM01', 'cost_price' => 5, 'selling_price' => 10]);
        $product->delete();

        $cat = Category::create(['name' => 'Cat Sum']);
        $cat->delete();

        $brand = Brand::create(['name' => 'Brand Sum']);
        $brand->delete();

        $rubro = Rubro::create(['name' => 'Rubro Sum', 'is_system' => false, 'vertical_type' => 'retail']);
        $rubro->delete();

        $offer = Offer::create(['name' => 'Promo Sum', 'type' => 'percentage', 'discount_percentage' => 10, 'period_type' => 'daily']);
        $offer->delete();

        $quote = Quote::create(['quote_number' => 'PRES-9001', 'status' => 'pending', 'subtotal' => 50, 'total' => 50]);
        $quote->delete();

        $reg = CashRegister::create(['name' => 'Caja 2', 'is_active' => false]);
        $reg->delete();

        $expCat = ExpenseCategory::create(['name' => 'Gasto Sum', 'is_active' => true]);
        $expCat->delete();

        $pm = PaymentMethod::create([
            'name' => 'Billetera X',
            'code' => 'wallet_x',
            'surcharge_type' => 'none',
            'surcharge_value' => 0,
            'is_cash' => false,
            'is_active' => false,
        ]);
        $pm->delete();

        $emp = User::factory()->create(['name' => 'Cajero Borrado', 'role' => 'cashier']);
        $emp->delete();

        $regMain = CashRegister::firstOrCreate(['id' => 1], ['name' => 'Caja Principal', 'is_active' => true]);
        $shift = CashShift::create([
            'cash_register_id' => $regMain->id,
            'user_id' => $this->admin->id,
            'opening_balance' => 100,
            'status' => 'open',
            'opened_at' => now(),
        ]);
        $mov = CashMovement::create([
            'cash_shift_id' => $shift->id,
            'user_id' => $this->admin->id,
            'amount' => 25,
            'payment_method' => 'cash',
            'type' => 'expense',
            'category' => 'Varios',
            'description' => 'Anulado',
        ]);
        $mov->delete();

        $summary = $this->getJson('/api/trash/summary')
            ->assertStatus(200)
            ->json();

        $this->assertSame(1, $summary['counts']['products']);
        $this->assertSame(1, $summary['counts']['categories']);
        $this->assertSame(1, $summary['counts']['brands']);
        $this->assertSame(1, $summary['counts']['rubros']);
        $this->assertSame(1, $summary['counts']['offers']);
        $this->assertSame(1, $summary['counts']['quotes']);
        $this->assertSame(1, $summary['counts']['cash_registers']);
        $this->assertSame(1, $summary['counts']['expense_categories']);
        $this->assertSame(1, $summary['counts']['payment_methods']);
        $this->assertSame(1, $summary['counts']['users']);
        $this->assertSame(1, $summary['counts']['cash_movements']);
        $this->assertSame(11, $summary['total']);
        $this->assertSame(10, $summary['restorable_total']);
    }

    public function test_tr07_restore_all_topological_order_restores_parents_and_reports_collisions()
    {
        BusinessSetting::updateOrCreate(
            ['key' => 'license_features_dict'],
            ['value' => json_encode(['multi_rubro' => true, 'suppliers' => true])]
        );

        $rubro = Rubro::create(['name' => 'Ferretería Test', 'vertical_type' => 'hardware_store', 'is_system' => false]);
        $category = Category::create(['name' => 'Bulonería', 'rubro_id' => $rubro->id]);
        $brand = Brand::create(['name' => 'Bremen']);
        $supplier = Supplier::create(['name' => 'Mayorista Sur', 'cuit' => '30-71234567-9', 'balance' => 0]);

        $productOk = Product::create([
            'name' => 'Tornillo Hexagonal',
            'barcode' => '7791111222233',
            'internal_code' => 'TOR01',
            'cost_price' => 100,
            'selling_price' => 200,
            'stock' => 0,
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'supplier_id' => $supplier->id,
        ]);

        // Crear comprobante de proveedor y anularlo a papelera
        $storeInv = $this->postJson("/api/suppliers/{$supplier->id}/invoices", [
            'type' => 'invoice',
            'invoice_number' => '0001-00001234',
            'amount' => 1000,
            'issue_date' => now()->toDateString(),
            'items' => [
                [
                    'product_id' => $productOk->id,
                    'quantity' => 10,
                    'unit_cost' => 100,
                    'subtotal' => 1000,
                ],
            ],
        ])->assertStatus(200);
        $invoiceId = $storeInv->json('id');

        $this->deleteJson("/api/supplier-invoices/{$invoiceId}", ['reason' => 'Error de carga'])->assertStatus(200);
        $this->assertEquals(0.0, (float) $productOk->fresh()->stock);
        $this->assertEquals(0.0, (float) $supplier->fresh()->balance);

        // Enviar jerarquía entera a papelera en orden hijo -> padre
        $productOk->delete();
        $supplier->delete();
        $brand->delete();
        $category->delete();
        $rubro->delete();

        // Crear colisión deliberada de código de barras y de CUIT de otro proveedor
        $trashedCollisionProd = Product::create([
            'name' => 'Producto Duplicado En Papelera',
            'barcode' => '7799999888877',
            'internal_code' => 'DUP01',
            'cost_price' => 10,
            'selling_price' => 20,
        ]);
        $trashedCollisionProd->delete();

        Product::create([
            'name' => 'Producto Activo Con Mismo EAN',
            'barcode' => '7799999888877',
            'internal_code' => 'ACT01',
            'cost_price' => 10,
            'selling_price' => 20,
        ]);

        $trashedCollisionSup = Supplier::create(['name' => 'Prov Duplicado', 'cuit' => '30-99999999-1']);
        $trashedCollisionSup->delete();
        Supplier::create(['name' => 'Prov Activo Mismo CUIT', 'cuit' => '30-99999999-1']);

        // Ejecutar Restaurar Todo
        $res = $this->postJson('/api/trash/restore-all', ['model' => 'all'])
            ->assertStatus(200)
            ->json();

        $this->assertSame(6, $res['processed_count']);
        $this->assertSame(2, $res['skipped_count']);
        $this->assertCount(2, $res['skipped_details']);

        $this->assertNotSoftDeleted('rubros', ['id' => $rubro->id]);
        $this->assertNotSoftDeleted('categories', ['id' => $category->id]);
        $this->assertNotSoftDeleted('brands', ['id' => $brand->id]);
        $this->assertNotSoftDeleted('suppliers', ['id' => $supplier->id]);
        $this->assertNotSoftDeleted('products', ['id' => $productOk->id]);
        $this->assertNotSoftDeleted('supplier_invoices', ['id' => $invoiceId]);

        // La factura restaurada reaplicó stock y deuda sobre padres ya restaurados
        $this->assertEquals(10.0, (float) $productOk->fresh()->stock);
        $this->assertEquals(1000.0, (float) $supplier->fresh()->balance);

        // Los registros en colisión permanecen en papelera sin romper el lote
        $this->assertSoftDeleted('products', ['id' => $trashedCollisionProd->id]);
        $this->assertSoftDeleted('suppliers', ['id' => $trashedCollisionSup->id]);
    }

    public function test_tr08_accounting_guard_protects_kardex_sales_transactions_and_invoices_from_cascade_destruction()
    {
        // 1. Producto con Kardex (StockMovement)
        $prodWithKardex = Product::create(['name' => 'Con Kardex', 'internal_code' => 'PK1', 'cost_price' => 10, 'selling_price' => 20]);
        $kardexMov = StockMovement::create([
            'product_id' => $prodWithKardex->id,
            'user_id' => $this->admin->id,
            'type' => 'in',
            'quantity' => 5,
            'notes' => 'Ingreso inicial',
        ]);
        $prodWithKardex->delete();

        // 2. Producto con Venta histórica (SaleItem)
        $prodWithSale = Product::create(['name' => 'Con Venta', 'internal_code' => 'PS1', 'cost_price' => 10, 'selling_price' => 20]);
        $sale = Sale::create([
            'total' => 20,
            'payment_status' => 'paid',
            'amount_due' => 0,
            'status' => 'completed',
            'user_id' => $this->admin->id,
        ]);
        $saleItem = SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $prodWithSale->id,
            'product_name' => 'Con Venta',
            'quantity' => 1,
            'unit_cost_price' => 10,
            'unit_price' => 20,
            'subtotal' => 20,
        ]);
        $prodWithSale->delete();

        // 3. Cliente con saldo 0 pero con historial en customer_transactions
        $custWithHistory = Customer::create(['name' => 'Cliente Histórico', 'balance' => 0]);
        $custTrx = CustomerTransaction::create([
            'customer_id' => $custWithHistory->id,
            'user_id' => $this->admin->id,
            'type' => 'payment',
            'amount' => 500,
            'balance_after' => 0,
            'description' => 'Pago cancelatorio histórico',
        ]);
        $custWithHistory->delete();

        // 4. Proveedor con factura histórica anulada
        $supWithInvoice = Supplier::create(['name' => 'Prov Histórico', 'balance' => 0]);
        $supInv = SupplierInvoice::create([
            'supplier_id' => $supWithInvoice->id,
            'type' => 'invoice',
            'status' => 'pending',
            'amount' => 300,
            'invoice_number' => 'A-0001',
            'issue_date' => now(),
            'user_id' => $this->admin->id,
        ]);
        $supInv->delete();
        $supWithInvoice->delete();

        // 5. Producto y Cliente huérfanos sin historial (sí deben poder destruirse)
        $orphanProduct = Product::create(['name' => 'Huérfano Prod', 'internal_code' => 'ORP1', 'cost_price' => 1, 'selling_price' => 2]);
        $orphanProduct->delete();
        $orphanCustomer = Customer::create(['name' => 'Huérfano Cust', 'balance' => 0]);
        $orphanCustomer->delete();

        // Force delete individual sobre registros con historial debe bloquearse con 422
        $this->deleteJson("/api/trash/products/{$prodWithKardex->id}/force")->assertStatus(422);
        $this->deleteJson("/api/trash/products/{$prodWithSale->id}/force")->assertStatus(422);
        $this->deleteJson("/api/trash/customers/{$custWithHistory->id}/force")->assertStatus(422);
        $this->deleteJson("/api/trash/suppliers/{$supWithInvoice->id}/force")->assertStatus(422);

        // Vaciar toda la papelera con PIN Admin destruye los huérfanos y protege el historial
        $emptyRes = $this->postJson('/api/trash/empty', [
            'model' => 'all',
            'admin_pin' => '1234',
        ])->assertStatus(200)->json();

        // Se destruyeron orphanProduct, orphanCustomer y supInv (que no tenía stock_movements ni audits),
        // quedando entonces supWithInvoice libre si su única factura sin auditoría se purgó; verifiquemos Kardex/ventas/transacciones intactos:
        $this->assertDatabaseHas('stock_movements', ['id' => $kardexMov->id]);
        $this->assertDatabaseHas('sale_items', ['id' => $saleItem->id, 'product_id' => $prodWithSale->id]);
        $this->assertDatabaseHas('customer_transactions', ['id' => $custTrx->id, 'customer_id' => $custWithHistory->id]);
        $this->assertSoftDeleted('products', ['id' => $prodWithKardex->id]);
        $this->assertSoftDeleted('products', ['id' => $prodWithSale->id]);
        $this->assertSoftDeleted('customers', ['id' => $custWithHistory->id]);

        $this->assertDatabaseMissing('products', ['id' => $orphanProduct->id]);
        $this->assertDatabaseMissing('customers', ['id' => $orphanCustomer->id]);
        $this->assertGreaterThanOrEqual(2, $emptyRes['processed_count']);
        $this->assertGreaterThanOrEqual(3, $emptyRes['skipped_count']);
    }

    public function test_tr09_users_soft_deletes_guards_last_admin_revokes_session_blocks_pin_and_preserves_historical_relations()
    {
        // No puede auto-eliminarse ni eliminar al único admin activo
        $this->deleteJson("/api/users/{$this->admin->id}")->assertStatus(422);

        $secondAdminRes = $this->postJson('/api/users', [
            'name' => 'Segundo Admin',
            'role' => 'admin',
            'pin' => '5678',
            'permissions' => [],
        ])->assertStatus(201);
        $secondAdminId = $secondAdminRes->json('id');

        $secondAdmin = User::findOrFail($secondAdminId);
        $secondAdmin->update(['session_token' => 'active_token_second_admin_123456']);

        // Segundo Admin registra una venta, un turno y una transacción de cliente
        $reg = CashRegister::firstOrCreate(['id' => 1], ['name' => 'Caja Principal', 'is_active' => true]);
        $shift = CashShift::create([
            'cash_register_id' => $reg->id,
            'user_id' => $secondAdminId,
            'closed_by_user_id' => $secondAdminId,
            'opening_balance' => 1000,
            'status' => 'closed',
            'opened_at' => now()->subHour(),
            'closed_at' => now(),
        ]);
        $customer = Customer::create(['name' => 'Cliente Test User', 'balance' => 0]);
        $trx = CustomerTransaction::create([
            'customer_id' => $customer->id,
            'user_id' => $secondAdminId,
            'type' => 'payment',
            'amount' => 100,
            'balance_after' => 0,
        ]);
        $sale = Sale::create([
            'total' => 500,
            'payment_status' => 'paid',
            'amount_due' => 0,
            'status' => 'completed',
            'user_id' => $secondAdminId,
            'cashier_id' => $secondAdminId,
        ]);

        // Enviar Segundo Admin a la papelera
        $this->deleteJson("/api/users/{$secondAdminId}")->assertStatus(200);
        $this->assertSoftDeleted('users', ['id' => $secondAdminId]);
        $this->assertNull(DB::table('users')->where('id', $secondAdminId)->value('session_token'));

        // Ahora $this->admin vuelve a ser el único admin activo: no puede degradarse a cashier
        $this->putJson("/api/users/{$this->admin->id}", [
            'name' => $this->admin->name,
            'role' => 'cashier',
        ])->assertStatus(422);

        // El usuario en papelera NO puede iniciar sesión ni autorizar con su PIN 5678 ni usar su token viejo
        $this->postJson('/api/auth/verify-pin', ['pin' => '5678'])->assertStatus(401);
        $this->postJson('/api/auth/authorize-pin', ['pin' => '5678'])->assertStatus(401);
        $this->withHeaders(['X-Session-Token' => 'active_token_second_admin_123456'])
            ->getJson('/api/auth/me')
            ->assertStatus(401);

        // Todas las relaciones históricas siguen devolviendo el usuario archivado (nunca null)
        $loadedSale = Sale::with(['user', 'cashier'])->findOrFail($sale->id);
        $this->assertNotNull($loadedSale->user);
        $this->assertSame('Segundo Admin', $loadedSale->user->name);
        $this->assertSame('Segundo Admin', $loadedSale->cashier->name);

        $loadedShift = CashShift::with(['user', 'closedByUser'])->findOrFail($shift->id);
        $this->assertSame('Segundo Admin', $loadedShift->user->name);
        $this->assertSame('Segundo Admin', $loadedShift->closedByUser->name);

        $loadedTrx = CustomerTransaction::with('user')->findOrFail($trx->id);
        $this->assertSame('Segundo Admin', $loadedTrx->user->name);

        // ForceDelete bloqueado por historial (no borra customer_transactions en cascada)
        $this->actingAsAdmin($this->admin);
        $this->deleteJson("/api/trash/users/{$secondAdminId}/force")->assertStatus(422);
        $this->assertDatabaseHas('customer_transactions', ['id' => $trx->id]);

        // Si un nuevo empleado activo toma el PIN 5678, restaurar a Segundo Admin se bloquea con 422
        $newEmp = $this->postJson('/api/users', [
            'name' => 'Nuevo Con Mismo Pin',
            'role' => 'cashier',
            'pin' => '5678',
        ])->assertStatus(201);

        $this->postJson("/api/trash/users/{$secondAdminId}/restore")->assertStatus(422);

        // Si el nuevo empleado cambia de PIN, Segundo Admin se restaura sin problemas
        $this->putJson('/api/users/'.$newEmp->json('id'), [
            'name' => 'Nuevo Con Otro Pin',
            'role' => 'cashier',
            'pin' => '8888',
        ])->assertStatus(200);

        $this->postJson("/api/trash/users/{$secondAdminId}/restore")->assertStatus(200);
        $this->assertNotSoftDeleted('users', ['id' => $secondAdminId]);
    }

    public function test_tr10_categories_brands_and_rubros_enforce_active_child_protection_and_basic_mixed_verticals()
    {
        $cat = Category::create(['name' => 'Lácteos']);
        $brand = Brand::create(['name' => 'La Serenísima']);
        $prod = Product::create([
            'name' => 'Leche Entera 1L',
            'internal_code' => 'LAC01',
            'cost_price' => 800,
            'selling_price' => 1200,
            'category_id' => $cat->id,
            'brand_id' => $brand->id,
        ]);

        // Con producto activo vinculado: ambos bloquean con 422
        $this->deleteJson("/api/catalog/categories/{$cat->id}")->assertStatus(422);
        $this->deleteJson("/api/catalog/brands/{$brand->id}")->assertStatus(422);

        // Al enviar el producto a papelera, categoría y marca pueden enviarse a papelera
        $prod->delete();
        $this->deleteJson("/api/catalog/categories/{$cat->id}")->assertStatus(204);
        $this->deleteJson("/api/catalog/brands/{$brand->id}")->assertStatus(204);
        $this->assertSoftDeleted('categories', ['id' => $cat->id]);
        $this->assertSoftDeleted('brands', ['id' => $brand->id]);

        // Plan Básico Mixto (hardware_store + tech): bloquea restaurar un rubro de carnicería ('butcher')
        BusinessSetting::updateOrCreate(['key' => 'app_plan'], ['value' => 'basic']);
        BusinessSetting::updateOrCreate(['key' => 'license_business_type'], ['value' => 'hardware_store']);
        BusinessSetting::updateOrCreate(['key' => 'license_secondary_business_types'], ['value' => json_encode(['tech'])]);
        BusinessSetting::updateOrCreate(['key' => 'license_features_dict'], ['value' => json_encode(['multi_rubro' => true])]);

        $rubroButcher = Rubro::create(['name' => 'Carnicería Extra', 'vertical_type' => 'butcher', 'is_system' => false]);
        $rubroButcher->delete();

        $rubroTech = Rubro::create(['name' => 'Tecnología Permitida', 'vertical_type' => 'tech', 'is_system' => false]);
        $rubroTech->delete();

        $this->postJson("/api/trash/rubros/{$rubroButcher->id}/restore")->assertStatus(422);
        $this->postJson("/api/trash/rubros/{$rubroTech->id}/restore")->assertStatus(200);
        $this->assertSoftDeleted('rubros', ['id' => $rubroButcher->id]);
        $this->assertNotSoftDeleted('rubros', ['id' => $rubroTech->id]);
    }

    public function test_tr11_destructive_bulk_endpoints_require_single_hit_admin_pin_and_prune_command_defaults_disabled()
    {
        $p1 = Product::create(['name' => 'Antiguo Sin Historial', 'internal_code' => 'OLD01', 'cost_price' => 10, 'selling_price' => 20]);
        $p1->delete();
        DB::table('products')->where('id', $p1->id)->update(['deleted_at' => now()->subDays(45)]);

        $p2 = Product::create(['name' => 'Antiguo Con Kardex', 'internal_code' => 'OLD02', 'cost_price' => 10, 'selling_price' => 20]);
        StockMovement::create([
            'product_id' => $p2->id,
            'user_id' => $this->admin->id,
            'type' => 'in',
            'quantity' => 3,
        ]);
        $p2->delete();
        DB::table('products')->where('id', $p2->id)->update(['deleted_at' => now()->subDays(45)]);

        // 1. Por defecto trash:prune sin --days NO purga nada (Nunca purgar automáticamente)
        Artisan::call('trash:prune');
        $this->assertSoftDeleted('products', ['id' => $p1->id]);
        $this->assertSoftDeleted('products', ['id' => $p2->id]);

        // 2. Sin PIN Admin -> 403 PIN_REQUIRED incluso siendo Admin
        $this->postJson('/api/trash/products/bulk-force-delete', ['ids' => [$p1->id]])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'PIN_REQUIRED');

        // 3. Cajero sin permiso manage_trash con PIN erróneo: RateLimiter suma exactamente 1 intento (no doble)
        $cashier = User::factory()->create([
            'role' => 'cashier',
            'permissions' => [],
            'session_token' => 'cashier_tok_test_999',
        ]);
        $throttleKey = 'pin_attempts:'.$cashier->id.':127.0.0.1';
        RateLimiter::clear($throttleKey);

        $this->withHeaders(['X-Session-Token' => 'cashier_tok_test_999'])
            ->postJson('/api/trash/products/bulk-force-delete', [
                'ids' => [$p1->id],
                'admin_pin' => '0000',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'INVALID_ADMIN_PIN');

        $this->assertSame(1, RateLimiter::attempts($throttleKey));

        // 4. Con PIN válido de Admin (1234), cajero ejecuta bulk-force-delete en una sola validación
        $this->withHeaders(['X-Session-Token' => 'cashier_tok_test_999'])
            ->postJson('/api/trash/products/bulk-force-delete', [
                'ids' => [$p1->id, $p2->id],
                'admin_pin' => '1234',
            ])
            ->assertStatus(200)
            ->assertJsonPath('processed_count', 1)
            ->assertJsonPath('skipped_count', 1);

        $this->assertDatabaseMissing('products', ['id' => $p1->id]);
        $this->assertSoftDeleted('products', ['id' => $p2->id]);
    }

    public function test_tr12_soft_deleted_quotes_preserve_sequential_numbering_and_do_not_block_demo_seed()
    {
        $q1 = Quote::create([
            'quote_number' => Quote::nextQuoteNumber(),
            'status' => 'pending',
            'subtotal' => 150,
            'total' => 150,
        ]);
        $this->assertSame('PRES-0001', $q1->quote_number);

        $q1->delete();
        $this->assertSoftDeleted('quotes', ['id' => $q1->id]);

        // nextQuoteNumber usa withTrashed() -> genera PRES-0002 sin chocar con PRES-0001 en papelera
        $this->assertSame('PRES-0002', Quote::nextQuoteNumber());

        // Tienda en Trial con únicamente registros en papelera sigue detectándose vacía y permite sembrar Demo
        BusinessSetting::updateOrCreate(['key' => 'license_is_trial'], ['value' => '1']);
        BusinessSetting::updateOrCreate(['key' => 'demo_mode_active'], ['value' => '0']);
        BusinessSetting::updateOrCreate(['key' => 'license_business_type'], ['value' => 'hardware_store']);

        $this->actingAsAdmin($this->admin);
        $statusRes = $this->getJson('/api/system/demo/status')->assertStatus(200)->json();
        $this->assertTrue($statusRes['is_fresh_empty_store']);
        $this->assertSame(0, $statusRes['counts']['quotes']);

        $this->postJson('/api/system/demo/seed')->assertStatus(200);
        $this->assertDatabaseMissing('quotes', ['id' => $q1->id]);
    }

    public function test_tr13_pre_migration_legacy_schema_resilience_without_persistent_negative_cache()
    {
        // Simular esquema legado (v1.4.4 / v1.8.5 durante ventana Fase 2 OTA antes de `migrate --force`):
        // quitar `deleted_at`, `deleted_by_id` y `pin_lookup` de `users` y `categories`.
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasIndex('users', 'users_pin_lookup_index')) {
                $table->dropIndex('users_pin_lookup_index');
            }
            if (Schema::hasIndex('users', 'users_deleted_by_id_index')) {
                $table->dropIndex('users_deleted_by_id_index');
            }
        });
        Schema::table('users', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['deleted_at', 'deleted_by_id', 'pin_lookup'],
                fn ($c) => Schema::hasColumn('users', $c)
            ));
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('categories', function (Blueprint $table) {
            if (Schema::hasIndex('categories', 'categories_deleted_by_id_index')) {
                $table->dropIndex('categories_deleted_by_id_index');
            }
        });
        Schema::table('categories', function (Blueprint $table) {
            $cols = array_values(array_filter(
                ['deleted_at', 'deleted_by_id'],
                fn ($c) => Schema::hasColumn('categories', $c)
            ));
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        SchemaSafeSoftDeletes::flushSchemaCache();

        $secondEmployee = User::create([
            'name' => 'Cajero Ventana OTA',
            'email' => 'ota.window@pos.internal',
            'password' => bcrypt('secret'),
            'pin' => Hash::make('5678'),
            'role' => 'cashier',
            'permissions' => ['manage_products'],
        ]);

        // 1. Login por PIN, /auth/me, /categories y /trash/summary funcionan SIN SQL 1054
        $loginRes = $this->postJson('/api/auth/verify-pin', ['pin' => '5678'])->assertStatus(200)->json();
        $token = $loginRes['session_token'];

        $this->withHeaders(['X-Session-Token' => $token])
            ->getJson('/api/auth/me')
            ->assertStatus(200)
            ->assertJsonPath('user.id', $secondEmployee->id);

        $this->actingAsAdmin($this->admin);
        $this->getJson('/api/catalog/categories')->assertStatus(200);
        $this->getJson('/api/trash/summary')->assertStatus(200);
        $this->getJson('/api/trash/users')->assertStatus(200)->assertJsonPath('total', 0);

        // 2. Blindaje sin caché negativo persistente:
        // Al terminar `php artisan migrate --force` en otro proceso (SIN llamar a flushSchemaCache()),
        // el siguiente request detecta inmediatamente `deleted_at = true` y excluye registros borrados.
        Schema::table('users', function (Blueprint $table) {
            $table->string('pin_lookup', 64)->nullable()->index();
            $table->unsignedBigInteger('deleted_by_id')->nullable()->index();
            $table->softDeletes();
        });
        Schema::table('categories', function (Blueprint $table) {
            $table->unsignedBigInteger('deleted_by_id')->nullable()->index();
            $table->softDeletes();
        });

        DB::table('users')
            ->where('id', $secondEmployee->id)
            ->update([
                'deleted_at' => now(),
                'session_token' => null,
            ]);

        // Sin invocar flushSchemaCache(), el nuevo request debe detectar `deleted_at` y rechazar el PIN archivado
        $this->postJson('/api/auth/verify-pin', ['pin' => '5678'])->assertStatus(401);
        $this->withHeaders(['X-Session-Token' => $token])->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_tr14_bulk_update_rejects_trashed_parents_and_secondary_relations_preserve_history()
    {
        $this->actingAsAdmin($this->admin);

        $cat = Category::create(['name' => 'Cat Archivada Bulk']);
        $brand = Brand::create(['name' => 'Marca Archivada Bulk']);
        $prod = Product::create([
            'name' => 'Producto Activo Bulk',
            'internal_code' => '99101',
            'cost_price' => 100,
            'selling_price' => 200,
            'stock' => 5,
            'active' => true,
        ]);

        $cat->delete();
        $brand->delete();

        // BulkUpdateProductsRequest bloquea asignar productos activos a categoría o marca en papelera
        $this->postJson('/api/catalog/products/bulk-update', [
            'product_ids' => [$prod->id],
            'category_id' => $cat->id,
        ])->assertStatus(422);

        $this->postJson('/api/catalog/products/bulk-update', [
            'product_ids' => [$prod->id],
            'brand_id' => $brand->id,
        ])->assertStatus(422);

        // Relaciones secundarias (`BulkPriceHistoryItem::product()` y `QuoteItem::quote()`) preservan `withTrashed()`
        $history = BulkPriceHistory::create([
            'user_id' => $this->admin->id,
            'percentage' => 10,
            'rounding_rule' => 'none',
            'target_field' => 'selling_price',
            'filters' => [],
            'affected_count' => 1,
        ]);
        $histItem = BulkPriceHistoryItem::create([
            'bulk_price_history_id' => $history->id,
            'product_id' => $prod->id,
            'old_cost_price' => 100,
            'new_cost_price' => 100,
            'old_selling_price' => 200,
            'new_selling_price' => 220,
        ]);

        $quote = Quote::create([
            'quote_number' => Quote::nextQuoteNumber(),
            'status' => 'pending',
            'subtotal' => 200,
            'total' => 200,
        ]);
        $quoteItem = QuoteItem::create([
            'quote_id' => $quote->id,
            'product_id' => $prod->id,
            'product_name' => $prod->name,
            'unit_price' => 200,
            'quantity' => 1,
            'subtotal' => 200,
        ]);

        $prod->delete();
        $quote->delete();

        $this->assertNotNull($histItem->fresh()->product);
        $this->assertSame('Producto Activo Bulk', $histItem->fresh()->product->name);
        $this->assertNotNull($quoteItem->fresh()->quote);
        $this->assertSame($quote->quote_number, $quoteItem->fresh()->quote->quote_number);
    }

    public function test_tr15_restore_legacy_v185_backup_without_deleted_at_reapplies_migrations_and_keeps_session()
    {
        $this->actingAsAdmin($this->admin);

        // Generar backup base válido y transformar `categories` en el dump para simular un SQL de v1.8.5 (sin `deleted_at` ni `deleted_by_id`)
        $backupRes = $this->get('/api/system/backup?include_db=1')->assertStatus(200);
        $zipPath = $backupRes->baseResponse->getFile()->getPathname();

        $legacyZipPath = storage_path('app/private/backups/test_legacy_v185_restore.zip');
        copy($zipPath, $legacyZipPath);

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($legacyZipPath) === true);
        $sql = (string) $zip->getFromName('database_backup.sql');
        $this->assertNotEmpty($sql);

        // Quitar la entrada de la migración 2026_11_26_160000 del dump para que `migrate --force` post-restore la vuelva a correr
        $legacySql = preg_replace(
            "/,\\s*\\(\\d+,\\s*'2026_11_26_160000_upgrade_enterprise_recycle_bin_soft_deletes',\\s*\\d+\\)/",
            '',
            $sql
        ) ?? $sql;
        $zip->addFromString('database_backup.sql', $legacySql);
        $zip->close();

        try {
            $uploaded = new UploadedFile(
                $legacyZipPath,
                'legacy_v185.zip',
                'application/zip',
                null,
                true
            );

            $restoreRes = $this->actingAsAdmin($this->admin)->post('/api/system/restore', [
                'backup_file' => $uploaded,
            ]);

            $restoreRes->assertStatus(200)
                ->assertJsonPath('migrations_applied', true)
                ->assertJsonPath('migration_warning', null);

            $this->assertTrue(Schema::hasColumn('users', 'deleted_at'));
            $this->assertTrue(Schema::hasColumn('categories', 'deleted_at'));
        } finally {
            @unlink($legacyZipPath);
        }
    }

    public function test_tr16_user_restore_blocks_pin_collision_for_legacy_null_pin_lookup_and_app_key_rotation()
    {
        $this->actingAsAdmin($this->admin);

        // 1. UserSeeder puebla `pin_lookup` y también rellena registros existentes con `pin_lookup` nulo
        (new UserSeeder)->run();
        $seededMobileAdmin = User::where('email', 'adminmovil@pos.com')->firstOrFail();
        $this->assertSame(User::computePinLookup('5678'), $seededMobileAdmin->pin_lookup);

        // Simular estado legado pre-v2.2.1 (`pin_lookup = NULL`) y enviar a Papelera sin haber iniciado sesión
        DB::table('users')->where('id', $seededMobileAdmin->id)->update(['pin_lookup' => null]);
        $this->assertNull($seededMobileAdmin->fresh()->pin_lookup);

        $this->deleteJson("/api/users/{$seededMobileAdmin->id}")->assertStatus(200);
        $this->assertSoftDeleted('users', ['id' => $seededMobileAdmin->id]);

        // Crear un cajero nuevo con el mismo PIN 5678 sincroniza `pin_lookup` en el usuario archivado
        $cashierRes = $this->postJson('/api/users', [
            'name' => 'Cajero Reuso Pin Legado',
            'role' => 'cashier',
            'pin' => '5678',
            'permissions' => [],
        ])->assertStatus(201);

        $this->assertSame(
            User::computePinLookup('5678'),
            User::withTrashed()->findOrFail($seededMobileAdmin->id)->pin_lookup
        );

        // Intentar restaurar al ex-admin se bloquea con 422 (evitando escalación de privilegios en verifyPin)
        $this->postJson("/api/trash/users/{$seededMobileAdmin->id}/restore")->assertStatus(422);
        $this->assertSoftDeleted('users', ['id' => $seededMobileAdmin->id]);

        $loginRes = $this->postJson('/api/auth/verify-pin', ['pin' => '5678'])->assertStatus(200)->json();
        $this->assertSame($cashierRes->json('id'), $loginRes['user']['id']);
        $this->assertSame('cashier', $loginRes['user']['role']);

        // 2. Rotación de `APP_KEY` tras restaurar backup en otra PC (`pin_lookup` firmado con clave previa)
        $staleLookup = hash_hmac('sha256', '7777', 'base64:OLD_PC_APP_KEY_DIFFERENT_FROM_CURRENT_KEY=');
        $this->assertNotSame($staleLookup, User::computePinLookup('7777'));

        $trashedOldKeyAdmin = User::factory()->create([
            'name' => 'Admin Backup Otra PC',
            'email' => 'old.pc.admin@pos.internal',
            'role' => 'admin',
            'pin' => Hash::make('7777'),
            'pin_lookup' => $staleLookup,
        ]);
        $trashedOldKeyAdmin->delete();

        $this->actingAsAdmin($this->admin)->postJson('/api/users', [
            'name' => 'Cajero Nueva PC',
            'role' => 'cashier',
            'pin' => '7777',
            'permissions' => [],
        ])->assertStatus(201);

        $this->assertSame(
            User::computePinLookup('7777'),
            User::withTrashed()->findOrFail($trashedOldKeyAdmin->id)->pin_lookup
        );

        $this->postJson("/api/trash/users/{$trashedOldKeyAdmin->id}/restore")->assertStatus(422);
        $this->assertSoftDeleted('users', ['id' => $trashedOldKeyAdmin->id]);
    }

    public function test_tr17_basic_mixed_plan_restores_null_vertical_rubro_and_guards_bulk_price_history_items()
    {
        $this->actingAsAdmin($this->admin);

        // Plan Básico Mixto (retail + hardware_store): permite crear y restaurar rubros con perfil automático (`vertical_type = null`)
        BusinessSetting::updateOrCreate(['key' => 'app_plan'], ['value' => 'basic']);
        BusinessSetting::updateOrCreate(['key' => 'license_business_type'], ['value' => 'retail']);
        BusinessSetting::updateOrCreate(['key' => 'license_secondary_business_types'], ['value' => json_encode(['hardware_store'])]);
        BusinessSetting::updateOrCreate(['key' => 'license_features_dict'], ['value' => json_encode(['multi_rubro' => true])]);

        $autoRubro1 = $this->postJson('/api/catalog/rubros', [
            'name' => 'Regalería General',
            'vertical_type' => null,
        ])->assertStatus(201)->json();

        $autoRubro2 = $this->postJson('/api/catalog/rubros', [
            'name' => 'Artículos Varios',
            'vertical_type' => null,
        ])->assertStatus(201)->json();

        $this->deleteJson('/api/catalog/rubros/'.$autoRubro1['id'])->assertStatus(200);
        $this->deleteJson('/api/catalog/rubros/'.$autoRubro2['id'])->assertStatus(200);

        $this->postJson('/api/trash/rubros/'.$autoRubro1['id'].'/restore')->assertStatus(200);
        $this->postJson('/api/trash/rubros/'.$autoRubro2['id'].'/restore')->assertStatus(200);
        $this->assertNotSoftDeleted('rubros', ['id' => $autoRubro1['id']]);
        $this->assertNotSoftDeleted('rubros', ['id' => $autoRubro2['id']]);

        // Mientras que un rubro explícito no contratado ('butcher') sigue bloqueado con 422
        $unlicensedRubro = Rubro::create([
            'name' => 'Carnes Especiales',
            'vertical_type' => 'butcher',
            'is_system' => false,
        ]);
        $unlicensedRubro->delete();
        $this->postJson("/api/trash/rubros/{$unlicensedRubro->id}/restore")->assertStatus(422);

        // Guardia M-02: producto sin ventas ni Kardex pero con `bulk_price_history_items` no se destruye en cascada
        $prodWithPriceHistory = Product::create([
            'name' => 'Prod Historial Masivo',
            'internal_code' => 'BPH01',
            'cost_price' => 50,
            'selling_price' => 100,
        ]);
        $history = BulkPriceHistory::create([
            'user_id' => $this->admin->id,
            'percentage' => 15,
            'rounding_rule' => 'none',
            'target_field' => 'selling_price',
            'filters' => [],
            'affected_count' => 1,
        ]);
        $historyItem = BulkPriceHistoryItem::create([
            'bulk_price_history_id' => $history->id,
            'product_id' => $prodWithPriceHistory->id,
            'old_cost_price' => 50,
            'new_cost_price' => 50,
            'old_selling_price' => 100,
            'new_selling_price' => 115,
        ]);

        $prodWithPriceHistory->delete();
        $this->deleteJson("/api/trash/products/{$prodWithPriceHistory->id}/force")->assertStatus(422);
        $this->assertSoftDeleted('products', ['id' => $prodWithPriceHistory->id]);
        $this->assertDatabaseHas('bulk_price_history_items', ['id' => $historyItem->id]);
    }
}
