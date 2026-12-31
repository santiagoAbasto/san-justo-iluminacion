<?php

namespace App\Http\Controllers;

use App\Console\Commands\ImportarExcelProductos;
use App\Jobs\ActualizarPreciosJob;
use App\Jobs\ImportarClientesJob;
use App\Jobs\ImportarOfertasJob;
use App\Jobs\ImportarProductosDesdeExcelJob;
use App\Jobs\ImportarPuntosJob;
use App\Jobs\ImportarVendedoresJob;
use App\Support\PuntoVentaImporter;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Models\Producto;

class ImportController extends Controller
{
    public function importar(Request $request)
    {

        // Guardar archivo en almacenamiento temporal
        $archivoPath = str_replace('/storage/', '', parse_url($request->path, PHP_URL_PATH));

        $lista_id = $request->lista_id;


        // Encolar el Job
        ActualizarPreciosJob::dispatch($archivoPath, $lista_id);
    }

    public function importarProductos(Request $request)
    {
        $request->validate([
            'archivo' => 'required|mimes:xlsx,xls'
        ]);
        // Guardar archivo en almacenamiento temporal
        $archivoPath = $request->file('archivo')->store('importaciones');

        // Encolar el Job
        ImportarProductosDesdeExcelJob::dispatch($archivoPath);
    }
    
    public function sincronizarprodu()
{
    $folder = 'certificados'; // Carpeta donde subiste los PDFs dentro de storage/app/public
    $productos = Producto::all();
    $asignados = 0;

    foreach ($productos as $producto) {
        $file = $folder . '/' . $producto->code . '.pdf';

        // Solo toca si existe un archivo con el mismo c贸digo
        if (Storage::disk('public')->exists($file)) {
            // Si ya tiene ese certificado no hace nada
            if ($producto->certificado !== $file) {
                $producto->certificado = $file;
                $producto->save();
                $asignados++;
            }
        }
    }

    return "Sincronizaci贸n finalizada. Se asignaron/actualizaron {$asignados} certificados.";
}

private function normalizarCoordenada($valor)
{
    if (!$valor) return null;

    // Quitar espacios
    $valor = trim($valor);

    // Reemplazar comas por puntos
    $valor = str_replace(',', '.', $valor);

    // Si hay más de un punto decimal, dejamos el primero como separador y juntamos el resto
    if (substr_count($valor, '.') > 1) {
        $partes = explode('.', $valor);
        $valor = $partes[0] . '.' . implode('', array_slice($partes, 1));
    }

    return $valor;
}




public function importarClientes(Request $request)
{
    $request->validate([
        'archivo' => 'required|file|mimes:xlsx,xls|extensions:xlsx,xls|max:10240',
    ]);

    $archivoPath = $request->file('archivo')->store('importaciones');
    try {
        $summary = app(PuntoVentaImporter::class)->run(Storage::path($archivoPath), true);
    } catch (ValidationException $error) {
        throw $error;
    } catch (Throwable $error) {
        Log::error('puntos_venta.import_failed', ['exception_class' => get_class($error)]);
        throw ValidationException::withMessages([
            'archivo' => 'No se pudo completar la importaci贸n. No se guardaron cambios; revis谩 el registro del servidor antes de reintentar.',
        ]);
    } finally {
        try {
            Storage::delete($archivoPath);
        } catch (Throwable) {
            error_log('PUNTOS_IMPORT_TEMP_CLEANUP_FAILED');
        }
    }

    return back()->with('success', sprintf(
        'Importaci贸n terminada: %d puntos creados, %d actualizados y %d sin cambios. Se omitieron %d filas vac铆as.',
        $summary['created'], $summary['updated'], $summary['unchanged'], $summary['blank_rows'],
    ));
}


    public function importarVendedores(Request $request)
    {
        $request->validate([
            'archivo' => 'required|mimes:xlsx,xls'
        ]);
        // Guardar archivo en almacenamiento temporal
        $archivoPath = $request->file('archivo')->store('importaciones');

        // Encolar el Job
        ImportarVendedoresJob::dispatch($archivoPath);
    }

    public function importarOfertas(Request $request)
    {
        $request->validate([
            'archivo' => 'required|mimes:xlsx,xls'
        ]);
        // Guardar archivo en almacenamiento temporal
        $archivoPath = $request->file('archivo')->store('importaciones');

        // Encolar el Job
        ImportarOfertasJob::dispatch($archivoPath);
    }
}
