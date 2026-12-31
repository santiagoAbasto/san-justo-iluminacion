<?php

namespace App\Console\Commands;

use App\Support\IncidentContainment;
use Illuminate\Console\Command;
use Throwable;

class ContainSecurityIncident extends Command
{
    protected $signature = 'seguridad:contener-incidente {--apply : Aplicar retirada y cuarentena} {--yes : Confirmación explícita sin pregunta interactiva}';

    protected $description = 'Revisa o retira exclusivamente el PNG identificado en el incidente del 02/12/2026, con respaldo privado y verificación de hash.';

    public function handle(): int
    {
        if (config('filesystems.disks.public.driver') !== 'local') {
            $this->error('Este comando requiere el disco público local. No se modificó nada.');

            return self::FAILURE;
        }
        $service = new IncidentContainment(config('filesystems.disks.public.root'), dirname(base_path()).'/incidentes-sanjusto');
        try {
            $plan = $service->plan();
            $display = $plan;
            unset($display['row']);
            $this->line(json_encode($display, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            if (! $this->option('apply') || $plan['state'] === 'already_absent') {
                $this->info('Diagnóstico solamente. Para retirar y conservar en cuarentena: --apply --yes');

                return self::SUCCESS;
            }
            if (! $this->option('yes') && ! $this->confirm('¿Retirar el banner identificado y mover SOLO ese PNG fuera de la web, conservando evidencia privada?', false)) {
                $this->info('Cancelado. No se modificó nada.');

                return self::SUCCESS;
            }
            $result = $service->apply();
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error(get_class($error) === \RuntimeException::class ? $error->getMessage() : 'No se pudo completar: '.get_class($error).'. Revisar respaldo y logs antes de reintentar.');

            return self::FAILURE;
        }
    }
}
