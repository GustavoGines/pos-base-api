<?php

namespace App\Services;

use App\Http\Controllers\Api\SupplierInvoiceController;
use App\Jobs\SyncProductStockToPlatformsJob;
use App\Models\Brand;
use App\Models\BusinessSetting;
use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\Category;
use App\Models\Concerns\SchemaSafeSoftDeletes;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Offer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Quote;
use App\Models\Rubro;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator as ConcreteLengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class TrashService
{
    /**
     * Orden topológico estricto Padre -> Hijo para restauraciones masivas sin huérfanos.
     * Excluye deliberadamente `cash_movements` por inmutabilidad contable.
     *
     * @var array<int, string>
     */
    public const RESTORE_ORDER_PARENT_FIRST = [
        'rubros',
        'categories',
        'brands',
        'expense_categories',
        'cash_registers',
        'payment_methods',
        'users',
        'suppliers',
        'customers',
        'products',
        'offers',
        'quotes',
        'supplier_invoices',
    ];

    /**
     * Orden topológico estricto Hijo -> Padre para destrucción permanente segura.
     *
     * @var array<int, string>
     */
    public const PURGE_ORDER_CHILD_FIRST = [
        'cash_movements',
        'supplier_invoices',
        'quotes',
        'offers',
        'products',
        'customers',
        'suppliers',
        'users',
        'payment_methods',
        'cash_registers',
        'expense_categories',
        'brands',
        'categories',
        'rubros',
    ];

    /**
     * Etiquetas legibles por módulo para reportes de operaciones en lote.
     *
     * @var array<string, string>
     */
    public const MODEL_LABELS = [
        'customers' => 'Clientes',
        'products' => 'Productos',
        'categories' => 'Categorías',
        'brands' => 'Marcas',
        'rubros' => 'Rubros',
        'offers' => 'Ofertas',
        'quotes' => 'Presupuestos',
        'suppliers' => 'Proveedores',
        'supplier_invoices' => 'Facturas de Proveedor',
        'cash_movements' => 'Gastos y Movimientos',
        'expense_categories' => 'Categorías de Gastos',
        'cash_registers' => 'Cajas Registradoras',
        'payment_methods' => 'Métodos de Pago',
        'users' => 'Empleados',
    ];

    public static function isSupportedModel(string $modelType): bool
    {
        return array_key_exists($modelType, self::MODEL_LABELS);
    }

    public static function resolveActorId(?Request $request = null): ?int
    {
        if (! $request) {
            return null;
        }

        $user = $request->user()
            ?? $request->attributes->get('authenticated_user')
            ?? $request->attributes->get('authorized_by_admin');

        if ($user instanceof User) {
            return (int) $user->id;
        }

        $token = $request->header('X-Session-Token');
        if (is_string($token) && trim($token) !== '') {
            $found = User::withoutGlobalScope('visible')
                ->where('session_token', trim($token))
                ->value('id');

            return $found ? (int) $found : null;
        }

        return null;
    }

    public static function stampDeletedBy(Model $item, ?Request $request = null): void
    {
        $table = $item->getTable();
        if (! SchemaSafeSoftDeletes::tableHasDeletedById($table, $item->getConnectionName())) {
            return;
        }

        $actorId = self::resolveActorId($request);
        if ($actorId !== null) {
            $item->forceFill(['deleted_by_id' => $actorId])->saveQuietly();
        }
    }

    public function getModelQuery(string $modelType): Builder
    {
        $table = $this->resolveTableName($modelType);
        $hasDeletedBy = $modelType === 'cash_movements'
            ? SchemaSafeSoftDeletes::hasColumn('cash_movements', 'deleted_by')
            : SchemaSafeSoftDeletes::tableHasDeletedById($table);
        $deletedByRel = $hasDeletedBy ? ['deletedBy:id,name'] : [];

        return match ($modelType) {
            'customers' => Customer::with($deletedByRel)->onlyTrashed(),
            'products' => Product::with(array_merge(['category:id,name', 'brand:id,name', 'supplier:id,name'], $deletedByRel))->onlyTrashed(),
            'suppliers' => Supplier::with($deletedByRel)->onlyTrashed(),
            'supplier_invoices' => SupplierInvoice::with(array_merge(['supplier:id,name,cuit', 'user:id,name'], $deletedByRel))
                ->withCount('items')
                ->onlyTrashed(),
            'cash_movements' => CashMovement::with(array_merge(['user:id,name', 'authorizer:id,name', 'supplier:id,name', 'check'], $deletedByRel))->onlyTrashed(),
            'cash_registers' => CashRegister::with($deletedByRel)->onlyTrashed(),
            'expense_categories' => ExpenseCategory::with($deletedByRel)->onlyTrashed(),
            'categories' => Category::with(array_merge(['rubro:id,name'], $deletedByRel))->onlyTrashed(),
            'brands' => Brand::with($deletedByRel)->onlyTrashed(),
            'rubros' => Rubro::with($deletedByRel)->onlyTrashed(),
            'offers' => Offer::with($deletedByRel)->withCount('allProducts')->onlyTrashed(),
            'quotes' => Quote::with(array_merge(['user:id,name'], $deletedByRel))->withCount('items')->onlyTrashed(),
            'users' => User::with($deletedByRel)->onlyTrashed(),
            'payment_methods' => PaymentMethod::with($deletedByRel)->onlyTrashed(),
            default => abort(404, 'Modelo no soportado para la papelera de reciclaje.'),
        };
    }

    public function applyFilters(Builder $query, string $modelType, ?string $search = null, ?string $period = null): Builder
    {
        $cleanSearch = trim((string) $search);
        if ($cleanSearch !== '') {
            $like = '%'.$cleanSearch.'%';
            $query->where(function (Builder $q) use ($like, $modelType) {
                switch ($modelType) {
                    case 'customers':
                        $q->where('name', 'like', $like)
                            ->orWhere('document_number', 'like', $like)
                            ->orWhere('phone', 'like', $like);
                        break;
                    case 'products':
                        $q->where('name', 'like', $like)
                            ->orWhere('barcode', 'like', $like)
                            ->orWhere('internal_code', 'like', $like);
                        if (Schema::hasColumn('products', 'supplier_sku')) {
                            $q->orWhere('supplier_sku', 'like', $like);
                        }
                        break;
                    case 'suppliers':
                        $q->where('name', 'like', $like)
                            ->orWhere('cuit', 'like', $like)
                            ->orWhere('contact_name', 'like', $like)
                            ->orWhere('phone', 'like', $like);
                        break;
                    case 'supplier_invoices':
                        $q->where('invoice_number', 'like', $like)
                            ->orWhere('description', 'like', $like)
                            ->orWhere('deletion_reason', 'like', $like)
                            ->orWhereHas('supplier', function (Builder $sq) use ($like) {
                                $sq->withTrashed()->where(function (Builder $inner) use ($like) {
                                    $inner->where('name', 'like', $like)->orWhere('cuit', 'like', $like);
                                });
                            });
                        break;
                    case 'cash_movements':
                        $q->where('category', 'like', $like)
                            ->orWhere('description', 'like', $like)
                            ->orWhere('receipt_number', 'like', $like);
                        break;
                    case 'quotes':
                        $q->where('quote_number', 'like', $like)
                            ->orWhere('customer_name', 'like', $like)
                            ->orWhere('customer_phone', 'like', $like)
                            ->orWhere('notes', 'like', $like);
                        break;
                    case 'offers':
                        $q->where('name', 'like', $like)
                            ->orWhere('description', 'like', $like);
                        break;
                    case 'users':
                        $q->where('name', 'like', $like)
                            ->orWhere('email', 'like', $like)
                            ->orWhere('role', 'like', $like);
                        break;
                    case 'payment_methods':
                        $q->where('name', 'like', $like)
                            ->orWhere('code', 'like', $like);
                        break;
                    case 'categories':
                    case 'brands':
                    case 'rubros':
                        $q->where('name', 'like', $like)
                            ->orWhere('description', 'like', $like);
                        break;
                    default:
                        $q->where('name', 'like', $like);
                        break;
                }
            });
        }

        if ($period === 'today') {
            $query->where('deleted_at', '>=', now()->startOfDay());
        } elseif ($period === '7d') {
            $query->where('deleted_at', '>=', now()->subDays(7));
        } elseif ($period === '30d_plus') {
            $query->where('deleted_at', '<', now()->subDays(30));
        }

        return $query;
    }

    /**
     * Resumen ultraliviano con contadores por entidad para los badges de la Papelera.
     */
    public function getSummary(): array
    {
        $counts = [];
        $total = 0;

        foreach (array_keys(self::MODEL_LABELS) as $modelKey) {
            $tableName = $this->resolveTableName($modelKey);
            if (! SchemaSafeSoftDeletes::tableHasDeletedAt($tableName)) {
                $counts[$modelKey] = 0;

                continue;
            }

            if ($modelKey === 'users') {
                $count = (int) User::onlyTrashed()->count();
            } else {
                $count = (int) DB::table($tableName)->whereNotNull('deleted_at')->count();
            }

            $counts[$modelKey] = $count;
            $total += $count;
        }

        $nonRestorable = $counts['cash_movements'] ?? 0;

        return [
            'counts' => $counts,
            'total' => $total,
            'restorable_total' => max(0, $total - $nonRestorable),
        ];
    }

    /**
     * Lista paginada compatible con v1.8.5 / v2.2.0 enriquecida con metadatos de protección contable.
     */
    public function listTrashed(
        string $modelType,
        ?string $search = null,
        int $perPage = 50,
        ?string $period = null
    ): LengthAwarePaginator {
        if (! self::isSupportedModel($modelType)) {
            abort(404, 'Modelo no soportado para la papelera de reciclaje.');
        }

        $safePerPage = max(1, min(200, $perPage));
        $tableName = $this->resolveTableName($modelType);
        if (! SchemaSafeSoftDeletes::tableHasDeletedAt($tableName)) {
            return new ConcreteLengthAwarePaginator(collect(), 0, $safePerPage, 1);
        }

        $query = $this->getModelQuery($modelType);
        $this->applyFilters($query, $modelType, $search, $period);

        $paginator = $query->orderBy('deleted_at', 'desc')->paginate($safePerPage);

        $paginator->getCollection()->transform(function (Model $item) use ($modelType) {
            $protectionReason = $this->evaluateForceDeleteGuard($modelType, $item);
            $item->setAttribute('can_force_delete', $protectionReason === null);
            $item->setAttribute('protection_reason', $protectionReason);
            $item->setAttribute('can_restore', $modelType !== 'cash_movements');

            return $item;
        });

        return $paginator;
    }

    /**
     * Determina si un registro puede destruirse físicamente sin violar trazabilidad contable,
     * Kardex, ventas, facturas de proveedor, cuentas corrientes ni auditorías.
     */
    public function canForceDelete(string $modelType, Model $item): bool
    {
        return $this->evaluateForceDeleteGuard($modelType, $item) === null;
    }

    /**
     * Retorna `null` si es 100% seguro destruir físicamente el registro, o el motivo exacto
     * de protección contable/histórica en caso contrario.
     */
    public function evaluateForceDeleteGuard(string $modelType, Model $item): ?string
    {
        $id = (int) $item->getKey();

        return match ($modelType) {
            'products' => $this->guardProductForceDelete($id),
            'customers' => $this->guardCustomerForceDelete($item, $id),
            'suppliers' => $this->guardSupplierForceDelete($item, $id),
            'supplier_invoices' => $this->guardSupplierInvoiceForceDelete($item, $id),
            'cash_movements' => $this->guardCashMovementForceDelete($item),
            'cash_registers' => $this->guardCashRegisterForceDelete($id),
            'expense_categories' => $this->guardExpenseCategoryForceDelete($id),
            'categories' => $this->guardCategoryForceDelete($id),
            'brands' => $this->guardBrandForceDelete($id),
            'rubros' => $this->guardRubroForceDelete($item, $id),
            'quotes' => $this->guardQuoteForceDelete($item),
            'offers' => null,
            'users' => $this->guardUserForceDelete($item, $id),
            'payment_methods' => $this->guardPaymentMethodForceDelete($item, $id),
            default => 'Modelo no soportado.',
        };
    }

    /**
     * Restaura un único registro validando colisiones de unicidad, cupos de licencia
     * y restaurando padres en Papelera si `$autoRestoreParents` es verdadero.
     */
    public function restoreSingle(
        Request $request,
        string $modelType,
        int $id,
        bool $autoRestoreParents = true
    ): Model {
        if ($modelType === 'cash_movements') {
            throw new DomainException(
                'Por seguridad contable, los movimientos de dinero anulados no se pueden restaurar. Debe registrar un movimiento nuevo.'
            );
        }

        if ($modelType === 'supplier_invoices') {
            return $this->restoreSupplierInvoiceWithDependencies($request, $id, $autoRestoreParents);
        }

        $item = $this->getModelQuery($modelType)->findOrFail($id);

        $affectedProductIdsForSync = [];
        $shouldFlushReportCache = false;

        DB::transaction(function () use (
            $request,
            $modelType,
            $item,
            $autoRestoreParents,
            &$affectedProductIdsForSync,
            &$shouldFlushReportCache
        ) {
            $locked = $this->getModelQuery($modelType)->lockForUpdate()->findOrFail($item->getKey());

            switch ($modelType) {
                case 'customers':
                    $this->validateCustomerRestore($locked);
                    $this->clearDeletedByAndRestore($locked);
                    break;

                case 'products':
                    $this->validateProductRestore($locked);
                    if ($autoRestoreParents) {
                        $this->restoreProductParentsIfNeeded($request, $locked);
                    }
                    $this->clearDeletedByAndRestore($locked);
                    $affectedProductIdsForSync[] = (int) $locked->id;
                    $shouldFlushReportCache = true;
                    break;

                case 'suppliers':
                    $this->validateSupplierRestore($locked);
                    $this->clearDeletedByAndRestore($locked);
                    break;

                case 'cash_registers':
                    $this->validateSimpleNameRestore('cash_registers', $locked, 'otra caja registradora activa');
                    $locked->is_active = true;
                    $this->clearDeletedByAndRestore($locked);
                    break;

                case 'expense_categories':
                    $this->validateSimpleNameRestore('expense_categories', $locked, 'otra categoría de gasto activa');
                    $locked->is_active = true;
                    $this->clearDeletedByAndRestore($locked);
                    $shouldFlushReportCache = true;
                    break;

                case 'categories':
                    $this->validateSimpleNameRestore('categories', $locked, 'otra categoría activa');
                    $this->resolveCategoryRubroOnRestore($request, $locked, $autoRestoreParents);
                    $this->clearDeletedByAndRestore($locked);
                    $shouldFlushReportCache = true;
                    break;

                case 'brands':
                    $this->validateSimpleNameRestore('brands', $locked, 'otra marca activa');
                    $this->clearDeletedByAndRestore($locked);
                    $shouldFlushReportCache = true;
                    break;

                case 'rubros':
                    $this->validateRubroRestore($locked);
                    $this->clearDeletedByAndRestore($locked);
                    $shouldFlushReportCache = true;
                    break;

                case 'offers':
                    $this->clearDeletedByAndRestore($locked);
                    break;

                case 'quotes':
                    if (Quote::where('id', '!=', $locked->id)
                        ->where('quote_number', $locked->quote_number)
                        ->exists()) {
                        throw new DomainException(
                            "No se puede restaurar este presupuesto porque ya existe otro activo con el número {$locked->quote_number}."
                        );
                    }
                    $this->clearDeletedByAndRestore($locked);
                    break;

                case 'users':
                    $this->validateUserRestore($locked);
                    $locked->session_token = null;
                    $this->clearDeletedByAndRestore($locked);
                    break;

                case 'payment_methods':
                    $this->validatePaymentMethodRestore($locked);
                    $locked->is_active = true;
                    $this->clearDeletedByAndRestore($locked);
                    break;
            }
        });

        if ($shouldFlushReportCache) {
            ReportCacheService::flush();
        }
        if (! empty($affectedProductIdsForSync)) {
            SyncProductStockToPlatformsJob::dispatchForProducts($affectedProductIdsForSync);
        }

        return $item->fresh();
    }

    /**
     * Destruye permanentemente un registro verificando previamente el Guardia Contable
     * y limpiando archivos públicos huérfanos en disco tras confirmar la transacción.
     */
    public function forceDeleteSingle(string $modelType, int $id): void
    {
        $item = $this->getModelQuery($modelType)->findOrFail($id);

        $guardReason = $this->evaluateForceDeleteGuard($modelType, $item);
        if ($guardReason !== null) {
            throw new DomainException(
                "No se puede destruir permanentemente porque tiene historial asociado ({$guardReason}) Manténgalo en la papelera por seguridad contable."
            );
        }

        $candidatePublicFile = $this->extractPublicFilePath($modelType, $item);

        try {
            DB::transaction(function () use ($modelType, $id) {
                $locked = $this->getModelQuery($modelType)->lockForUpdate()->findOrFail($id);
                $recheck = $this->evaluateForceDeleteGuard($modelType, $locked);
                if ($recheck !== null) {
                    throw new DomainException(
                        "No se puede destruir permanentemente porque tiene historial asociado ({$recheck}) Manténgalo en la papelera por seguridad contable."
                    );
                }

                if ($modelType === 'offers' && Schema::hasTable('offer_products')) {
                    DB::table('offer_products')->where('offer_id', $locked->getKey())->delete();
                }
                if ($modelType === 'quotes' && Schema::hasTable('quote_items')) {
                    DB::table('quote_items')->where('quote_id', $locked->getKey())->delete();
                }
                if ($modelType === 'products') {
                    $pid = (int) $locked->getKey();
                    if (Schema::hasTable('offer_products')) {
                        DB::table('offer_products')->where('product_id', $pid)->delete();
                    }
                    if (Schema::hasTable('product_price_tiers')) {
                        DB::table('product_price_tiers')->where('product_id', $pid)->delete();
                    }
                    if (Schema::hasTable('product_combos')) {
                        DB::table('product_combos')->where('parent_product_id', $pid)->delete();
                    }
                    if (Schema::hasTable('product_recipe_items')) {
                        DB::table('product_recipe_items')->where('parent_product_id', $pid)->delete();
                    }
                }
                if ($modelType === 'supplier_invoices') {
                    if (SupplierInvoice::hasExternalFreightMovementColumn()
                        && ! empty($locked->external_freight_cash_movement_id)
                        && Schema::hasTable('cash_movements')) {
                        DB::table('cash_movements')
                            ->where('id', (int) $locked->external_freight_cash_movement_id)
                            ->whereNotNull('deleted_at')
                            ->whereNull('cash_shift_id')
                            ->delete();
                    }
                }
                if ($modelType === 'cash_movements') {
                    if (SupplierInvoice::hasExternalFreightMovementColumn() && Schema::hasTable('supplier_invoices')) {
                        DB::table('supplier_invoices')
                            ->where('external_freight_cash_movement_id', (int) $locked->getKey())
                            ->update(['external_freight_cash_movement_id' => null]);
                    }
                }
                if ($modelType === 'users') {
                    $uid = (int) $locked->getKey();
                    foreach (array_keys(self::MODEL_LABELS) as $mKey) {
                        $tbl = $this->resolveTableName($mKey);
                        if ($mKey !== 'cash_movements' && SchemaSafeSoftDeletes::tableHasDeletedById($tbl)) {
                            DB::table($tbl)->where('deleted_by_id', $uid)->update(['deleted_by_id' => null]);
                        }
                    }
                }

                $locked->forceDelete();
            });
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23000') {
                throw new DomainException(
                    'No se puede destruir permanentemente porque tiene historial u otros registros asociados en el sistema (por ej. pagos o facturas). Manténgalo en la papelera por seguridad contable.'
                );
            }
            throw $e;
        }

        if ($candidatePublicFile !== null) {
            $this->deletePublicFileIfOrphan($modelType, $candidatePublicFile);
        }
    }

    /**
     * Restaura un lote de IDs de una entidad con éxito parcial (aislamiento individual).
     *
     * @param  array<int, int>  $ids
     */
    public function bulkRestore(Request $request, string $modelType, array $ids): array
    {
        if (! self::isSupportedModel($modelType)) {
            abort(404, 'Modelo no soportado para la papelera de reciclaje.');
        }

        if ($modelType === 'cash_movements') {
            return [
                'processed_count' => 0,
                'skipped_count' => count($ids),
                'skipped_details' => [[
                    'id' => 0,
                    'model' => 'cash_movements',
                    'title' => 'Gastos y Movimientos de Caja',
                    'reason' => 'Por seguridad contable, los movimientos de caja anulados no pueden restaurarse.',
                ]],
                'message' => 'Los movimientos de caja anulados no admiten restauración.',
            ];
        }

        $cleanIds = array_values(array_unique(array_map('intval', $ids)));
        $itemsById = $this->getModelQuery($modelType)->whereIn('id', $cleanIds)->get()->keyBy('id');

        $processed = 0;
        $skippedDetails = [];

        foreach ($cleanIds as $id) {
            $existing = $itemsById->get($id);
            if (! $existing) {
                continue;
            }

            try {
                $this->restoreSingle($request, $modelType, $id, true);
                $processed++;
            } catch (DomainException|InvalidArgumentException $e) {
                $skippedDetails[] = [
                    'id' => $id,
                    'model' => $modelType,
                    'title' => $this->describeItemTitle($modelType, $existing),
                    'reason' => $e->getMessage(),
                ];
            } catch (\Throwable $e) {
                $skippedDetails[] = [
                    'id' => $id,
                    'model' => $modelType,
                    'title' => $this->describeItemTitle($modelType, $existing),
                    'reason' => $e instanceof QueryException
                        ? 'No se pudo restaurar el registro por un error interno de base de datos.'
                        : 'No se pudo restaurar el registro: '.$e->getMessage(),
                ];
            }
        }

        $skipped = count($skippedDetails);

        return [
            'processed_count' => $processed,
            'skipped_count' => $skipped,
            'skipped_details' => $skippedDetails,
            'message' => $this->buildBatchMessage('restauraron', 'restauró', $processed, $skipped),
        ];
    }

    /**
     * Restaura todos los elementos de una categoría o de toda la Papelera en orden topológico Padre -> Hijo.
     */
    public function restoreAll(
        Request $request,
        string $targetModel = 'all',
        ?string $search = null,
        ?string $period = null
    ): array {
        if ($targetModel !== 'all' && ! self::isSupportedModel($targetModel)) {
            abort(404, 'Modelo no soportado para la papelera de reciclaje.');
        }

        if ($targetModel === 'cash_movements') {
            return [
                'processed_count' => 0,
                'skipped_count' => 0,
                'skipped_details' => [],
                'by_model' => [],
                'message' => 'Por seguridad contable, los movimientos de caja anulados no pueden restaurarse.',
            ];
        }

        $modelsToProcess = $targetModel === 'all'
            ? self::RESTORE_ORDER_PARENT_FIRST
            : [$targetModel];

        $totalProcessed = 0;
        $skippedDetails = [];
        $byModel = [];

        foreach ($modelsToProcess as $modelKey) {
            $tableName = $this->resolveTableName($modelKey);
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'deleted_at')) {
                continue;
            }

            $query = $this->getModelQuery($modelKey);
            if ($targetModel !== 'all') {
                $this->applyFilters($query, $modelKey, $search, $period);
            }

            $ids = $query->orderBy('id', 'asc')->pluck('id')->map(fn ($v) => (int) $v)->all();
            if (empty($ids)) {
                continue;
            }

            $res = $this->bulkRestore($request, $modelKey, $ids);
            $totalProcessed += $res['processed_count'];
            $byModel[$modelKey] = $res['processed_count'];
            foreach ($res['skipped_details'] as $detail) {
                $skippedDetails[] = $detail;
            }
        }

        $skipped = count($skippedDetails);

        return [
            'processed_count' => $totalProcessed,
            'skipped_count' => $skipped,
            'skipped_details' => $skippedDetails,
            'by_model' => $byModel,
            'message' => $this->buildBatchMessage('restauraron', 'restauró', $totalProcessed, $skipped),
        ];
    }

    /**
     * Destruye permanentemente un lote de IDs protegiendo registros con historial contable.
     *
     * @param  array<int, int>  $ids
     */
    public function bulkForceDelete(string $modelType, array $ids): array
    {
        if (! self::isSupportedModel($modelType)) {
            abort(404, 'Modelo no soportado para la papelera de reciclaje.');
        }

        $cleanIds = array_values(array_unique(array_map('intval', $ids)));
        $itemsById = $this->getModelQuery($modelType)->whereIn('id', $cleanIds)->get()->keyBy('id');

        $processed = 0;
        $skippedDetails = [];

        foreach ($cleanIds as $id) {
            $existing = $itemsById->get($id);
            if (! $existing) {
                continue;
            }

            try {
                $this->forceDeleteSingle($modelType, $id);
                $processed++;
            } catch (DomainException $e) {
                $skippedDetails[] = [
                    'id' => $id,
                    'model' => $modelType,
                    'title' => $this->describeItemTitle($modelType, $existing),
                    'reason' => $this->evaluateForceDeleteGuard($modelType, $existing) ?? $e->getMessage(),
                ];
            } catch (\Throwable $e) {
                $skippedDetails[] = [
                    'id' => $id,
                    'model' => $modelType,
                    'title' => $this->describeItemTitle($modelType, $existing),
                    'reason' => $e instanceof QueryException
                        ? 'No se pudo destruir el registro por un error interno de base de datos.'
                        : 'No se pudo destruir el registro: '.$e->getMessage(),
                ];
            }
        }

        $skipped = count($skippedDetails);

        return [
            'processed_count' => $processed,
            'skipped_count' => $skipped,
            'skipped_details' => $skippedDetails,
            'message' => $this->buildBatchMessage('eliminaron definitivamente', 'eliminó definitivamente', $processed, $skipped, true),
        ];
    }

    /**
     * Vacía una categoría o toda la Papelera en orden inverso Hijo -> Padre,
     * preservando intactos todos los registros protegidos por historial contable o fiscal.
     */
    public function emptyTrash(
        string $targetModel = 'all',
        ?string $search = null,
        ?string $period = null,
        ?Carbon $olderThan = null
    ): array {
        if ($targetModel !== 'all' && ! self::isSupportedModel($targetModel)) {
            abort(404, 'Modelo no soportado para la papelera de reciclaje.');
        }

        $modelsToProcess = $targetModel === 'all'
            ? self::PURGE_ORDER_CHILD_FIRST
            : [$targetModel];

        $totalProcessed = 0;
        $skippedDetails = [];
        $byModel = [];

        foreach ($modelsToProcess as $modelKey) {
            $tableName = $this->resolveTableName($modelKey);
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'deleted_at')) {
                continue;
            }

            $query = $this->getModelQuery($modelKey);
            if ($targetModel !== 'all') {
                $this->applyFilters($query, $modelKey, $search, $period);
            }
            if ($olderThan !== null) {
                $query->where('deleted_at', '<', $olderThan);
            }

            $ids = $query->orderBy('id', 'desc')->pluck('id')->map(fn ($v) => (int) $v)->all();
            if (empty($ids)) {
                continue;
            }

            $res = $this->bulkForceDelete($modelKey, $ids);
            $totalProcessed += $res['processed_count'];
            $byModel[$modelKey] = $res['processed_count'];
            foreach ($res['skipped_details'] as $detail) {
                $skippedDetails[] = $detail;
            }
        }

        $skipped = count($skippedDetails);

        return [
            'processed_count' => $totalProcessed,
            'skipped_count' => $skipped,
            'skipped_details' => $skippedDetails,
            'by_model' => $byModel,
            'message' => $this->buildBatchMessage('eliminaron definitivamente', 'eliminó definitivamente', $totalProcessed, $skipped, true),
        ];
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Guardias Contables de Destrucción Física (`canForceDelete`)
    // ──────────────────────────────────────────────────────────────────────────

    private function guardProductForceDelete(int $id): ?string
    {
        if (Schema::hasTable('sale_items') && DB::table('sale_items')->where('product_id', $id)->exists()) {
            return 'Tiene ventas registradas en el historial.';
        }
        if (Schema::hasTable('stock_movements') && DB::table('stock_movements')->where('product_id', $id)->exists()) {
            return 'Tiene movimientos registrados en el Kardex de stock.';
        }
        if (Schema::hasTable('supplier_invoice_items') && DB::table('supplier_invoice_items')->where('product_id', $id)->exists()) {
            return 'Está vinculado a comprobantes de compra de proveedores.';
        }
        if (Schema::hasTable('delivery_note_items') && DB::table('delivery_note_items')->where('product_id', $id)->exists()) {
            return 'Está vinculado a remitos logísticos.';
        }
        if (Schema::hasTable('product_batches') && DB::table('product_batches')->where('product_id', $id)->exists()) {
            return 'Tiene lotes de trazabilidad registrados.';
        }
        if (Schema::hasTable('sale_item_batch_allocations') && DB::table('sale_item_batch_allocations')->where('product_id', $id)->exists()) {
            return 'Tiene asignaciones de lotes en ventas.';
        }
        if (Schema::hasTable('production_orders') && DB::table('production_orders')->where('product_id', $id)->exists()) {
            return 'Tiene órdenes de producción registradas.';
        }
        if (Schema::hasTable('production_order_consumptions') && DB::table('production_order_consumptions')->where('ingredient_product_id', $id)->exists()) {
            return 'Fue utilizado como insumo en órdenes de producción.';
        }
        if (Schema::hasTable('product_recipe_items') && DB::table('product_recipe_items')->where('ingredient_product_id', $id)->exists()) {
            return 'Participa como ingrediente en la receta de otro artículo.';
        }
        if (Schema::hasTable('product_combos') && DB::table('product_combos')->where('child_product_id', $id)->exists()) {
            return 'Participa como componente dentro de un combo.';
        }
        if (Schema::hasTable('quote_items') && DB::table('quote_items')->where('product_id', $id)->exists()) {
            return 'Está incluido en presupuestos emitidos.';
        }
        if (Schema::hasTable('ecommerce_product_mappings') && DB::table('ecommerce_product_mappings')->where('product_id', $id)->exists()) {
            return 'Tiene vinculaciones activas con tiendas E-commerce.';
        }
        if (Schema::hasTable('bulk_price_history_items') && DB::table('bulk_price_history_items')->where('product_id', $id)->exists()) {
            return 'Posee historial de actualizaciones masivas de precios.';
        }

        return null;
    }

    private function guardCustomerForceDelete(Model $item, int $id): ?string
    {
        if (abs((float) ($item->balance ?? 0)) > 0.001) {
            return 'Registra saldo distinto de cero en cuenta corriente.';
        }
        if (Schema::hasTable('sales') && DB::table('sales')->where('customer_id', $id)->exists()) {
            return 'Tiene ventas históricas asociadas.';
        }
        if (Schema::hasTable('customer_transactions') && DB::table('customer_transactions')->where('customer_id', $id)->exists()) {
            return 'Tiene movimientos históricos en cuenta corriente.';
        }
        if (Schema::hasTable('third_party_checks') && DB::table('third_party_checks')->where('customer_id', $id)->exists()) {
            return 'Tiene cheques de terceros vinculados.';
        }

        return null;
    }

    private function guardSupplierForceDelete(Model $item, int $id): ?string
    {
        if (abs((float) ($item->balance ?? 0)) > 0.009) {
            return 'Registra saldo pendiente con el proveedor.';
        }
        if (Schema::hasTable('supplier_invoices') && DB::table('supplier_invoices')->where('supplier_id', $id)->exists()) {
            return 'Tiene comprobantes de compra históricos registrados.';
        }
        if (Schema::hasTable('cash_movements') && DB::table('cash_movements')->where('supplier_id', $id)->exists()) {
            return 'Tiene pagos o movimientos de caja asociados.';
        }
        if (Schema::hasTable('third_party_checks') && DB::table('third_party_checks')->where('supplier_id', $id)->exists()) {
            return 'Tiene cheques endosados asociados.';
        }
        if (Schema::hasTable('products') && DB::table('products')->where('supplier_id', $id)->exists()) {
            return 'Tiene productos vinculados en el catálogo o en papelera.';
        }
        if (Schema::hasTable('product_batches') && DB::table('product_batches')->where('supplier_id', $id)->exists()) {
            return 'Tiene lotes de mercadería asociados.';
        }

        return null;
    }

    private function guardSupplierInvoiceForceDelete(Model $item, int $id): ?string
    {
        if (Schema::hasTable('stock_movements') && DB::table('stock_movements')->where('supplier_invoice_id', $id)->exists()) {
            return 'Generó movimientos en el Kardex de stock.';
        }
        if (Schema::hasTable('product_batches') && DB::table('product_batches')->where('supplier_invoice_id', $id)->exists()) {
            return 'Originó lotes de mercadería con trazabilidad.';
        }
        if (Schema::hasTable('supplier_invoice_audits') && DB::table('supplier_invoice_audits')->where('supplier_invoice_id', $id)->exists()) {
            return 'Posee bitácora de auditoría contable registrada.';
        }
        if (SupplierInvoice::hasExternalFreightMovementColumn()
            && ! empty($item->external_freight_cash_movement_id)
            && Schema::hasTable('cash_movements')) {
            $linkedMov = DB::table('cash_movements')
                ->where('id', (int) $item->external_freight_cash_movement_id)
                ->first();
            if ($linkedMov !== null && (
                $linkedMov->deleted_at === null
                || $linkedMov->cash_shift_id !== null
                || $linkedMov->supplier_id !== null
                || $linkedMov->check_id !== null
            )) {
                return 'Posee un movimiento de pago de transporte registrado en Caja.';
            }
        }

        return null;
    }

    private function guardCashMovementForceDelete(Model $item): ?string
    {
        $rawShiftId = $item->getRawOriginal('cash_shift_id');
        if ($rawShiftId !== null && (int) $rawShiftId > 0) {
            return 'Pertenece a la auditoría de un turno de caja.';
        }
        if (! empty($item->supplier_id)) {
            return 'Está vinculado al historial contable de un proveedor.';
        }
        if (! empty($item->check_id)) {
            return 'Está vinculado a un cheque de terceros.';
        }
        if (SupplierInvoice::hasExternalFreightMovementColumn()
            && Schema::hasTable('supplier_invoices')
            && DB::table('supplier_invoices')
                ->where('external_freight_cash_movement_id', $item->getKey())
                ->whereNull('deleted_at')
                ->exists()) {
            return 'Está vinculado al pago de transporte de un comprobante de compra activo.';
        }

        return null;
    }

    private function guardCashRegisterForceDelete(int $id): ?string
    {
        if ($id === 1) {
            return 'La Caja Principal del sistema no puede destruirse.';
        }
        if (Schema::hasTable('cash_shifts') && DB::table('cash_shifts')->where('cash_register_id', $id)->exists()) {
            return 'Tiene turnos de caja históricos registrados.';
        }

        return null;
    }

    private function guardExpenseCategoryForceDelete(int $id): ?string
    {
        if (Schema::hasTable('cash_movements') && DB::table('cash_movements')->where('expense_category_id', $id)->exists()) {
            return 'Tiene gastos o movimientos históricos asociados.';
        }

        return null;
    }

    private function guardCategoryForceDelete(int $id): ?string
    {
        if (Schema::hasTable('products') && DB::table('products')->where('category_id', $id)->exists()) {
            return 'Tiene productos vinculados (activos o en papelera).';
        }

        return null;
    }

    private function guardBrandForceDelete(int $id): ?string
    {
        if (Schema::hasTable('products') && DB::table('products')->where('brand_id', $id)->exists()) {
            return 'Tiene productos vinculados (activos o en papelera).';
        }

        return null;
    }

    private function guardRubroForceDelete(Model $item, int $id): ?string
    {
        if ((bool) ($item->is_system ?? false)) {
            return 'El rubro principal del sistema no puede destruirse.';
        }
        if (Schema::hasTable('categories') && DB::table('categories')->where('rubro_id', $id)->exists()) {
            return 'Tiene categorías vinculadas (activas o en papelera).';
        }

        return null;
    }

    private function guardQuoteForceDelete(Model $item): ?string
    {
        if (($item->status ?? '') === 'approved') {
            return 'El presupuesto ya fue cobrado y aprobado.';
        }

        return null;
    }

    private function guardUserForceDelete(Model $item, int $id): ?string
    {
        if ((bool) ($item->is_system ?? false)) {
            return 'El perfil técnico del sistema no puede destruirse.';
        }
        if (Schema::hasTable('sales') && DB::table('sales')->where(function ($q) use ($id) {
            $q->where('user_id', $id)
                ->orWhere('cashier_id', $id)
                ->orWhere('voided_by_user_id', $id)
                ->orWhere('void_authorized_by_admin_id', $id);
        })->exists()) {
            return 'Participó en ventas o anulaciones históricas.';
        }
        if (Schema::hasTable('cash_shifts') && DB::table('cash_shifts')->where(function ($q) use ($id) {
            $q->where('user_id', $id)
                ->orWhere('closed_by_user_id', $id)
                ->orWhere('difference_authorized_by_admin_id', $id);
        })->exists()) {
            return 'Participó en aperturas o cierres de turnos de caja.';
        }
        if (Schema::hasTable('cash_movements') && DB::table('cash_movements')->where(function ($q) use ($id) {
            $q->where('user_id', $id)
                ->orWhere('authorized_by', $id)
                ->orWhere('deleted_by', $id);
        })->exists()) {
            return 'Registró o autorizó movimientos de caja.';
        }
        if (Schema::hasTable('customer_transactions') && DB::table('customer_transactions')->where('user_id', $id)->exists()) {
            return 'Registró operaciones de cuenta corriente de clientes.';
        }
        if (Schema::hasTable('stock_movements') && DB::table('stock_movements')->where(function ($q) use ($id) {
            $q->where('user_id', $id);
            if (Schema::hasColumn('stock_movements', 'authorized_by_admin_id')) {
                $q->orWhere('authorized_by_admin_id', $id);
            }
        })->exists()) {
            return 'Registró movimientos en el Kardex de stock.';
        }
        if (Schema::hasTable('supplier_invoices') && DB::table('supplier_invoices')->where(function ($q) use ($id) {
            $q->where('user_id', $id);
            if (Schema::hasColumn('supplier_invoices', 'last_edited_by_id')) {
                $q->orWhere('last_edited_by_id', $id);
            }
            if (Schema::hasColumn('supplier_invoices', 'deleted_by_id')) {
                $q->orWhere('deleted_by_id', $id);
            }
        })->exists()) {
            return 'Registró o auditó comprobantes de proveedores.';
        }
        if (Schema::hasTable('supplier_invoice_audits') && DB::table('supplier_invoice_audits')->where(function ($q) use ($id) {
            $q->where('user_id', $id)->orWhere('authorized_by_id', $id);
        })->exists()) {
            return 'Posee registros en la auditoría de proveedores.';
        }
        if (Schema::hasTable('bulk_price_histories') && DB::table('bulk_price_histories')->where('user_id', $id)->exists()) {
            return 'Ejecutó actualizaciones masivas de precios.';
        }
        if (Schema::hasTable('quotes') && DB::table('quotes')->where('user_id', $id)->exists()) {
            return 'Emitió presupuestos en el sistema.';
        }
        if (Schema::hasTable('production_orders') && DB::table('production_orders')->where(function ($q) use ($id) {
            $q->where('user_id', $id)->orWhere('authorized_by_admin_id', $id);
        })->exists()) {
            return 'Participó en órdenes de producción.';
        }
        if (Schema::hasTable('product_batches') && DB::table('product_batches')->where('created_by_user_id', $id)->exists()) {
            return 'Dio de alta lotes de trazabilidad.';
        }
        if (Schema::hasTable('mp_transactions') && DB::table('mp_transactions')->where('user_id', $id)->exists()) {
            return 'Operó cobros electrónicos con Mercado Pago.';
        }
        if (Schema::hasTable('third_party_checks') && DB::table('third_party_checks')->where(function ($q) use ($id) {
            $q->where('status_changed_by_user_id', $id)
                ->orWhere('status_authorized_by_admin_id', $id);
        })->exists()) {
            return 'Gestionó estados de cheques en cartera.';
        }

        return null;
    }

    private function guardPaymentMethodForceDelete(Model $item, int $id): ?string
    {
        if (in_array((string) $item->code, PaymentMethod::SYSTEM_PROTECTED_CODES, true)) {
            return 'Es un método de pago nativo del sistema.';
        }
        if (Schema::hasTable('sale_payments') && DB::table('sale_payments')->where('payment_method_id', $id)->exists()) {
            return 'Tiene cobros de ventas históricas vinculados.';
        }

        return null;
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Validaciones de Restauración y Dependencias Padre -> Hijo
    // ──────────────────────────────────────────────────────────────────────────

    private function validateCustomerRestore(Customer $customer): void
    {
        if ($customer->document_number !== null && trim((string) $customer->document_number) !== '') {
            $cleanDoc = preg_replace('/[\s.\-]/', '', trim((string) $customer->document_number));
            $duplicateExists = Customer::whereNull('deleted_at')
                ->where('id', '!=', $customer->id)
                ->whereIn('document_number', array_values(array_unique([$customer->document_number, $cleanDoc])))
                ->exists();

            if ($duplicateExists) {
                throw new DomainException(
                    "No se puede restaurar este cliente porque ya existe otro cliente activo con el documento {$cleanDoc}."
                );
            }
        }
    }

    private function validateProductRestore(Product $product): void
    {
        if (Product::whereNull('deleted_at')
            ->where('id', '!=', $product->id)
            ->where('name', $product->name)
            ->exists()) {
            throw new DomainException(
                "No se puede restaurar «{$product->name}» porque ya existe otro producto activo con el mismo nombre."
            );
        }

        $barcode = trim((string) ($product->barcode ?? ''));
        if ($barcode !== '' && Product::whereNull('deleted_at')
            ->where('id', '!=', $product->id)
            ->where('barcode', $barcode)
            ->exists()) {
            throw new DomainException(
                "No se puede restaurar «{$product->name}» porque su código de barras ({$barcode}) ya está asignado a otro producto activo."
            );
        }

        $internalCode = trim((string) ($product->internal_code ?? ''));
        if ($internalCode !== '' && Product::whereNull('deleted_at')
            ->where('id', '!=', $product->id)
            ->where('internal_code', $internalCode)
            ->exists()) {
            throw new DomainException(
                "No se puede restaurar «{$product->name}» porque su código interno ({$internalCode}) ya está asignado a otro producto activo."
            );
        }
    }

    private function restoreProductParentsIfNeeded(Request $request, Product $product): void
    {
        if ($product->category_id) {
            $cat = Category::withTrashed()->find($product->category_id);
            if ($cat && $cat->trashed()) {
                try {
                    $this->restoreSingle($request, 'categories', (int) $cat->id, true);
                } catch (DomainException) {
                    // Si existe una categoría activa homónima, revincular a la activa para no dejar el producto huérfano
                    $activeHomonym = Category::whereNull('deleted_at')->where('name', $cat->name)->first();
                    $product->category_id = $activeHomonym?->id;
                }
            }
        }

        if ($product->brand_id) {
            $brand = Brand::withTrashed()->find($product->brand_id);
            if ($brand && $brand->trashed()) {
                try {
                    $this->restoreSingle($request, 'brands', (int) $brand->id, true);
                } catch (DomainException) {
                    $activeHomonym = Brand::whereNull('deleted_at')->where('name', $brand->name)->first();
                    $product->brand_id = $activeHomonym?->id;
                }
            }
        }

        if ($product->supplier_id) {
            $supplier = Supplier::withTrashed()->find($product->supplier_id);
            if ($supplier && $supplier->trashed()) {
                try {
                    $this->restoreSingle($request, 'suppliers', (int) $supplier->id, true);
                } catch (DomainException) {
                    $product->supplier_id = null;
                }
            }
        }
    }

    private function validateSupplierRestore(Supplier $supplier): void
    {
        $rawCuit = trim((string) ($supplier->cuit ?? ''));
        if ($rawCuit !== '') {
            $cleanCuit = preg_replace('/[\s.\-]/', '', $rawCuit);
            $candidates = array_values(array_unique(array_filter([$rawCuit, $cleanCuit])));
            $duplicate = Supplier::whereNull('deleted_at')
                ->where('id', '!=', $supplier->id)
                ->where(function (Builder $q) use ($candidates, $cleanCuit) {
                    $q->whereIn('cuit', $candidates)
                        ->orWhereRaw("REPLACE(REPLACE(REPLACE(cuit, '-', ''), '.', ''), ' ', '') = ?", [$cleanCuit]);
                })
                ->exists();

            if ($duplicate) {
                throw new DomainException(
                    "No se puede restaurar este proveedor porque ya existe otro proveedor activo con el CUIT {$rawCuit}."
                );
            }
        }
    }

    private function restoreSupplierInvoiceWithDependencies(
        Request $request,
        int $invoiceId,
        bool $autoRestoreParents
    ): SupplierInvoice {
        $trashedInvoice = SupplierInvoice::onlyTrashed()
            ->with(['items.product', 'supplier'])
            ->findOrFail($invoiceId);

        if ($trashedInvoice->supplier && $trashedInvoice->supplier->trashed()) {
            if (! $autoRestoreParents) {
                throw new DomainException(
                    "El proveedor «{$trashedInvoice->supplier->name}» se encuentra en la papelera. Restáurelo antes de restaurar este comprobante."
                );
            }
            $this->restoreSingle($request, 'suppliers', (int) $trashedInvoice->supplier->id, true);
        }

        foreach ($trashedInvoice->items as $invItem) {
            if ($invItem->product && $invItem->product->trashed()) {
                if (! $autoRestoreParents) {
                    throw new DomainException(
                        "El producto «{$invItem->product->name}» del comprobante se encuentra en la papelera. Restáurelo primero."
                    );
                }
                $this->restoreSingle($request, 'products', (int) $invItem->product->id, true);
            }
        }

        try {
            $restored = app(SupplierInvoiceController::class)->restoreTrashedInvoice($request, $invoiceId);
            ReportCacheService::flush();

            return $restored;
        } catch (InvalidArgumentException $e) {
            throw new DomainException($e->getMessage());
        }
    }

    private function validateSimpleNameRestore(string $table, Model $item, string $entityLabel): void
    {
        $name = trim((string) ($item->name ?? ''));
        if ($name === '') {
            return;
        }

        $query = DB::table($table)
            ->where('id', '!=', $item->getKey())
            ->where('name', $name);
        SchemaSafeSoftDeletes::applyWhereNotDeleted($query, $table);

        if ($query->exists()) {
            throw new DomainException(
                "No se puede restaurar «{$name}» porque ya existe {$entityLabel} con el mismo nombre."
            );
        }
    }

    private function resolveCategoryRubroOnRestore(
        Request $request,
        Category $category,
        bool $autoRestoreParents
    ): void {
        if (! $category->rubro_id || ! Schema::hasTable('rubros')) {
            return;
        }

        $rubro = Rubro::withTrashed()->find($category->rubro_id);
        if (! $rubro || ! $rubro->trashed()) {
            return;
        }

        if ($autoRestoreParents) {
            try {
                $this->restoreSingle($request, 'rubros', (int) $rubro->id, true);

                return;
            } catch (DomainException) {
                // Fallback al rubro principal del sistema si el plan actual no permite restaurar el rubro padre
            }
        }

        $defaultRubroId = Rubro::where('is_system', true)->value('id')
            ?? Rubro::value('id');
        if ($defaultRubroId) {
            $category->rubro_id = (int) $defaultRubroId;
        }
    }

    private function validateRubroRestore(Rubro $rubro): void
    {
        $this->validateSimpleNameRestore('rubros', $rubro, 'otro rubro activo');

        if ((bool) $rubro->is_system) {
            return;
        }

        if (! BusinessSetting::isFeatureEnabled('multi_rubro')) {
            throw new DomainException(
                'No se puede restaurar este rubro porque su licencia actual no incluye el módulo Multi-Rubro.'
            );
        }

        if (BusinessSetting::isExplicitBasicPlan()) {
            $explicitVertical = strtolower(trim((string) ($rubro->vertical_type ?? '')));
            if ($explicitVertical !== '') {
                $licensed = BusinessSetting::getLicensedVerticals();
                if (! in_array($explicitVertical, $licensed, true)) {
                    throw new DomainException(
                        'No se puede restaurar este rubro porque su perfil operativo no está incluido en los rubros contratados de su Plan Básico.'
                    );
                }
            }
        }
    }

    private function validateUserRestore(User $user): void
    {
        $email = trim((string) ($user->email ?? ''));
        if ($email !== '') {
            $emailExists = User::withoutGlobalScope('visible')
                ->where('id', '!=', $user->id)
                ->where('email', $email)
                ->exists();

            if ($emailExists) {
                throw new DomainException(
                    "No se puede restaurar al empleado «{$user->name}» porque el correo {$email} ya está en uso por otro usuario activo."
                );
            }
        }

        if (SchemaSafeSoftDeletes::usersHasPinLookup() && ! empty($user->pin_lookup)) {
            $pinLookupCollision = User::withoutGlobalScope('visible')
                ->where('id', '!=', $user->id)
                ->where('pin_lookup', $user->pin_lookup)
                ->exists();

            if ($pinLookupCollision) {
                throw new DomainException(
                    "No se puede restaurar al empleado «{$user->name}» porque su PIN de acceso ya está en uso por otro empleado activo."
                );
            }
        }

        if (! empty($user->pin)) {
            $exactPinCollision = User::withoutGlobalScope('visible')
                ->where('id', '!=', $user->id)
                ->where('pin', $user->pin)
                ->exists();

            if ($exactPinCollision) {
                throw new DomainException(
                    "No se puede restaurar al empleado «{$user->name}» porque su PIN de acceso ya está en uso por otro empleado activo."
                );
            }
        }
    }

    private function validatePaymentMethodRestore(PaymentMethod $method): void
    {
        $code = trim((string) ($method->code ?? ''));
        if ($code !== '' && PaymentMethod::where('id', '!=', $method->id)
            ->where('code', $code)
            ->exists()) {
            throw new DomainException(
                "No se puede restaurar «{$method->name}» porque ya existe otro método de pago activo con el código «{$code}»."
            );
        }
    }

    // ──────────────────────────────────────────────────────────────────────────
    // Utilidades Internas
    // ──────────────────────────────────────────────────────────────────────────

    private function clearDeletedByAndRestore(Model $item): void
    {
        $table = $item->getTable();
        if (SchemaSafeSoftDeletes::tableHasDeletedById($table, $item->getConnectionName())) {
            $item->deleted_by_id = null;
        }
        $item->restore();
    }

    private function resolveTableName(string $modelKey): string
    {
        return match ($modelKey) {
            'customers' => 'customers',
            'products' => 'products',
            'suppliers' => 'suppliers',
            'supplier_invoices' => 'supplier_invoices',
            'cash_movements' => 'cash_movements',
            'cash_registers' => 'cash_registers',
            'expense_categories' => 'expense_categories',
            'categories' => 'categories',
            'brands' => 'brands',
            'rubros' => 'rubros',
            'offers' => 'offers',
            'quotes' => 'quotes',
            'users' => 'users',
            'payment_methods' => 'payment_methods',
            default => $modelKey,
        };
    }

    private function extractPublicFilePath(string $modelType, Model $item): ?string
    {
        if ($modelType === 'products' && ! empty($item->image_path)) {
            return trim((string) $item->image_path);
        }
        if (($modelType === 'supplier_invoices' || $modelType === 'cash_movements') && ! empty($item->receipt_file_url)) {
            $clean = ltrim(str_replace('/storage/', '', (string) $item->receipt_file_url), '/');
            if ($clean !== '' && ! str_starts_with($clean, 'http')) {
                return $clean;
            }
        }

        return null;
    }

    private function deletePublicFileIfOrphan(string $modelType, string $relativePath): void
    {
        if ($relativePath === '') {
            return;
        }

        try {
            $stillReferenced = false;
            if ($modelType === 'products') {
                $stillReferenced = DB::table('products')->where('image_path', $relativePath)->exists();
            } elseif ($modelType === 'supplier_invoices' && Schema::hasTable('supplier_invoices')) {
                $stillReferenced = DB::table('supplier_invoices')
                    ->where('receipt_file_url', 'like', '%'.$relativePath)
                    ->exists();
            } elseif ($modelType === 'cash_movements' && Schema::hasTable('cash_movements')) {
                $stillReferenced = DB::table('cash_movements')
                    ->where('receipt_file_url', 'like', '%'.$relativePath)
                    ->exists();
            }

            if (! $stillReferenced && Storage::disk('public')->exists($relativePath)) {
                Storage::disk('public')->delete($relativePath);
            }
        } catch (\Throwable) {
        }
    }

    private function describeItemTitle(string $modelType, Model $item): string
    {
        return match ($modelType) {
            'supplier_invoices' => 'Comprobante #'.($item->invoice_number ?: $item->getKey()),
            'cash_movements' => (string) (($item->category ?? 'Movimiento').' ($'.($item->amount ?? 0).')'),
            'quotes' => (string) ($item->quote_number ?? ('Presupuesto #'.$item->getKey())),
            default => (string) ($item->name ?? ('Registro #'.$item->getKey())),
        };
    }

    private function buildBatchMessage(
        string $verbPlural,
        string $verbSingular,
        int $processed,
        int $skipped,
        bool $isDestructive = false
    ): string {
        if ($processed === 0 && $skipped === 0) {
            return 'No se encontraron elementos en la papelera para procesar.';
        }

        if ($processed === 0 && $skipped > 0) {
            return $isDestructive
                ? "No se pudo destruir ningún registro ({$skipped} protegido(s) por historial contable)."
                : "No se pudo restaurar ningún registro ({$skipped} omitido(s) por conflicto).";
        }

        $main = $processed === 1
            ? "Se {$verbSingular} 1 elemento exitosamente."
            : "Se {$verbPlural} {$processed} elementos exitosamente.";

        if ($skipped > 0) {
            $suffix = $isDestructive
                ? " Se conservaron {$skipped} registro(s) en la papelera por poseer historial contable."
                : " Se omitieron {$skipped} registro(s) por conflictos de validación.";

            return $main.$suffix;
        }

        return $main;
    }
}
