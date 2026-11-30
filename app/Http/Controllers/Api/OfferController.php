<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Offer;
use App\Models\Product;
use App\Services\TrashService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OfferController extends Controller
{
    /**
     * Listar todas las ofertas (historial y gestión con filtros).
     */
    public function index(Request $request): JsonResponse
    {
        $query = Offer::with(['products:id,name,barcode,internal_code,selling_price,cost_price']);

        if ($request->filled('status')) {
            $query->byStatus($request->query('status'));
        }

        if ($request->filled('q')) {
            $search = trim($request->query('q'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhereHas('products', function ($pq) use ($search) {
                        $pq->where('name', 'like', "%{$search}%")
                            ->orWhere('barcode', 'like', "%{$search}%")
                            ->orWhere('internal_code', 'like', "%{$search}%");
                    });
            });
        }

        $offers = $query->orderBy('id', 'desc')->get();

        return response()->json([
            'success' => true,
            'data' => $offers,
        ]);
    }

    /**
     * Listar ofertas que están vigentes HOY para la terminal POS.
     */
    public function active(Request $request): JsonResponse
    {
        $activeOffers = Offer::active()
            ->with(['products:id,name,barcode,internal_code,selling_price,cost_price'])
            ->orderBy('id', 'desc')
            ->get()
            ->filter(function (Offer $offer) {
                return $offer->isCurrentDayValid();
            })
            ->values();

        return response()->json([
            'success' => true,
            'data' => $activeOffers,
        ]);
    }

    /**
     * Crear una nueva oferta desde el POS o el Catálogo.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'description' => 'nullable|string|max:255',
            'type' => 'required|in:percentage,fixed_price',
            'discount_percentage' => 'required_if:type,percentage|nullable|numeric|gt:0|max:100',
            'discount_amount' => 'nullable|numeric|gt:0',
            'period_type' => 'required|in:daily,weekly,monthly,custom',
            'days_of_week' => 'nullable|array',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'products' => 'required|array|min:1',
            'products.*.product_id' => 'required|exists:products,id,deleted_at,NULL',
            'products.*.special_price' => 'nullable|numeric|min:0',
        ]);

        $now = Carbon::now();
        $startDate = ! empty($validated['start_date']) ? Carbon::parse($validated['start_date']) : $now->copy();
        $endDate = ! empty($validated['end_date']) ? Carbon::parse($validated['end_date']) : null;
        if ($endDate && $endDate->format('H:i:s') === '00:00:00') {
            $endDate = $endDate->copy()->endOfDay();
        }

        // Auto-calcular rango tomando como base $startDate si no se proveyó end_date explícito
        if (! $endDate) {
            switch ($validated['period_type']) {
                case 'daily':
                    $startDate = $startDate->copy()->startOfDay();
                    $endDate = $startDate->copy()->endOfDay();
                    break;
                case 'weekly':
                    $endDate = $startDate->copy()->addDays(7)->endOfDay();
                    break;
                case 'monthly':
                    $endDate = $startDate->copy()->addDays(30)->endOfDay();
                    break;
                default:
                    $endDate = $startDate->copy()->addDay()->endOfDay();
                    break;
            }
        }

        if ($dateError = $this->validateOfferDates($startDate, $endDate, $now, true)) {
            return $dateError;
        }

        if (($validated['type'] ?? '') === 'fixed_price' && ! empty($validated['discount_amount'])) {
            $discAmt = (float) $validated['discount_amount'];
            $productIdsWithoutSpecial = collect($validated['products'])
                ->filter(fn ($p) => empty($p['special_price']))
                ->pluck('product_id')
                ->all();
            if (! empty($productIdsWithoutSpecial)) {
                $invalidProd = Product::whereIn('id', $productIdsWithoutSpecial)
                    ->where('selling_price', '<=', $discAmt)
                    ->first();
                if ($invalidProd) {
                    $msg = "El descuento fijo (\${$discAmt}) iguala o supera el precio de venta de '{$invalidProd->name}' (\${$invalidProd->selling_price}). Quitalo de la lista o reducí el monto.";

                    return response()->json([
                        'success' => false,
                        'message' => $msg,
                        'errors' => ['discount_amount' => [$msg]],
                    ], 422);
                }
            }
        }

        DB::beginTransaction();
        try {
            $isPercentage = $validated['type'] === 'percentage';
            $offer = Offer::create([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'type' => $validated['type'],
                'discount_percentage' => $isPercentage ? ($validated['discount_percentage'] ?? null) : null,
                'discount_amount' => ! $isPercentage ? ($validated['discount_amount'] ?? null) : null,
                'period_type' => $validated['period_type'],
                'days_of_week' => $validated['days_of_week'] ?? null,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'is_active' => true,
            ]);

            $syncData = [];
            foreach ($validated['products'] as $p) {
                $syncData[$p['product_id']] = [
                    'special_price' => $p['special_price'] ?? null,
                ];
            }
            $offer->products()->sync($syncData);

            DB::commit();

            $offer->load('products:id,name,barcode,internal_code,selling_price,cost_price');

            return response()->json([
                'success' => true,
                'message' => 'Oferta creada y activada correctamente',
                'data' => $offer,
                'margin_warnings' => $this->evaluateMarginWarnings($offer),
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Error al crear la oferta: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Actualizar una oferta existente.
     */
    public function update(Request $request, Offer $offer): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'description' => 'nullable|string|max:255',
            'type' => 'required|in:percentage,fixed_price',
            'discount_percentage' => 'required_if:type,percentage|nullable|numeric|gt:0|max:100',
            'discount_amount' => 'nullable|numeric|gt:0',
            'period_type' => 'required|in:daily,weekly,monthly,custom',
            'days_of_week' => 'nullable|array',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'products' => 'required|array|min:1',
            'products.*.product_id' => 'required|exists:products,id,deleted_at,NULL',
            'products.*.special_price' => 'nullable|numeric|min:0',
        ]);

        $now = Carbon::now();
        $originalPeriodType = $offer->period_type;
        $startDate = ! empty($validated['start_date']) ? Carbon::parse($validated['start_date']) : null;
        $endDate = ! empty($validated['end_date']) ? Carbon::parse($validated['end_date']) : null;
        if ($endDate && $endDate->format('H:i:s') === '00:00:00') {
            $endDate = $endDate->copy()->endOfDay();
        }

        // Si no se proporcionaron fechas explícitas y el period_type no cambió, conservar las fechas originales
        if ($startDate === null && $endDate === null && $validated['period_type'] === $originalPeriodType) {
            $startDate = $offer->start_date;
            $endDate = $offer->end_date;
        } else {
            // Reiniciar fechas solo si se cambió period_type o se proporcionaron fechas explícitas
            if ($startDate === null) {
                $startDate = $offer->start_date ?? $now->copy();
            }
            if ($endDate === null) {
                switch ($validated['period_type']) {
                    case 'daily':
                        $startDate = $startDate->copy()->startOfDay();
                        $endDate = $startDate->copy()->endOfDay();
                        break;
                    case 'weekly':
                        $endDate = $startDate->copy()->addDays(7)->endOfDay();
                        break;
                    case 'monthly':
                        $endDate = $startDate->copy()->addDays(30)->endOfDay();
                        break;
                    default:
                        $endDate = $startDate->copy()->addDay()->endOfDay();
                        break;
                }
            }
        }

        if ($dateError = $this->validateOfferDates($startDate, $endDate, $now, false)) {
            return $dateError;
        }

        if (($validated['type'] ?? '') === 'fixed_price' && ! empty($validated['discount_amount'])) {
            $discAmt = (float) $validated['discount_amount'];
            $productIdsWithoutSpecial = collect($validated['products'])
                ->filter(fn ($p) => empty($p['special_price']))
                ->pluck('product_id')
                ->all();
            if (! empty($productIdsWithoutSpecial)) {
                $invalidProd = Product::whereIn('id', $productIdsWithoutSpecial)
                    ->where('selling_price', '<=', $discAmt)
                    ->first();
                if ($invalidProd) {
                    $msg = "El descuento fijo (\${$discAmt}) iguala o supera el precio de venta de '{$invalidProd->name}' (\${$invalidProd->selling_price}). Quitalo de la lista o reducí el monto.";

                    return response()->json([
                        'success' => false,
                        'message' => $msg,
                        'errors' => ['discount_amount' => [$msg]],
                    ], 422);
                }
            }
        }

        DB::beginTransaction();
        try {
            $isPercentage = $validated['type'] === 'percentage';
            $offer->update([
                'name' => $validated['name'],
                'description' => $validated['description'] ?? null,
                'type' => $validated['type'],
                'discount_percentage' => $isPercentage ? ($validated['discount_percentage'] ?? null) : null,
                'discount_amount' => ! $isPercentage ? ($validated['discount_amount'] ?? null) : null,
                'period_type' => $validated['period_type'],
                'days_of_week' => $validated['days_of_week'] ?? null,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'is_active' => true,
            ]);

            $syncData = [];
            foreach ($validated['products'] as $p) {
                $syncData[$p['product_id']] = [
                    'special_price' => $p['special_price'] ?? null,
                ];
            }
            $offer->products()->sync($syncData);

            DB::commit();

            $offer->load('products:id,name,barcode,internal_code,selling_price,cost_price');

            return response()->json([
                'success' => true,
                'message' => 'Oferta actualizada correctamente',
                'data' => $offer,
                'margin_warnings' => $this->evaluateMarginWarnings($offer),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Error al actualizar la oferta: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Relanzar una oferta (reactivar existente o duplicar como nueva).
     */
    public function relaunch(Request $request, Offer $offer): JsonResponse
    {
        $validated = $request->validate([
            'period_type' => 'required|in:daily,weekly,monthly,custom',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'duplicate' => 'nullable|boolean',
        ]);

        $duplicate = $request->boolean('duplicate', false);
        $now = Carbon::now();
        $startDate = ! empty($validated['start_date']) ? Carbon::parse($validated['start_date']) : $now->copy();
        $endDate = ! empty($validated['end_date']) ? Carbon::parse($validated['end_date']) : null;
        if ($endDate && $endDate->format('H:i:s') === '00:00:00') {
            $endDate = $endDate->copy()->endOfDay();
        }

        if (! $endDate) {
            switch ($validated['period_type']) {
                case 'daily':
                    $startDate = $startDate->copy()->startOfDay();
                    $endDate = $startDate->copy()->endOfDay();
                    break;
                case 'weekly':
                    $endDate = $startDate->copy()->addDays(7)->endOfDay();
                    break;
                case 'monthly':
                    $endDate = $startDate->copy()->addDays(30)->endOfDay();
                    break;
                default:
                    $endDate = $startDate->copy()->addDay()->endOfDay();
                    break;
            }
        }

        if ($dateError = $this->validateOfferDates($startDate, $endDate, $now, true)) {
            return $dateError;
        }

        // Candado Anti-$0 en Relanzar: verificar que ningún producto actual quede en <= $0 con el monto fijo
        $offer->loadMissing('products');
        if ($offer->type === 'fixed_price' && (float) $offer->discount_amount > 0) {
            $discAmt = (float) $offer->discount_amount;
            $invalidProd = $offer->products->first(function ($p) use ($discAmt) {
                $special = $p->pivot?->special_price;
                if ($special !== null && (float) $special > 0) {
                    return false;
                }

                return (float) $p->selling_price <= $discAmt;
            });

            if ($invalidProd) {
                $msg = "No se puede relanzar la oferta: el descuento fijo (\${$discAmt}) iguala o supera el precio de venta actual de '{$invalidProd->name}' (\${$invalidProd->selling_price}). Editá la oferta para ajustar el monto o quitar el producto.";

                return response()->json([
                    'success' => false,
                    'message' => $msg,
                    'errors' => ['discount_amount' => [$msg]],
                ], 422);
            }
        }

        DB::beginTransaction();
        try {
            if ($duplicate) {
                $targetOffer = Offer::create([
                    'name' => $offer->name,
                    'description' => $offer->description,
                    'type' => $offer->type,
                    'discount_percentage' => $offer->discount_percentage,
                    'discount_amount' => $offer->discount_amount,
                    'period_type' => $validated['period_type'],
                    'days_of_week' => $offer->days_of_week,
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'is_active' => true,
                ]);

                $syncData = [];
                foreach ($offer->products as $p) {
                    $syncData[$p->id] = [
                        'special_price' => $p->pivot->special_price ?? null,
                    ];
                }
                $targetOffer->products()->sync($syncData);
            } else {
                $offer->update([
                    'period_type' => $validated['period_type'],
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'is_active' => true,
                ]);
                $targetOffer = $offer;
            }

            DB::commit();

            $targetOffer->load('products:id,name,barcode,internal_code,selling_price,cost_price');
            $warnings = $this->evaluateMarginWarnings($targetOffer);

            return response()->json([
                'success' => true,
                'message' => $duplicate ? 'Oferta duplicada y relanzada correctamente' : 'Oferta relanzada correctamente',
                'data' => $targetOffer,
                'margin_warnings' => $warnings,
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Error al relanzar la oferta: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Alternar estado activo/pausado de una oferta.
     */
    public function toggleStatus(Offer $offer): JsonResponse
    {
        if ($offer->end_date && $offer->end_date->lt(Carbon::now())) {
            return response()->json([
                'success' => false,
                'message' => 'No se puede pausar o reanudar una oferta vencida. Utilizá la opción Relanzar para asignarle una nueva vigencia.',
            ], 422);
        }

        // Si se va a reanudar una oferta pausada de monto fijo, validar que ningún producto actual quede en <= $0
        if (! $offer->is_active && $offer->type === 'fixed_price' && (float) $offer->discount_amount > 0) {
            $offer->loadMissing('products');
            $discAmt = (float) $offer->discount_amount;
            $invalidProd = $offer->products->first(function ($p) use ($discAmt) {
                $special = $p->pivot?->special_price;
                if ($special !== null && (float) $special > 0) {
                    return false;
                }

                return (float) $p->selling_price <= $discAmt;
            });

            if ($invalidProd) {
                $msg = "No se puede reanudar la oferta: el descuento fijo (\${$discAmt}) iguala o supera el precio de venta actual de '{$invalidProd->name}' (\${$invalidProd->selling_price}). Editá la oferta para ajustar el monto o quitar el producto.";

                return response()->json([
                    'success' => false,
                    'message' => $msg,
                    'errors' => ['discount_amount' => [$msg]],
                ], 422);
            }
        }

        $offer->is_active = ! $offer->is_active;
        $offer->save();

        return response()->json([
            'success' => true,
            'message' => $offer->is_active ? 'Oferta reanudada y activada' : 'Oferta pausada correctamente',
            'data' => $offer->load('products:id,name,barcode,internal_code,selling_price,cost_price'),
        ]);
    }

    /**
     * Valida que el rango de vigencia sea consistente y que no nazca vencido al crear o relanzar.
     */
    private function validateOfferDates(
        ?Carbon $startDate,
        ?Carbon $endDate,
        Carbon $now,
        bool $rejectPastEndDate = false
    ): ?JsonResponse {
        if ($startDate && $endDate && $endDate->lt($startDate)) {
            $msg = 'La fecha de fin de vigencia no puede ser anterior a la fecha de inicio.';

            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['end_date' => [$msg]],
            ], 422);
        }

        if ($rejectPastEndDate && $endDate && $endDate->lt($now)) {
            $msg = 'La fecha de fin de la oferta ya pasó. Elegí hoy o una fecha futura para que impacte en caja.';

            return response()->json([
                'success' => false,
                'message' => $msg,
                'errors' => ['end_date' => [$msg]],
            ], 422);
        }

        return null;
    }

    /**
     * Evalúa si algún producto incluido en la oferta queda con precio promocional por debajo de su costo.
     */
    private function evaluateMarginWarnings(Offer $offer): array
    {
        $warnings = [];
        foreach ($offer->products as $product) {
            $selling = (float) $product->selling_price;
            $cost = (float) $product->cost_price;
            $discounted = $selling;

            if ($offer->type === 'percentage' && $offer->discount_percentage > 0) {
                $discounted = $selling * (1 - ($offer->discount_percentage / 100));
            } elseif ($offer->type === 'fixed_price') {
                if ($product->pivot->special_price !== null && (float) $product->pivot->special_price > 0) {
                    $discounted = (float) $product->pivot->special_price;
                } elseif ($offer->discount_amount > 0) {
                    $discounted = max(0, $selling - (float) $offer->discount_amount);
                }
            }

            if ($cost > 0 && $discounted < $cost) {
                $roundedDiscounted = round($discounted, 2);
                $warnings[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'cost_price' => $cost,
                    'discounted_price' => $roundedDiscounted,
                    'message' => "El precio de oferta (\${$roundedDiscounted}) es inferior al costo de reposición (\${$cost}).",
                ];
            }
        }

        return $warnings;
    }

    /**
     * Eliminar o desactivar una oferta.
     */
    public function destroy(Request $request, Offer $offer): JsonResponse
    {
        TrashService::stampDeletedBy($offer, $request);
        $offer->delete();

        return response()->json([
            'success' => true,
            'message' => 'Oferta enviada a la papelera correctamente',
        ]);
    }
}
