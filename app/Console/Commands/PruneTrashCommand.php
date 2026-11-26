<?php

namespace App\Console\Commands;

use App\Models\BusinessSetting;
use App\Services\TrashService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class PruneTrashCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'trash:prune {--days= : Cantidad de días de retención en papelera (si se omite usa configuración del sistema; por defecto desactivado)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Purga de forma segura elementos antiguos de la papelera respetando estrictamente el Guardia Contable (canForceDelete).';

    /**
     * Execute the console command.
     */
    public function handle(TrashService $trashService): int
    {
        $rawOption = $this->option('days');

        if ($rawOption === null || trim((string) $rawOption) === '') {
            $configuredDays = 0;
            if (Schema::hasTable('business_settings')) {
                $configuredDays = (int) (BusinessSetting::where('key', 'trash_auto_prune_days')->value('value') ?? 0);
            }

            if ($configuredDays <= 0) {
                $this->info('Purga automática de papelera desactivada (Nunca purgar automáticamente).');

                return self::SUCCESS;
            }

            $days = $configuredDays;
        } else {
            $days = (int) $rawOption;
            if ($days <= 0) {
                $this->info('Purga omitida: los días de retención deben ser mayores a 0.');

                return self::SUCCESS;
            }
        }

        $cutoff = Carbon::now()->subDays($days);
        $this->info("Purgando registros sin historial contable anteriores a {$days} días ({$cutoff->toDateTimeString()})...");

        $result = $trashService->emptyTrash(
            targetModel: 'all',
            olderThan: $cutoff
        );

        foreach (($result['by_model'] ?? []) as $model => $deletedCount) {
            if ($deletedCount > 0) {
                $this->info(" - {$model}: {$deletedCount} eliminado(s) permanentemente.");
            }
        }

        $this->info(
            "Purga completada: {$result['processed_count']} eliminado(s), {$result['skipped_count']} protegido(s) por historial contable."
        );

        return self::SUCCESS;
    }
}
