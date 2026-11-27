<?php

namespace App\Http\Controllers\Api;

use App\Constants\Permissions;
use App\Http\Controllers\Controller;
use App\Models\Concerns\SchemaSafeSoftDeletes;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class UserController extends Controller
{
    /**
     * GET /api/users — Lista todos los usuarios activos (sin PIN ni password)
     */
    public function index()
    {
        $users = User::select('id', 'name', 'email', 'role', 'permissions')
            ->orderBy('role')
            ->orderBy('name')
            ->get();

        return response()->json($users);
    }

    /**
     * POST /api/users — Crear nuevo empleado
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'role' => 'required|in:admin,cashier',
            'pin' => 'required|string|size:4|regex:/^[0-9]{4}$/',
            'permissions' => 'nullable|array',
            'permissions.*' => 'string|in:'.implode(',', Permissions::all()),
        ]);

        // Generar email único interno basado en el nombre (incluyendo papelera para no chocar al restaurar)
        $baseEmail = strtolower(str_replace(' ', '.', $validated['name'])).'@pos.internal';
        $email = $baseEmail;
        $i = 1;
        while (User::withoutGlobalScope('visible')->withTrashed()->where('email', $email)->exists()) {
            $email = $baseEmail.'.'.$i++;
        }

        // Verificar que el PIN no exista en ningún otro usuario ACTIVO
        $pinExists = User::withoutGlobalScope('visible')
            ->whereNotNull('pin')
            ->get()
            ->first(function ($u) use ($validated) {
                return Hash::check($validated['pin'], $u->pin);
            });

        if ($pinExists) {
            return response()->json([
                'message' => 'El PIN ya está en uso por otro empleado. Por favor elegí uno diferente.',
                'errors' => ['pin' => ['El PIN ya está en uso.']],
            ], 422);
        }

        $payload = [
            'name' => $validated['name'],
            'email' => $email,
            'password' => Hash::make('pos_internal_'.$validated['pin']),
            'role' => $validated['role'],
            'pin' => Hash::make($validated['pin']),
            'permissions' => $validated['permissions'] ?? [],
        ];

        if (SchemaSafeSoftDeletes::usersHasPinLookup()) {
            $payload['pin_lookup'] = User::syncPinLookupForMatchingUsers($validated['pin']);
        }

        $user = User::create($payload);

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'permissions' => $user->permissions ?? [],
        ], 201);
    }

    /**
     * PUT /api/users/{id} — Actualizar empleado
     */
    public function update(Request $request, User $user)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'role' => 'required|in:admin,cashier',
            'pin' => 'nullable|string|size:4|regex:/^[0-9]{4}$/',
            'permissions' => 'nullable|array',
            'permissions.*' => 'string|in:'.implode(',', Permissions::all()),
        ]);

        if ($user->role === 'admin' && $validated['role'] !== 'admin') {
            $otherActiveAdmins = User::where('role', 'admin')
                ->where('id', '!=', $user->id)
                ->count();
            if ($otherActiveAdmins === 0) {
                return response()->json([
                    'message' => 'No se puede quitar el rol de administrador al único administrador activo del sistema.',
                ], 422);
            }
        }

        $data = [
            'name' => $validated['name'],
            'role' => $validated['role'],
            'permissions' => $validated['permissions'] ?? [],
        ];

        // Si viene nuevo PIN, verificar que no lo use ya otro usuario activo distinto
        if (! empty($validated['pin'])) {
            $pinExists = User::withoutGlobalScope('visible')
                ->where('id', '!=', $user->id)
                ->whereNotNull('pin')
                ->get()
                ->first(function ($u) use ($validated) {
                    return Hash::check($validated['pin'], $u->pin);
                });

            if ($pinExists) {
                return response()->json([
                    'message' => 'El PIN ya está en uso por otro empleado. Por favor elegí uno diferente.',
                    'errors' => ['pin' => ['El PIN ya está en uso.']],
                ], 422);
            }

            $data['pin'] = Hash::make($validated['pin']);
            if (SchemaSafeSoftDeletes::usersHasPinLookup()) {
                $data['pin_lookup'] = User::syncPinLookupForMatchingUsers($validated['pin']);
            }
        }

        $user->update($data);

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
            'permissions' => $user->permissions ?? [],
        ]);
    }

    /**
     * DELETE /api/users/{id} — Enviar empleado a la Papelera de Reciclaje
     */
    public function destroy(Request $request, User $user)
    {
        $actingUser = $request->user()
            ?? $request->attributes->get('authenticated_user')
            ?? User::withoutGlobalScope('visible')
                ->where('session_token', $request->header('X-Session-Token'))
                ->first();

        if ($actingUser && (int) $actingUser->id === (int) $user->id) {
            return response()->json(['message' => 'No puedes eliminar tu propio perfil.'], 422);
        }

        if ((bool) ($user->is_system ?? false)) {
            return response()->json(['message' => 'El perfil técnico del sistema no puede eliminarse.'], 422);
        }

        if ($user->role === 'admin') {
            $otherActiveAdmins = User::where('role', 'admin')
                ->where('id', '!=', $user->id)
                ->count();

            if ($otherActiveAdmins === 0) {
                return response()->json([
                    'message' => 'No se puede eliminar al único administrador activo del sistema.',
                ], 422);
            }
        }

        DB::transaction(function () use ($user, $actingUser) {
            if (Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)
                    ->where('tokenable_id', $user->id)
                    ->delete();
            }

            if (method_exists($user, 'tokens')) {
                $user->tokens()->delete();
            }

            $updates = ['session_token' => null];
            if (SchemaSafeSoftDeletes::tableHasDeletedById('users')) {
                $updates['deleted_by_id'] = $actingUser?->id;
            }

            $user->forceFill($updates)->saveQuietly();
            $user->delete();
        });

        return response()->json(['message' => 'Empleado enviado a la papelera correctamente.']);
    }
}
