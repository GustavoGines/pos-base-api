<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreSupplierInvoiceRequest;
use App\Http\Requests\UpdateSupplierInvoiceRequest;
use App\Jobs\SyncProductStockToPlatformsJob;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\SaleItemBatchAllocation;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceAudit;
use App\Models\SupplierInvoiceItem;
use App\Services\BatchStockService;
use App\Services\ReportCacheService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;

class SupplierInvoiceController extends Controller
{
    private function invoiceProductSelectColumns(): string
    {
        $cols = 'id,name,internal_code,barcode,unit_type,is_sold_by_weight,selling_price,cost_price,supplier_id,stock,min_stock';
        if (BatchStockService::hasLotTrackingSchema()) {
            $cols .= ',track_batches,vencimiento_dias';
        }
        if (Product::hasExtendedCatalogColumns()) {
            $cols .= ',supplier_sku,technical_spec,purchase_package_name,conversion_factor';
        }
        if (Product::hasFreightBreakdownColumns()) {
            $cols .= ',base_cost_price,supplier_freight_cost,supplier_freight_mode,supplier_freight_raw_value';
        }

        return $cols;
    }

    /**
     * Listado y auditoría global de comprobantes de proveedores (Facturas, Remitos, Notas de Crédito)
     * con filtros avanzados y desglose Maestro-Detalle.
     */
    public function index(Request $request)
    {
        $auditFilter = $request->query('audit_filter', 'active');

        $query = SupplierInvoice::query();
        if ($auditFilter === 'deleted') {
            $query->onlyTrashed();
        } elseif ($auditFilter === 'edited') {
            $query->withTrashed()->where('edit_count', '>', 0);
        } elseif ($auditFilter === 'all' || $auditFilter === 'with_deleted') {
            $query->withTrashed();
        }

        $relations = [
            'supplier:id,name,cuit',
            'user:id,name',
            'lastEditor:id,name',
            'deletedBy:id,name',
            'items.product:'.$this->invoiceProductSelectColumns(),
        ];
        if (Schema::hasTable('supplier_invoice_audits')) {
            $relations[] = 'audits.user:id,name';
            $relations[] = 'audits.authorizer:id,name';
        }
        $query->with($relations);

        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', (int) $request->query('supplier_id'));
        }

        if ($request->filled('type') && $request->query('type') !== 'all') {
            $query->where('type', $request->query('type'));
        }

        if ($request->filled('status') && $request->query('status') !== 'all') {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->where('invoice_number', 'LIKE', "%{$search}%")
                    ->orWhere('description', 'LIKE', "%{$search}%")
                    ->orWhereHas('supplier', function ($sq) use ($search) {
                        $sq->where('name', 'LIKE', "%{$search}%")
                            ->orWhere('cuit', 'LIKE', "%{$search}%");
                    })
                    ->orWhereHas('items.product', function ($pq) use ($search) {
                        $pq->where('name', 'LIKE', "%{$search}%")
                            ->orWhere('internal_code', 'LIKE', "%{$search}%")
                            ->orWhere('barcode', 'LIKE', "%{$search}%");
                    });
            });
        }

        if ($request->filled('date_from')) {
            $query->whereDate('issue_date', '>=', $request->query('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('issue_date', '<=', $request->query('date_to'));
        }

        $invoices = $query->orderBy('issue_date', 'desc')
            ->orderBy('id', 'desc')
            ->limit(250)
            ->get()
            ->map(fn (SupplierInvoice $inv) => $this->formatInvoice($inv));

        return response()->json([
            'data' => $invoices,
        ]);
    }

    /**
     * Detalle individual de un comprobante de proveedor (incluyendo anulados y su historial de auditoría).
     */
    public function show(int $invoice)
    {
        $relations = [
            'supplier:id,name,cuit',
            'user:id,name',
            'lastEditor:id,name',
            'deletedBy:id,name',
            'items.product:'.$this->invoiceProductSelectColumns(),
        ];
        if (Schema::hasTable('supplier_invoice_audits')) {
            $relations[] = 'audits.user:id,name';
            $relations[] = 'audits.authorizer:id,name';
        }

        $inv = SupplierInvoice::withTrashed()->with($relations)->findOrFail($invoice);

        return response()->json($this->formatInvoice($inv));
    }

    public function formatInvoice(SupplierInvoice $inv): array
    {
        $hasAuditTable = Schema::hasTable('supplier_invoice_audits');
        $auditsCollection = ($hasAuditTable && $inv->relationLoaded('audits'))
            ? $inv->audits
            : collect();

        $audits = $auditsCollection->map(fn (SupplierInvoiceAudit $a) => [
            'id' => $a->id,
            'action' => $a->action,
            'reason' => $a->reason,
            'user_id' => $a->user_id,
            'user_name' => $a->user?->name ?? $a->authorizer?->name ?? 'Administrador',
            'authorized_by_id' => $a->authorized_by_id,
            'authorizer_name' => $a->authorizer?->name,
            'before_snapshot' => $a->before_snapshot,
            'after_snapshot' => $a->after_snapshot,
            'changes_summary' => $a->changes_summary ?? [],
            'created_at' => $a->created_at?->toIso8601String(),
        ])->values()->all();

        $editCount = (int) ($inv->edit_count ?? 0);

        $createdAudit = $auditsCollection->firstWhere('action', 'created');
        $resolvedUserName = $inv->user?->name
            ?? $createdAudit?->user?->name
            ?? $createdAudit?->authorizer?->name
            ?? 'Administrador';

        $updatedAudit = $auditsCollection->firstWhere('action', 'updated');
        $resolvedEditorName = $inv->lastEditor?->name
            ?? $updatedAudit?->user?->name
            ?? $updatedAudit?->authorizer?->name
            ?? ($editCount > 0 ? 'Administrador' : null);

        $deletedAudit = $auditsCollection->firstWhere('action', 'deleted');
        $resolvedDeletedByName = $inv->deletedBy?->name
            ?? $deletedAudit?->user?->name
            ?? $deletedAudit?->authorizer?->name
            ?? ($inv->trashed() ? 'Administrador' : null);

        $freightMeta = $this->extractLatestFreightMeta($inv);
        $snapItemsByProduct = $freightMeta['items_by_product'];

        $extMovId = SupplierInvoice::hasExternalFreightMovementColumn() && $inv->external_freight_cash_movement_id !== null
            ? (int) $inv->external_freight_cash_movement_id
            : null;
        $activeExtMov = null;
        $extMovShiftClosed = false;
        if ($extMovId !== null && Schema::hasTable('cash_movements')) {
            $loadedExtMov = $inv->relationLoaded('externalFreightCashMovement')
                ? $inv->externalFreightCashMovement
                : CashMovement::withTrashed()->find($extMovId);
            if ($loadedExtMov && ! $loadedExtMov->trashed()) {
                $activeExtMov = $loadedExtMov;
                if (
                    ($activeExtMov->funding_source === 'cash_register' || $activeExtMov->funding_source === null)
                    && $activeExtMov->payment_method === 'cash'
                    && $activeExtMov->cash_shift_id !== null
                    && Schema::hasTable('cash_shifts')
                ) {
                    $movShift = CashShift::find($activeExtMov->cash_shift_id);
                    $extMovShiftClosed = ! $movShift || $movShift->status !== 'open';
                }
            }
        }

        return [
            'id' => $inv->id,
            'supplier_id' => $inv->supplier_id,
            'supplier_name' => $inv->supplier?->name ?? 'Proveedor #'.$inv->supplier_id,
            'supplier_cuit' => $inv->supplier?->cuit,
            'user_id' => $inv->user_id,
            'user_name' => $resolvedUserName,
            'type' => $inv->type ?? 'invoice',
            'status' => $inv->status ?? 'pending',
            'voucher_letter' => $inv->voucher_letter,
            'point_of_sale' => $inv->point_of_sale !== null ? (int) $inv->point_of_sale : null,
            'voucher_number' => $inv->voucher_number !== null ? (int) $inv->voucher_number : null,
            'formatted_number' => $inv->formatted_number,
            'invoice_number' => $inv->invoice_number,
            'description' => $inv->description,
            'receipt_file_url' => $inv->receipt_file_url,
            'amount' => (float) $inv->amount,
            'total_amount' => (float) $inv->amount,
            'tax_amount' => (float) ($inv->tax_amount ?? 0),
            'net_21' => (float) ($inv->net_21 ?? 0),
            'iva_21' => (float) ($inv->iva_21 ?? 0),
            'net_105' => (float) ($inv->net_105 ?? 0),
            'iva_105' => (float) ($inv->iva_105 ?? 0),
            'net_27' => (float) ($inv->net_27 ?? 0),
            'iva_27' => (float) ($inv->iva_27 ?? 0),
            'non_taxed_amount' => (float) ($inv->non_taxed_amount ?? 0),
            'exempt_amount' => (float) ($inv->exempt_amount ?? 0),
            'iva_perception' => (float) ($inv->iva_perception ?? 0),
            'iibb_perception' => (float) ($inv->iibb_perception ?? 0),
            'internal_taxes' => (float) ($inv->internal_taxes ?? 0),
            'affects_vat_book' => (bool) ($inv->affects_vat_book ?? true),
            'freight_amount' => (float) ($inv->freight_amount ?? 0),
            'prorate_freight' => $freightMeta['prorate_freight'],
            'freight_proration_mode' => $freightMeta['freight_proration_mode'],
            'external_freight_amount' => $freightMeta['external_freight_amount'],
            'external_freight_cash_movement_id' => $extMovId,
            'external_freight_paid_in_cash' => $activeExtMov !== null,
            'external_freight_payment_method' => $activeExtMov?->payment_method,
            'external_freight_funding_source' => $activeExtMov?->funding_source,
            'external_freight_shift_closed' => $extMovShiftClosed,
            'discount_amount' => (float) ($inv->discount_amount ?? 0),
            'issue_date' => $inv->issue_date?->toIso8601String(),
            'due_date' => $inv->due_date?->format('Y-m-d'),
            'created_at' => $inv->created_at?->toIso8601String(),
            'edit_count' => $editCount,
            'is_edited' => $editCount > 0,
            'last_edited_at' => $inv->last_edited_at?->toIso8601String(),
            'last_edited_by_id' => $inv->last_edited_by_id,
            'last_edited_by_name' => $resolvedEditorName,
            'is_deleted' => $inv->trashed(),
            'deleted_at' => $inv->deleted_at?->toIso8601String(),
            'deleted_by_id' => $inv->deleted_by_id,
            'deleted_by_name' => $resolvedDeletedByName,
            'deletion_reason' => $inv->deletion_reason,
            'items_count' => $inv->items->count(),
            'items' => $inv->items->map(function ($i) use ($snapItemsByProduct) {
                $p = $i->product;
                $snapIt = $snapItemsByProduct[$i->product_id] ?? null;
                $hasDirectItemCols = SupplierInvoiceItem::hasFreightBreakdownColumns()
                    && ($i->landed_unit_cost !== null || (float) ($i->freight_per_unit ?? 0) > 0.004);
                $freightPerUnit = $hasDirectItemCols
                    ? (float) ($i->freight_per_unit ?? 0.0)
                    : (isset($snapIt['freight_per_unit']) ? (float) $snapIt['freight_per_unit'] : 0.0);
                $landedUnitCost = $hasDirectItemCols && $i->landed_unit_cost !== null
                    ? (float) $i->landed_unit_cost
                    : (isset($snapIt['landed_unit_cost'])
                        ? (float) $snapIt['landed_unit_cost']
                        : round((float) $i->unit_cost + $freightPerUnit, 2));

                return [
                    'id' => $i->id,
                    'product_id' => $i->product_id,
                    'product_name' => $p?->name ?? 'Producto #'.$i->product_id,
                    'internal_code' => $p?->internal_code ?? '-',
                    'barcode' => $p?->barcode,
                    'unit_type' => $p?->unit_type ?? 'un',
                    'is_sold_by_weight' => (bool) ($p?->is_sold_by_weight ?? false),
                    'supplier_id' => $p?->supplier_id !== null ? (int) $p->supplier_id : null,
                    'stock' => $p?->stock !== null ? (float) $p->stock : 0.0,
                    'min_stock' => $p?->min_stock !== null ? (float) $p->min_stock : null,
                    'supplier_sku' => $p?->supplier_sku,
                    'technical_spec' => $p?->technical_spec,
                    'purchase_package_name' => $p?->purchase_package_name,
                    'conversion_factor' => $p?->conversion_factor !== null ? (float) $p->conversion_factor : null,
                    'track_batches' => (bool) ($p?->track_batches ?? false),
                    'vencimiento_dias' => $p?->vencimiento_dias !== null ? (int) $p->vencimiento_dias : null,
                    'current_cost_price' => (float) ($p?->cost_price ?? 0),
                    'current_base_cost_price' => $p?->base_cost_price !== null ? (float) $p->base_cost_price : null,
                    'current_supplier_freight_cost' => $p?->supplier_freight_cost !== null ? (float) $p->supplier_freight_cost : null,
                    'current_selling_price' => (float) ($p?->selling_price ?? 0),
                    'quantity' => (float) $i->quantity,
                    'previous_cost' => $i->previous_cost !== null ? (float) $i->previous_cost : null,
                    'unit_cost' => (float) $i->unit_cost,
                    'freight_per_unit' => $freightPerUnit,
                    'landed_unit_cost' => $landedUnitCost,
                    'new_selling_price' => $i->new_selling_price !== null
                        ? (float) $i->new_selling_price
                        : ($p?->selling_price !== null ? (float) $p->selling_price : null),
                    'subtotal' => (float) $i->subtotal,
                    'batch_id' => $i->batch_id !== null ? (int) $i->batch_id : null,
                    'batch_code' => $i->batch_code,
                    'expiration_date' => $i->expiration_date?->format('Y-m-d'),
                ];
            })->values()->all(),
            'audits' => $audits,
        ];
    }

    public function store(StoreSupplierInvoiceRequest $request, Supplier $supplier)
    {
        // CP-06: 'type' es nullable con default 'invoice' para retrocompatibilidad con v1.8.5
        $validated = $request->validated();

        $validated['items'] = $this->normalizeValidatedItems($validated['items'] ?? []);

        $type = $validated['type'] ?? 'invoice';
        $isCreditNote = $type === 'credit_note';

        if ($request->filled('invoice_number')) {
            $exists = SupplierInvoice::where('supplier_id', $supplier->id)
                ->where('invoice_number', $request->invoice_number)
                ->exists();
            if ($exists) {
                return response()->json([
                    'message' => 'El número de comprobante ya existe para este proveedor.',
                ], 422);
            }
        }

        // CP-10: Validar que el nuevo precio de venta no sea inferior al costo unitario real (incluyendo flete repartido)
        if (! $isCreditNote && ! empty($validated['items'])) {
            $previewItems = $this->attachProratedFreightToItems(
                items: $validated['items'],
                invoiceFreight: (float) ($validated['freight_amount'] ?? 0),
                prorateInvoiceFreight: filter_var($validated['prorate_freight'] ?? false, FILTER_VALIDATE_BOOLEAN),
                externalFreight: max(0.0, (float) ($validated['external_freight_amount'] ?? 0)),
                prorationMode: in_array($validated['freight_proration_mode'] ?? '', ['by_subtotal', 'by_quantity'], true)
                    ? (string) $validated['freight_proration_mode']
                    : 'by_subtotal',
                isCreditNote: false
            );
            foreach ($previewItems as $idx => $itemData) {
                $unitCost = (float) ($itemData['unit_cost'] ?? 0);
                $landedCost = (float) ($itemData['_landed_unit_cost'] ?? $unitCost);
                $effectiveMinCost = max($unitCost, $landedCost);
                $newPrice = $itemData['new_selling_price'] ?? $itemData['new_sale_price'] ?? null;
                if ($effectiveMinCost > 0 && $newPrice !== null && (float) $newPrice > 0 && (float) $newPrice < ($effectiveMinCost - 0.005)) {
                    return response()->json([
                        'message' => 'El nuevo precio de venta no puede ser menor al costo unitario real de compra.',
                        'errors' => [
                            "items.{$idx}.new_selling_price" => ['El nuevo precio de venta no puede ser menor al costo unitario real de compra.'],
                        ],
                    ], 422);
                }
            }
        }

        try {
            $affectedProductIds = [];
            $createdInvoice = null;

            DB::transaction(function () use ($validated, $supplier, $request, $type, $isCreditNote, &$affectedProductIds, &$createdInvoice) {
                $user = $request->user() ?? $request->attributes->get('authenticated_user') ?? $request->attributes->get('authorized_by_admin');
                $authorizedAdminId = $request->attributes->get('authorized_by_admin_id') ?? $request->input('authorized_by_admin_id');

                // CP-01: Bloqueo pesimista del proveedor al inicio de la transacción
                $lockedSupplier = Supplier::where('id', $supplier->id)->lockForUpdate()->firstOrFail();

                // BK-CONC-04: Re-evaluar unicidad de invoice_number bajo lock del proveedor para prevenir duplicados concurrentes
                if (! empty($validated['invoice_number'])) {
                    $duplicate = SupplierInvoice::where('supplier_id', $lockedSupplier->id)
                        ->where('invoice_number', $validated['invoice_number'])
                        ->exists();
                    if ($duplicate) {
                        throw new InvalidArgumentException('El número de comprobante ya existe para este proveedor.');
                    }
                }

                $tax = isset($validated['tax_amount'])
                    ? (float) $validated['tax_amount']
                    : ((float) ($validated['iva_21'] ?? 0) + (float) ($validated['iva_105'] ?? 0) + (float) ($validated['iva_27'] ?? 0));
                $freight = (float) ($validated['freight_amount'] ?? 0);
                $prorateFreight = filter_var($validated['prorate_freight'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $prorationMode = in_array($validated['freight_proration_mode'] ?? '', ['by_subtotal', 'by_quantity'], true)
                    ? (string) $validated['freight_proration_mode']
                    : 'by_subtotal';
                $externalFreight = max(0.0, (float) ($validated['external_freight_amount'] ?? 0));
                $discount = (float) ($validated['discount_amount'] ?? 0);

                $isFiscal = ! empty($validated['voucher_letter']) || (
                    (float) ($validated['net_21'] ?? 0) > 0 || (float) ($validated['iva_21'] ?? 0) > 0 ||
                    (float) ($validated['net_105'] ?? 0) > 0 || (float) ($validated['iva_105'] ?? 0) > 0 ||
                    (float) ($validated['net_27'] ?? 0) > 0 || (float) ($validated['iva_27'] ?? 0) > 0 ||
                    (float) ($validated['iva_perception'] ?? 0) > 0 || (float) ($validated['iibb_perception'] ?? 0) > 0 ||
                    (float) ($validated['internal_taxes'] ?? 0) > 0 || (float) ($validated['non_taxed_amount'] ?? 0) > 0 ||
                    (float) ($validated['exempt_amount'] ?? 0) > 0
                );

                if (! empty($validated['items'])) {
                    $subtotal = array_sum(array_column($validated['items'], 'subtotal'));
                    if (isset($validated['amount']) && (float) $validated['amount'] > 0) {
                        $totalAmount = (float) $validated['amount'];
                    } else {
                        $perceptions = (float) ($validated['iva_perception'] ?? 0)
                            + (float) ($validated['iibb_perception'] ?? 0)
                            + (float) ($validated['internal_taxes'] ?? 0);
                        $totalAmount = $subtotal + $freight + $tax + $perceptions - $discount;
                    }
                } elseif (isset($validated['amount']) && $isFiscal) {
                    $totalAmount = (float) $validated['amount'];
                } else {
                    $subtotal = isset($validated['amount']) ? (float) $validated['amount'] : 0.0;
                    $totalAmount = $subtotal + $freight + $tax - $discount;
                }

                // 1. Crear la cabecera de la factura
                $invoice = $lockedSupplier->invoices()->create([
                    'type' => $type,
                    'status' => $validated['status'] ?? 'pending',
                    'amount' => $totalAmount,
                    'tax_amount' => $tax,
                    'freight_amount' => $freight,
                    'prorate_freight' => $prorateFreight,
                    'freight_proration_mode' => $prorationMode,
                    'external_freight_amount' => $externalFreight,
                    'discount_amount' => $discount,
                    'invoice_number' => $validated['invoice_number'] ?? null,
                    'description' => $validated['description'] ?? null,
                    'receipt_file_url' => $validated['receipt_file_url'] ?? null,
                    'issue_date' => $validated['issue_date'] ?? now(),
                    'due_date' => $validated['due_date'] ?? null,
                    'user_id' => $user->id ?? null,
                    'voucher_letter' => $validated['voucher_letter'] ?? null,
                    'point_of_sale' => isset($validated['point_of_sale']) ? (int) $validated['point_of_sale'] : null,
                    'voucher_number' => isset($validated['voucher_number']) ? (int) $validated['voucher_number'] : null,
                    'net_21' => (float) ($validated['net_21'] ?? 0),
                    'iva_21' => (float) ($validated['iva_21'] ?? 0),
                    'net_105' => (float) ($validated['net_105'] ?? 0),
                    'iva_105' => (float) ($validated['iva_105'] ?? 0),
                    'net_27' => (float) ($validated['net_27'] ?? 0),
                    'iva_27' => (float) ($validated['iva_27'] ?? 0),
                    'non_taxed_amount' => (float) ($validated['non_taxed_amount'] ?? 0),
                    'exempt_amount' => (float) ($validated['exempt_amount'] ?? 0),
                    'iva_perception' => (float) ($validated['iva_perception'] ?? 0),
                    'iibb_perception' => (float) ($validated['iibb_perception'] ?? 0),
                    'internal_taxes' => (float) ($validated['internal_taxes'] ?? 0),
                    'affects_vat_book' => $type === 'delivery_note'
                        ? false
                        : (isset($validated['affects_vat_book']) ? (bool) $validated['affects_vat_book'] : true),
                ]);

                // 2. Procesar ítems si existen con bloqueo pesimista ordenado (CP-01 / CP-08)
                $itemsWithFreight = $this->attachProratedFreightToItems(
                    items: $validated['items'] ?? [],
                    invoiceFreight: $freight,
                    prorateInvoiceFreight: $prorateFreight,
                    externalFreight: $externalFreight,
                    prorationMode: $prorationMode,
                    isCreditNote: $isCreditNote
                );
                if (! empty($itemsWithFreight)) {
                    $this->applyInvoiceItemsAndStock(
                        invoice: $invoice,
                        items: $itemsWithFreight,
                        isCreditNote: $isCreditNote,
                        userId: $user->id ?? null,
                        affectedProductIds: $affectedProductIds,
                        notePrefix: $isCreditNote ? 'Devolución: Nota de Crédito ' : 'Ingreso por Compra: Factura '
                    );
                }

                // 3. Aumentar o disminuir deuda global del proveedor (NUNCA suma el flete de transporte externo)
                if ($isCreditNote) {
                    $lockedSupplier->decrement('balance', $totalAmount);
                } else {
                    $lockedSupplier->increment('balance', $totalAmount);
                }

                // 3b. Registrar atómicamente el pago al transporte externo en Caja si fue solicitado
                $this->syncExternalFreightCashMovementOnStore(
                    invoice: $invoice,
                    supplier: $lockedSupplier,
                    validated: $validated,
                    isCreditNote: $isCreditNote,
                    externalFreight: $externalFreight,
                    userId: $user->id ?? null,
                    authorizedAdminId: $authorizedAdminId ? (int) $authorizedAdminId : null
                );

                // 4. Registrar auditoría de creación inicial (incluyendo metadatos de prorrateo sin migraciones)
                if (Schema::hasTable('supplier_invoice_audits')) {
                    $invoice->load('items.product');
                    SupplierInvoiceAudit::create([
                        'supplier_invoice_id' => $invoice->id,
                        'user_id' => $user->id ?? null,
                        'authorized_by_id' => $authorizedAdminId ? (int) $authorizedAdminId : null,
                        'action' => 'created',
                        'reason' => 'Alta inicial de comprobante',
                        'before_snapshot' => null,
                        'after_snapshot' => $this->buildInvoiceSnapshot($invoice, [
                            'prorate_freight' => $prorateFreight,
                            'freight_proration_mode' => $prorationMode,
                            'external_freight_amount' => $externalFreight,
                            'items_with_freight' => $itemsWithFreight,
                        ]),
                        'changes_summary' => [],
                    ]);
                }

                $createdInvoice = $invoice;
            });

            // CP-02: Sincronizar stock con plataformas e-commerce (MercadoLibre / Tiendanube)
            if (! empty($affectedProductIds)) {
                SyncProductStockToPlatformsJob::dispatchForProducts(array_values(array_unique($affectedProductIds)));
            }
            ReportCacheService::flush();

            return response()->json([
                'id' => $createdInvoice?->id,
                'external_freight_cash_movement_id' => SupplierInvoice::hasExternalFreightMovementColumn()
                    ? $createdInvoice?->external_freight_cash_movement_id
                    : null,
                'message' => 'Factura/Remito cargado exitosamente',
                'supplier' => $supplier->fresh(),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Error al registrar la factura: '.$e->getMessage()], 500);
        }
    }

    /**
     * Edición integral de un comprobante de proveedor (cabecera, montos e ítems)
     * revirtiendo atómicamente el impacto contable/stock previo y aplicando el nuevo con trazabilidad de auditoría.
     */
    public function update(UpdateSupplierInvoiceRequest $request, int $invoice)
    {
        $validated = $request->validated();

        $validated['items'] = $this->normalizeValidatedItems($validated['items'] ?? []);

        $existingInvoice = SupplierInvoice::withTrashed()->findOrFail($invoice);
        if ($existingInvoice->trashed()) {
            return response()->json([
                'message' => 'No se puede editar un comprobante anulado. Restáurelo primero desde la Papelera o el Historial.',
            ], 422);
        }

        $newType = $validated['type'] ?? $existingInvoice->type ?? 'invoice';
        $isNewCreditNote = $newType === 'credit_note';

        if (! $isNewCreditNote && ! empty($validated['items'])) {
            $fallbackMeta = $this->extractLatestFreightMeta($existingInvoice);
            $previewFreight = array_key_exists('freight_amount', $validated)
                ? (float) $validated['freight_amount']
                : (float) ($existingInvoice->freight_amount ?? 0);
            $previewProrate = array_key_exists('prorate_freight', $validated)
                ? filter_var($validated['prorate_freight'], FILTER_VALIDATE_BOOLEAN)
                : $fallbackMeta['prorate_freight'];
            $previewExtFreight = array_key_exists('external_freight_amount', $validated)
                ? max(0.0, (float) $validated['external_freight_amount'])
                : $fallbackMeta['external_freight_amount'];
            $previewMode = array_key_exists('freight_proration_mode', $validated) && in_array($validated['freight_proration_mode'], ['by_subtotal', 'by_quantity'], true)
                ? (string) $validated['freight_proration_mode']
                : $fallbackMeta['freight_proration_mode'];
            $previewItems = $this->attachProratedFreightToItems(
                items: $validated['items'],
                invoiceFreight: $previewFreight,
                prorateInvoiceFreight: $previewProrate,
                externalFreight: $previewExtFreight,
                prorationMode: $previewMode,
                isCreditNote: false
            );
            foreach ($previewItems as $idx => $itemData) {
                $unitCost = (float) ($itemData['unit_cost'] ?? 0);
                $landedCost = (float) ($itemData['_landed_unit_cost'] ?? $unitCost);
                $effectiveMinCost = max($unitCost, $landedCost);
                $newPrice = $itemData['new_selling_price'] ?? $itemData['new_sale_price'] ?? null;
                if ($effectiveMinCost > 0 && $newPrice !== null && (float) $newPrice > 0 && (float) $newPrice < ($effectiveMinCost - 0.005)) {
                    return response()->json([
                        'message' => 'El nuevo precio de venta no puede ser menor al costo unitario real de compra.',
                        'errors' => [
                            "items.{$idx}.new_selling_price" => ['El nuevo precio de venta no puede ser menor al costo unitario real de compra.'],
                        ],
                    ], 422);
                }
            }
        }

        try {
            $affectedProductIds = [];
            $updatedInvoice = null;

            DB::transaction(function () use ($validated, $invoice, $request, $newType, $isNewCreditNote, &$affectedProductIds, &$updatedInvoice) {
                $user = $request->user() ?? $request->attributes->get('authenticated_user') ?? $request->attributes->get('authorized_by_admin');
                $authorizedAdminId = $request->attributes->get('authorized_by_admin_id') ?? $request->input('authorized_by_admin_id');

                $lockedRelations = ['items.product', 'supplier', 'user'];
                if (Schema::hasTable('supplier_invoice_audits')) {
                    $lockedRelations[] = 'audits';
                }
                $lockedInvoice = SupplierInvoice::with($lockedRelations)
                    ->where('id', $invoice)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedSupplier = Supplier::withTrashed()
                    ->where('id', $lockedInvoice->supplier_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! empty($validated['invoice_number'])) {
                    $duplicate = SupplierInvoice::where('supplier_id', $lockedSupplier->id)
                        ->where('invoice_number', $validated['invoice_number'])
                        ->where('id', '!=', $lockedInvoice->id)
                        ->exists();
                    if ($duplicate) {
                        throw new InvalidArgumentException('El número de comprobante ya existe para este proveedor.');
                    }
                }

                $prevFreightMeta = $this->extractLatestFreightMeta($lockedInvoice);
                $beforeSnapshot = $this->buildInvoiceSnapshot($lockedInvoice, $prevFreightMeta);

                // 1. Revertir el impacto de stock y deuda del comprobante anterior
                $wasCreditNote = ($lockedInvoice->type ?? 'invoice') === 'credit_note';
                $oldAmount = (float) $lockedInvoice->amount;

                if ($wasCreditNote) {
                    $lockedSupplier->increment('balance', $oldAmount);
                } else {
                    $lockedSupplier->decrement('balance', $oldAmount);
                }

                $this->revertInvoiceItemsAndStock(
                    invoice: $lockedInvoice,
                    wasCreditNote: $wasCreditNote,
                    userId: $user->id ?? null,
                    affectedProductIds: $affectedProductIds,
                    noteLabel: 'Reversión por edición de comprobante #'.($lockedInvoice->invoice_number ?? $lockedInvoice->id)
                );

                $lockedInvoice->items()->delete();

                // 2. Calcular nuevos totales y actualizar cabecera
                $tax = isset($validated['tax_amount'])
                    ? (float) $validated['tax_amount']
                    : ((float) ($validated['iva_21'] ?? $lockedInvoice->iva_21 ?? 0)
                        + (float) ($validated['iva_105'] ?? $lockedInvoice->iva_105 ?? 0)
                        + (float) ($validated['iva_27'] ?? $lockedInvoice->iva_27 ?? 0));
                $freight = isset($validated['freight_amount']) ? (float) $validated['freight_amount'] : (float) ($lockedInvoice->freight_amount ?? 0);
                $prorateFreight = array_key_exists('prorate_freight', $validated)
                    ? filter_var($validated['prorate_freight'], FILTER_VALIDATE_BOOLEAN)
                    : $prevFreightMeta['prorate_freight'];
                $prorationMode = array_key_exists('freight_proration_mode', $validated) && in_array($validated['freight_proration_mode'], ['by_subtotal', 'by_quantity'], true)
                    ? (string) $validated['freight_proration_mode']
                    : $prevFreightMeta['freight_proration_mode'];
                $externalFreight = array_key_exists('external_freight_amount', $validated)
                    ? max(0.0, (float) $validated['external_freight_amount'])
                    : $prevFreightMeta['external_freight_amount'];
                $discount = isset($validated['discount_amount']) ? (float) $validated['discount_amount'] : (float) ($lockedInvoice->discount_amount ?? 0);

                $isFiscal = ! empty($validated['voucher_letter'] ?? $lockedInvoice->voucher_letter) || (
                    (float) ($validated['net_21'] ?? $lockedInvoice->net_21 ?? 0) > 0 ||
                    (float) ($validated['iva_21'] ?? $lockedInvoice->iva_21 ?? 0) > 0 ||
                    (float) ($validated['net_105'] ?? $lockedInvoice->net_105 ?? 0) > 0 ||
                    (float) ($validated['iva_105'] ?? $lockedInvoice->iva_105 ?? 0) > 0 ||
                    (float) ($validated['net_27'] ?? $lockedInvoice->net_27 ?? 0) > 0 ||
                    (float) ($validated['iva_27'] ?? $lockedInvoice->iva_27 ?? 0) > 0 ||
                    (float) ($validated['iva_perception'] ?? $lockedInvoice->iva_perception ?? 0) > 0 ||
                    (float) ($validated['iibb_perception'] ?? $lockedInvoice->iibb_perception ?? 0) > 0 ||
                    (float) ($validated['internal_taxes'] ?? $lockedInvoice->internal_taxes ?? 0) > 0 ||
                    (float) ($validated['non_taxed_amount'] ?? $lockedInvoice->non_taxed_amount ?? 0) > 0 ||
                    (float) ($validated['exempt_amount'] ?? $lockedInvoice->exempt_amount ?? 0) > 0
                );

                if (! empty($validated['items'])) {
                    $subtotal = array_sum(array_column($validated['items'], 'subtotal'));
                    if (isset($validated['amount']) && (float) $validated['amount'] > 0) {
                        $newTotalAmount = (float) $validated['amount'];
                    } else {
                        $perceptions = (float) ($validated['iva_perception'] ?? $lockedInvoice->iva_perception ?? 0)
                            + (float) ($validated['iibb_perception'] ?? $lockedInvoice->iibb_perception ?? 0)
                            + (float) ($validated['internal_taxes'] ?? $lockedInvoice->internal_taxes ?? 0);
                        $newTotalAmount = $subtotal + $freight + $tax + $perceptions - $discount;
                    }
                } elseif (isset($validated['amount'])) {
                    $subtotal = (float) $validated['amount'];
                    $newTotalAmount = $isFiscal ? $subtotal : ($subtotal + $freight + $tax - $discount);
                } else {
                    $newTotalAmount = (float) ($lockedInvoice->amount ?? 0);
                }

                $updatePayload = [
                    'type' => $newType,
                    'status' => $validated['status'] ?? $lockedInvoice->status ?? 'pending',
                    'amount' => $newTotalAmount,
                    'tax_amount' => $tax,
                    'freight_amount' => $freight,
                    'prorate_freight' => $prorateFreight,
                    'freight_proration_mode' => $prorationMode,
                    'external_freight_amount' => $externalFreight,
                    'discount_amount' => $discount,
                    'invoice_number' => array_key_exists('invoice_number', $validated) ? $validated['invoice_number'] : $lockedInvoice->invoice_number,
                    'description' => array_key_exists('description', $validated) ? $validated['description'] : $lockedInvoice->description,
                    'receipt_file_url' => array_key_exists('receipt_file_url', $validated) ? $validated['receipt_file_url'] : $lockedInvoice->receipt_file_url,
                    'issue_date' => $validated['issue_date'] ?? $lockedInvoice->issue_date ?? now(),
                    'due_date' => array_key_exists('due_date', $validated) ? $validated['due_date'] : $lockedInvoice->due_date,
                    'voucher_letter' => array_key_exists('voucher_letter', $validated) ? $validated['voucher_letter'] : $lockedInvoice->voucher_letter,
                    'point_of_sale' => array_key_exists('point_of_sale', $validated) ? ($validated['point_of_sale'] !== null ? (int) $validated['point_of_sale'] : null) : $lockedInvoice->point_of_sale,
                    'voucher_number' => array_key_exists('voucher_number', $validated) ? ($validated['voucher_number'] !== null ? (int) $validated['voucher_number'] : null) : $lockedInvoice->voucher_number,
                    'net_21' => array_key_exists('net_21', $validated) ? (float) $validated['net_21'] : $lockedInvoice->net_21,
                    'iva_21' => array_key_exists('iva_21', $validated) ? (float) $validated['iva_21'] : $lockedInvoice->iva_21,
                    'net_105' => array_key_exists('net_105', $validated) ? (float) $validated['net_105'] : $lockedInvoice->net_105,
                    'iva_105' => array_key_exists('iva_105', $validated) ? (float) $validated['iva_105'] : $lockedInvoice->iva_105,
                    'net_27' => array_key_exists('net_27', $validated) ? (float) $validated['net_27'] : $lockedInvoice->net_27,
                    'iva_27' => array_key_exists('iva_27', $validated) ? (float) $validated['iva_27'] : $lockedInvoice->iva_27,
                    'non_taxed_amount' => array_key_exists('non_taxed_amount', $validated) ? (float) $validated['non_taxed_amount'] : $lockedInvoice->non_taxed_amount,
                    'exempt_amount' => array_key_exists('exempt_amount', $validated) ? (float) $validated['exempt_amount'] : $lockedInvoice->exempt_amount,
                    'iva_perception' => array_key_exists('iva_perception', $validated) ? (float) $validated['iva_perception'] : $lockedInvoice->iva_perception,
                    'iibb_perception' => array_key_exists('iibb_perception', $validated) ? (float) $validated['iibb_perception'] : $lockedInvoice->iibb_perception,
                    'internal_taxes' => array_key_exists('internal_taxes', $validated) ? (float) $validated['internal_taxes'] : $lockedInvoice->internal_taxes,
                    'affects_vat_book' => $newType === 'delivery_note'
                        ? false
                        : (array_key_exists('affects_vat_book', $validated) ? (bool) $validated['affects_vat_book'] : (bool) ($lockedInvoice->affects_vat_book ?? true)),
                ];

                if (Schema::hasColumn('supplier_invoices', 'edit_count')) {
                    $updatePayload['edit_count'] = ((int) ($lockedInvoice->edit_count ?? 0)) + 1;
                    $updatePayload['last_edited_at'] = now();
                    $updatePayload['last_edited_by_id'] = $user->id ?? null;
                }

                $lockedInvoice->update($updatePayload);

                // 3. Aplicar los nuevos ítems y su impacto en stock/costos
                $itemsWithFreight = $this->attachProratedFreightToItems(
                    items: $validated['items'] ?? [],
                    invoiceFreight: $freight,
                    prorateInvoiceFreight: $prorateFreight,
                    externalFreight: $externalFreight,
                    prorationMode: $prorationMode,
                    isCreditNote: $isNewCreditNote
                );
                if (! empty($itemsWithFreight)) {
                    $this->applyInvoiceItemsAndStock(
                        invoice: $lockedInvoice,
                        items: $itemsWithFreight,
                        isCreditNote: $isNewCreditNote,
                        userId: $user->id ?? null,
                        affectedProductIds: $affectedProductIds,
                        notePrefix: $isNewCreditNote ? 'Edición Nota de Crédito ' : 'Edición Comprobante Compra '
                    );
                }

                // 4. Aplicar el nuevo saldo al proveedor (NUNCA suma el flete de transporte externo)
                if ($isNewCreditNote) {
                    $lockedSupplier->decrement('balance', $newTotalAmount);
                } else {
                    $lockedSupplier->increment('balance', $newTotalAmount);
                }

                // 4b. Sincronizar atómicamente el movimiento de Caja del transporte externo (alta / cambio / anulación)
                $this->syncExternalFreightCashMovementOnUpdate(
                    invoice: $lockedInvoice,
                    supplier: $lockedSupplier,
                    validated: $validated,
                    isCreditNote: $isNewCreditNote,
                    externalFreight: $externalFreight,
                    userId: $user->id ?? null,
                    authorizedAdminId: $authorizedAdminId ? (int) $authorizedAdminId : null
                );

                // 5. Guardar auditoría Antes / Después
                $lockedInvoice->load('items.product');
                $afterSnapshot = $this->buildInvoiceSnapshot($lockedInvoice, [
                    'prorate_freight' => $prorateFreight,
                    'freight_proration_mode' => $prorationMode,
                    'external_freight_amount' => $externalFreight,
                    'items_with_freight' => $itemsWithFreight,
                ]);
                $changesSummary = $this->computeChangesSummary($beforeSnapshot, $afterSnapshot);

                if (Schema::hasTable('supplier_invoice_audits')) {
                    SupplierInvoiceAudit::create([
                        'supplier_invoice_id' => $lockedInvoice->id,
                        'user_id' => $user->id ?? null,
                        'authorized_by_id' => $authorizedAdminId ? (int) $authorizedAdminId : null,
                        'action' => 'updated',
                        'reason' => ! empty($validated['edit_reason'])
                            ? trim((string) $validated['edit_reason'])
                            : 'Modificación de comprobante',
                        'before_snapshot' => $beforeSnapshot,
                        'after_snapshot' => $afterSnapshot,
                        'changes_summary' => $changesSummary,
                    ]);
                }

                $lockedInvoice->load([
                    'supplier:id,name,cuit',
                    'user:id,name',
                    'lastEditor:id,name',
                    'deletedBy:id,name',
                    'items.product:'.$this->invoiceProductSelectColumns(),
                    'audits.user:id,name',
                    'audits.authorizer:id,name',
                ]);
                $updatedInvoice = $lockedInvoice;
            });

            if (! empty($affectedProductIds)) {
                SyncProductStockToPlatformsJob::dispatchForProducts(array_values(array_unique($affectedProductIds)));
            }
            ReportCacheService::flush();

            return response()->json([
                'message' => 'Comprobante actualizado correctamente. Stock, costos y deuda recalculados.',
                'data' => $updatedInvoice ? $this->formatInvoice($updatedInvoice) : null,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Error al actualizar el comprobante: '.$e->getMessage()], 500);
        }
    }

    /**
     * Anula (baja lógica / Papelera) un comprobante de proveedor, revirtiendo su impacto
     * en la deuda del proveedor y en el stock de los artículos involucrados.
     */
    public function destroy(Request $request, int $invoice)
    {
        $reason = trim((string) $request->input('reason', 'Anulación de comprobante'));
        if ($reason === '') {
            $reason = 'Anulación de comprobante';
        }

        try {
            $affectedProductIds = [];

            DB::transaction(function () use ($invoice, $request, $reason, &$affectedProductIds) {
                $user = $request->user() ?? $request->attributes->get('authenticated_user') ?? $request->attributes->get('authorized_by_admin');
                $authorizedAdminId = $request->attributes->get('authorized_by_admin_id') ?? $request->input('authorized_by_admin_id');

                $destroyRelations = ['items.product', 'supplier'];
                if (Schema::hasTable('supplier_invoice_audits')) {
                    $destroyRelations[] = 'audits';
                }
                $lockedInvoice = SupplierInvoice::with($destroyRelations)
                    ->where('id', $invoice)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedSupplier = Supplier::withTrashed()
                    ->where('id', $lockedInvoice->supplier_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $prevFreightMeta = $this->extractLatestFreightMeta($lockedInvoice);
                $beforeSnapshot = $this->buildInvoiceSnapshot($lockedInvoice, $prevFreightMeta);
                $wasCreditNote = ($lockedInvoice->type ?? 'invoice') === 'credit_note';
                $oldAmount = (float) $lockedInvoice->amount;

                // 1. Revertir deuda en el proveedor
                if ($wasCreditNote) {
                    $lockedSupplier->increment('balance', $oldAmount);
                } else {
                    $lockedSupplier->decrement('balance', $oldAmount);
                }

                // 2. Revertir impacto de stock en productos y combos
                $this->revertInvoiceItemsAndStock(
                    invoice: $lockedInvoice,
                    wasCreditNote: $wasCreditNote,
                    userId: $user->id ?? null,
                    affectedProductIds: $affectedProductIds,
                    noteLabel: 'Anulación Comprobante Proveedor #'.($lockedInvoice->invoice_number ?? $lockedInvoice->id)." ({$reason})"
                );

                // 2b. Anular movimiento de Caja vinculado al transporte externo (evita egresos fantasma en Caja Z y Gastos)
                $this->voidExternalFreightCashMovementOnDestroy($lockedInvoice, $user->id ?? null);

                // 3. Marcar metadatos de anulación y ejecutar SoftDelete
                if (Schema::hasColumn('supplier_invoices', 'deleted_by_id')) {
                    $lockedInvoice->deleted_by_id = $user->id ?? null;
                    $lockedInvoice->deletion_reason = $reason;
                    $lockedInvoice->save();
                }

                $lockedInvoice->delete();

                // 4. Registrar evento en tabla de auditoría
                if (Schema::hasTable('supplier_invoice_audits')) {
                    SupplierInvoiceAudit::create([
                        'supplier_invoice_id' => $lockedInvoice->id,
                        'user_id' => $user->id ?? null,
                        'authorized_by_id' => $authorizedAdminId ? (int) $authorizedAdminId : null,
                        'action' => 'deleted',
                        'reason' => $reason,
                        'before_snapshot' => $beforeSnapshot,
                        'after_snapshot' => null,
                        'changes_summary' => [
                            [
                                'field' => 'Estado',
                                'old' => 'Vigente ($'.number_format($oldAmount, 2, ',', '.').')',
                                'new' => 'Anulado / En Papelera',
                            ],
                        ],
                    ]);
                }
            });

            if (! empty($affectedProductIds)) {
                SyncProductStockToPlatformsJob::dispatchForProducts(array_values(array_unique($affectedProductIds)));
            }
            ReportCacheService::flush();

            return response()->json([
                'message' => 'Comprobante anulado correctamente. Se revirtió la deuda del proveedor y el stock ingresado.',
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al anular el comprobante: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Restaura un comprobante anulado (desde Papelera o desde el Historial de Comprobantes),
     * volviendo a aplicar su impacto en la deuda del proveedor y en el stock de sus artículos.
     */
    public function restore(Request $request, int $invoice)
    {
        try {
            $restored = $this->restoreTrashedInvoice($request, $invoice);

            return response()->json([
                'message' => 'Comprobante restaurado exitosamente. Stock y saldo del proveedor reaplicados.',
                'data' => $this->formatInvoice($restored),
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Error al restaurar el comprobante: '.$e->getMessage(),
            ], 500);
        }
    }

    public function restoreTrashedInvoice(Request $request, int $invoiceId): SupplierInvoice
    {
        $affectedProductIds = [];
        $restoredInvoice = null;

        DB::transaction(function () use ($invoiceId, $request, &$affectedProductIds, &$restoredInvoice) {
            $user = $request->user() ?? $request->attributes->get('authenticated_user') ?? $request->attributes->get('authorized_by_admin');
            $authorizedAdminId = $request->attributes->get('authorized_by_admin_id') ?? $request->input('authorized_by_admin_id');

            $restoreRelations = ['items.product', 'supplier'];
            if (Schema::hasTable('supplier_invoice_audits')) {
                $restoreRelations[] = 'audits';
            }
            $lockedInvoice = SupplierInvoice::onlyTrashed()
                ->with($restoreRelations)
                ->where('id', $invoiceId)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedSupplier = Supplier::withTrashed()
                ->where('id', $lockedInvoice->supplier_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! empty($lockedInvoice->invoice_number)) {
                $duplicate = SupplierInvoice::where('supplier_id', $lockedSupplier->id)
                    ->where('invoice_number', $lockedInvoice->invoice_number)
                    ->where('id', '!=', $lockedInvoice->id)
                    ->exists();
                if ($duplicate) {
                    throw new InvalidArgumentException(
                        'No se puede restaurar: ya existe otro comprobante vigente con el número '.$lockedInvoice->invoice_number.' para este proveedor.'
                    );
                }
            }

            $isCreditNote = ($lockedInvoice->type ?? 'invoice') === 'credit_note';
            $totalAmount = (float) $lockedInvoice->amount;
            $restoredFreightMeta = $this->extractLatestFreightMeta($lockedInvoice);

            $lockedInvoice->restore();
            if (Schema::hasColumn('supplier_invoices', 'deleted_by_id')) {
                $lockedInvoice->deleted_by_id = null;
                $lockedInvoice->deletion_reason = null;
                $lockedInvoice->save();
            }

            // Reaplicar stock de los ítems existentes sin duplicar filas en supplier_invoice_items
            $existingItems = $lockedInvoice->items->map(fn ($item) => [
                'product_id' => $item->product_id,
                'quantity' => (float) $item->quantity,
                'unit_cost' => (float) $item->unit_cost,
                'subtotal' => (float) $item->subtotal,
                'new_selling_price' => $item->new_selling_price !== null ? (float) $item->new_selling_price : null,
                'batch_id' => $item->batch_id,
                'batch_code' => $item->batch_code,
                'expiration_date' => $item->expiration_date?->format('Y-m-d'),
                '_invoice_item_id' => $item->id,
            ])->values()->all();

            $existingItems = $this->attachProratedFreightToItems(
                items: $existingItems,
                invoiceFreight: (float) ($lockedInvoice->freight_amount ?? 0),
                prorateInvoiceFreight: $restoredFreightMeta['prorate_freight'],
                externalFreight: $restoredFreightMeta['external_freight_amount'],
                prorationMode: $restoredFreightMeta['freight_proration_mode'],
                isCreditNote: $isCreditNote
            );

            if (! empty($existingItems)) {
                $this->applyInvoiceItemsAndStock(
                    invoice: $lockedInvoice,
                    items: $existingItems,
                    isCreditNote: $isCreditNote,
                    userId: $user->id ?? null,
                    affectedProductIds: $affectedProductIds,
                    notePrefix: 'Restauración Comprobante Proveedor ',
                    createInvoiceItemRows: false
                );
            }

            if ($isCreditNote) {
                $lockedSupplier->decrement('balance', $totalAmount);
            } else {
                $lockedSupplier->increment('balance', $totalAmount);
            }

            $this->restoreExternalFreightCashMovementOnRestore(
                invoice: $lockedInvoice,
                supplier: $lockedSupplier,
                request: $request,
                userId: $user->id ?? null,
                authorizedAdminId: $authorizedAdminId ? (int) $authorizedAdminId : null
            );

            if (Schema::hasTable('supplier_invoice_audits')) {
                $lockedInvoice->load('items.product');
                SupplierInvoiceAudit::create([
                    'supplier_invoice_id' => $lockedInvoice->id,
                    'user_id' => $user->id ?? null,
                    'authorized_by_id' => $authorizedAdminId ? (int) $authorizedAdminId : null,
                    'action' => 'restored',
                    'reason' => 'Restaurado desde Papelera / Historial',
                    'before_snapshot' => null,
                    'after_snapshot' => $this->buildInvoiceSnapshot($lockedInvoice, [
                        'prorate_freight' => $restoredFreightMeta['prorate_freight'],
                        'freight_proration_mode' => $restoredFreightMeta['freight_proration_mode'],
                        'external_freight_amount' => $restoredFreightMeta['external_freight_amount'],
                        'items_with_freight' => $existingItems,
                    ]),
                    'changes_summary' => [
                        [
                            'field' => 'Estado',
                            'old' => 'Anulado / En Papelera',
                            'new' => 'Vigente ($'.number_format($totalAmount, 2, ',', '.').')',
                        ],
                    ],
                ]);
            }

            $lockedInvoice->load([
                'supplier:id,name,cuit',
                'user:id,name',
                'lastEditor:id,name',
                'deletedBy:id,name',
                'items.product:'.$this->invoiceProductSelectColumns(),
                'audits.user:id,name',
                'audits.authorizer:id,name',
            ]);
            $restoredInvoice = $lockedInvoice;
        });

        if (! empty($affectedProductIds)) {
            SyncProductStockToPlatformsJob::dispatchForProducts(array_values(array_unique($affectedProductIds)));
        }
        ReportCacheService::flush();

        return $restoredInvoice;
    }

    private function buildExternalFreightDescription(Supplier $supplier, SupplierInvoice $invoice): string
    {
        $invRef = trim((string) ($invoice->invoice_number ?? ''));
        $suffix = $invRef !== '' ? " · #{$invRef}" : " · Comp. #{$invoice->id}";

        return "Flete / Transporte mercadería ({$supplier->name}{$suffix})";
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{method: string, funding_source: string, shift_id: ?int, register_id: ?int}
     */
    private function extractExternalFreightPaymentInput(array $validated, ?CashMovement $existing = null): array
    {
        $rawMethod = array_key_exists('external_freight_payment_method', $validated) && $validated['external_freight_payment_method'] !== null
            ? strtolower(trim((string) $validated['external_freight_payment_method']))
            : strtolower(trim((string) ($existing?->payment_method ?? 'cash')));
        $method = in_array($rawMethod, ['cash', 'transfer', 'card', 'check'], true) ? $rawMethod : 'cash';

        if (array_key_exists('external_freight_funding_source', $validated) && $validated['external_freight_funding_source'] !== null) {
            $fundingSource = strtolower(trim((string) $validated['external_freight_funding_source']));
        } elseif ($existing !== null && ! array_key_exists('external_freight_payment_method', $validated)) {
            $fundingSource = strtolower(trim((string) ($existing->funding_source ?? 'cash_register')));
        } else {
            $fundingSource = $method === 'cash' ? 'cash_register' : 'owner_funds';
        }
        if (! in_array($fundingSource, ['cash_register', 'owner_funds'], true)) {
            $fundingSource = 'cash_register';
        }

        $shiftId = isset($validated['external_freight_cash_shift_id']) && (int) $validated['external_freight_cash_shift_id'] > 0
            ? (int) $validated['external_freight_cash_shift_id']
            : null;
        $registerId = isset($validated['external_freight_cash_register_id']) && (int) $validated['external_freight_cash_register_id'] > 0
            ? (int) $validated['external_freight_cash_register_id']
            : null;

        return [
            'method' => $method,
            'funding_source' => $fundingSource,
            'shift_id' => $shiftId,
            'register_id' => $registerId,
        ];
    }

    private function resolveOpenShiftForExternalFreight(
        string $fundingSource,
        ?int $explicitShiftId = null,
        ?int $explicitRegisterId = null
    ): ?CashShift {
        if (! Schema::hasTable('cash_shifts')) {
            if ($fundingSource === 'cash_register') {
                throw new InvalidArgumentException('No hay un turno de caja abierto para registrar el pago del transporte en Efectivo Caja.');
            }

            return null;
        }

        if ($fundingSource === 'cash_register') {
            if ($explicitShiftId !== null) {
                $lockedShift = CashShift::where('id', $explicitShiftId)->lockForUpdate()->first();
                if (! $lockedShift || $lockedShift->status !== 'open') {
                    throw new InvalidArgumentException('El turno de caja seleccionado no se encuentra abierto para registrar el pago del transporte.');
                }

                return $lockedShift;
            }

            if ($explicitRegisterId !== null) {
                $lockedShift = CashShift::where('cash_register_id', $explicitRegisterId)
                    ->where('status', 'open')
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();
                if (! $lockedShift) {
                    throw new InvalidArgumentException('La caja seleccionada no posee un turno abierto para registrar el pago del transporte.');
                }

                return $lockedShift;
            }

            $openShifts = CashShift::where('status', 'open')->orderBy('id')->lockForUpdate()->get();
            if ($openShifts->isEmpty()) {
                throw new InvalidArgumentException(
                    'No hay un turno de caja abierto para descontar el pago del transporte desde Efectivo Caja. Abra un turno o elija Transferencia / Fondos Propios.'
                );
            }
            if ($openShifts->count() > 1) {
                throw new InvalidArgumentException(
                    'Existen múltiples cajas abiertas. Debe indicar la caja o turno para descontar el pago del transporte.'
                );
            }

            return $openShifts->first();
        }

        if ($explicitShiftId !== null) {
            return CashShift::where('id', $explicitShiftId)->where('status', 'open')->first();
        }
        if ($explicitRegisterId !== null) {
            return CashShift::where('cash_register_id', $explicitRegisterId)
                ->where('status', 'open')
                ->orderByDesc('id')
                ->first();
        }

        $openShifts = CashShift::where('status', 'open')->orderBy('id')->limit(2)->get();

        return $openShifts->count() === 1 ? $openShifts->first() : null;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function syncExternalFreightCashMovementOnStore(
        SupplierInvoice $invoice,
        Supplier $supplier,
        array $validated,
        bool $isCreditNote,
        float $externalFreight,
        ?int $userId,
        ?int $authorizedAdminId
    ): void {
        if (
            $isCreditNote
            || $externalFreight <= 0.004
            || ! filter_var($validated['register_external_freight_payment'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || ! Schema::hasTable('cash_movements')
            || ! SupplierInvoice::hasExternalFreightMovementColumn()
        ) {
            return;
        }

        $paymentInput = $this->extractExternalFreightPaymentInput($validated);
        $shift = $this->resolveOpenShiftForExternalFreight(
            $paymentInput['funding_source'],
            $paymentInput['shift_id'],
            $paymentInput['register_id']
        );

        $movement = CashMovement::create([
            'cash_shift_id' => $shift?->id,
            'user_id' => $userId,
            'authorized_by' => $authorizedAdminId,
            'supplier_id' => null,
            'check_id' => null,
            'amount' => round($externalFreight, 2),
            'payment_method' => $paymentInput['method'],
            'funding_source' => $paymentInput['funding_source'],
            'type' => 'expense',
            'category' => 'freight_capitalized',
            'expense_category_id' => null,
            'receipt_file_url' => null,
            'description' => $this->buildExternalFreightDescription($supplier, $invoice),
            'receipt_number' => $invoice->invoice_number ?: null,
        ]);

        $invoice->external_freight_cash_movement_id = $movement->id;
        $invoice->save();
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function syncExternalFreightCashMovementOnUpdate(
        SupplierInvoice $invoice,
        Supplier $supplier,
        array $validated,
        bool $isCreditNote,
        float $externalFreight,
        ?int $userId,
        ?int $authorizedAdminId
    ): void {
        if (! Schema::hasTable('cash_movements') || ! SupplierInvoice::hasExternalFreightMovementColumn()) {
            return;
        }

        $existingMov = $invoice->external_freight_cash_movement_id
            ? CashMovement::withTrashed()->lockForUpdate()->find($invoice->external_freight_cash_movement_id)
            : null;
        $activeMov = ($existingMov && ! $existingMov->trashed()) ? $existingMov : null;

        if ($isCreditNote || $externalFreight <= 0.004) {
            $wantsPayment = false;
        } elseif (array_key_exists('register_external_freight_payment', $validated)) {
            $wantsPayment = filter_var($validated['register_external_freight_payment'], FILTER_VALIDATE_BOOLEAN);
        } else {
            $wantsPayment = $activeMov !== null;
        }

        $paymentInput = $this->extractExternalFreightPaymentInput($validated, $activeMov);

        if ($activeMov !== null) {
            $wasPhysicalCashInShift = ($activeMov->funding_source === 'cash_register' || $activeMov->funding_source === null)
                && $activeMov->payment_method === 'cash'
                && $activeMov->cash_shift_id !== null;
            $origShift = ($wasPhysicalCashInShift && Schema::hasTable('cash_shifts'))
                ? CashShift::where('id', $activeMov->cash_shift_id)->lockForUpdate()->first()
                : null;
            $isOrigShiftClosed = $wasPhysicalCashInShift && (! $origShift || $origShift->status !== 'open');

            if (! $wantsPayment) {
                if ($isOrigShiftClosed) {
                    throw new InvalidArgumentException(
                        'No se puede quitar ni anular el pago en efectivo al transporte porque pertenece a un turno de caja ya cerrado (Arqueo Z histórico).'
                    );
                }
                $activeMov->deleted_by = $userId;
                $activeMov->save();
                $activeMov->delete();

                $invoice->external_freight_cash_movement_id = null;
                $invoice->save();

                return;
            }

            $amountChanged = abs((float) $activeMov->amount - round($externalFreight, 2)) >= 0.005;
            $methodChanged = (string) $activeMov->payment_method !== $paymentInput['method'];
            $fundingChanged = (string) ($activeMov->funding_source ?? 'cash_register') !== $paymentInput['funding_source'];

            if (! $amountChanged && ! $methodChanged && ! $fundingChanged) {
                $newDesc = $this->buildExternalFreightDescription($supplier, $invoice);
                $newReceipt = $invoice->invoice_number ?: null;
                if ($activeMov->description !== $newDesc || $activeMov->receipt_number !== $newReceipt) {
                    $activeMov->description = $newDesc;
                    $activeMov->receipt_number = $newReceipt;
                    $activeMov->save();
                }

                return;
            }

            if ($isOrigShiftClosed) {
                throw new InvalidArgumentException(
                    'No se puede modificar el monto ni el origen del pago en efectivo al transporte porque pertenece a un turno de caja ya cerrado (Arqueo Z histórico).'
                );
            }

            $resolvedShiftId = $activeMov->cash_shift_id;
            if ($paymentInput['funding_source'] === 'cash_register') {
                if ($wasPhysicalCashInShift && $origShift && $origShift->status === 'open') {
                    $resolvedShiftId = $origShift->id;
                } else {
                    $resolvedShift = $this->resolveOpenShiftForExternalFreight(
                        'cash_register',
                        $paymentInput['shift_id'],
                        $paymentInput['register_id']
                    );
                    $resolvedShiftId = $resolvedShift?->id;
                }
            } else {
                $resolvedShift = $this->resolveOpenShiftForExternalFreight(
                    'owner_funds',
                    $paymentInput['shift_id'],
                    $paymentInput['register_id']
                );
                $resolvedShiftId = $resolvedShift?->id;
            }

            $activeMov->update([
                'cash_shift_id' => $resolvedShiftId,
                'amount' => round($externalFreight, 2),
                'payment_method' => $paymentInput['method'],
                'funding_source' => $paymentInput['funding_source'],
                'description' => $this->buildExternalFreightDescription($supplier, $invoice),
                'receipt_number' => $invoice->invoice_number ?: null,
            ]);

            return;
        }

        if (! $wantsPayment) {
            return;
        }

        $shift = $this->resolveOpenShiftForExternalFreight(
            $paymentInput['funding_source'],
            $paymentInput['shift_id'],
            $paymentInput['register_id']
        );

        $newMov = CashMovement::create([
            'cash_shift_id' => $shift?->id,
            'user_id' => $userId,
            'authorized_by' => $authorizedAdminId,
            'supplier_id' => null,
            'check_id' => null,
            'amount' => round($externalFreight, 2),
            'payment_method' => $paymentInput['method'],
            'funding_source' => $paymentInput['funding_source'],
            'type' => 'expense',
            'category' => 'freight_capitalized',
            'expense_category_id' => null,
            'receipt_file_url' => null,
            'description' => $this->buildExternalFreightDescription($supplier, $invoice),
            'receipt_number' => $invoice->invoice_number ?: null,
        ]);

        $invoice->external_freight_cash_movement_id = $newMov->id;
        $invoice->save();
    }

    private function voidExternalFreightCashMovementOnDestroy(SupplierInvoice $invoice, ?int $userId): void
    {
        if (
            ! Schema::hasTable('cash_movements')
            || ! SupplierInvoice::hasExternalFreightMovementColumn()
            || empty($invoice->external_freight_cash_movement_id)
        ) {
            return;
        }

        $linkedMov = CashMovement::withTrashed()
            ->lockForUpdate()
            ->find($invoice->external_freight_cash_movement_id);

        if ($linkedMov && ! $linkedMov->trashed()) {
            $linkedMov->deleted_by = $userId;
            $linkedMov->save();
            $linkedMov->delete();
        }
    }

    private function restoreExternalFreightCashMovementOnRestore(
        SupplierInvoice $invoice,
        Supplier $supplier,
        Request $request,
        ?int $userId,
        ?int $authorizedAdminId
    ): void {
        if (
            ! Schema::hasTable('cash_movements')
            || ! SupplierInvoice::hasExternalFreightMovementColumn()
            || empty($invoice->external_freight_cash_movement_id)
        ) {
            return;
        }

        $linkedMov = CashMovement::withTrashed()
            ->lockForUpdate()
            ->find($invoice->external_freight_cash_movement_id);

        if (! $linkedMov || ! $linkedMov->trashed()) {
            return;
        }

        $isPhysicalCash = ($linkedMov->funding_source === 'cash_register' || $linkedMov->funding_source === null)
            && $linkedMov->payment_method === 'cash';

        if ($isPhysicalCash) {
            $origShift = ($linkedMov->cash_shift_id && Schema::hasTable('cash_shifts'))
                ? CashShift::where('id', $linkedMov->cash_shift_id)->lockForUpdate()->first()
                : null;

            if ($origShift && $origShift->status === 'open') {
                $linkedMov->deleted_by = null;
                $linkedMov->restore();

                return;
            }

            $explicitShiftId = $request->filled('cash_shift_id') ? (int) $request->input('cash_shift_id') : null;
            $explicitRegisterId = $request->filled('cash_register_id') ? (int) $request->input('cash_register_id') : null;
            $currentOpenShift = $this->resolveOpenShiftForExternalFreight(
                'cash_register',
                $explicitShiftId,
                $explicitRegisterId
            );

            $replacementMov = CashMovement::create([
                'cash_shift_id' => $currentOpenShift?->id,
                'user_id' => $userId ?? $linkedMov->user_id,
                'authorized_by' => $authorizedAdminId ?? $linkedMov->authorized_by,
                'supplier_id' => null,
                'check_id' => null,
                'amount' => (float) $linkedMov->amount,
                'payment_method' => $linkedMov->payment_method,
                'funding_source' => 'cash_register',
                'type' => 'expense',
                'category' => 'freight_capitalized',
                'expense_category_id' => $linkedMov->expense_category_id,
                'receipt_file_url' => $linkedMov->receipt_file_url,
                'description' => $this->buildExternalFreightDescription($supplier, $invoice),
                'receipt_number' => $invoice->invoice_number ?: $linkedMov->receipt_number,
            ]);

            $invoice->external_freight_cash_movement_id = $replacementMov->id;
            $invoice->save();

            return;
        }

        if ($linkedMov->cash_shift_id && Schema::hasTable('cash_shifts')) {
            $origShift = CashShift::find($linkedMov->cash_shift_id);
            if (! $origShift || $origShift->status !== 'open') {
                $openShift = $this->resolveOpenShiftForExternalFreight('owner_funds');
                $linkedMov->cash_shift_id = $openShift?->id;
            }
        }
        $linkedMov->deleted_by = null;
        $linkedMov->restore();
    }

    private function normalizeValidatedItems(array $items): array
    {
        foreach ($items as $idx => $itemData) {
            $qty = (float) ($itemData['quantity'] ?? 1);
            $unitCost = isset($itemData['unit_cost']) && is_numeric($itemData['unit_cost'])
                ? (float) $itemData['unit_cost']
                : 0.0;
            $items[$idx]['unit_cost'] = $unitCost;
            if (! isset($itemData['subtotal']) || $itemData['subtotal'] === null) {
                $items[$idx]['subtotal'] = round($qty * $unitCost, 2);
            }
        }

        return $items;
    }

    /**
     * Recupera los metadatos de reparto de flete y transporte externo priorizando
     * las columnas propias de `supplier_invoices` / `supplier_invoice_items` y usando
     * el snapshot de auditoría únicamente como respaldo retrocompatible.
     *
     * @return array{prorate_freight: bool, freight_proration_mode: string, external_freight_amount: float, items_by_product: array<int, array<string, mixed>>}
     */
    private function extractLatestFreightMeta(SupplierInvoice $inv): array
    {
        $default = [
            'prorate_freight' => false,
            'freight_proration_mode' => 'by_subtotal',
            'external_freight_amount' => 0.0,
            'items_by_product' => [],
        ];

        $hasInvoiceCols = SupplierInvoice::hasFreightProrationColumns();
        $hasItemCols = SupplierInvoiceItem::hasFreightBreakdownColumns();

        if ($hasInvoiceCols) {
            $colMode = (string) ($inv->freight_proration_mode ?? 'by_subtotal');
            if (! in_array($colMode, ['by_subtotal', 'by_quantity'], true)) {
                $colMode = 'by_subtotal';
            }
            $colProrate = (bool) ($inv->prorate_freight ?? false);
            $colExternal = round(max(0.0, (float) ($inv->external_freight_amount ?? 0)), 2);

            $itemsLoaded = $inv->relationLoaded('items') ? $inv->items : collect();
            $hasAnyPersistedItemMeta = $hasItemCols && $itemsLoaded->contains(
                fn ($it) => $it->landed_unit_cost !== null || (float) ($it->freight_per_unit ?? 0) > 0.004
            );

            if ($colProrate || $colExternal > 0.004 || $colMode !== 'by_subtotal' || $hasAnyPersistedItemMeta) {
                $byProduct = [];
                if ($hasItemCols) {
                    foreach ($itemsLoaded as $it) {
                        $fpu = round((float) ($it->freight_per_unit ?? 0), 2);
                        $landed = $it->landed_unit_cost !== null
                            ? round((float) $it->landed_unit_cost, 2)
                            : round((float) $it->unit_cost + $fpu, 2);
                        $byProduct[(int) $it->product_id] = [
                            'freight_per_unit' => $fpu,
                            'landed_unit_cost' => $landed,
                        ];
                    }
                }

                return [
                    'prorate_freight' => $colProrate,
                    'freight_proration_mode' => $colMode,
                    'external_freight_amount' => $colExternal,
                    'items_by_product' => $byProduct,
                ];
            }
        }

        if (! Schema::hasTable('supplier_invoice_audits')) {
            return $default;
        }

        $audits = $inv->relationLoaded('audits')
            ? $inv->audits
            : SupplierInvoiceAudit::where('supplier_invoice_id', $inv->id)->orderBy('id', 'desc')->get();

        foreach ($audits as $audit) {
            $snap = null;
            if (is_array($audit->after_snapshot) && ! empty($audit->after_snapshot)) {
                $snap = $audit->after_snapshot;
            } elseif ($audit->action === 'deleted' && is_array($audit->before_snapshot) && ! empty($audit->before_snapshot)) {
                $snap = $audit->before_snapshot;
            }

            if ($snap !== null) {
                $mode = (string) ($snap['freight_proration_mode'] ?? 'by_subtotal');
                if (! in_array($mode, ['by_subtotal', 'by_quantity'], true)) {
                    $mode = 'by_subtotal';
                }

                return [
                    'prorate_freight' => (bool) ($snap['prorate_freight'] ?? false),
                    'freight_proration_mode' => $mode,
                    'external_freight_amount' => round(max(0.0, (float) ($snap['external_freight_amount'] ?? 0)), 2),
                    'items_by_product' => collect($snap['items'] ?? [])->keyBy('product_id')->all(),
                ];
            }
        }

        return $default;
    }

    /**
     * Calcula el flete prorrateado por unidad (`_freight_per_unit`) y el costo real puesto en depósito
     * (`_landed_unit_cost`) preservando intacto `unit_cost` y `subtotal` de la factura del proveedor.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function attachProratedFreightToItems(
        array $items,
        float $invoiceFreight,
        bool $prorateInvoiceFreight,
        float $externalFreight,
        string $prorationMode,
        bool $isCreditNote
    ): array {
        if (empty($items)) {
            return $items;
        }

        $totalFreightPool = $isCreditNote
            ? 0.0
            : round(($prorateInvoiceFreight ? max(0.0, $invoiceFreight) : 0.0) + max(0.0, $externalFreight), 2);

        if ($totalFreightPool <= 0.004) {
            foreach ($items as $idx => $it) {
                $items[$idx]['_freight_per_unit'] = 0.0;
                $items[$idx]['_landed_unit_cost'] = round((float) ($it['unit_cost'] ?? 0), 2);
            }

            return $items;
        }

        $sumQty = 0.0;
        $sumSubtotal = 0.0;
        foreach ($items as $it) {
            $qty = max(0.0, (float) ($it['quantity'] ?? 0));
            if ($qty <= 0) {
                continue;
            }
            $unitCost = max(0.0, (float) ($it['unit_cost'] ?? 0));
            $sub = isset($it['subtotal']) && (float) $it['subtotal'] > 0
                ? (float) $it['subtotal']
                : round($qty * $unitCost, 2);
            $sumQty += $qty;
            $sumSubtotal += $sub;
        }

        $effectiveMode = ($prorationMode === 'by_quantity' || $sumSubtotal <= 0.004)
            ? 'by_quantity'
            : 'by_subtotal';

        foreach ($items as $idx => $it) {
            $qty = max(0.0, (float) ($it['quantity'] ?? 0));
            $invoiceUnitCost = round(max(0.0, (float) ($it['unit_cost'] ?? 0)), 2);

            if ($qty <= 0 || ($effectiveMode === 'by_quantity' && $sumQty <= 0.0001)) {
                $items[$idx]['_freight_per_unit'] = 0.0;
                $items[$idx]['_landed_unit_cost'] = $invoiceUnitCost;

                continue;
            }

            $lineSub = isset($it['subtotal']) && (float) $it['subtotal'] > 0
                ? (float) $it['subtotal']
                : round($qty * $invoiceUnitCost, 2);
            $weight = $effectiveMode === 'by_quantity'
                ? ($qty / $sumQty)
                : ($lineSub / $sumSubtotal);

            $lineFreight = $totalFreightPool * $weight;
            $freightPerUnit = round($lineFreight / $qty, 2);

            $items[$idx]['_freight_per_unit'] = $freightPerUnit;
            $items[$idx]['_landed_unit_cost'] = $invoiceUnitCost > 0
                ? round($invoiceUnitCost + $freightPerUnit, 2)
                : 0.0;
        }

        return $items;
    }

    private function lockProductsGraph(array $requestedIds)
    {
        if (empty($requestedIds)) {
            return [collect(), []];
        }

        $childIds = DB::table('product_combos')
            ->whereIn('parent_product_id', $requestedIds)
            ->pluck('child_product_id')
            ->toArray();

        $allIngredientIds = array_values(array_unique(array_merge($requestedIds, $childIds)));

        $parentComboIds = DB::table('product_combos')
            ->whereIn('child_product_id', $allIngredientIds)
            ->pluck('parent_product_id')
            ->toArray();

        $allLockIds = array_values(array_unique(array_merge($allIngredientIds, $parentComboIds)));

        $lockedProducts = Product::withTrashed()
            ->whereIn('id', $allLockIds)
            ->with('children')
            ->orderBy('id', 'asc')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        return [$lockedProducts, $parentComboIds];
    }

    private function shouldAssignSupplierToProduct(Product $product, ?int $invoiceSupplierId, array $itemData): bool
    {
        if (empty($invoiceSupplierId)) {
            return false;
        }
        if (array_key_exists('link_supplier', $itemData) && $itemData['link_supplier'] !== null) {
            return filter_var($itemData['link_supplier'], FILTER_VALIDATE_BOOLEAN);
        }

        return $product->supplier_id === null;
    }

    private function applyInvoiceItemsAndStock(
        SupplierInvoice $invoice,
        array $items,
        bool $isCreditNote,
        ?int $userId,
        array &$affectedProductIds,
        string $notePrefix,
        bool $createInvoiceItemRows = true
    ): void {
        $requestedIds = array_values(array_unique(array_column($items, 'product_id')));
        [$lockedProducts, $parentComboIds] = $this->lockProductsGraph($requestedIds);
        $batchService = app(BatchStockService::class);
        $hasProdFreightCols = Product::hasFreightBreakdownColumns();
        $preInvoiceCosts = [];
        $preInvoiceBaseCosts = [];
        $preInvoiceFreightCosts = [];
        foreach ($lockedProducts as $lpId => $lp) {
            $preInvoiceCosts[$lpId] = (float) $lp->cost_price;
            $preInvoiceBaseCosts[$lpId] = ($hasProdFreightCols && $lp->base_cost_price !== null)
                ? (float) $lp->base_cost_price
                : null;
            $preInvoiceFreightCosts[$lpId] = ($hasProdFreightCols && $lp->supplier_freight_cost !== null)
                ? (float) $lp->supplier_freight_cost
                : null;
        }

        foreach ($items as $itemData) {
            $product = $lockedProducts->get($itemData['product_id']);
            $previousCost = $product
                ? ($preInvoiceCosts[$product->id] ?? (float) $product->cost_price)
                : null;
            $previousBaseCost = $product ? ($preInvoiceBaseCosts[$product->id] ?? null) : null;
            $previousFreightCost = $product ? ($preInvoiceFreightCosts[$product->id] ?? null) : null;
            $itemFreightPerUnit = round((float) ($itemData['_freight_per_unit'] ?? 0), 2);
            $itemLandedUnitCost = round((float) ($itemData['_landed_unit_cost'] ?? ($itemData['unit_cost'] ?? 0)), 2);
            $rawNewPrice = $itemData['new_selling_price'] ?? $itemData['new_sale_price'] ?? null;
            $effectiveSellingPrice = ($rawNewPrice !== null && (float) $rawNewPrice > 0)
                ? (float) $rawNewPrice
                : ($product ? (float) $product->selling_price : null);

            $createdInvoiceItem = null;
            if ($createInvoiceItemRows) {
                $createdInvoiceItem = $invoice->items()->create([
                    'product_id' => $itemData['product_id'],
                    'batch_id' => $itemData['batch_id'] ?? null,
                    'batch_code' => $itemData['batch_code'] ?? null,
                    'expiration_date' => $itemData['expiration_date'] ?? null,
                    'quantity' => $itemData['quantity'],
                    'previous_cost' => $previousCost,
                    'previous_base_cost' => $previousBaseCost,
                    'previous_freight_cost' => $previousFreightCost,
                    'unit_cost' => $itemData['unit_cost'],
                    'freight_per_unit' => $itemFreightPerUnit,
                    'landed_unit_cost' => $itemLandedUnitCost,
                    'new_selling_price' => $effectiveSellingPrice,
                    'subtotal' => $itemData['subtotal'],
                ]);
            } elseif (! empty($itemData['_invoice_item_id'])) {
                $createdInvoiceItem = $invoice->items->firstWhere('id', (int) $itemData['_invoice_item_id']);
                if ($createdInvoiceItem && SupplierInvoiceItem::hasFreightBreakdownColumns()) {
                    $createdInvoiceItem->update([
                        'freight_per_unit' => $itemFreightPerUnit,
                        'landed_unit_cost' => $itemLandedUnitCost,
                    ]);
                }
            }

            if (! $product) {
                continue;
            }

            $absQty = abs((float) $itemData['quantity']);
            $quantityModifier = $isCreditNote ? -$absQty : $absQty;
            $invNumLabel = $invoice->invoice_number ?? 'S/N';
            $hasExplicitLotInput = ! $isCreditNote
                && (
                    ! empty(trim((string) ($itemData['batch_code'] ?? '')))
                    || ! empty($itemData['expiration_date'])
                );

            if ($product->is_combo && $product->children->isNotEmpty()) {
                foreach ($product->children as $child) {
                    $lockedChild = $lockedProducts->get($child->id) ?? $child;
                    $childDelta = $quantityModifier * (float) $child->pivot->quantity;

                    if (BatchStockService::hasLotTrackingSchema() && $lockedChild->track_batches && ! $lockedChild->is_service) {
                        $batchService->ensureInitialBatchOnEnable($lockedChild, $userId);
                        if ($childDelta > 0) {
                            $batchService->receiveStockBatch($lockedChild, $childDelta, [
                                'source_type' => ProductBatch::SOURCE_PURCHASE,
                                'supplier_invoice_id' => $invoice->id,
                                'supplier_id' => $invoice->supplier_id,
                                'batch_code' => $itemData['batch_code'] ?? null,
                                'expiration_date' => $itemData['expiration_date'] ?? null,
                                'unit_cost' => (float) $lockedChild->cost_price,
                                'user_id' => $userId,
                                'movement_type' => 'purchase',
                                'movement_notes' => "{$notePrefix}(Hijo Combo) #{$invNumLabel}",
                            ]);
                        } else {
                            $batchService->deductStockFEFO($lockedChild, abs($childDelta), [
                                'supplier_invoice_id' => $invoice->id,
                                'user_id' => $userId,
                                'allow_deficit' => true,
                                'ignore_expired_guard' => true,
                                'movement_type' => 'out',
                                'movement_notes' => "{$notePrefix}(Hijo Combo) #{$invNumLabel}",
                            ]);
                        }
                    } else {
                        StockMovement::create([
                            'product_id' => $lockedChild->id,
                            'user_id' => $userId,
                            'supplier_invoice_id' => $invoice->id,
                            'type' => $isCreditNote ? 'out' : 'purchase',
                            'quantity' => $childDelta,
                            'unit_cost' => $lockedChild->cost_price,
                            'notes' => "{$notePrefix}(Hijo Combo) #{$invNumLabel}",
                        ]);

                        $lockedChild->stock = (float) $lockedChild->stock + $childDelta;
                        $lockedChild->save();
                    }
                    $affectedProductIds[] = $lockedChild->id;
                }

                if (! $isCreditNote) {
                    $newPrice = $itemData['new_selling_price'] ?? $itemData['new_sale_price'] ?? null;
                    if ($newPrice !== null && (float) $newPrice > 0) {
                        $product->selling_price = (float) $newPrice;
                    }
                    if ($this->shouldAssignSupplierToProduct($product, $invoice->supplier_id, $itemData)) {
                        $product->supplier_id = $invoice->supplier_id;
                    }
                }
                $product->load('children');
                $product->cost_price = $product->calculateComboCostPrice();
                $product->stock = $product->calculateComboAvailableStock();
                $product->save();
                $affectedProductIds[] = $product->id;
            } elseif (BatchStockService::hasLotTrackingSchema() && ! $product->is_service && ($product->track_batches || $hasExplicitLotInput)) {
                if (! $product->track_batches) {
                    $product->track_batches = true;
                    $product->save();
                }
                // Materializar primero el stock previo con su costo y vencimiento históricos antes de aplicar la compra nueva
                $batchService->ensureInitialBatchOnEnable($product, $userId);

                if (! $isCreditNote) {
                    $unitCost = (float) ($itemData['unit_cost'] ?? 0);
                    $freightPerUnit = (float) ($itemData['_freight_per_unit'] ?? 0);
                    $baseForFreight = $unitCost > 0
                        ? $unitCost
                        : ((float) ($product->base_cost_price ?? $product->cost_price) > 0
                            ? (float) ($product->base_cost_price ?? $product->cost_price)
                            : 0.0);
                    $landedCost = $unitCost > 0
                        ? round($unitCost + $freightPerUnit, 2)
                        : ($baseForFreight > 0 && $freightPerUnit > 0
                            ? round($baseForFreight + $freightPerUnit, 2)
                            : 0.0);
                    if ($landedCost > 0) {
                        $product->cost_price = $landedCost;
                        if ($hasProdFreightCols) {
                            if ($freightPerUnit > 0.004 && $baseForFreight > 0) {
                                $product->base_cost_price = round($baseForFreight, 2);
                                $product->supplier_freight_cost = round($freightPerUnit, 2);
                                $product->supplier_freight_mode = 'invoice_prorated';
                                $product->supplier_freight_raw_value = round($freightPerUnit, 2);
                            } else {
                                $product->base_cost_price = null;
                                $product->supplier_freight_cost = null;
                                $product->supplier_freight_mode = null;
                                $product->supplier_freight_raw_value = null;
                            }
                        }
                    }
                    $newPrice = $itemData['new_selling_price'] ?? $itemData['new_sale_price'] ?? null;
                    if ($newPrice !== null && (float) $newPrice > 0) {
                        $product->selling_price = (float) $newPrice;
                    } elseif ((float) $product->selling_price > 0 && (float) $product->cost_price > (float) $product->selling_price) {
                        $product->selling_price = (float) $product->cost_price;
                        $product->needs_catalog_review = true;
                    }
                    if ($this->shouldAssignSupplierToProduct($product, $invoice->supplier_id, $itemData)) {
                        $product->supplier_id = $invoice->supplier_id;
                    }
                    $product->save();

                    $restoredBatch = null;
                    if (! $createInvoiceItemRows && ! empty($itemData['batch_id'])) {
                        $candidate = ProductBatch::where('id', (int) $itemData['batch_id'])
                            ->where('product_id', $product->id)
                            ->lockForUpdate()
                            ->first();
                        if ($candidate && $candidate->status === ProductBatch::STATUS_VOIDED) {
                            $restoredBatch = $batchService->reactivateVoidedBatch($product, $candidate, $absQty, [
                                'user_id' => $userId,
                                'supplier_invoice_id' => $invoice->id,
                                'movement_type' => 'purchase',
                                'movement_notes' => "{$notePrefix}#{$invNumLabel}",
                            ]);
                            if ($restoredBatch && $landedCost > 0 && abs((float) $restoredBatch->unit_cost - $landedCost) >= 0.005) {
                                $restoredBatch->unit_cost = $landedCost;
                                $restoredBatch->save();
                            }
                        }
                    }

                    $batch = $restoredBatch ?? $batchService->receiveStockBatch($product, $absQty, [
                        'source_type' => ProductBatch::SOURCE_PURCHASE,
                        'supplier_invoice_id' => $invoice->id,
                        'supplier_id' => $invoice->supplier_id,
                        'batch_code' => $itemData['batch_code'] ?? null,
                        'expiration_date' => $itemData['expiration_date'] ?? null,
                        'unit_cost' => $landedCost > 0 ? $landedCost : (float) $product->cost_price,
                        'user_id' => $userId,
                        'movement_type' => 'purchase',
                        'movement_notes' => "{$notePrefix}#{$invNumLabel}",
                    ]);

                    if ($createdInvoiceItem) {
                        $createdInvoiceItem->update([
                            'batch_id' => $batch->id,
                            'batch_code' => $batch->batch_code,
                            'expiration_date' => $batch->expiration_date?->format('Y-m-d'),
                        ]);
                    }
                } else {
                    $batchService->deductStockFEFO($product, $absQty, [
                        'explicit_batch_id' => $itemData['batch_id'] ?? null,
                        'supplier_invoice_id' => $invoice->id,
                        'user_id' => $userId,
                        'allow_deficit' => true,
                        'ignore_expired_guard' => true,
                        'movement_type' => 'out',
                        'movement_notes' => "{$notePrefix}#{$invNumLabel}",
                    ]);
                }

                $affectedProductIds[] = $product->id;
            } else {
                $unitCost = (float) ($itemData['unit_cost'] ?? 0);
                $freightPerUnit = (float) ($itemData['_freight_per_unit'] ?? 0);
                $baseForFreight = $unitCost > 0
                    ? $unitCost
                    : ((float) ($product->base_cost_price ?? $product->cost_price) > 0
                        ? (float) ($product->base_cost_price ?? $product->cost_price)
                        : 0.0);
                $landedCost = (! $isCreditNote)
                    ? ($unitCost > 0
                        ? round($unitCost + $freightPerUnit, 2)
                        : ($baseForFreight > 0 && $freightPerUnit > 0
                            ? round($baseForFreight + $freightPerUnit, 2)
                            : 0.0))
                    : 0.0;

                StockMovement::create([
                    'product_id' => $product->id,
                    'user_id' => $userId,
                    'supplier_invoice_id' => $invoice->id,
                    'type' => $isCreditNote ? 'out' : 'purchase',
                    'quantity' => $quantityModifier,
                    'unit_cost' => $landedCost > 0 ? $landedCost : $product->cost_price,
                    'notes' => "{$notePrefix}#{$invNumLabel}",
                ]);

                $product->stock = (float) $product->stock + $quantityModifier;

                if (! $isCreditNote) {
                    if ($landedCost > 0) {
                        $product->cost_price = $landedCost;
                        if ($hasProdFreightCols) {
                            if ($freightPerUnit > 0.004 && $baseForFreight > 0) {
                                $product->base_cost_price = round($baseForFreight, 2);
                                $product->supplier_freight_cost = round($freightPerUnit, 2);
                                $product->supplier_freight_mode = 'invoice_prorated';
                                $product->supplier_freight_raw_value = round($freightPerUnit, 2);
                            } else {
                                $product->base_cost_price = null;
                                $product->supplier_freight_cost = null;
                                $product->supplier_freight_mode = null;
                                $product->supplier_freight_raw_value = null;
                            }
                        }
                    }
                    $newPrice = $itemData['new_selling_price'] ?? $itemData['new_sale_price'] ?? null;
                    if ($newPrice !== null && (float) $newPrice > 0) {
                        $product->selling_price = (float) $newPrice;
                    } elseif ((float) $product->selling_price > 0 && (float) $product->cost_price > (float) $product->selling_price) {
                        $product->selling_price = (float) $product->cost_price;
                        $product->needs_catalog_review = true;
                    }
                    if ($this->shouldAssignSupplierToProduct($product, $invoice->supplier_id, $itemData)) {
                        $product->supplier_id = $invoice->supplier_id;
                    }
                    if (! empty($itemData['expiration_date'])) {
                        $product->expiration_date = $itemData['expiration_date'];
                        $product->expiry_alert_snoozed_until = null;
                        $product->expiry_alert_last_stage = null;
                    } elseif (! empty($product->vencimiento_dias) && $product->vencimiento_dias > 0) {
                        $product->expiration_date = now()->addDays((int) $product->vencimiento_dias)->format('Y-m-d');
                        $product->expiry_alert_snoozed_until = null;
                        $product->expiry_alert_last_stage = null;
                    }
                }

                $product->save();
                $affectedProductIds[] = $product->id;
            }
        }

        foreach ($parentComboIds as $comboId) {
            $combo = $lockedProducts->get($comboId);
            if ($combo && $combo->is_combo) {
                $combo->load('children');
                $combo->cost_price = $combo->calculateComboCostPrice();
                $combo->stock = $combo->calculateComboAvailableStock();
                $combo->save();
                $affectedProductIds[] = $combo->id;
            }
        }
    }

    private function revertInvoiceItemsAndStock(
        SupplierInvoice $invoice,
        bool $wasCreditNote,
        ?int $userId,
        array &$affectedProductIds,
        string $noteLabel
    ): void {
        if ($invoice->items->isEmpty()) {
            return;
        }

        $requestedIds = $invoice->items->pluck('product_id')->filter()->unique()->values()->all();
        [$lockedProducts, $parentComboIds] = $this->lockProductsGraph($requestedIds);
        $batchService = app(BatchStockService::class);

        foreach ($invoice->items as $oldItem) {
            $product = $lockedProducts->get($oldItem->product_id);
            if (! $product) {
                continue;
            }

            $absQty = abs((float) $oldItem->quantity);
            // Al revertir: si era compra normal, descontamos lo que había sumado; si era nota de crédito, devolvemos lo que había restado
            $reverseDelta = $wasCreditNote ? $absQty : -$absQty;

            if ($product->is_combo && $product->children->isNotEmpty()) {
                foreach ($product->children as $child) {
                    $lockedChild = $lockedProducts->get($child->id) ?? $child;
                    $childDelta = $reverseDelta * (float) $child->pivot->quantity;

                    if (BatchStockService::hasLotTrackingSchema() && $lockedChild->track_batches && ! $lockedChild->is_service) {
                        if ($childDelta > 0) {
                            $batchService->receiveStockBatch($lockedChild, $childDelta, [
                                'source_type' => ProductBatch::SOURCE_ADJUSTMENT,
                                'supplier_invoice_id' => $invoice->id,
                                'supplier_id' => $invoice->supplier_id,
                                'unit_cost' => (float) $lockedChild->cost_price,
                                'user_id' => $userId,
                                'movement_type' => 'in',
                                'movement_notes' => "{$noteLabel} (Hijo Combo)",
                            ]);
                        } else {
                            $batchService->deductStockFEFO($lockedChild, abs($childDelta), [
                                'supplier_invoice_id' => $invoice->id,
                                'user_id' => $userId,
                                'allow_deficit' => true,
                                'ignore_expired_guard' => true,
                                'movement_type' => 'out',
                                'movement_notes' => "{$noteLabel} (Hijo Combo)",
                            ]);
                        }
                    } else {
                        StockMovement::create([
                            'product_id' => $lockedChild->id,
                            'user_id' => $userId,
                            'supplier_invoice_id' => $invoice->id,
                            'type' => $childDelta >= 0 ? 'in' : 'out',
                            'quantity' => $childDelta,
                            'unit_cost' => $lockedChild->cost_price,
                            'notes' => "{$noteLabel} (Hijo Combo)",
                        ]);

                        $lockedChild->stock = (float) $lockedChild->stock + $childDelta;
                        $lockedChild->save();
                    }
                    $affectedProductIds[] = $lockedChild->id;
                }

                $product->load('children');
                $product->cost_price = $product->calculateComboCostPrice();
                $product->stock = $product->calculateComboAvailableStock();
                $product->save();
                $affectedProductIds[] = $product->id;
            } elseif (BatchStockService::hasLotTrackingSchema() && $product->track_batches && ! $product->is_service) {
                if (! $wasCreditNote && $oldItem->batch_id) {
                    $batch = ProductBatch::where('id', $oldItem->batch_id)
                        ->where('product_id', $product->id)
                        ->lockForUpdate()
                        ->first();

                    if ($batch) {
                        $hasActiveAllocations = SaleItemBatchAllocation::where('batch_id', $batch->id)
                            ->whereColumn('quantity', '>', 'restored_quantity')
                            ->exists();
                        $hasWasteOrProductionOut = StockMovement::where('batch_id', $batch->id)
                            ->whereIn('type', ['waste', 'production_out'])
                            ->exists();
                        $wasConsumed = ((float) $batch->remaining_quantity + 0.0005) < (float) $batch->initial_quantity
                            || $hasActiveAllocations
                            || $hasWasteOrProductionOut;

                        if ($wasConsumed) {
                            throw new InvalidArgumentException(
                                "No se puede anular ni editar el comprobante porque el lote {$batch->batch_code} de «{$product->name}» ya registra ventas, consumos o mermas."
                            );
                        }

                        $batch->remaining_quantity = 0.0;
                        $batch->status = ProductBatch::STATUS_VOIDED;
                        $batch->save();

                        StockMovement::create([
                            'product_id' => $product->id,
                            'batch_id' => $batch->id,
                            'user_id' => $userId,
                            'supplier_invoice_id' => $invoice->id,
                            'type' => 'out',
                            'quantity' => -$absQty,
                            'unit_cost' => $batch->unit_cost ?? $product->cost_price,
                            'notes' => $noteLabel,
                        ]);
                    }
                } elseif ($wasCreditNote) {
                    $batchService->receiveStockBatch($product, $absQty, [
                        'source_type' => ProductBatch::SOURCE_ADJUSTMENT,
                        'supplier_invoice_id' => $invoice->id,
                        'supplier_id' => $invoice->supplier_id,
                        'expiration_date' => $oldItem->expiration_date?->format('Y-m-d'),
                        'unit_cost' => (float) $product->cost_price,
                        'user_id' => $userId,
                        'movement_type' => 'in',
                        'movement_notes' => $noteLabel,
                    ]);
                } else {
                    $batchService->deductStockFEFO($product, $absQty, [
                        'supplier_invoice_id' => $invoice->id,
                        'user_id' => $userId,
                        'allow_deficit' => true,
                        'ignore_expired_guard' => true,
                        'movement_type' => 'out',
                        'movement_notes' => $noteLabel,
                    ]);
                }

                if (! $wasCreditNote && $oldItem->previous_cost !== null && (float) $oldItem->previous_cost > 0) {
                    $product->cost_price = (float) $oldItem->previous_cost;
                    if (Product::hasFreightBreakdownColumns() && SupplierInvoiceItem::hasFreightBreakdownColumns()) {
                        $prevFreight = $oldItem->previous_freight_cost !== null ? (float) $oldItem->previous_freight_cost : 0.0;
                        $prevBase = $oldItem->previous_base_cost !== null ? (float) $oldItem->previous_base_cost : null;
                        if ($prevFreight > 0.004 && $prevBase !== null && $prevBase > 0) {
                            $product->base_cost_price = round($prevBase, 2);
                            $product->supplier_freight_cost = round($prevFreight, 2);
                            $product->supplier_freight_mode = $product->supplier_freight_mode ?: 'per_unit';
                            $product->supplier_freight_raw_value = round($prevFreight, 2);
                        } else {
                            $product->base_cost_price = null;
                            $product->supplier_freight_cost = null;
                            $product->supplier_freight_mode = null;
                            $product->supplier_freight_raw_value = null;
                        }
                    }
                    $product->save();
                }

                $batchService->syncProductMaterializedFields($product);
                $affectedProductIds[] = $product->id;
            } else {
                $revertedUnitCost = (SupplierInvoiceItem::hasFreightBreakdownColumns() && $oldItem->landed_unit_cost !== null && (float) $oldItem->landed_unit_cost > 0)
                    ? (float) $oldItem->landed_unit_cost
                    : ((float) ($oldItem->unit_cost ?? 0) > 0 ? (float) $oldItem->unit_cost : (float) $product->cost_price);

                StockMovement::create([
                    'product_id' => $product->id,
                    'user_id' => $userId,
                    'supplier_invoice_id' => $invoice->id,
                    'type' => $reverseDelta >= 0 ? 'in' : 'out',
                    'quantity' => $reverseDelta,
                    'unit_cost' => $revertedUnitCost,
                    'notes' => $noteLabel,
                ]);

                $product->stock = (float) $product->stock + $reverseDelta;

                // Si el comprobante había pisado el costo del artículo y tenemos previous_cost registrado, restaurarlo
                if (! $wasCreditNote && $oldItem->previous_cost !== null && (float) $oldItem->previous_cost > 0) {
                    $product->cost_price = (float) $oldItem->previous_cost;
                    if (Product::hasFreightBreakdownColumns() && SupplierInvoiceItem::hasFreightBreakdownColumns()) {
                        $prevFreight = $oldItem->previous_freight_cost !== null ? (float) $oldItem->previous_freight_cost : 0.0;
                        $prevBase = $oldItem->previous_base_cost !== null ? (float) $oldItem->previous_base_cost : null;
                        if ($prevFreight > 0.004 && $prevBase !== null && $prevBase > 0) {
                            $product->base_cost_price = round($prevBase, 2);
                            $product->supplier_freight_cost = round($prevFreight, 2);
                            $product->supplier_freight_mode = $product->supplier_freight_mode ?: 'per_unit';
                            $product->supplier_freight_raw_value = round($prevFreight, 2);
                        } else {
                            $product->base_cost_price = null;
                            $product->supplier_freight_cost = null;
                            $product->supplier_freight_mode = null;
                            $product->supplier_freight_raw_value = null;
                        }
                    }
                }

                $product->save();
                $affectedProductIds[] = $product->id;
            }
        }

        foreach ($parentComboIds as $comboId) {
            $combo = $lockedProducts->get($comboId);
            if ($combo && $combo->is_combo) {
                $combo->load('children');
                $combo->cost_price = $combo->calculateComboCostPrice();
                $combo->stock = $combo->calculateComboAvailableStock();
                $combo->save();
                $affectedProductIds[] = $combo->id;
            }
        }
    }

    private function buildInvoiceSnapshot(SupplierInvoice $inv, array $freightMeta = []): array
    {
        $prorateFreight = (bool) ($freightMeta['prorate_freight'] ?? false);
        $prorationMode = in_array($freightMeta['freight_proration_mode'] ?? '', ['by_subtotal', 'by_quantity'], true)
            ? (string) $freightMeta['freight_proration_mode']
            : 'by_subtotal';
        $externalFreight = round(max(0.0, (float) ($freightMeta['external_freight_amount'] ?? 0)), 2);

        $computedByLineIdx = [];
        $computedByProduct = [];
        if (! empty($freightMeta['items_with_freight']) && is_array($freightMeta['items_with_freight'])) {
            foreach (array_values($freightMeta['items_with_freight']) as $lineIdx => $fIt) {
                $entry = [
                    'freight_per_unit' => round((float) ($fIt['_freight_per_unit'] ?? 0), 2),
                    'landed_unit_cost' => round((float) ($fIt['_landed_unit_cost'] ?? ($fIt['unit_cost'] ?? 0)), 2),
                ];
                $computedByLineIdx[$lineIdx] = $entry;
                if (! empty($fIt['product_id'])) {
                    $computedByProduct[(int) $fIt['product_id']] = $entry;
                }
            }
        } elseif (! empty($freightMeta['items_by_product']) && is_array($freightMeta['items_by_product'])) {
            foreach ($freightMeta['items_by_product'] as $pid => $snapIt) {
                $computedByProduct[(int) $pid] = [
                    'freight_per_unit' => round((float) ($snapIt['freight_per_unit'] ?? 0), 2),
                    'landed_unit_cost' => round((float) ($snapIt['landed_unit_cost'] ?? ($snapIt['unit_cost'] ?? 0)), 2),
                ];
            }
        }

        return [
            'type' => $inv->type ?? 'invoice',
            'voucher_letter' => $inv->voucher_letter,
            'point_of_sale' => $inv->point_of_sale,
            'voucher_number' => $inv->voucher_number,
            'invoice_number' => $inv->invoice_number,
            'description' => $inv->description,
            'issue_date' => $inv->issue_date?->format('Y-m-d'),
            'due_date' => $inv->due_date?->format('Y-m-d'),
            'amount' => round((float) $inv->amount, 2),
            'tax_amount' => round((float) ($inv->tax_amount ?? 0), 2),
            'net_21' => round((float) ($inv->net_21 ?? 0), 2),
            'iva_21' => round((float) ($inv->iva_21 ?? 0), 2),
            'net_105' => round((float) ($inv->net_105 ?? 0), 2),
            'iva_105' => round((float) ($inv->iva_105 ?? 0), 2),
            'net_27' => round((float) ($inv->net_27 ?? 0), 2),
            'iva_27' => round((float) ($inv->iva_27 ?? 0), 2),
            'non_taxed_amount' => round((float) ($inv->non_taxed_amount ?? 0), 2),
            'exempt_amount' => round((float) ($inv->exempt_amount ?? 0), 2),
            'iva_perception' => round((float) ($inv->iva_perception ?? 0), 2),
            'iibb_perception' => round((float) ($inv->iibb_perception ?? 0), 2),
            'internal_taxes' => round((float) ($inv->internal_taxes ?? 0), 2),
            'affects_vat_book' => (bool) ($inv->affects_vat_book ?? true),
            'freight_amount' => round((float) ($inv->freight_amount ?? 0), 2),
            'prorate_freight' => $prorateFreight,
            'freight_proration_mode' => $prorationMode,
            'external_freight_amount' => $externalFreight,
            'discount_amount' => round((float) ($inv->discount_amount ?? 0), 2),
            'items' => $inv->items->values()->map(function ($i, int $idx) use ($computedByLineIdx, $computedByProduct) {
                $unitCost = round((float) $i->unit_cost, 2);
                $hasDirectItemCols = SupplierInvoiceItem::hasFreightBreakdownColumns()
                    && ($i->landed_unit_cost !== null || (float) ($i->freight_per_unit ?? 0) > 0.004);
                $fData = $computedByLineIdx[$idx] ?? $computedByProduct[(int) $i->product_id] ?? null;
                $batchCode = trim((string) ($i->batch_code ?? ''));

                return [
                    'product_id' => $i->product_id,
                    'product_name' => $i->product?->name ?? 'Producto #'.$i->product_id,
                    'batch_code' => $batchCode !== '' ? $batchCode : null,
                    'batch_number' => $batchCode !== '' ? $batchCode : null,
                    'line_index' => $idx,
                    'quantity' => round((float) $i->quantity, 3),
                    'unit_cost' => $unitCost,
                    'freight_per_unit' => $hasDirectItemCols
                        ? round((float) ($i->freight_per_unit ?? 0), 2)
                        : ($fData['freight_per_unit'] ?? 0.0),
                    'landed_unit_cost' => $hasDirectItemCols && $i->landed_unit_cost !== null
                        ? round((float) $i->landed_unit_cost, 2)
                        : ($fData['landed_unit_cost'] ?? $unitCost),
                    'subtotal' => round((float) $i->subtotal, 2),
                ];
            })->values()->all(),
        ];
    }

    private function computeChangesSummary(array $before, array $after): array
    {
        $changes = [];

        $typeLabels = [
            'invoice' => 'Factura de Compra',
            'delivery_note' => 'Remito de Mercadería',
            'credit_note' => 'Nota de Crédito',
        ];

        if (($before['type'] ?? '') !== ($after['type'] ?? '')) {
            $changes[] = [
                'field' => 'Tipo Comprobante',
                'old' => $typeLabels[$before['type'] ?? 'invoice'] ?? $before['type'],
                'new' => $typeLabels[$after['type'] ?? 'invoice'] ?? $after['type'],
            ];
        }

        if (($before['voucher_letter'] ?? '') !== ($after['voucher_letter'] ?? '')) {
            $changes[] = [
                'field' => 'Letra Fiscal',
                'old' => $before['voucher_letter'] ?: '-',
                'new' => $after['voucher_letter'] ?: '-',
            ];
        }

        if (($before['point_of_sale'] ?? '') !== ($after['point_of_sale'] ?? '')) {
            $changes[] = [
                'field' => 'Pto. Venta Fiscal',
                'old' => (string) ($before['point_of_sale'] ?? '-'),
                'new' => (string) ($after['point_of_sale'] ?? '-'),
            ];
        }

        if (($before['voucher_number'] ?? '') !== ($after['voucher_number'] ?? '')) {
            $changes[] = [
                'field' => 'Nº Fiscal',
                'old' => (string) ($before['voucher_number'] ?? '-'),
                'new' => (string) ($after['voucher_number'] ?? '-'),
            ];
        }

        if (($before['invoice_number'] ?? '') !== ($after['invoice_number'] ?? '')) {
            $changes[] = [
                'field' => 'Nº Comprobante',
                'old' => $before['invoice_number'] ?: 'S/N',
                'new' => $after['invoice_number'] ?: 'S/N',
            ];
        }

        if (($before['issue_date'] ?? '') !== ($after['issue_date'] ?? '')) {
            $changes[] = [
                'field' => 'Fecha Emisión',
                'old' => $before['issue_date'] ?: '-',
                'new' => $after['issue_date'] ?: '-',
            ];
        }

        if (($before['description'] ?? '') !== ($after['description'] ?? '')) {
            $changes[] = [
                'field' => 'Concepto',
                'old' => $before['description'] ?: '-',
                'new' => $after['description'] ?: '-',
            ];
        }

        foreach ([
            'freight_amount' => 'Flete',
            'external_freight_amount' => 'Flete Transporte Externo',
            'tax_amount' => 'Impuestos',
            'discount_amount' => 'Descuento',
            'amount' => 'Total Comprobante',
        ] as $key => $label) {
            $oldVal = (float) ($before[$key] ?? 0);
            $newVal = (float) ($after[$key] ?? 0);
            if (abs($oldVal - $newVal) >= 0.01) {
                $changes[] = [
                    'field' => $label,
                    'old' => '$'.number_format($oldVal, 2, ',', '.'),
                    'new' => '$'.number_format($newVal, 2, ',', '.'),
                ];
            }
        }

        if ((bool) ($before['prorate_freight'] ?? false) !== (bool) ($after['prorate_freight'] ?? false)) {
            $changes[] = [
                'field' => 'Prorrateo de Flete',
                'old' => ! empty($before['prorate_freight']) ? 'Activado' : 'Desactivado',
                'new' => ! empty($after['prorate_freight']) ? 'Activado' : 'Desactivado',
            ];
        }

        $oldIndexed = $this->indexInvoiceItemsForDiff($before['items'] ?? []);
        $newIndexed = $this->indexInvoiceItemsForDiff($after['items'] ?? []);
        $oldItemsByKey = $oldIndexed['by_key'];
        $newItemsByKey = $newIndexed['by_key'];
        $multiLineProdIds = array_unique(array_merge($oldIndexed['multi_prod_ids'], $newIndexed['multi_prod_ids']));
        $allKeys = array_values(array_unique(array_merge(array_keys($oldItemsByKey), array_keys($newItemsByKey))));

        foreach ($allKeys as $lineKey) {
            $oldIt = $oldItemsByKey[$lineKey] ?? null;
            $newIt = $newItemsByKey[$lineKey] ?? null;

            if ($oldIt && ! $newIt) {
                $label = $this->formatDiffItemLabel($oldIt, in_array((int) ($oldIt['product_id'] ?? 0), $multiLineProdIds, true));
                $changes[] = [
                    'field' => 'Artículo Quitado: '.$label,
                    'old' => $oldIt['quantity'].' x $'.number_format((float) $oldIt['unit_cost'], 2, ',', '.'),
                    'new' => 'Eliminado del comprobante',
                ];
            } elseif (! $oldIt && $newIt) {
                $label = $this->formatDiffItemLabel($newIt, in_array((int) ($newIt['product_id'] ?? 0), $multiLineProdIds, true));
                $changes[] = [
                    'field' => 'Artículo Agregado: '.$label,
                    'old' => 'No estaba',
                    'new' => $newIt['quantity'].' x $'.number_format((float) $newIt['unit_cost'], 2, ',', '.'),
                ];
            } elseif ($oldIt && $newIt) {
                $qtyChanged = abs((float) $oldIt['quantity'] - (float) $newIt['quantity']) >= 0.001;
                $costChanged = abs((float) $oldIt['unit_cost'] - (float) $newIt['unit_cost']) >= 0.01;
                if ($qtyChanged || $costChanged) {
                    $label = $this->formatDiffItemLabel($newIt, in_array((int) ($newIt['product_id'] ?? 0), $multiLineProdIds, true));
                    $changes[] = [
                        'field' => 'Artículo: '.$label,
                        'old' => $oldIt['quantity'].' u. a $'.number_format((float) $oldIt['unit_cost'], 2, ',', '.'),
                        'new' => $newIt['quantity'].' u. a $'.number_format((float) $newIt['unit_cost'], 2, ',', '.'),
                    ];
                }
            }
        }

        return $changes;
    }

    /**
     * Indexa líneas del comprobante por clave compuesta (`product_id` + `batch_number`/`batch_code` + ocurrencia)
     * para evitar que múltiples lotes de un mismo producto se pisen en `computeChangesSummary`.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{by_key: array<string, array<string, mixed>>, multi_prod_ids: array<int, int>}
     */
    private function indexInvoiceItemsForDiff(array $items): array
    {
        $byKey = [];
        $baseOccurrences = [];
        $prodCounts = [];

        foreach (array_values($items) as $idx => $item) {
            $prodId = (int) ($item['product_id'] ?? 0);
            $prodCounts[$prodId] = ($prodCounts[$prodId] ?? 0) + 1;
            $batchRaw = trim((string) ($item['batch_number'] ?? $item['batch_code'] ?? ''));
            $baseKey = $batchRaw !== ''
                ? "p:{$prodId}|b:".strtoupper($batchRaw)
                : "p:{$prodId}";
            $occ = $baseOccurrences[$baseKey] ?? 0;
            $baseOccurrences[$baseKey] = $occ + 1;

            $item['_diff_batch'] = $batchRaw;
            $item['_diff_prod_occurrence'] = $prodCounts[$prodId];
            $item['_diff_line_index'] = isset($item['line_index']) ? (int) $item['line_index'] : $idx;
            $byKey["{$baseKey}#{$occ}"] = $item;
        }

        $multiProdIds = [];
        foreach ($prodCounts as $pid => $cnt) {
            if ($cnt > 1) {
                $multiProdIds[] = (int) $pid;
            }
        }

        return [
            'by_key' => $byKey,
            'multi_prod_ids' => $multiProdIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function formatDiffItemLabel(array $item, bool $hasMultipleLinesForProduct): string
    {
        $name = (string) ($item['product_name'] ?? ('Producto #'.($item['product_id'] ?? '?')));
        $batch = trim((string) ($item['_diff_batch'] ?? $item['batch_number'] ?? $item['batch_code'] ?? ''));
        if ($batch !== '') {
            return "{$name} (Lote {$batch})";
        }
        if ($hasMultipleLinesForProduct) {
            $lineNo = (int) ($item['_diff_prod_occurrence'] ?? (($item['_diff_line_index'] ?? 0) + 1));

            return "{$name} (Lote #{$lineNo})";
        }

        return $name;
    }

    public function uploadAttachment(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:pdf,jpeg,png,jpg|max:10240',
        ]);

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $extension = $file->getClientOriginalExtension();
            $safeName = Str::random(40).($extension ? '.'.strtolower($extension) : '');
            $path = $file->storeAs('supplier_invoices', $safeName, 'public');

            // CP-05: Devolver ambas claves ('file_url' y 'path') para compatibilidad total con v1.8.5 y v2.0.3
            return response()->json([
                'message' => 'Archivo subido correctamente',
                'file_url' => '/storage/'.$path,
                'path' => '/storage/'.$path,
            ]);
        }

        return response()->json(['message' => 'No se recibió ningún archivo.'], 400);
    }
}
