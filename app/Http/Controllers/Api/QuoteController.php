<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Services\TrashService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Módulo de Presupuestos — solo activo cuando business_type = 'hardware_store'.
 *
 * REGLA DE ORO: Guardar un presupuesto NUNCA modifica el stock de ningún producto.
 */
class QuoteController extends Controller
{
    /**
     * Listado paginado de presupuestos.
     */
    public function index(Request $request)
    {
        $query = Quote::with('items.product')->latest();

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('quote_number', 'like', "%{$search}%")
                    ->orWhere('customer_name', 'like', "%{$search}%")
                    ->orWhere('customer_phone', 'like', "%{$search}%");
            });
        }

        if ($status = $request->query('status')) {
            if ($status === 'expired') {
                $query->where('status', 'pending')
                    ->where('valid_until', '<', now()->toDateString());
            } elseif ($status === 'pending') {
                $query->where('status', 'pending')
                    ->where(function ($q) {
                        $q->whereNull('valid_until')
                            ->orWhere('valid_until', '>=', now()->toDateString());
                    });
            } else {
                $query->where('status', $status);
            }
        }

        return response()->json($query->paginate(50));
    }

    /**
     * Recupera un presupuesto con sus ítems.
     */
    public function show(Quote $quote)
    {
        return response()->json($quote->load('items.product'));
    }

    /**
     * Recupera un presupuesto por su número, e hidrata los productos
     */
    public function showByNumber($number)
    {
        $quote = Quote::where('quote_number', $number)
            ->with(['items.product'])
            ->firstOrFail();

        return response()->json($quote);
    }

    /**
     * Crea un nuevo presupuesto.
     * ⚠️  NO descuenta stock bajo ningún concepto.
     */
    public function store(Request $request)
    {
        try {
            $validated = $request->validate([
                'customer_name' => 'nullable|string|max:255',
                'customer_phone' => 'nullable|string|max:50',
                'notes' => 'nullable|string|max:1000',
                'valid_until' => 'nullable|date|after_or_equal:today',
                'user_id' => 'nullable|exists:users,id',
                // Lista de precios aplicada (base | wholesale | card | custom label)
                'price_list' => 'nullable|string|max:100',
                'items' => 'required|array|min:1',
                'items.*.product_id' => 'nullable|integer',
                'items.*.product_name' => 'required|string|max:255',
                'items.*.custom_details' => 'nullable|string|max:1000',
                'items.*.unit_price' => 'required|numeric|min:0',
                'items.*.quantity' => 'required|numeric|min:0.001',
            ]);
        } catch (ValidationException $e) {
            Log::error('Validation Failed in QuoteController: '.json_encode($e->errors()));
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Unknown error in QuoteController store validation: '.$e->getMessage());
            throw $e;
        }

        $maxAttempts = 5;
        $attempt = 0;

        while ($attempt < $maxAttempts) {
            $attempt++;
            DB::beginTransaction();
            try {
                // Calcular totales en el servidor para evitar manipulación del cliente
                $subtotal = collect($validated['items'])->sum(function ($item) {
                    return round($item['unit_price'] * $item['quantity'], 2);
                });

                $quote = Quote::create([
                    'quote_number' => Quote::nextQuoteNumber(),
                    'status' => 'pending',
                    'subtotal' => $subtotal,
                    'total' => $subtotal, // Sin impuestos en esta versión MVP
                    'customer_name' => $validated['customer_name'] ?? null,
                    'customer_phone' => $validated['customer_phone'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                    'valid_until' => $validated['valid_until'] ?? now()->addDays(7)->toDateString(),
                    'user_id' => $validated['user_id'] ?? null,
                    'price_list' => $validated['price_list'] ?? 'base',
                ]);

                $hasCustomDetailsColumn = Schema::hasColumn('quote_items', 'custom_details');

                foreach ($validated['items'] as $item) {
                    $rawProductId = $item['product_id'] ?? null;
                    $productId = (is_numeric($rawProductId) && (int) $rawProductId > 0) ? (int) $rawProductId : null;
                    $customDetails = isset($item['custom_details']) && trim((string) $item['custom_details']) !== ''
                        ? trim((string) $item['custom_details'])
                        : null;
                    $quoteItemData = [
                        'quote_id' => $quote->id,
                        'product_id' => $productId,
                        'product_name' => $item['product_name'],
                        'unit_price' => $item['unit_price'],
                        'quantity' => $item['quantity'],
                        'subtotal' => round($item['unit_price'] * $item['quantity'], 2),
                    ];
                    if ($hasCustomDetailsColumn) {
                        $quoteItemData['custom_details'] = $customDetails;
                    }
                    QuoteItem::create($quoteItemData);
                }

                DB::commit();

                return response()->json($quote->load('items.product'), 201);
            } catch (QueryException $e) {
                DB::rollBack();
                $isRetryable = in_array($e->getCode(), [23000, '23000', 40001, '40001', 1213])
                    || str_contains($e->getMessage(), 'Duplicate entry')
                    || str_contains($e->getMessage(), 'UNIQUE constraint failed')
                    || str_contains($e->getMessage(), 'Deadlock found')
                    || str_contains($e->getMessage(), 'Serialization failure');

                if ($isRetryable && $attempt < $maxAttempts) {
                    usleep(random_int(10000, 30000) * $attempt);

                    continue;
                }

                Log::error('Database Error in QuoteController store: '.$e->getMessage()."\n".$e->getTraceAsString());

                return response()->json(['message' => 'Error al guardar el presupuesto: '.$e->getMessage()], 500);
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error('Database Error in QuoteController store: '.$e->getMessage()."\n".$e->getTraceAsString());

                return response()->json(['message' => 'Error al guardar el presupuesto: '.$e->getMessage()], 500);
            }
        }
    }

    /**
     * Actualiza el estado de un presupuesto (pending → approved / rejected / expired).
     */
    public function updateStatus(Request $request, Quote $quote)
    {
        $validated = $request->validate([
            'status' => 'required|in:pending,approved,rejected,expired',
        ]);

        $quote->update(['status' => $validated['status']]);

        return response()->json($quote->fresh());
    }

    /**
     * Edita los datos del encabezado de un presupuesto (cliente, notas, validez).
     * Solo se permite si el presupuesto no está cobrado. No modifica ítems ni totales.
     */
    public function update(Request $request, Quote $quote)
    {
        if ($quote->status === 'approved') {
            return response()->json(['message' => 'No se puede editar un presupuesto ya cobrado.'], 422);
        }

        $validated = $request->validate([
            'customer_name' => 'nullable|string|max:255',
            'customer_phone' => 'nullable|string|max:50',
            'notes' => 'nullable|string|max:1000',
            'valid_until' => 'nullable|date',
        ]);

        $quote->update($validated);

        return response()->json($quote->fresh()->load('items'));
    }

    /**
     * Elimina un presupuesto.
     * Protegido: no se pueden borrar presupuestos ya cobrados (approved)
     * para preservar la trazabilidad contable.
     */
    public function destroy(Request $request, Quote $quote)
    {
        if ($quote->status === 'approved') {
            return response()->json(['message' => 'No se puede eliminar un presupuesto ya cobrado.'], 422);
        }

        TrashService::stampDeletedBy($quote, $request);
        $quote->delete();

        return response()->json(['message' => 'Presupuesto enviado a la papelera correctamente.']);
    }
}
