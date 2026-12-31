<?php

namespace App\Console\Commands;

use App\Support\PuntoVentaImporter;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;
use Throwable;

class ImportPuntosVenta extends Command
{
    protected $signature = 'puntos:importar {archivo : Ruta al Excel de puntos de venta} {--aplicar : Guardar los cambios después de validar todo el archivo} {--yes : Confirmar la aplicación sin pregunta interactiva} {--solo-actualizar : Rechazar todo el archivo si alguna fila requiere crear una sucursal} {--confirmar-provincias= : IDs separados por coma para corregir provincias de fichas con la misma identidad y coordenadas}';

    protected $description = 'Valida un Excel y distingue sucursales por ubicación. Sin --aplicar no modifica datos.';

    public function handle(PuntoVentaImporter $importer): int
    {
        $confirmation = $this->option('confirmar-provincias');
        $confirmedProvinceIds = [];
        if ($confirmation !== null) {
            if (! is_string($confirmation) || ! preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D', $confirmation)) {
                $this->error('IDs inválidos. Usá --confirmar-provincias=537,545 sin espacios ni valores vacíos.');

                return self::FAILURE;
            }
            foreach (explode(',', $confirmation) as $id) {
                $parsed = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($parsed === false || in_array($parsed, $confirmedProvinceIds, true)) {
                    $this->error('Los IDs deben ser enteros positivos, sin repeticiones.');

                    return self::FAILURE;
                }
                $confirmedProvinceIds[] = $parsed;
            }
        }
        $path = realpath($this->argument('archivo'));
        if ($path === false || ! is_file($path) || ! is_readable($path)) {
            $this->error('No se encontró un Excel legible en la ruta indicada.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('aplicar');
        if ($apply && ! $this->option('yes') && ! $this->confirm('¿Validar todo el Excel, respaldar los puntos actuales e importar únicamente sucursales identificadas sin ambigüedad?', false)) {
            $this->info('Cancelado. No se modificaron datos.');

            return self::SUCCESS;
        }
        try {
            $summary = $importer->run($path, $apply, (bool) $this->option('solo-actualizar'), $confirmedProvinceIds);
            $this->line(json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $this->info($apply ? 'IMPORTACION_COMPLETA: se guardaron todos los cambios validados.' : 'VALIDACION_OK: no se modificaron datos. Para importar, repetir con --aplicar --yes.');

            return self::SUCCESS;
        } catch (ValidationException $error) {
            $this->error('VALIDACION_RECHAZADA: no se guardaron cambios.');
            foreach ($error->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->line($message);
                }
            }

            return self::FAILURE;
        } catch (Throwable $error) {
            $this->error('IMPORTACION_RECHAZADA: '.get_class($error).'. Revisar el registro del servidor; no se guardaron cambios.');

            return self::FAILURE;
        }
    }
}
