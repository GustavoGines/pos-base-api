<?php

namespace App\Models\Concerns;

use App\Models\Scopes\SchemaSafeSoftDeletingScope;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * Envuelve `SoftDeletes` de Laravel con detección segura de columnas en tiempo real:
 *  - Cachea resultados positivos (`true`) en memoria del proceso PHP.
 *  - Nunca persiste resultados negativos (`false`) entre procesos ni entre requests HTTP:
 *    si una tabla aún no posee `deleted_at`, `deleted_by_id` o `pin_lookup` durante la ventana
 *    OTA pre-migración, solo recuerda `false` dentro del objeto `Request` actual. Apenas
 *    `php artisan migrate --force` concluye por CLI, el siguiente request HTTP detecta `true` al instante.
 */
trait SchemaSafeSoftDeletes
{
    use SoftDeletes {
        bootSoftDeletes as parentBootSoftDeletes;
        runSoftDelete as parentRunSoftDelete;
        trashed as parentTrashed;
    }

    /**
     * Caché positivo en memoria del proceso (`conn:table.column` => true).
     *
     * @var array<string, bool>
     */
    private static array $positiveColumnCache = [];

    /**
     * Identificador del `Request` HTTP actual al que pertenece `$requestNegativeColumnCache`.
     */
    private static ?int $negativeCacheRequestId = null;

    /**
     * Caché negativo efímero acotado estrictamente al `Request` HTTP en curso.
     * En CLI nunca se retiene `false` para que migraciones en caliente surtan efecto inmediato.
     *
     * @var array<string, bool>
     */
    private static array $requestNegativeColumnCache = [];

    public static function bootSoftDeletes(): void
    {
        static::addGlobalScope(new SchemaSafeSoftDeletingScope);
    }

    public static function bootSchemaSafeSoftDeletes(): void
    {
        static::saving(function (Model $model): void {
            $table = $model->getTable();
            $conn = $model->getConnectionName();
            $attrs = $model->getAttributes();

            if (array_key_exists('deleted_by_id', $attrs) && ! self::hasColumn($table, 'deleted_by_id', $conn)) {
                unset($model->attributes['deleted_by_id']);
            }

            if ($table === 'users' && array_key_exists('pin_lookup', $attrs) && ! self::hasColumn('users', 'pin_lookup', $conn)) {
                unset($model->attributes['pin_lookup']);
            }

            if (array_key_exists('deleted_at', $attrs) && ! self::hasColumn($table, 'deleted_at', $conn)) {
                unset($model->attributes['deleted_at']);
            }
        });
    }

    protected function runSoftDelete(): void
    {
        if (! self::tableHasDeletedAt($this->getTable(), $this->getConnectionName())) {
            throw new DomainException(
                'La base de datos tiene actualizaciones pendientes de aplicar. Complete la actualización del servidor antes de eliminar registros.'
            );
        }

        $this->parentRunSoftDelete();
    }

    public function trashed(): bool
    {
        if (! self::tableHasDeletedAt($this->getTable(), $this->getConnectionName())) {
            return false;
        }

        return $this->parentTrashed();
    }

    /**
     * Verifica la existencia real de una columna sin guardar jamás negativos persistentes.
     */
    public static function hasColumn(string $table, string $column, ?string $connection = null): bool
    {
        $resolvedConn = $connection ?: (string) DB::getDefaultConnection();
        $cacheKey = "{$resolvedConn}:{$table}.{$column}";

        if (isset(self::$positiveColumnCache[$cacheKey])) {
            return true;
        }

        $currentReqId = self::resolveCurrentHttpRequestId();
        if ($currentReqId !== null) {
            if (self::$negativeCacheRequestId !== $currentReqId) {
                self::$negativeCacheRequestId = $currentReqId;
                self::$requestNegativeColumnCache = [];
            } elseif (array_key_exists($cacheKey, self::$requestNegativeColumnCache)) {
                return false;
            }
        }

        try {
            $schema = $connection ? Schema::connection($connection) : Schema::getFacadeRoot();
            $exists = $schema->hasTable($table) && $schema->hasColumn($table, $column);
        } catch (\Throwable) {
            $exists = false;
        }

        if ($exists) {
            self::$positiveColumnCache[$cacheKey] = true;
            unset(self::$requestNegativeColumnCache[$cacheKey]);

            return true;
        }

        if ($currentReqId !== null) {
            self::$requestNegativeColumnCache[$cacheKey] = false;
        }

        return false;
    }

    public static function tableHasDeletedAt(string $table, ?string $connection = null): bool
    {
        return self::hasColumn($table, 'deleted_at', $connection);
    }

    public static function tableHasDeletedById(string $table, ?string $connection = null): bool
    {
        return self::hasColumn($table, 'deleted_by_id', $connection);
    }

    public static function usersHasPinLookup(?string $connection = null): bool
    {
        return self::hasColumn('users', 'pin_lookup', $connection);
    }

    /**
     * Aplica `->whereNull($qualifiedColumn)` únicamente si la tabla ya posee `deleted_at`.
     *
     * @template TBuilder of \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function applyWhereNotDeleted($query, string $table, string $qualifiedColumn = 'deleted_at', ?string $connection = null)
    {
        if (self::tableHasDeletedAt($table, $connection)) {
            $query->whereNull($qualifiedColumn);
        }

        return $query;
    }

    public static function uniqueNotDeleted(string $table, string $column = 'NULL'): Unique
    {
        $rule = Rule::unique($table, $column);

        return self::tableHasDeletedAt($table) ? $rule->whereNull('deleted_at') : $rule;
    }

    public static function existsNotDeleted(string $table, string $column = 'id'): Exists
    {
        $rule = Rule::exists($table, $column);

        return self::tableHasDeletedAt($table) ? $rule->whereNull('deleted_at') : $rule;
    }

    public static function flushSchemaCache(): void
    {
        self::$positiveColumnCache = [];
        self::$negativeCacheRequestId = null;
        self::$requestNegativeColumnCache = [];
    }

    private static function resolveCurrentHttpRequestId(): ?int
    {
        try {
            if (! function_exists('app') || ! app()->bound('request') || app()->runningInConsole()) {
                return null;
            }
            $req = app('request');

            return is_object($req) ? spl_object_id($req) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
