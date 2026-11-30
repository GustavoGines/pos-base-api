<?php

use App\Constants\Permissions;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BrandController;
use App\Http\Controllers\Api\CashRegisterController;
use App\Http\Controllers\Api\CashShiftController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DemoEnvironmentController;
use App\Http\Controllers\Api\EcommerceIntegrationController;
use App\Http\Controllers\Api\EcommerceWebhookController;
use App\Http\Controllers\Api\ElectronicInvoiceController;
use App\Http\Controllers\Api\MercadoPagoController;
use App\Http\Controllers\Api\OfferController;
use App\Http\Controllers\Api\PosController;
use App\Http\Controllers\Api\ProductBatchController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductionOrderController;
use App\Http\Controllers\Api\QuoteController;
use App\Http\Controllers\Api\RubroController;
use App\Http\Controllers\Api\SalesController;
use App\Http\Controllers\Api\SettingController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\TrashController;
use App\Http\Controllers\DeliveryNoteController;
use Illuminate\Support\Facades\Route;

// ══════════════════════════════════════════════════════════════════════════════
// RUTAS PÚBLICAS — No requieren sesión activa
// ══════════════════════════════════════════════════════════════════════════════

Route::prefix('auth')->group(function () {
    // Login completo: valida PIN, emite session_token, invalida sesión anterior
    Route::post('/verify-pin', [AuthController::class, 'verifyPin'])->middleware('throttle:10,1');

    // Autorización puntual (AdminPinDialog): valida PIN SIN emitir token ni tocar sesiones
    Route::post('/authorize-pin', [AuthController::class, 'authorizePin'])->middleware('throttle:10,1');

    // Validación silenciosa del token al arranque de la app (Crash Recovery)
    // Pública para que funcione antes del primer login y sin middleware de sesión.
    Route::get('/me', [AuthController::class, 'me'])->middleware('throttle:30,1');

    // Logout: requiere el token actual para poder nullificarlo
    Route::post('/logout', [AuthController::class, 'logout']);
});

// Lectura de configuración pública — necesaria en el arranque de la app ANTES del login
Route::get('/settings', [SettingController::class, 'index']);
// Escritura de licencia pública — se necesita sin sesión para activar/sincronizar licencias desde LicenseLockScreen
// L-04: Protegido con throttle para prevenir saturación de workers (DoS)
Route::post('/settings/license', [SettingController::class, 'updateLicense'])->middleware('throttle:10,1');
Route::post('/settings/license/sync', [SettingController::class, 'syncLicense'])->middleware('throttle:10,1');

use App\Http\Controllers\Api\CashMovementController;
use App\Http\Controllers\Api\ExpenseCategoryController;
use App\Http\Controllers\Api\MobileScannerController;
use App\Http\Controllers\Api\PaymentMethodController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\SupplierInvoiceController;
use App\Http\Controllers\Api\SystemController;
use App\Http\Controllers\Api\ThirdPartyCheckController;
use App\Http\Controllers\Api\UserController;

// Endpoint de rescate de migraciones OTA (silencioso)
Route::match(['get', 'post'], '/system/rescue-migrate', [SystemController::class, 'rescueMigrate']);
Route::get('/version-check', [SystemController::class, 'versionCheck']);
Route::get('/system/install-path', [SystemController::class, 'installPath']);

// Webhook de Mercado Pago (público, autenticado criptográficamente vía HMAC x-signature)
Route::post('/webhooks/mercadopago', [MercadoPagoController::class, 'webhook']);

// Webhooks E-Commerce (públicos, autenticados y desacoplados a colas asíncronas)
Route::prefix('webhooks/ecommerce')->group(function () {
    Route::post('/mercadolibre', [EcommerceWebhookController::class, 'mercadolibre']);
    Route::post('/tiendanube', [EcommerceWebhookController::class, 'tiendanube']);
    Route::post('/woocommerce', [EcommerceWebhookController::class, 'woocommerce']);
    Route::post('/ecommerce_platform', [EcommerceWebhookController::class, 'ecommerce_platform']);
});

// Verificación de turno activo (necesaria antes del login para decidir ruta inicial)
Route::prefix('shifts')->group(function () {
    // /current sigue siendo pública: necesaria antes del login para decidir la ruta inicial.
    Route::get('/current', [CashShiftController::class, 'current']);
    // /index (historial completo) se mueve al grupo protegido (ver más abajo).
});

// Lista de cajas disponibles (necesaria en CashRegisterScreen antes de login)
Route::get('/registers', [CashRegisterController::class, 'index']);

// Búsqueda de productos POS (usada antes de confirmar la venta)
Route::get('/pos/products/search', [PosController::class, 'searchProducts']);
Route::get('/pos/batches/scan', [PosController::class, 'scanBatch'])
    ->middleware('feature:batch_expiration');

// Lectura de catálogo, clientes e historial (pantallas de solo lectura)
Route::get('/catalog/products/alerts/critical', [ProductController::class, 'criticalAlerts']);
Route::get('/catalog/products/stock', [ProductController::class, 'stockBulk']);
Route::apiResource('catalog/products', ProductController::class)->only(['index', 'show'])->parameters(['products' => 'product'])->where(['product' => '[0-9]+']);
Route::get('/catalog/categories', [CategoryController::class, 'index']);
Route::get('/catalog/rubros', [RubroController::class, 'index']);
Route::get('/catalog/rubros/{rubro}', [RubroController::class, 'show']);
Route::get('/catalog/brands', [BrandController::class, 'index']);
// FIX A-2: GET /users era pública y exponía nombres y roles sin sesión.
// Ahora la lista de usuarios solo se puede obtener con un token válido.
// La ruta de lectura se consolida dentro del grupo session.validate (ver más abajo).
Route::apiResource('payment-methods', PaymentMethodController::class)->only(['index']);

// ══════════════════════════════════════════════════════════════════════════════
// RUTAS PROTEGIDAS — Requieren X-Session-Token válido y Licencia Activa (L-02)
// ══════════════════════════════════════════════════════════════════════════════

Route::middleware(['session.validate', 'license.active'])->group(function () {

    // ── 1. CONFIGURACIÓN Y ADMINISTRACIÓN ─────────────────────────────
    Route::put('/settings', [SettingController::class, 'update'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    Route::get('/settings/integrations', [SettingController::class, 'integrations'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    Route::put('/settings/integrations', [SettingController::class, 'updateIntegrations'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    Route::post('/settings/integrations/mercadopago/test', [SettingController::class, 'testMercadoPagoConnection'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    Route::post('/settings/afip/certificates', [SettingController::class, 'uploadAfipCertificates'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    Route::post('/settings/afip/upload-certificates', [SettingController::class, 'uploadAfipCertificates'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    Route::post('/settings/afip/generate-csr', [SettingController::class, 'generateAfipCsr'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    Route::post('/settings/logo', [SettingController::class, 'uploadLogo'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    Route::get('/system/backup', [SystemController::class, 'downloadBackup'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    Route::post('/system/restore', [SystemController::class, 'restoreBackup'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);

    // ── Modo Exploración con Datos de Ejemplo (Licencias en Prueba) ─────
    Route::prefix('system/demo')->group(function () {
        Route::get('/status', [DemoEnvironmentController::class, 'status']);
        Route::post('/seed', [DemoEnvironmentController::class, 'seed'])->middleware('throttle:10,1');
        Route::post('/dismiss-onboarding', [DemoEnvironmentController::class, 'dismissOnboarding'])->middleware('throttle:10,1');
        Route::post('/reset', [DemoEnvironmentController::class, 'reset'])->middleware('throttle:10,1');
        Route::post('/prepare-clean-trial', [DemoEnvironmentController::class, 'prepareCleanTrial'])->middleware('throttle:10,1');
    });
    Route::middleware(['feature:ecommerce_sync'])->group(function () {
        Route::apiResource('ecommerce/integrations', EcommerceIntegrationController::class)
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
        Route::post('/ecommerce/integrations/{integration}/test-connection', [EcommerceIntegrationController::class, 'testConnection'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
        Route::post('/ecommerce/integrations/{integration}/toggle-active', [EcommerceIntegrationController::class, 'toggleActive'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
        Route::post('/ecommerce/integrations/{integration}/import-catalog', [EcommerceIntegrationController::class, 'importCatalog'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
        Route::post('/ecommerce/integrations/{integration}/export-catalog', [EcommerceIntegrationController::class, 'exportCatalog'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
        Route::get('/ecommerce/logs', [EcommerceIntegrationController::class, 'logs'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
        Route::get('/settings/ecommerce/logs', [EcommerceIntegrationController::class, 'logs'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    });

    // ── POS: Procesar venta (CRÍTICO) ────────────────────────────────
    Route::post('/pos/sales', [PosController::class, 'processSale']);

    // ── Mercado Pago (QR & Posnet Point) ─────────────────────────────
    Route::prefix('pos/mp')->group(function () {
        Route::post('/create-order', [MercadoPagoController::class, 'createOrder']);
        Route::post('/create-point-intent', [MercadoPagoController::class, 'createPointIntent']);
        Route::get('/devices', [MercadoPagoController::class, 'devices']);
        Route::patch('/devices/operating-mode', [MercadoPagoController::class, 'updateDeviceOperatingMode']);
        Route::get('/status/{external_reference}', [MercadoPagoController::class, 'status']);
        Route::post('/cancel-order', [MercadoPagoController::class, 'cancelOrder']);
    });

    // ── Turnos de caja (CRÍTICO) ─────────────────────────────────────
    Route::prefix('shifts')->group(function () {
        Route::post('/open', [CashShiftController::class, 'open']);
        Route::post('/{id}/close', [CashShiftController::class, 'close']);
    });

    // ── Ventas: listado, anulación y pago de cuentas corrientes ──────
    Route::get('/sales', [SalesController::class, 'index']);
    Route::get('/sales/pending', [SalesController::class, 'pending']);
    Route::post('/sales/{sale}/void', [SalesController::class, 'void'])
        ->middleware('permission.or.pin:'.Permissions::VOID_SALES);
    Route::put('/sales/{sale}/pay', [SalesController::class, 'pay'])
        ->middleware('permission.or.pin:'.Permissions::COLLECT_CUSTOMER_DEBT);
    Route::get('/sales/{sale}/ticket-pdf', [SalesController::class, 'ticketPdf']);
    Route::get('/sales/{sale}', [SalesController::class, 'show']);
    Route::post('/sales/{sale}/invoice', [ElectronicInvoiceController::class, 'issueInvoice']);
    Route::get('/sales/{sale}/electronic-invoice', [ElectronicInvoiceController::class, 'show']);
    Route::get('/electronic-invoices/lookup-recipient', [ElectronicInvoiceController::class, 'lookupRecipient']);

    // ── Clientes: gestión completa y cuentas corrientes ──────────────
    Route::get('/customers', [CustomerController::class, 'index']);
    Route::get('/customers/{customer}', [CustomerController::class, 'show']);
    Route::apiResource('customers', CustomerController::class)
        ->except(['index', 'show'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CUSTOMERS);
    Route::middleware(['feature:current_accounts'])->group(function () {
        Route::get('/customers/{customer}/pending-sales', [CustomerController::class, 'getPendingSales'])
            ->middleware('permission.or.pin:'.Permissions::VIEW_CUSTOMERS_ACCOUNT);
        Route::post('/customers/{customer}/payments', [CustomerController::class, 'registerPayment'])
            ->middleware('permission.or.pin:'.Permissions::COLLECT_CUSTOMER_DEBT);
    });

    // 💸 Módulo Movimientos de Caja y Gastos 💸
    Route::middleware(['feature:expenses'])->group(function () {
        Route::get('/cash-movements', [CashMovementController::class, 'index'])
            ->middleware('permission.or.pin:'.Permissions::VIEW_EXPENSES);
        Route::get('/cash-movements/export', [CashMovementController::class, 'export'])
            ->middleware('permission.or.pin:'.Permissions::VIEW_EXPENSES);

        Route::get('/expense-categories', [ExpenseCategoryController::class, 'index']);
        Route::apiResource('expense-categories', ExpenseCategoryController::class)
            ->except(['index'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_EXPENSE_CATEGORIES);
    });

    // Escritura y anulación de movimientos: permitido con `expenses` O con Add-on `suppliers`
    // (CashMovementController restringe a operaciones con supplier_id cuando expenses == false).
    Route::middleware(['feature:expenses,suppliers'])->group(function () {
        Route::post('/cash-movements/upload', [CashMovementController::class, 'uploadAttachment'])
            ->middleware('permission.or.pin:'.Permissions::CREATE_EXPENSES);
        Route::post('/cash-movements', [CashMovementController::class, 'store'])
            ->middleware('permission.or.pin:'.Permissions::CREATE_EXPENSES);
        Route::delete('/cash-movements/{cash_movement}', [CashMovementController::class, 'destroy'])
            ->middleware('permission.or.pin:'.Permissions::DELETE_CASH_MOVEMENTS);
    });

    // ── Módulo Cartera de Cheques ────────────────────────────────────
    Route::middleware(['feature:checks'])->group(function () {
        Route::get('/third-party-checks', [ThirdPartyCheckController::class, 'index'])
            ->middleware('permission.or.pin:'.Permissions::VIEW_CHECKS);
        Route::patch('/third-party-checks/{check}/status', [ThirdPartyCheckController::class, 'updateStatus'])
            ->middleware('permission.or.pin:'.Permissions::ENDORSE_CHECKS);
    });

    // ── Módulo Proveedores ───────────────────────────────────────────
    Route::middleware(['feature:suppliers'])->group(function () {
        Route::get('/suppliers', [SupplierController::class, 'index'])
            ->middleware('permission.or.pin:'.Permissions::VIEW_SUPPLIERS);
        Route::get('/suppliers/{supplier}', [SupplierController::class, 'show'])
            ->middleware('permission.or.pin:'.Permissions::VIEW_SUPPLIERS);
        Route::get('/suppliers/{supplier}/current-account', [SupplierController::class, 'currentAccount'])
            ->middleware('permission.or.pin:'.Permissions::VIEW_SUPPLIERS);
        Route::get('/suppliers/{supplier}/purchase-assistant', [SupplierController::class, 'purchaseAssistant'])
            ->middleware('permission.or.pin:'.Permissions::VIEW_SUPPLIERS);

        Route::post('/suppliers', [SupplierController::class, 'store'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
        Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
        Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);

        Route::get('/supplier-invoices', [SupplierInvoiceController::class, 'index'])
            ->middleware('permission.or.pin:'.Permissions::VIEW_SUPPLIERS);
        Route::get('/supplier-invoices/{invoice}', [SupplierInvoiceController::class, 'show'])
            ->middleware('permission.or.pin:'.Permissions::VIEW_SUPPLIERS)
            ->where(['invoice' => '[0-9]+']);
        Route::post('/suppliers/{supplier}/invoices', [SupplierInvoiceController::class, 'store'])
            ->middleware('permission.or.pin:'.Permissions::CREATE_SUPPLIER_INVOICE);
        Route::put('/supplier-invoices/{invoice}', [SupplierInvoiceController::class, 'update'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SUPPLIER_INVOICES)
            ->where(['invoice' => '[0-9]+']);
        Route::delete('/supplier-invoices/{invoice}', [SupplierInvoiceController::class, 'destroy'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SUPPLIER_INVOICES)
            ->where(['invoice' => '[0-9]+']);
        Route::post('/supplier-invoices/{invoice}/restore', [SupplierInvoiceController::class, 'restore'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SUPPLIER_INVOICES)
            ->where(['invoice' => '[0-9]+']);
        Route::post('/supplier-invoices/upload', [SupplierInvoiceController::class, 'uploadAttachment'])
            ->middleware('permission.or.pin:'.Permissions::CREATE_SUPPLIER_INVOICE.','.Permissions::MANAGE_SUPPLIER_INVOICES);
    });

    // ── Catálogo: escritura (crear, editar, borrar productos) ────────
    Route::post('/catalog/products/bulk-delete', [CatalogController::class, 'bulkDelete'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
    Route::post('/catalog/bulk-update', [CatalogController::class, 'bulkUpdate'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
    Route::match(['put', 'post'], '/catalog/products/bulk-update', [CatalogController::class, 'bulkUpdate'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
    Route::get('/catalog/bulk-price-history', [CatalogController::class, 'bulkPriceHistory'])
        ->middleware('permission.or.pin:'.Permissions::BULK_PRICE_UPDATE);
    Route::post('/catalog/bulk-price-history/{id}/revert', [CatalogController::class, 'bulkPriceRevert'])
        ->middleware('permission.or.pin:'.Permissions::BULK_PRICE_UPDATE);
    Route::post('/catalog/products/bulk-price-preview', [CatalogController::class, 'bulkPricePreview'])
        ->middleware('permission.or.pin:'.Permissions::BULK_PRICE_UPDATE);
    Route::put('/catalog/products/bulk-price-update', [CatalogController::class, 'bulkPriceUpdate'])
        ->middleware('permission.or.pin:'.Permissions::BULK_PRICE_UPDATE);
    Route::post('/catalog/products/{product}/adjust-stock', [StockController::class, 'adjust'])
        ->middleware('permission.or.pin:'.Permissions::ADJUST_STOCK);
    Route::middleware(['feature:batch_expiration'])->group(function () {
        Route::get('/catalog/products/{product}/batches', [ProductBatchController::class, 'index']);
        Route::post('/catalog/products/{product}/batches', [ProductBatchController::class, 'store'])
            ->middleware('permission.or.pin:'.Permissions::ADJUST_STOCK.','.Permissions::MANAGE_CATALOG);
        Route::get('/batches/expired', [ProductBatchController::class, 'expiredBatches']);
        Route::post('/batches/write-off-expired', [ProductBatchController::class, 'writeOffExpired'])
            ->middleware('permission.or.pin:'.Permissions::ADJUST_STOCK);
        Route::patch('/batches/{batch}', [ProductBatchController::class, 'update'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG.','.Permissions::ADJUST_STOCK)
            ->where(['batch' => '[0-9]+']);
        Route::post('/batches/{batch}/split', [ProductBatchController::class, 'split'])
            ->middleware('permission.or.pin:'.Permissions::ADJUST_STOCK.','.Permissions::MANAGE_CATALOG)
            ->where(['batch' => '[0-9]+']);
        Route::post('/batches/{batch}/write-off', [ProductBatchController::class, 'writeOff'])
            ->middleware('permission.or.pin:'.Permissions::ADJUST_STOCK)
            ->where(['batch' => '[0-9]+']);
    });

    // ── Producción Propia (Pastelería / Cocina) ──────────────────────
    Route::middleware(['feature:production'])->prefix('production-orders')->group(function () {
        Route::get('/', [ProductionOrderController::class, 'index']);
        Route::get('/{productionOrder}', [ProductionOrderController::class, 'show'])
            ->where(['productionOrder' => '[0-9]+']);
        Route::post('/batch', [ProductionOrderController::class, 'storeBatch'])
            ->middleware('permission.or.pin:'.Permissions::ADJUST_STOCK.','.Permissions::MANAGE_CATALOG);
        Route::post('/', [ProductionOrderController::class, 'store'])
            ->middleware('permission.or.pin:'.Permissions::ADJUST_STOCK.','.Permissions::MANAGE_CATALOG);
        Route::post('/{productionOrder}/void', [ProductionOrderController::class, 'void'])
            ->middleware('permission.or.pin:'.Permissions::ADJUST_STOCK.','.Permissions::MANAGE_CATALOG)
            ->where(['productionOrder' => '[0-9]+']);
    });
    Route::post('/catalog/products/{product}/image', [ProductController::class, 'uploadImage'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
    Route::delete('/catalog/products/{product}/image', [ProductController::class, 'deleteImage'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
    Route::patch('/catalog/products/{product}/calc-config', [ProductController::class, 'updateCalcConfig'])
        ->where(['product' => '[0-9]+']);
    Route::get('/catalog/products/export', [CatalogController::class, 'export'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
    Route::post('/catalog/products/import', [CatalogController::class, 'import'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
    Route::get('/catalog/products/import-template', [CatalogController::class, 'downloadImportTemplate'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
    Route::apiResource('catalog/products', ProductController::class)->except(['index', 'show'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
    Route::apiResource('catalog/categories', CategoryController::class)->except(['index'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
    Route::middleware(['feature:multi_rubro'])->group(function () {
        Route::apiResource('catalog/rubros', RubroController::class)->except(['index', 'show'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);
    });
    Route::apiResource('catalog/brands', BrandController::class)->except(['index'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_CATALOG);

    // ── Cajas (escritura: crear/editar/borrar) ───────────────────────
    Route::middleware(['feature:multi_caja'])->group(function () {
        Route::post('/registers', [CashRegisterController::class, 'store'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
        Route::put('/registers/{id}', [CashRegisterController::class, 'update'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
        Route::delete('/registers/{id}', [CashRegisterController::class, 'destroy'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    });

    Route::apiResource('users', UserController::class)
        ->middleware('permission.or.pin:'.Permissions::MANAGE_USERS);

    Route::get('/shifts', [CashShiftController::class, 'index']);

    // ── Métodos de pago y papelera ───────────────────────────────────
    Route::apiResource('payment-methods', PaymentMethodController::class)->except(['index'])
        ->middleware('permission.or.pin:'.Permissions::MANAGE_SETTINGS);
    Route::prefix('trash')
        ->middleware('permission.or.pin:'.Permissions::MANAGE_TRASH)
        ->group(function () {
            Route::get('/summary', [TrashController::class, 'summary']);
            Route::post('/restore-all', [TrashController::class, 'restoreAll']);
            Route::post('/empty', [TrashController::class, 'empty']);
            Route::get('/{model}', [TrashController::class, 'index']);
            Route::post('/{model}/bulk-restore', [TrashController::class, 'bulkRestore']);
            Route::post('/{model}/bulk-force-delete', [TrashController::class, 'bulkForceDelete']);
            Route::post('/{model}/{id}/restore', [TrashController::class, 'restore'])
                ->where(['id' => '[0-9]+']);
            Route::delete('/{model}/{id}/force', [TrashController::class, 'forceDelete'])
                ->where(['id' => '[0-9]+']);
        });

    // ── Auditoría (Kardex) ───────────────────────────────────────────
    Route::prefix('audit')->group(function () {
        Route::get('/stock', [StockController::class, 'kardex'])
            ->middleware('permission.or.pin:'.Permissions::VIEW_KARDEX);
    });

    // ── Módulo Presupuestos [hardware_store] ─────────────────────────
    Route::middleware(['feature:quotes'])->prefix('quotes')->group(function () {
        Route::get('/', [QuoteController::class, 'index'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_QUOTES);
        Route::post('/', [QuoteController::class, 'store'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_QUOTES);
        Route::get('/number/{number}', [QuoteController::class, 'showByNumber'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_QUOTES);
        Route::get('/{quote}', [QuoteController::class, 'show'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_QUOTES);
        Route::patch('/{quote}/status', [QuoteController::class, 'updateStatus'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_QUOTES);
        Route::put('/{quote}', [QuoteController::class, 'update'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_QUOTES);
        Route::delete('/{quote}', [QuoteController::class, 'destroy'])
            ->middleware('permission.or.pin:'.Permissions::MANAGE_QUOTES);
    });

    // ── Módulo de Reportes Gerenciales ───────────────────────────────
    Route::prefix('reports')->middleware('permission.or.pin:'.Permissions::VIEW_REPORTS)->group(function () {
        Route::post('/pos-popularity/recalibrate', [ReportController::class, 'recalibratePosPopularity']);
        Route::get('/sales-by-category', [ReportController::class, 'profitByCategory']);
        Route::get('/sales-by-category/export', [ReportController::class, 'exportProfitByCategory']);
        Route::get('/sales-by-category/pdf', [ReportController::class, 'exportPdfByCategory']);
        Route::get('/sales-by-brand', [ReportController::class, 'profitByBrand']);
        Route::get('/monthly-balance', [ReportController::class, 'monthlyBalance']);
        Route::get('/monthly-balance/export', [ReportController::class, 'exportMonthlyBalanceExcel']);
        Route::get('/monthly-balance/pdf', [ReportController::class, 'exportMonthlyBalancePdf']);
        Route::get('/waste', [ProductBatchController::class, 'wasteReport']);
        Route::get('/vat-sales', [ReportController::class, 'vatSales']);
        Route::get('/vat-sales/export', [ReportController::class, 'exportVatSalesExcel']);
        Route::get('/vat-sales/pdf', [ReportController::class, 'exportVatSalesPdf']);

        Route::middleware(['feature:multi_rubro'])->group(function () {
            Route::get('/sales-by-rubro/export', [ReportController::class, 'exportProfitByRubro']);
            Route::get('/sales-by-rubro/pdf', [ReportController::class, 'exportPdfByRubro']);
            Route::get('/sales-by-rubro', [ReportController::class, 'profitByRubro']);
        });

        Route::middleware(['feature:current_accounts'])->group(function () {
            Route::get('/internal-consumption', [ReportController::class, 'internalConsumption']);
        });

        Route::middleware(['feature:suppliers'])->group(function () {
            Route::get('/vat-purchases/export', [ReportController::class, 'exportVatPurchasesExcel']);
            Route::get('/vat-purchases/pdf', [ReportController::class, 'exportVatPurchasesPdf']);
            Route::get('/vat-purchases', [ReportController::class, 'vatPurchases']);
            Route::get('/vat-position', [ReportController::class, 'vatPosition']);
        });

        Route::middleware(['feature:expenses'])->group(function () {
            Route::get('/expenses-analysis/export', [ReportController::class, 'exportExpensesAnalysisExcel']);
            Route::get('/expenses-analysis/pdf', [ReportController::class, 'exportExpensesAnalysisPdf']);
            Route::get('/expenses-analysis', [ReportController::class, 'expensesAnalysis']);
        });
    });

    // ── Módulo de Inteligencia de Inventario y Alertas de Vencimiento ──
    Route::get('/inventory/alerts', [ProductController::class, 'inventoryAlerts']);
    Route::post('/inventory/alerts/{product}/snooze', [ProductController::class, 'snoozeExpirationAlert']);

    // ── Módulo Logística (Remitos / Corralón) ──────────────────────────
    Route::middleware(['feature:logistics', 'permission.or.pin:'.Permissions::MANAGE_DELIVERY_NOTES])
        ->prefix('delivery-notes')
        ->group(function () {
            Route::get('/', [DeliveryNoteController::class, 'index']);
            Route::post('/from-sale/{saleId}', [DeliveryNoteController::class, 'generateFromSale']);
            Route::put('/{id}/deliver', [DeliveryNoteController::class, 'updateDelivery']);
        });
    // Mobile Scanner Module
    Route::post('/mobile/scan', [MobileScannerController::class, 'scan']);
    Route::post('/mobile/print-label', [MobileScannerController::class, 'printLabel']);

    // ── Módulo Ofertas y Promociones ─────────────────────────────────
    Route::prefix('offers')->group(function () {
        Route::get('/', [OfferController::class, 'index']);
        Route::get('/active', [OfferController::class, 'active']);
        Route::post('/', [OfferController::class, 'store'])
            ->middleware('permission.or.pin:'.Permissions::APPLY_DISCOUNTS);
        Route::put('/{offer}', [OfferController::class, 'update'])
            ->middleware('permission.or.pin:'.Permissions::APPLY_DISCOUNTS);
        Route::post('/{offer}/relaunch', [OfferController::class, 'relaunch'])
            ->middleware('permission.or.pin:'.Permissions::APPLY_DISCOUNTS);
        Route::patch('/{offer}/toggle-status', [OfferController::class, 'toggleStatus'])
            ->middleware('permission.or.pin:'.Permissions::APPLY_DISCOUNTS);
        Route::delete('/{offer}', [OfferController::class, 'destroy'])
            ->middleware('permission.or.pin:'.Permissions::APPLY_DISCOUNTS);
    });
});
