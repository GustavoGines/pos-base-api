<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CashRegister;
use App\Models\Concerns\SchemaSafeSoftDeletes;
use App\Services\CashShiftService;
use App\Services\TrashService;
use Illuminate\Http\Request;

class CashRegisterController extends Controller
{
    protected CashShiftService $cashShiftService;

    public function __construct(CashShiftService $cashShiftService)
    {
        $this->cashShiftService = $cashShiftService;
    }

    public function index(Request $request)
    {
        $isPro = $this->cashShiftService->hasMultiCajaPermission();

        if (! $isPro) {
            // Seguridad: Leakage Prevention. Plan Básico siempre retorna Caja 1 ignorando BD.
            $primaryRegister = CashRegister::firstOrCreate(
                ['id' => 1],
                ['name' => 'Caja Principal', 'is_active' => true]
            );

            // Retorna un Array con 1 solo objeto simulando respuesta múltiple limpia
            return response()->json([$primaryRegister]);
        }

        // Plan Pro o Multi Caja: Retorno transparente de la BD real
        $registers = CashRegister::where('is_active', true)->get();

        return response()->json($registers);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', SchemaSafeSoftDeletes::uniqueNotDeleted('cash_registers', 'name')],
        ]);

        $register = CashRegister::create([
            'name' => $validated['name'],
            'is_active' => true,
        ]);

        return response()->json($register, 201);
    }

    public function update(Request $request, $id)
    {
        $register = CashRegister::findOrFail($id);

        if ($register->id === 1) {
            return response()->json(['message' => 'La Caja Principal no puede ser modificada ni desactivada.'], 403);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255', SchemaSafeSoftDeletes::uniqueNotDeleted('cash_registers', 'name')->ignore($id)],
            'is_active' => 'sometimes|boolean',
        ]);

        $register->update($validated);

        return response()->json($register);
    }

    public function destroy(Request $request, $id)
    {
        $register = CashRegister::findOrFail($id);

        if ($register->id === 1) {
            return response()->json(['message' => 'La Caja Principal es obligatoria y no puede eliminarse.'], 403);
        }

        if ($register->shifts()->where('status', 'open')->exists()) {
            return response()->json([
                'message' => 'No se puede eliminar ni desactivar una caja con un turno abierto. Cierre el turno primero.',
            ], 422);
        }

        $register->update(['is_active' => false]);
        TrashService::stampDeletedBy($register, $request);
        $register->delete();

        return response()->json(['message' => 'Caja enviada a la papelera correctamente.']);
    }
}
