<?php

namespace App\Console\Commands;

use App\Support\RestoreIncidentLogo as LogoRestoration;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class RestoreIncidentLogo extends Command
{
    protected $signature = 'seguridad:restaurar-logo {--apply : Restaurar el logo y conservar evidencia privada} {--yes : Confirmación explícita sin pregunta interactiva} {--original= : Ruta al PNG legítimo de hash verificado}';

    protected $description = 'Diagnostica o restaura exclusivamente el logo principal identificado en el incidente del 02/12/2026.';

    public function handle(): int
    {
        if (config('filesystems.disks.public.driver') !== 'local') {
            $this->error('Este comando requiere el disco público local. No se modificó nada.');

            return self::FAILURE;
        }
        $service = new LogoRestoration(
            config('filesystems.disks.public.root'), dirname(base_path()).'/incidentes-sanjusto',
            $this->option('original') ?: resource_path('images/logos/logo principal.png'),
        );
        try {
            $plan = $service->plan();
            $display = $plan;
            unset($display['row']);
            $this->line(json_encode($display, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            if (! $this->option('apply') || $plan['state'] === 'already_restored') {
                $this->info('Diagnóstico terminado. Para aplicar la restauración verificada: --apply --yes');

                return self::SUCCESS;
            }
            if (! $this->option('yes') && ! $this->confirm('¿Restaurar SOLO el logo principal identificado y poner el PNG retirado en cuarentena privada?', false)) {
                $this->info('Cancelado. No se modificó nada.');

                return self::SUCCESS;
            }
            $this->line(json_encode($service->apply(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error(get_class($error) === RuntimeException::class ? $error->getMessage() : 'No se pudo completar: '.get_class($error).'. Revisar el estado y la evidencia privada antes de reintentar.');

            return self::FAILURE;
        }
    }
}
