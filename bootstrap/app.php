<?php

use App\Http\Middleware\CheckAddonPermission;
use App\Http\Middleware\CheckFeatureAccess;
use App\Http\Middleware\EnsureLicenseIsActive;
use App\Http\Middleware\EnsurePermissionOrPin;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\ValidateSessionToken;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'addon' => CheckAddonPermission::class,
            'feature' => CheckFeatureAccess::class,   // [feature-flags] Seguridad modular
            'license.active' => EnsureLicenseIsActive::class, // [L-02] Control de licencia activa en backend
            'session.validate' => ValidateSessionToken::class, // [single-session] Sesión única por usuario
            'role.admin' => EnsureUserIsAdmin::class,
            'permission.or.pin' => EnsurePermissionOrPin::class,
            'role.or.pin' => EnsurePermissionOrPin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(function (Request $request, Throwable $e) {
            if ($request->is('api/*')) {
                return true;
            }

            return $request->expectsJson();
        });

        $exceptions->render(function (QueryException $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode() ?? '');
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            $isSchemaMismatch = in_array($sqlState, ['42S02', '42S22'], true)
                || in_array($driverCode, [1054, 1146], true)
                || str_contains($e->getMessage(), 'no such column')
                || str_contains($e->getMessage(), 'no such table');

            if ($isSchemaMismatch) {
                return response()->json([
                    'message' => 'La base de datos del servidor tiene actualizaciones de estructura pendientes. Complete la actualización del Servidor Principal e intente nuevamente.',
                    'error_code' => 'DATABASE_MIGRATION_PENDING',
                ], 500);
            }

            return response()->json([
                'message' => 'Error interno de base de datos al procesar la solicitud.',
                'error_code' => 'DATABASE_QUERY_ERROR',
            ], 500);
        });
    })->create();
