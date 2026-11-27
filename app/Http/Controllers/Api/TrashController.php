<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\TrashService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class TrashController extends Controller
{
    public function __construct(
        private readonly TrashService $trashService
    ) {}

    /**
     * GET /api/trash/summary — Contadores globales por categoría de papelera.
     */
    public function summary(): JsonResponse
    {
        return response()->json($this->trashService->getSummary());
    }

    /**
     * GET /api/trash/{model} — Listar elementos eliminados con paginación y estado de protección.
     */
    public function index(Request $request, string $model): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 50);
        $paginator = $this->trashService->listTrashed(
            modelType: $model,
            search: $request->query('search'),
            perPage: $perPage > 0 ? $perPage : 50,
            period: $request->query('period')
        );

        return response()->json($paginator);
    }

    /**
     * POST /api/trash/{model}/{id}/restore — Restaurar un elemento individual.
     */
    public function restore(Request $request, string $model, int $id): JsonResponse
    {
        try {
            $restored = $this->trashService->restoreSingle($request, $model, $id, true);

            $message = $model === 'supplier_invoices'
                ? 'Comprobante de proveedor restaurado exitosamente (stock y deuda reaplicados).'
                : 'Elemento restaurado exitosamente.';

            return response()->json([
                'message' => $message,
                'data' => $restored,
            ]);
        } catch (DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * DELETE /api/trash/{model}/{id}/force — Destruir permanentemente un elemento individual.
     */
    public function forceDelete(string $model, int $id): JsonResponse
    {
        try {
            $this->trashService->forceDeleteSingle($model, $id);

            return response()->json([
                'message' => 'Elemento destruido permanentemente.',
            ], 200);
        } catch (DomainException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (QueryException $e) {
            throw $e;
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Error al intentar destruir el elemento.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/trash/{model}/bulk-restore — Restaurar múltiples elementos seleccionados.
     */
    public function bulkRestore(Request $request, string $model): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:1000',
            'ids.*' => 'required|integer|min:1',
        ]);

        $result = $this->trashService->bulkRestore($request, $model, $validated['ids']);

        return response()->json($result, 200);
    }

    /**
     * POST /api/trash/restore-all — Restaurar todos los elementos de una pestaña o de toda la papelera.
     */
    public function restoreAll(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'model' => 'nullable|string|max:50',
            'search' => 'nullable|string|max:255',
            'period' => 'nullable|string|in:today,7d,30d_plus',
        ]);

        $targetModel = $validated['model'] ?? 'all';
        $result = $this->trashService->restoreAll(
            request: $request,
            targetModel: $targetModel,
            search: $validated['search'] ?? null,
            period: $validated['period'] ?? null
        );

        return response()->json($result, 200);
    }

    /**
     * POST /api/trash/{model}/bulk-force-delete — Destruir permanentemente seleccionados (requiere PIN Admin).
     */
    public function bulkForceDelete(Request $request, string $model): JsonResponse
    {
        if ($pinError = $this->verifyExplicitAdminPin($request)) {
            return $pinError;
        }

        $validated = $request->validate([
            'ids' => 'required|array|min:1|max:1000',
            'ids.*' => 'required|integer|min:1',
        ]);

        $result = $this->trashService->bulkForceDelete($model, $validated['ids']);

        return response()->json($result, 200);
    }

    /**
     * POST /api/trash/empty — Vaciar pestaña o toda la papelera (requiere PIN Admin).
     */
    public function empty(Request $request): JsonResponse
    {
        if ($pinError = $this->verifyExplicitAdminPin($request)) {
            return $pinError;
        }

        $validated = $request->validate([
            'model' => 'nullable|string|max:50',
            'search' => 'nullable|string|max:255',
            'period' => 'nullable|string|in:today,7d,30d_plus',
        ]);

        $targetModel = $validated['model'] ?? 'all';
        $result = $this->trashService->emptyTrash(
            targetModel: $targetModel,
            search: $validated['search'] ?? null,
            period: $validated['period'] ?? null
        );

        return response()->json($result, 200);
    }

    /**
     * Exige confirmación con PIN de Administrador en operaciones destructivas masivas,
     * reutilizando la verificación de `EnsurePermissionOrPin` si ya se ejecutó en el request
     * para no duplicar intentos ni penalizaciones en el `RateLimiter`.
     */
    private function verifyExplicitAdminPin(Request $request): ?JsonResponse
    {
        if ($request->attributes->get('authorized_by_admin') instanceof User) {
            return null;
        }

        $rawHeaderPin = $request->header('X-Admin-Pin');
        $rawBodyPin = $request->input('admin_pin');
        $adminPin = (is_string($rawHeaderPin) && trim($rawHeaderPin) !== '')
            ? trim($rawHeaderPin)
            : ((is_string($rawBodyPin) && trim($rawBodyPin) !== '') ? trim($rawBodyPin) : null);

        if ($adminPin === null) {
            return response()->json([
                'message' => 'Se requiere confirmación con PIN de Administrador para eliminar elementos de forma permanente.',
                'error_code' => 'PIN_REQUIRED',
            ], 403);
        }

        $user = $request->user() ?? $request->attributes->get('authenticated_user');
        $throttleKey = 'pin_attempts:'.($user ? $user->id : 'guest').':'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return response()->json([
                'message' => "Demasiados intentos erróneos de PIN. Operación bloqueada temporalmente por {$seconds} segundos.",
                'error_code' => 'PIN_LOCKED_TEMPORARILY',
                'retry_after' => $seconds,
            ], 429);
        }

        $admins = User::withoutGlobalScope('visible')
            ->where('role', 'admin')
            ->whereNotNull('pin')
            ->get();

        foreach ($admins as $admin) {
            if (Hash::check($adminPin, (string) $admin->pin)) {
                RateLimiter::clear($throttleKey);
                $request->attributes->set('authorized_by_admin_id', $admin->id);
                $request->attributes->set('authorized_by_admin', $admin);

                return null;
            }
        }

        RateLimiter::hit($throttleKey, 300);

        return response()->json([
            'message' => 'El PIN de administrador ingresado es incorrecto.',
            'error_code' => 'INVALID_ADMIN_PIN',
        ], 403);
    }
}
