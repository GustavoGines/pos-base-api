<?php

namespace App\Services;

use App\DTOs\PaySaleDTO;
use App\DTOs\ProcessSaleDTO;
use App\DTOs\SaleContextDTO;
use App\Events\SaleCompleted;
use App\Exceptions\StaleLockSetException;
use App\Jobs\SyncProductStockToPlatformsJob;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Customer;
use App\Models\CustomerTransaction;
use App\Models\DeliveryNote;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Quote;
use App\Models\Sale;
use App\Models\ThirdPartyCheck;
use App\Services\Afip\AfipHelper;
use App\Services\Afip\AfipWsfeService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Testing\Fakes\EventFake;
use Illuminate\Validation\ValidationException;

class SaleService
{
    public const REVERB_CIRCUIT_BREAKER_KEY = 'reverb:broadcast_circuit_open';

    public const REVERB_CIRCUIT_BREAKER_TTL_SECONDS = 60;

    public function __construct(
        protected StockService $stockService,
        protected PaymentService $paymentService,
        protected AfipWsfeService $afipWsfeService
    ) {}

    protected function hasClientTransactionColumn(): bool
    {
        try {
            return Schema::hasColumn('sales', 'client_transaction_id');
        } catch (\Throwable) {
            return false;
        }
    }

    protected function findIdempotentSale(?string $clientTransactionId): ?Sale
    {
        if (empty($clientTransactionId)) {
            return null;
        }

        if ($this->hasClientTransactionColumn()) {
            $existing = Sale::where('client_transaction_id', $clientTransactionId)
                ->where('status', '!=', 'voided')
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        $cachedId = Cache::get("pos_sale_idemp:{$clientTransactionId}");
        if ($cachedId) {
            $existing = Sale::find($cachedId);
            if ($existing && $existing->status !== 'voided') {
                return $existing;
            }
        }

        return null;
    }

    public function executeSale(ProcessSaleDTO $dto, SaleContextDTO $context): Sale
    {
        // F3-RESIL-01 / FN-F3-04: Idempotencia rápida previa a bloqueo de turno
        $existingSale = $this->findIdempotentSale($dto->clientTransactionId);
        if ($existingSale) {
            return $existingSale;
        }

        $completedSale = DB::transaction(function () use ($dto, $context) {
            // F3-CAJA-03 / FN-F3-03: Bloqueo pesimista de CashShift como PRIMER lock de la transacción
            // para evitar carreras con closeShift y prevenir deadlocks AB-BA con productos.
            if ($context->cashShiftId) {
                $lockedShift = CashShift::where('id', $context->cashShiftId)->lockForUpdate()->first();
                if (! $lockedShift || $lockedShift->status !== 'open') {
                    throw ValidationException::withMessages([
                        'cash_shift_id' => ['El turno de caja ya fue cerrado. Por favor, recargue la aplicación.'],
                    ]);
                }
            }

            // Re-verificar idempotencia dentro de la sección crítica serializada por el turno
            $existingInsideLock = $this->findIdempotentSale($dto->clientTransactionId);
            if ($existingInsideLock) {
                return $existingInsideLock;
            }

            $isPendingSale = $dto->status === 'pending';

            $ccPaymentTotal = 0;
            $isCuentaCorriente = false;

            if (! $isPendingSale && ! empty($dto->payments)) {
                $paymentMethodIds = array_column($dto->payments, 'payment_method_id');
                $paymentMethods = PaymentMethod::whereIn('id', $paymentMethodIds)->get()->keyBy('id');

                $ccPaymentTotal = collect($dto->payments)->filter(function ($p) use ($paymentMethods) {
                    $method = $paymentMethods->get($p['payment_method_id']);

                    return $method && $method->code === 'cuenta_corriente';
                })->sum('total_amount');

                $isCuentaCorriente = $ccPaymentTotal > 0;

                if ($isCuentaCorriente) {
                    $featuresJson = DB::table('business_settings')->where('key', 'license_features_dict')->value('value');
                    $features = ! empty($featuresJson) ? json_decode($featuresJson, true) : [];
                    if (! empty($features) && (! isset($features['current_accounts']) || $features['current_accounts'] !== true)) {
                        throw ValidationException::withMessages([
                            'payment_methods' => 'El cobro con Cuenta Corriente (Fiado) requiere el módulo de Cuentas Corrientes habilitado en su licencia.',
                        ]);
                    }

                    // FINDING-CC-01: Bloquear Customer en orden canónico (1° CashShift -> 2° Customer -> 3° Sale -> 4° Product)
                    // y verificar credit_limit antes de crear la venta o descontar stock.
                    if (! $context->customerId) {
                        throw new \InvalidArgumentException('Debe asociar un cliente a la venta para pagar con Cuenta Corriente.');
                    }

                    $lockedCustomer = Customer::where('id', $context->customerId)->lockForUpdate()->first();
                    if (! $lockedCustomer) {
                        throw new \InvalidArgumentException('El cliente seleccionado no existe.');
                    }

                    if (! $lockedCustomer->is_internal_account && (float) $lockedCustomer->credit_limit > 0) {
                        $projectedBalance = round((float) $lockedCustomer->balance + (float) $ccPaymentTotal, 2);
                        if ($projectedBalance > (round((float) $lockedCustomer->credit_limit, 2) + 0.01) && empty($context->authorizedByAdminId)) {
                            $available = max(0.0, round((float) $lockedCustomer->credit_limit - (float) $lockedCustomer->balance, 2));
                            throw new \InvalidArgumentException(
                                "El monto en Cuenta Corriente (\${$ccPaymentTotal}) supera el límite de crédito disponible del cliente (\${$available}). Se requiere autorización de supervisor."
                            );
                        }
                    }
                }
            }

            $items = $dto->items;
            $persistentProductIds = $this->extractExistingProductIds($items);
            $lockedProducts = $this->stockService->lockProducts($persistentProductIds);

            $total = $dto->total;
            $totalSurcharge = $dto->totalSurcharge;

            $paymentStatus = $isPendingSale ? 'pending' :
                ($isCuentaCorriente ? ($ccPaymentTotal >= ($total + $totalSurcharge + $dto->shippingCost - 0.1) ? 'pending' : 'partial') : 'paid');
            $amountDue = $isCuentaCorriente ? $ccPaymentTotal : ($isPendingSale ? $total + $totalSurcharge + $dto->shippingCost : 0);

            $saleAttributes = [
                'total' => $total,
                'total_surcharge' => $totalSurcharge,
                'shipping_cost' => $dto->shippingCost,
                'payment_status' => $paymentStatus,
                'amount_due' => $amountDue,
                'tendered_amount' => $dto->tenderedAmount,
                'change_amount' => $dto->changeAmount,
                'user_id' => $context->userId,
                'customer_id' => $context->customerId,
                'cashier_id' => $context->userId,
                'cash_shift_id' => $context->cashShiftId,
                'delivery_address' => $context->deliveryAddress,
                'price_list' => $context->priceList,
                'iibb_perception_amount' => $dto->iibbPerceptionAmount,
                'iibb_perception_rate' => $dto->iibbPerceptionRate,
                'status' => $dto->status,
            ];

            if (! empty($dto->clientTransactionId) && $this->hasClientTransactionColumn()) {
                $saleAttributes['client_transaction_id'] = $dto->clientTransactionId;
            }

            $sale = Sale::create($saleAttributes);

            if (! empty($dto->clientTransactionId)) {
                Cache::put("pos_sale_idemp:{$dto->clientTransactionId}", $sale->id, now()->addHours(24));
            }

            if ($context->quoteId) {
                $quote = Quote::find($context->quoteId);
                if ($quote) {
                    $quote->update(['status' => 'approved']);
                }
            }

            // Recién después de adquirir los locks canónicos (CashShift -> Customer -> Products ID ASC -> Sale),
            // materializar productos rápidos marcados con save_to_catalog = true y product_id = null
            $items = $this->materializeOnTheFlyCatalogProducts($items, $lockedProducts);

            // Fix F1-BAJA-10 + FN-4: Procesar ítems y reconciliar total autoritativo ANTES de validar y registrar pagos
            $this->processItems($sale, $items, $lockedProducts, $context);

            $itemsSubtotal = round((float) $sale->items()->sum('subtotal'), 2);
            $reconciledTotal = round($itemsSubtotal + (float) $dto->iibbPerceptionAmount, 2);
            if (abs($reconciledTotal - (float) $sale->total) > 0.001) {
                $total = $reconciledTotal;
                $paymentStatus = $isPendingSale ? 'pending' :
                    ($isCuentaCorriente ? ($ccPaymentTotal >= ($total + $totalSurcharge + $dto->shippingCost - 0.1) ? 'pending' : 'partial') : 'paid');
                $amountDue = $isCuentaCorriente ? $ccPaymentTotal : ($isPendingSale ? $total + $totalSurcharge + $dto->shippingCost : 0);

                $sale->update([
                    'total' => $total,
                    'payment_status' => $paymentStatus,
                    'amount_due' => $amountDue,
                ]);
            }

            if (! $isPendingSale && ! empty($dto->payments)) {
                $this->paymentService->validatePaymentsTotal($dto->payments, $total + $totalSurcharge + $dto->shippingCost);
                $this->paymentService->registerPayments($sale, $dto->payments, $dto->checkDetails, $context);

                if ($isCuentaCorriente) {
                    $this->paymentService->registerCustomerCharge($sale, $ccPaymentTotal, $context);
                }
            }

            $affectedProductIds = $this->stockService->processCartStock($items, $lockedProducts, $sale, $context, $dto->requiresDispatch, $dto->fulfillmentStatus);

            if ($dto->requiresDispatch) {
                $this->createDeliveryNote($sale, $items, $dto->fulfillmentStatus);
            }

            // Fix F1-ALTA-03 & FN-2: Enqueue asynchronous stock synchronization (including parent combos)
            $productsToSync = array_values(array_unique(array_filter(array_merge($lockedProducts->keys()->all(), $affectedProductIds))));
            SyncProductStockToPlatformsJob::dispatchForProducts($productsToSync);

            ReportCacheService::flush();

            return $sale;
        });

        $this->dispatchSaleCompletedAfterCommit($completedSale);

        return $completedSale;
    }

    public function payPendingSale(Sale $sale, PaySaleDTO $dto, SaleContextDTO $context): Sale
    {
        $completedSale = DB::transaction(function () use ($sale, $dto, $context) {
            // F3-CAJA-03 / FN-F3-03 / CC-04 / FINDING-CC-01: Bloqueo pesimista en orden canónico:
            // 1° CashShift -> 2° Customer -> 3° Sale -> 4° Product
            $shiftIdToLock = $context->cashShiftId ?? $sale->cash_shift_id;
            if ($shiftIdToLock) {
                $lockedShift = CashShift::where('id', $shiftIdToLock)->lockForUpdate()->first();
                if (! $lockedShift || $lockedShift->status !== 'open') {
                    $msg = $context->cashShiftId
                        ? 'El turno de caja ya fue cerrado. Por favor, recargue la aplicación.'
                        : 'El turno de caja de esta venta pendiente ya fue cerrado. Debe enviar un cash_shift_id activo.';
                    throw ValidationException::withMessages([
                        'cash_shift_id' => [$msg],
                    ]);
                }
            }

            $customerIdToLock = $context->customerId ?? $sale->customer_id;
            if ($customerIdToLock) {
                Customer::where('id', $customerIdToLock)->lockForUpdate()->first();
            }

            $lockedSale = Sale::with('items')->lockForUpdate()->find($sale->id);
            if (! $lockedSale) {
                \Log::error('Sale not found! id='.$sale->id.', count='.Sale::count().', without lock='.(Sale::find($sale->id) ? 'yes' : 'no'));
            }

            if (! $shiftIdToLock && $lockedSale?->cash_shift_id) {
                $lockedShift = CashShift::where('id', $lockedSale->cash_shift_id)->lockForUpdate()->first();
                if (! $lockedShift || $lockedShift->status !== 'open') {
                    throw ValidationException::withMessages([
                        'cash_shift_id' => ['El turno de caja de esta venta pendiente ya fue cerrado. Debe enviar un cash_shift_id activo.'],
                    ]);
                }
            }

            if ($lockedSale->status !== 'pending') {
                // COL-07: Retorno idempotente cuando un reintento de red vuelve a enviar el cobro
                // de una orden en espera que acaba de completarse en este mismo turno.
                $targetShiftId = $context->cashShiftId ?? $lockedSale->cash_shift_id;
                if (
                    $lockedSale->status === 'completed'
                    && (int) $lockedSale->cash_shift_id === (int) $targetShiftId
                    && abs((float) $lockedSale->total_surcharge - (float) $dto->totalSurcharge) <= 0.05
                    && abs((float) $lockedSale->shipping_cost - (float) $dto->shippingCost) <= 0.05
                    && $lockedSale->payments()->exists()
                ) {
                    $lockedSale->load(['items.product', 'user', 'cashier', 'customer', 'payments.paymentMethod']);

                    return $lockedSale;
                }

                throw new \InvalidArgumentException('Esta venta ya no está en estado pendiente.');
            }

            $previousItemProductIds = $lockedSale->items->pluck('product_id')->filter()->values()->toArray();

            // Order Recall Items Delta
            if (! empty($dto->items)) {
                $items = $dto->items;
                $lockedProducts = $this->stockService->reconcileStockDiff($items, $lockedSale, $context);
                $items = $this->materializeOnTheFlyCatalogProducts($items, $lockedProducts);

                $onTheFlyItems = array_values(array_filter($items, fn ($i) => ! empty($i['_created_on_the_fly'])));
                if (! empty($onTheFlyItems)) {
                    $this->stockService->processCartStock($onTheFlyItems, $lockedProducts, $lockedSale, $context, false, 'delivered');
                }

                $lockedSale->items()->delete();

                $this->processItems($lockedSale, $items, $lockedProducts, $context);

                // Recalculate Totals based on new items
                $newTotal = round((float) $lockedSale->items()->sum('subtotal'), 2);
                $lockedSale->total = round($newTotal + (float) $dto->iibbPerceptionAmount, 2);
            } elseif ((float) $dto->iibbPerceptionAmount > 0 || (float) $lockedSale->iibb_perception_amount > 0) {
                $itemsSubtotal = round((float) $lockedSale->items->sum('subtotal'), 2);
                $baseSubtotal = $itemsSubtotal > 0
                    ? $itemsSubtotal
                    : round((float) $lockedSale->total - (float) $lockedSale->iibb_perception_amount, 2);
                $lockedSale->total = round($baseSubtotal + (float) $dto->iibbPerceptionAmount, 2);
            }

            $totalToValidate = round((float) $lockedSale->total + (float) $dto->totalSurcharge + (float) $dto->shippingCost, 2);
            $this->paymentService->validatePaymentsTotal($dto->payments, $totalToValidate);

            $effectiveCustomerId = $context->customerId ?? $lockedSale->customer_id;
            $lockedSale->customer_id = $effectiveCustomerId;

            $this->paymentService->registerPayments($lockedSale, $dto->payments, $dto->checkDetails, $context);

            $ccPaymentTotal = 0;
            $isCuentaCorriente = false;
            if (! empty($dto->payments)) {
                $paymentMethodIds = array_column($dto->payments, 'payment_method_id');
                $paymentMethods = PaymentMethod::whereIn('id', $paymentMethodIds)->get()->keyBy('id');

                $ccPaymentTotal = collect($dto->payments)->filter(function ($p) use ($paymentMethods) {
                    $method = $paymentMethods->get($p['payment_method_id']);

                    return $method && $method->code === 'cuenta_corriente';
                })->sum('total_amount');

                $isCuentaCorriente = $ccPaymentTotal > 0;
            }

            if ($isCuentaCorriente) {
                $featuresJson = DB::table('business_settings')->where('key', 'license_features_dict')->value('value');
                $features = ! empty($featuresJson) ? json_decode($featuresJson, true) : [];
                if (! empty($features) && (! isset($features['current_accounts']) || $features['current_accounts'] !== true)) {
                    throw ValidationException::withMessages([
                        'payment_methods' => 'El cobro con Cuenta Corriente (Fiado) requiere el módulo de Cuentas Corrientes habilitado en su licencia.',
                    ]);
                }

                $effectiveCustomerId = $context->customerId ?? $lockedSale->customer_id;
                if (! $effectiveCustomerId) {
                    throw new \InvalidArgumentException('Debe asociar un cliente a la venta para pagar con Cuenta Corriente.');
                }
                $this->paymentService->registerCustomerCharge($lockedSale, $ccPaymentTotal, $context);
            } else {
                $effectiveCustomerId = $context->customerId ?? $lockedSale->customer_id;
            }

            $lockedSale->update([
                'status' => 'completed',
                'payment_status' => $isCuentaCorriente ? ($ccPaymentTotal >= ($totalToValidate - 0.1) ? 'pending' : 'partial') : 'paid',
                'total' => $lockedSale->total,
                'total_surcharge' => $dto->totalSurcharge,
                'shipping_cost' => $dto->shippingCost,
                'iibb_perception_amount' => $dto->iibbPerceptionAmount,
                'iibb_perception_rate' => $dto->iibbPerceptionRate,
                'amount_due' => $isCuentaCorriente ? $ccPaymentTotal : 0,
                'tendered_amount' => $dto->tenderedAmount,
                'change_amount' => $dto->changeAmount,
                'cash_shift_id' => $context->cashShiftId ?? $lockedSale->cash_shift_id,
                'cashier_id' => $context->userId ?? $lockedSale->cashier_id,
                'customer_id' => $effectiveCustomerId,
            ]);

            // Enqueue asynchronous stock synchronization to online platforms (including parent combos and removed items)
            if (isset($lockedProducts) && $lockedProducts instanceof \Illuminate\Support\Collection) {
                $idsToSync = array_values(array_unique(array_merge(
                    $lockedProducts->keys()->toArray(),
                    $previousItemProductIds ?? []
                )));
                SyncProductStockToPlatformsJob::dispatchForProducts($idsToSync);
            } else {
                $lockedSale->loadMissing('items');
                SyncProductStockToPlatformsJob::dispatchForProducts($lockedSale->items->pluck('product_id'));
            }

            ReportCacheService::flush();

            $lockedSale->load(['items.product', 'user', 'cashier', 'customer', 'payments.paymentMethod']);

            return $lockedSale;
        });

        $this->dispatchSaleCompletedAfterCommit($completedSale);

        return $completedSale;
    }

    public function voidSale(Sale $sale, SaleContextDTO $context): Sale
    {
        // BK-02: Mutex atómico distribuido para prevenir emisión duplicada de Notas de Crédito en AFIP
        // ante doble clic o reintentos concurrentes durante la ventana SOAP de la Fase B.
        $lock = Cache::lock("sale_void_lock:{$sale->id}", 60);
        if (! $lock->get()) {
            throw new \InvalidArgumentException('La anulación de esta venta ya se encuentra en proceso por otra petición.');
        }

        try {
            // ── FASE A: Pre-validación de invariantes antes de comunicar a AFIP ──
            DB::transaction(function () use ($sale) {
                $lockedSale = Sale::lockForUpdate()->find($sale->id);

                if ($lockedSale->status === 'voided') {
                    throw new \InvalidArgumentException('Esta venta ya está anulada.');
                }
                if ($lockedSale->status !== 'pending' && $lockedSale->status !== 'completed') {
                    throw new \InvalidArgumentException('No se puede anular una venta en este estado.');
                }

                // BK-01: Bloquear cheques estrictamente por PK para evitar gap locks en el índice secundario sale_id (InnoDB)
                $checkIds = ThirdPartyCheck::where('sale_id', $lockedSale->id)->orderBy('id')->pluck('id')->all();
                $checks = empty($checkIds)
                    ? collect()
                    : ThirdPartyCheck::with('supplier')->whereIn('id', $checkIds)->orderBy('id')->lockForUpdate()->get();
                foreach ($checks as $check) {
                    if ($check->status === 'endorsed') {
                        $supplierName = $check->supplier?->name;
                        $msg = $supplierName
                            ? "No se puede anular la venta porque el cheque #{$check->check_number} fue endosado al proveedor '{$supplierName}'. Debe anular primero el pago al proveedor en Movimientos de Caja para reincorporarlo a cartera."
                            : "No se puede anular la venta porque el cheque #{$check->check_number} figura como endosado. Debe reincorporarlo a cartera primero.";
                        throw new \InvalidArgumentException($msg);
                    }
                    if ($check->status === 'deposited') {
                        throw new \InvalidArgumentException(
                            "No se puede anular la venta porque el cheque #{$check->check_number} ya fue depositado en el banco."
                        );
                    }
                    if ($check->status === 'rejected') {
                        throw new \InvalidArgumentException(
                            "No se puede anular la venta porque el cheque #{$check->check_number} figura como rechazado."
                        );
                    }
                    if ($check->status !== 'in_wallet' && $check->status !== 'voided') {
                        throw new \InvalidArgumentException(
                            "No se puede anular la venta porque el cheque #{$check->check_number} tiene un estado incompatible ({$check->status})."
                        );
                    }
                }
            });

            // ── FASE B: Emisión de Nota de Crédito AFIP fuera de la transacción de reversión local ──
            // Si AFIP autoriza el CAE, se persiste inmediatamente en electronic_invoices para garantizar
            // idempotencia fiscal y evitar duplicar Notas de Crédito si fallara una operación local posterior.
            $saleForAfip = Sale::with('electronicInvoice')->find($sale->id);
            $electronicInvoice = $saleForAfip?->electronicInvoice?->fresh();
            if ($electronicInvoice && $electronicInvoice->cae && empty($electronicInvoice->credit_note_cae)) {
                $ncVoucherType = match ($electronicInvoice->voucher_type) {
                    AfipHelper::VOUCHER_FACTURA_A => AfipHelper::VOUCHER_NOTA_CREDITO_A,
                    AfipHelper::VOUCHER_FACTURA_C => AfipHelper::VOUCHER_NOTA_CREDITO_C,
                    default => AfipHelper::VOUCHER_NOTA_CREDITO_B,
                };

                $cbtesAsoc = [
                    [
                        'Tipo' => $electronicInvoice->voucher_type,
                        'PtoVta' => $electronicInvoice->point_of_sale,
                        'Nro' => $electronicInvoice->voucher_number,
                        // 'Cuit' lo completa AfipWsfeService con el CUIT emisor (comprobante propio)
                        'CbteFch' => $electronicInvoice->issued_at ? $electronicInvoice->issued_at->format('Ymd') : date('Ymd'),
                    ],
                ];

                $originalTributeAmount = round((float) ($electronicInvoice->tribute_amount ?? 0.0), 2);
                $originalTributeRate = (float) ($electronicInvoice->tributes_breakdown[0]['Alic'] ?? $saleForAfip->iibb_perception_rate ?? 0.0);
                $originalTributeBase = isset($electronicInvoice->tributes_breakdown[0]['BaseImp'])
                    ? round((float) $electronicInvoice->tributes_breakdown[0]['BaseImp'], 2)
                    : null;

                $options = [
                    'voucher_type' => $ncVoucherType,
                    'point_of_sale' => $electronicInvoice->point_of_sale,
                    'doc_type' => $electronicInvoice->doc_type,
                    'doc_number' => $electronicInvoice->doc_number,
                    'receiver_name' => $electronicInvoice->receiver_name,
                    'receiver_address' => $electronicInvoice->receiver_address,
                    'receiver_tax_condition' => $electronicInvoice->receiver_tax_condition,
                    'iibb_perception_amount' => $originalTributeAmount,
                    'iibb_perception_rate' => $originalTributeAmount > 0 ? $originalTributeRate : 0.0,
                    'iibb_perception_base' => $originalTributeAmount > 0 ? $originalTributeBase : null,
                    'cbtes_asoc' => $cbtesAsoc,
                ];

                try {
                    $ncData = $this->afipWsfeService->authorizeInvoice($saleForAfip, $options);
                    $electronicInvoice->update([
                        'credit_note_cae' => $ncData['cae'],
                        'credit_note_expiration' => $ncData['cae_expiration'],
                        'credit_note_number' => $ncData['voucher_number'],
                        'credit_note_issued_at' => now(),
                        'credit_note_voucher_type' => $ncVoucherType,
                        'credit_note_qr_data' => $ncData['qr_data'] ?? null,
                    ]);
                } catch (\Exception $e) {
                    throw new \InvalidArgumentException('No se pudo emitir la Nota de Crédito en ARCA. Motivo: '.$e->getMessage());
                }
            }

            // ── FASE C: Restitución transaccional local (Stock, Remito, Cheques, Cta Cte, Caja) ──
            // BK-01: Orden canónico estricto de bloqueos pesimistas (1° CashShift -> 2° Customer -> 3° Sale -> 4° Product)
            // Pre-calcular turnos y clientes a bloquear antes de DB::transaction para no fijar snapshot temprano en REPEATABLE-READ.
            // D-03: El plan se recalcula en cada intento (ver bucle al final) porque la venta no está bloqueada entre
            // la Fase A y la Fase C: un cobro concurrente (payPendingSale) puede cambiar cliente, turno o cargos de Cta Cte.
            $shiftIdsToLock = [];
            $customerIdsToLock = [];

            $voidTransaction = function () use ($sale, $context, &$shiftIdsToLock, &$customerIdsToLock) {
                // 1° Bloquear CashShift(s) involucrados en orden ascendente de ID
                $lockedShifts = ! empty($shiftIdsToLock)
                    ? CashShift::whereIn('id', $shiftIdsToLock)->orderBy('id', 'asc')->lockForUpdate()->get()->keyBy('id')
                    : collect();

                // 2° Bloquear Customer(s) involucrados en orden ascendente de ID
                if (! empty($customerIdsToLock)) {
                    Customer::whereIn('id', $customerIdsToLock)->orderBy('id', 'asc')->lockForUpdate()->get();
                }

                // 3° Bloquear la Venta y sus Cheques de Terceros
                $lockedSale = Sale::lockForUpdate()->find($sale->id);

                if ($lockedSale->status === 'voided') {
                    throw new \InvalidArgumentException('Esta venta ya está anulada.');
                }
                if ($lockedSale->status !== 'pending' && $lockedSale->status !== 'completed') {
                    throw new \InvalidArgumentException('No se puede anular una venta en este estado.');
                }

                // D-03: Con la venta ya bloqueada (estado definitivo), verificar que el plan pre-calculado cubra
                // todos los turnos y clientes que se van a tocar. Si no, abortar antes de bloquear Productos y
                // recalcular afuera, para nunca bloquear un CashShift/Customer después de Sale (riesgo de Deadlock 1213).
                [$requiredShiftIds, $requiredCustomerIds] = $this->resolveVoidLockPlan($lockedSale, $context);
                if (array_diff($requiredShiftIds, $shiftIdsToLock) || array_diff($requiredCustomerIds, $customerIdsToLock)) {
                    throw new StaleLockSetException("El plan de bloqueos de la anulación de la Venta #{$lockedSale->id} quedó desactualizado.");
                }

                // BK-01: Bloquear cheques estrictamente por PK para evitar gap locks en el índice secundario sale_id (InnoDB)
                $checkIds = ThirdPartyCheck::where('sale_id', $lockedSale->id)->orderBy('id')->pluck('id')->all();
                $checks = empty($checkIds)
                    ? collect()
                    : ThirdPartyCheck::with('supplier')->whereIn('id', $checkIds)->orderBy('id')->lockForUpdate()->get();
                foreach ($checks as $check) {
                    if ($check->status === 'endorsed') {
                        $supplierName = $check->supplier?->name;
                        $msg = $supplierName
                            ? "No se puede anular la venta porque el cheque #{$check->check_number} fue endosado al proveedor '{$supplierName}'. Debe anular primero el pago al proveedor en Movimientos de Caja para reincorporarlo a cartera."
                            : "No se puede anular la venta porque el cheque #{$check->check_number} figura como endosado. Debe reincorporarlo a cartera primero.";
                        throw new \InvalidArgumentException($msg);
                    }
                    if ($check->status === 'deposited') {
                        throw new \InvalidArgumentException(
                            "No se puede anular la venta porque el cheque #{$check->check_number} ya fue depositado en el banco."
                        );
                    }
                    if ($check->status === 'rejected') {
                        throw new \InvalidArgumentException(
                            "No se puede anular la venta porque el cheque #{$check->check_number} figura como rechazado."
                        );
                    }
                    if ($check->status !== 'in_wallet' && $check->status !== 'voided') {
                        throw new \InvalidArgumentException(
                            "No se puede anular la venta porque el cheque #{$check->check_number} tiene un estado incompatible ({$check->status})."
                        );
                    }
                }

                // BK-CONC-01 / D-01: Localizar por índice sin lock de rango y bloquear por PK (sin gap lock en InnoDB)
                $deliveryNoteId = DeliveryNote::where('sale_id', $lockedSale->id)->orderBy('id')->value('id');
                $deliveryNote = $deliveryNoteId
                    ? DeliveryNote::with('items')->lockForUpdate()->find($deliveryNoteId)
                    : null;

                // 4° Bloquear Productos (incluyendo ingredientes de combos en orden ID ASC) y restituir stock
                $restoredProductIds = $this->stockService->restoreStockForVoid($lockedSale, $context, $deliveryNote);

                if ($deliveryNote) {
                    $deliveryNote->update(['status' => 'cancelled']);
                }

                // Si están 'in_wallet', procedemos a anularlos
                foreach ($checks as $check) {
                    if ($check->status === 'in_wallet') {
                        $check->update(['status' => 'voided']);
                    }
                }

                // Revertir Cuenta Corriente (el Customer ya fue bloqueado en el paso 2°)
                $this->paymentService->revertCustomerTransactionsForVoid($lockedSale, $context);

                if ($lockedSale->cash_shift_id !== $context->cashShiftId) {
                    $originShift = $lockedSale->cash_shift_id
                        ? ($lockedShifts->get((int) $lockedSale->cash_shift_id) ?? CashShift::where('id', $lockedSale->cash_shift_id)->lockForUpdate()->first())
                        : null;

                    // MC-05: Solo generar egreso compensatorio ("Devolución Turno anterior") cuando el turno original
                    // de la venta YA ESTÁ CERRADO (su balance quedó congelado). Si el turno original sigue ABIERTO
                    // (ej. anulación desde Caja 1 de una venta del turno actual abierto de Caja 2), el cambio de
                    // status a 'voided' YA descuenta automáticamente el efectivo de calculateLiveTotals($originShift),
                    // por lo que crear además un CashMovement en Caja 1 duplicaría el descuento de efectivo.
                    if (! $originShift || $originShift->status !== 'open') {
                        $cashRefundAmount = $lockedSale->payments()
                            ->whereHas('paymentMethod', fn ($q) => $q->where('is_cash', true))
                            ->sum('total_amount');

                        if ($cashRefundAmount > 0 && $context->cashShiftId) {
                            CashMovement::create([
                                'cash_shift_id' => $context->cashShiftId,
                                'user_id' => $context->userId,
                                'amount' => $cashRefundAmount,
                                'payment_method' => 'cash',
                                'type' => 'expense',
                                'category' => 'refund',
                                'description' => "Devolución en efectivo por anulación de Venta #{$lockedSale->id} (Turno anterior)",
                            ]);
                        }
                    }
                }

                $voidPayload = [
                    'status' => 'voided',
                    'voided_by_user_id' => $context->userId,
                    'void_authorized_by_admin_id' => $context->authorizedByAdminId,
                    'voided_at' => now(),
                    'void_reason' => $context->voidReason,
                ];

                if ($this->hasClientTransactionColumn() && ! empty($lockedSale->client_transaction_id)) {
                    Cache::forget("pos_sale_idemp:{$lockedSale->client_transaction_id}");
                    $voidPayload['client_transaction_id'] = null;
                }

                $lockedSale->update($voidPayload);

                // Fix F1-ALTA-04 & FINDING-STOCK-04: Sincronizar stock restituido (físicos + combos) hacia plataformas e-commerce
                $lockedSale->loadMissing('items');
                $productsToSync = ! empty($restoredProductIds)
                    ? $restoredProductIds
                    : $lockedSale->items->pluck('product_id')->toArray();
                SyncProductStockToPlatformsJob::dispatchForProducts($productsToSync);

                $this->broadcastSaleCompletedSafely($lockedSale); // Opcional, podría ser SaleVoided

                ReportCacheService::flush();

                return $lockedSale;
            };

            // D-03: Si la venta cambió entre el pre-cálculo y el lock, recalcular el plan y reintentar (máx. 3 veces).
            // Los Deadlock 1213 residuales los sigue reintentando DB::transaction(..., 3) con el mismo plan.
            $maxLockPlanAttempts = 3;
            for ($lockPlanAttempt = 1; ; $lockPlanAttempt++) {
                [$shiftIdsToLock, $customerIdsToLock] = $this->resolveVoidLockPlan(Sale::findOrFail($sale->id), $context);

                try {
                    return DB::transaction($voidTransaction, 3);
                } catch (StaleLockSetException $e) {
                    if ($lockPlanAttempt >= $maxLockPlanAttempts) {
                        throw new \InvalidArgumentException('La venta fue modificada por otra operación mientras se anulaba. Intente nuevamente.');
                    }
                }
            }
        } finally {
            optional($lock)->release();
        }
    }

    /**
     * D-03: Turnos de caja y clientes que la anulación debe bloquear antes que la Venta (orden canónico),
     * calculados a partir del estado de $sale. Ambos arreglos se devuelven sin duplicados y en orden ascendente.
     *
     * @return array{0: array<int, int>, 1: array<int, int>}
     */
    protected function resolveVoidLockPlan(Sale $sale, SaleContextDTO $context): array
    {
        $shiftIds = array_values(array_unique(array_filter([
            $sale->cash_shift_id ? (int) $sale->cash_shift_id : null,
            $context->cashShiftId ? (int) $context->cashShiftId : null,
        ])));
        sort($shiftIds);

        $txCustomerIds = CustomerTransaction::where('sale_id', $sale->id)
            ->where('type', 'charge')
            ->pluck('customer_id')
            ->toArray();
        $customerIds = array_values(array_unique(array_filter(array_merge(
            $sale->customer_id ? [(int) $sale->customer_id] : [],
            array_map('intval', $txCustomerIds)
        ))));
        sort($customerIds);

        return [$shiftIds, $customerIds];
    }

    /**
     * Extrae y ordena por ID ASC todos los product_id existentes de catálogo involucrados
     * en los ítems del carrito (omitiendo los temporales puros y los aún no creados).
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, int>
     */
    protected function extractExistingProductIds(array $items): array
    {
        $ids = [];
        foreach ($items as $itemData) {
            $isTemporary = filter_var($itemData['is_temporary'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if (! empty($itemData['product_id']) && ! $isTemporary) {
                $ids[] = (int) $itemData['product_id'];
            }

            if (! empty($itemData['combo_ingredients']) && is_array($itemData['combo_ingredients'])) {
                foreach ($itemData['combo_ingredients'] as $ing) {
                    if (! empty($ing['id'])) {
                        $ids[] = (int) $ing['id'];
                    }
                }
            }
        }

        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids);

        return $ids;
    }

    /**
     * Materializa en el catálogo los ítems rápidos que tengan save_to_catalog == true y product_id == null.
     * Se ejecuta estrictamente DESPUÉS de haber adquirido todos los locks pesimistas sobre turnos, clientes y productos existentes.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function materializeOnTheFlyCatalogProducts(array $items, Collection $lockedProducts): array
    {
        $barcodeService = app(BarcodeService::class);
        /** @var array<string, Product> $materializedByBarcode */
        $materializedByBarcode = [];

        foreach ($items as $idx => $itemData) {
            $saveToCatalog = filter_var($itemData['save_to_catalog'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if (! $saveToCatalog || ! empty($itemData['product_id'])) {
                continue;
            }

            $name = trim((string) ($itemData['name'] ?? $itemData['product_name'] ?? $itemData['custom_description'] ?? 'Producto Rápido'));
            $sellingPrice = max(0.0, round((float) ($itemData['unit_price'] ?? $itemData['price'] ?? 0), 2));
            $costPrice = max(0.0, round((float) ($itemData['cost_price'] ?? $itemData['unit_cost_price'] ?? 0), 2));
            $ivaRate = isset($itemData['iva_rate']) && is_numeric($itemData['iva_rate'])
                ? (float) $itemData['iva_rate']
                : 21.00;
            $isSoldByWeight = filter_var($itemData['is_sold_by_weight'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $isCombo = filter_var($itemData['is_combo'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $isService = filter_var($itemData['is_service'] ?? false, FILTER_VALIDATE_BOOLEAN);

            $requestedBarcode = (! $isService && ! empty($itemData['barcode']))
                ? trim((string) $itemData['barcode'])
                : '';

            if ($requestedBarcode !== '') {
                $barcodeKey = mb_strtoupper($requestedBarcode, 'UTF-8');
                if (isset($materializedByBarcode[$barcodeKey])) {
                    $reusedProduct = $materializedByBarcode[$barcodeKey];
                    $items[$idx]['product_id'] = $reusedProduct->id;
                    $items[$idx]['is_temporary'] = false;
                    $items[$idx]['_created_on_the_fly'] = true;

                    continue;
                }
            }

            $internalCode = $this->generateNonLockingInternalCode();
            $barcode = null;
            if ($requestedBarcode !== '') {
                $barcodeInUse = Product::where('barcode', $requestedBarcode)
                    ->whereNull('deleted_at')
                    ->exists();
                if (! $barcodeInUse) {
                    $barcode = $requestedBarcode;
                }
            }

            if ($barcode === null && ! $isSoldByWeight && ! $isService) {
                $barcode = $barcodeService->generateInternalEan13($internalCode);
            }

            $newProduct = Product::create([
                'name' => $name,
                'internal_code' => $internalCode,
                'barcode' => $barcode,
                'cost_price' => $costPrice,
                'selling_price' => $sellingPrice,
                'iva_rate' => $ivaRate,
                'stock' => 0,
                'active' => true,
                'needs_catalog_review' => true,
                'is_sold_by_weight' => $isSoldByWeight,
                'is_combo' => $isCombo,
                'is_service' => $isService,
            ]);

            if ($requestedBarcode !== '' && $barcode === $requestedBarcode) {
                $materializedByBarcode[mb_strtoupper($requestedBarcode, 'UTF-8')] = $newProduct;
            }

            if ($isCombo && ! empty($itemData['combo_ingredients']) && is_array($itemData['combo_ingredients'])) {
                $syncData = [];
                foreach ($itemData['combo_ingredients'] as $ing) {
                    if (! empty($ing['id'])) {
                        $syncData[(int) $ing['id']] = ['quantity' => max(0.001, (float) ($ing['quantity'] ?? 1))];
                    }
                }
                if (! empty($syncData)) {
                    $newProduct->children()->sync($syncData);
                    $newProduct->load('children');
                    if ($costPrice <= 0) {
                        $newProduct->update([
                            'cost_price' => $newProduct->calculateComboCostPrice(),
                        ]);
                    }
                }
            }

            $items[$idx]['product_id'] = $newProduct->id;
            $items[$idx]['is_temporary'] = false;
            $items[$idx]['_created_on_the_fly'] = true;
            $lockedProducts->put($newProduct->id, $newProduct);
        }

        return $items;
    }

    /**
     * Genera un código interno (PLU de 5 dígitos) sin realizar un lockForUpdate de tabla completa
     * sobre `products`, preservando el orden canónico anti-deadlock.
     */
    protected function generateNonLockingInternalCode(): string
    {
        if (DB::getDriverName() === 'sqlite') {
            $lastCode = Product::withTrashed()
                ->get(['internal_code'])
                ->filter(fn ($p) => ctype_digit((string) $p->internal_code) && strlen((string) $p->internal_code) <= 5)
                ->max(fn ($p) => (int) $p->internal_code);
            $nextNumber = $lastCode ? $lastCode + 1 : 1;
        } else {
            $lastCode = Product::withTrashed()
                ->whereRaw('internal_code REGEXP "^[0-9]{1,5}$"')
                ->orderByRaw('CAST(internal_code AS UNSIGNED) DESC')
                ->first(['internal_code']);
            $nextNumber = $lastCode ? (int) $lastCode->internal_code + 1 : 1;
        }

        while (Product::withTrashed()->where('internal_code', str_pad((string) $nextNumber, 5, '0', STR_PAD_LEFT))->exists()) {
            $nextNumber++;
        }

        return str_pad((string) $nextNumber, 5, '0', STR_PAD_LEFT);
    }

    protected function processItems(Sale $sale, array $items, Collection $products, SaleContextDTO $context): void
    {
        foreach ($items as $itemData) {
            $quantity = isset($itemData['quantity']) && is_numeric($itemData['quantity'])
                ? (float) $itemData['quantity']
                : 1.0;

            $customDescription = isset($itemData['custom_description']) && trim((string) $itemData['custom_description']) !== ''
                ? trim((string) $itemData['custom_description'])
                : null;
            $customDetails = isset($itemData['custom_details']) && trim((string) $itemData['custom_details']) !== ''
                ? trim((string) $itemData['custom_details'])
                : null;

            $isTemporary = filter_var($itemData['is_temporary'] ?? false, FILTER_VALIDATE_BOOLEAN) && empty($itemData['product_id']);

            if ($isTemporary) {
                $rawPrice = $itemData['unit_price'] ?? $itemData['price'] ?? 0;
                $unitPrice = max(0.0, round(is_numeric($rawPrice) ? (float) $rawPrice : 0.0, 2));
                $calculatedSubtotal = round($unitPrice * $quantity, 2);
                $subtotal = $calculatedSubtotal;
                if (isset($itemData['subtotal']) && is_numeric($itemData['subtotal']) && (float) $itemData['subtotal'] >= 0) {
                    $requestedSubtotal = round((float) $itemData['subtotal'], 2);
                    $maxRoundingTolerance = max(0.05, round(0.02 * abs($quantity), 2));
                    if (abs($requestedSubtotal - $calculatedSubtotal) <= $maxRoundingTolerance) {
                        $subtotal = $requestedSubtotal;
                    }
                }
                $costPrice = max(0.0, round((float) ($itemData['cost_price'] ?? $itemData['unit_cost_price'] ?? 0), 2));
                $tempFreightPerUnit = max(0.0, round((float) ($itemData['supplier_freight_per_unit'] ?? 0), 2));
                if ($costPrice <= 0 && ! empty($itemData['combo_ingredients']) && is_array($itemData['combo_ingredients'])) {
                    $computedCost = 0.0;
                    foreach ($itemData['combo_ingredients'] as $ing) {
                        $childId = (int) ($ing['id'] ?? 0);
                        $ingQty = (float) ($ing['quantity'] ?? 0);
                        if ($childId > 0 && $ingQty > 0 && isset($products[$childId])) {
                            $computedCost += ((float) $products[$childId]->cost_price) * $ingQty;
                        }
                    }
                    $costPrice = max(0.0, round($computedCost, 2));
                } elseif ($tempFreightPerUnit > 0 && ($costPrice - $tempFreightPerUnit) <= 0.004) {
                    // Protección Costo Base $0: no registrar un flete aislado como costo total de mercadería
                    $costPrice = 0.0;
                }
                $resolvedTempUnitFreight = ($costPrice > 0.004 && $tempFreightPerUnit > 0.004)
                    ? round(min($costPrice, $tempFreightPerUnit), 2)
                    : null;
                $ivaRate = isset($itemData['iva_rate']) && is_numeric($itemData['iva_rate'])
                    ? (float) $itemData['iva_rate']
                    : 21.00;
                $taxCalc = AfipHelper::calculateNetAndIva($subtotal, $ivaRate);
                $productName = trim((string) ($itemData['name'] ?? $itemData['product_name'] ?? $customDescription ?? 'Producto Temporal'));

                $sale->items()->create([
                    'product_id' => null,
                    'is_temporary' => true,
                    'product_name' => $productName,
                    'custom_description' => $customDescription,
                    'custom_details' => $customDetails,
                    'quantity' => $quantity,
                    'unit_cost_price' => $costPrice,
                    'unit_freight_cost' => $resolvedTempUnitFreight,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                    'iva_rate' => $ivaRate,
                    'net_amount' => $taxCalc['net'],
                    'iva_amount' => $taxCalc['iva'],
                ]);

                continue;
            }

            $product = ! empty($itemData['product_id']) ? ($products[$itemData['product_id']] ?? null) : null;
            if (! $product) {
                // Fix F1-ALTA-02: No omitir silenciosamente productos dados de baja (SoftDeletes)
                throw new \InvalidArgumentException("El producto con ID {$itemData['product_id']} ya no está disponible o fue dado de baja.");
            }

            $rawPrice = $itemData['unit_price'] ?? $itemData['price'] ?? null;
            if ($rawPrice !== null && is_numeric($rawPrice)) {
                $unitPrice = (float) $rawPrice;
            } else {
                $unitPrice = (float) $product->getPriceForQuantity($quantity);
            }
            $unitPrice = max(0.0, round($unitPrice, 2));

            $calculatedSubtotal = round($unitPrice * $quantity, 2);
            $subtotal = $calculatedSubtotal;
            if (isset($itemData['subtotal']) && is_numeric($itemData['subtotal']) && (float) $itemData['subtotal'] >= 0) {
                $requestedSubtotal = round((float) $itemData['subtotal'], 2);
                $maxRoundingTolerance = max(0.05, round(0.02 * abs($quantity), 2));
                if (abs($requestedSubtotal - $calculatedSubtotal) <= $maxRoundingTolerance) {
                    $subtotal = $requestedSubtotal;
                }
            }

            $baseCatalogCost = $this->stockService->calculateCostPrice($product, $sale);
            $freightPerUnit = max(0.0, round((float) ($itemData['supplier_freight_per_unit'] ?? 0), 2));
            $catalogEmbeddedFreight = (Product::hasFreightBreakdownColumns() && $product->supplier_freight_cost !== null && (float) $product->supplier_freight_cost > 0)
                ? round((float) $product->supplier_freight_cost, 2)
                : 0.0;

            if (isset($itemData['custom_cost_price']) && is_numeric($itemData['custom_cost_price']) && (float) $itemData['custom_cost_price'] >= 0) {
                $rawCustomCost = round((float) $itemData['custom_cost_price'], 2);
                if ($freightPerUnit > 0 && $baseCatalogCost <= 0.004 && ($rawCustomCost - $freightPerUnit) <= 0.004) {
                    // Protección Costo = $0: si el artículo no tenía costo base en catálogo ni se ingresó costo base manual,
                    // no guardar el flete aislado como costo de mercadería para evitar márgenes ficticios (~90%) en reportes.
                    $costPrice = 0.0;
                } else {
                    $costPrice = $rawCustomCost;
                }
            } else {
                $costPrice = $baseCatalogCost;
            }

            $resolvedUnitFreight = null;
            if ($costPrice > 0.004) {
                if ($freightPerUnit > 0.004) {
                    if ($catalogEmbeddedFreight > 0.004 && abs($costPrice - ($baseCatalogCost + $freightPerUnit)) <= 0.02) {
                        $resolvedUnitFreight = round(min($costPrice, $catalogEmbeddedFreight + $freightPerUnit), 2);
                    } else {
                        $resolvedUnitFreight = round(min($costPrice, $freightPerUnit), 2);
                    }
                } elseif (! isset($itemData['custom_cost_price']) && $catalogEmbeddedFreight > 0.004) {
                    $resolvedUnitFreight = round(min($costPrice, $catalogEmbeddedFreight), 2);
                }
            }

            $ivaRate = isset($itemData['iva_rate']) && is_numeric($itemData['iva_rate'])
                ? (float) $itemData['iva_rate']
                : (float) ($product->iva_rate ?? 21.00);
            $taxCalc = AfipHelper::calculateNetAndIva($subtotal, $ivaRate);

            $sale->items()->create([
                'product_id' => $product->id,
                'is_temporary' => false,
                'product_name' => $product->name,
                'custom_description' => $customDescription,
                'custom_details' => $customDetails,
                'quantity' => $quantity,
                'unit_cost_price' => $costPrice,
                'unit_freight_cost' => $resolvedUnitFreight,
                'unit_price' => $unitPrice,
                'subtotal' => $subtotal,
                'iva_rate' => $ivaRate,
                'net_amount' => $taxCalc['net'],
                'iva_amount' => $taxCalc['iva'],
            ]);
        }
    }

    protected function createDeliveryNote(Sale $sale, array $items, string $fulfillmentStatus): void
    {
        $deliverableItems = array_values(array_filter(
            $items,
            fn ($itemData) => ! empty($itemData['product_id']) && empty($itemData['is_temporary'])
        ));

        if (empty($deliverableItems)) {
            return;
        }

        $deliveryNote = DeliveryNote::create([
            'sale_id' => $sale->id,
            'status' => $fulfillmentStatus,
        ]);

        foreach ($deliverableItems as $itemData) {
            $qty = (float) $itemData['quantity'];
            $deliveryNote->items()->create([
                'product_id' => $itemData['product_id'],
                'quantity_purchased' => $qty,
                'quantity_delivered' => $fulfillmentStatus === 'delivered' ? $qty : 0,
            ]);
        }
    }

    /**
     * Programa el broadcast WebSocket estrictamente fuera de la transacción de stock/caja.
     */
    protected function dispatchSaleCompletedAfterCommit(Sale $sale): void
    {
        if (Event::getFacadeRoot() instanceof EventFake) {
            $this->broadcastSaleCompletedSafely($sale);

            return;
        }

        DB::afterCommit(fn () => $this->broadcastSaleCompletedSafely($sale));
    }

    /**
     * Dispara el evento de WebSocket hacia Reverb sin abortar ni bloquear la venta
     * si el servicio local se encuentra detenido, activando un circuit-breaker de 60s.
     */
    protected function broadcastSaleCompletedSafely(Sale $sale): void
    {
        $isReverbDriver = config('broadcasting.default') === 'reverb'
            && ! (Event::getFacadeRoot() instanceof EventFake);

        if ($isReverbDriver && Cache::has(self::REVERB_CIRCUIT_BREAKER_KEY)) {
            return;
        }

        try {
            event(new SaleCompleted($sale));
        } catch (\Throwable $e) {
            if ($isReverbDriver) {
                Cache::put(
                    self::REVERB_CIRCUIT_BREAKER_KEY,
                    true,
                    self::REVERB_CIRCUIT_BREAKER_TTL_SECONDS
                );
            }
            \Log::warning('No se pudo emitir evento WebSocket SaleCompleted (Reverb inactivo): '.$e->getMessage(), [
                'sale_id' => $sale->id,
            ]);
        }
    }
}
