<?php

namespace App\Models\Scopes;

use App\Models\Concerns\SchemaSafeSoftDeletes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;

/**
 * Scope de borrado lógico resiliente ante esquemas pre-migración (ej. ventana Fase 2 OTA
 * desde v1.4.4 / v1.8.5 o restauración en caliente de un backup legado).
 *
 * Solo inyecta `WHERE table.deleted_at IS NULL` si la columna realmente existe en la tabla.
 */
class SchemaSafeSoftDeletingScope extends SoftDeletingScope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! SchemaSafeSoftDeletes::tableHasDeletedAt($model->getTable(), $model->getConnectionName())) {
            return;
        }

        $builder->whereNull($model->getQualifiedDeletedAtColumn());
    }

    protected function addRestore(Builder $builder): void
    {
        $builder->macro('restore', function (Builder $builder) {
            $builder->withTrashed();
            $model = $builder->getModel();

            if (! SchemaSafeSoftDeletes::tableHasDeletedAt($model->getTable(), $model->getConnectionName())) {
                return 0;
            }

            return $builder->update([$model->getDeletedAtColumn() => null]);
        });
    }

    protected function addWithoutTrashed(Builder $builder): void
    {
        $builder->macro('withoutTrashed', function (Builder $builder) {
            $model = $builder->getModel();
            $builder->withoutGlobalScope($this);

            if (SchemaSafeSoftDeletes::tableHasDeletedAt($model->getTable(), $model->getConnectionName())) {
                $builder->whereNull($model->getQualifiedDeletedAtColumn());
            }

            return $builder;
        });
    }

    protected function addOnlyTrashed(Builder $builder): void
    {
        $builder->macro('onlyTrashed', function (Builder $builder) {
            $model = $builder->getModel();
            $builder->withoutGlobalScope($this);

            if (! SchemaSafeSoftDeletes::tableHasDeletedAt($model->getTable(), $model->getConnectionName())) {
                $builder->whereRaw('1 = 0');

                return $builder;
            }

            $builder->whereNotNull($model->getQualifiedDeletedAtColumn());

            return $builder;
        });
    }
}
