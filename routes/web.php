<?php

use App\Http\Controllers\ContactoController;
use App\Http\Controllers\DescargarArchivo;
use App\Http\Controllers\HomePages;
use App\Http\Controllers\NovedadesController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\PuntoVentaController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\TrabajaConNosotrosController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// El área de clientes se gestiona en el portal comercial externo.
Route::permanentRedirect('/pedidos/login.php', 'https://proyecto4.ddns.net/proyecto4/login');

// Redirecciones permanentes del sitio anterior.
Route::permanentRedirect('/lineas-de-productos', '/productos');
Route::permanentRedirect('/productos-colgantes', '/productos');
Route::permanentRedirect('/productos-apliques', '/productos');
Route::permanentRedirect('/luminarias-para-living', '/productos');
Route::permanentRedirect('/luminarias-para-oficina', '/productos');
Route::permanentRedirect('/productos-faroles-y-farolas', '/productos');
Route::permanentRedirect('/productos-linea-bidireccionales', '/productos');
Route::permanentRedirect('/catalogo-general-2023', '/calidad');

Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])->name('seo.sitemap');

Route::middleware(['LocaleMiddleware'])->group(function () {
    Route::get('/', [HomePages::class, 'home'])->name('home');

    Route::get('/nosotros', [HomePages::class, 'nosotros'])
        ->name('nosotros');

    Route::get('/trabaja-con-nosotros', [HomePages::class, 'trabajaConNosotros'])
        ->name('trabaja.con.nosotros');

    Route::get('/comercio-exterior', [HomePages::class, 'comercioExterior'])
        ->name('comercio.exterior');

    Route::get('/recursos', [HomePages::class, 'recursos'])
        ->name('recursos');

    Route::get('/calidad', [HomePages::class, 'calidad'])
        ->name('calidad');

    Route::get('/contacto', [HomePages::class, 'contacto'])
        ->name('contacto');

    /*
    |--------------------------------------------------------------------------
    | Novedades
    |--------------------------------------------------------------------------
    */

    Route::get('/novedades', [HomePages::class, 'novedades'])
        ->name('novedades');

    Route::get('/novedades/{id}', [NovedadesController::class, 'novedadesShow'])
        ->name('novedades.show');

    /*
    |--------------------------------------------------------------------------
    | Dónde comprar
    |--------------------------------------------------------------------------
    */

    Route::get('/donde-comprar', [PuntoVentaController::class, 'index'])
        ->name('donde-comprar.index');

    Route::get('/donde-comprar/api', [PuntoVentaController::class, 'api'])
        ->name('donde-comprar.api');

    Route::get('/donde-comprar/localidades', [PuntoVentaController::class, 'getLocalidades'])
        ->name('donde-comprar.localidades');

    /*
    |--------------------------------------------------------------------------
    | Productos
    |--------------------------------------------------------------------------
    */

    Route::get('/productos', [ProductoController::class, 'indexVistaPrevia'])
        ->name('productos');

    Route::get('/productos/{id}/{productoId}', [ProductoController::class, 'showExact'])
        ->whereNumber('productoId')
        ->name('producto.show.exact');

    Route::get('/productos/{id}', [ProductoController::class, 'show'])
        ->name('producto.show');

    Route::get('/busqueda', [ProductoController::class, 'SearchProducts'])
        ->name('searchproducts');

    /*
    |--------------------------------------------------------------------------
    | API pública
    |--------------------------------------------------------------------------
    */

    Route::get('/api/usos-by-espacio', [ProductoController::class, 'getUsosByEspacio'])
        ->name('api.usos.by.espacio');

    Route::get('/api/ambientes-by-linea', [ProductoController::class, 'getAmbientesByLinea'])
        ->name('api.ambientes.by.linea');

    /*
    |--------------------------------------------------------------------------
    | Formularios
    |--------------------------------------------------------------------------
    */

    Route::post('/contacto/sendemail', [ContactoController::class, 'sendContact'])
        ->name('send.contact');

    Route::post('/trabaja-con-nosotros/enviar', [TrabajaConNosotrosController::class, 'mandarMail'])
        ->name('trabaja.enviar');
});

/*
|--------------------------------------------------------------------------
| Búsqueda
|--------------------------------------------------------------------------
*/

Route::get('/buscar', function (\Illuminate\Http\Request $request) {
    $code = $request->query('q');

    return redirect()->route('productos', is_string($code) && $code !== '' ? ['code' => $code] : []);
})->name('search.results');

/*
|--------------------------------------------------------------------------
| Utilidades de productos
|--------------------------------------------------------------------------
*/

// Las utilidades que alteran datos nunca se ejecutan mediante una URL pública.
// Se conservan los nombres/URIs, pero se retiran estas operaciones HTTP.
Route::match(['GET', 'POST'], '/fix-images', static fn () => abort(404))->name('fix.images');
Route::match(['GET', 'POST'], '/imagenes-prod', static fn () => abort(404));
Route::match(['GET', 'POST'], '/agregar-marca', static fn () => abort(404));

/*
|--------------------------------------------------------------------------
| Descargas
|--------------------------------------------------------------------------
*/

Route::get('/descargar/archivo/{id}', [DescargarArchivo::class, 'descargarArchivo'])
    ->name('descargar.archivo');

/*
|--------------------------------------------------------------------------
| Dashboard
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', function () {
        return Inertia::render('dashboard');
    })->name('dashboard');
});

/*
|--------------------------------------------------------------------------
| Archivos de rutas adicionales
|--------------------------------------------------------------------------
*/

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
require __DIR__.'/admin_auth.php';
