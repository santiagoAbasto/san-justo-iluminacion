<?php

use App\Models\PuntoVenta;
use App\Support\PuntoVentaImporter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function writeProvinceCorrectionWorkbook(string $path, array $rows): void
{
    $workbook = new Spreadsheet;
    $workbook->getActiveSheet()->fromArray([
        ['Nombre', 'Dirección', 'Provincia', 'Ciudad', 'Teléfono', 'Mail', 'Latitud', 'Longitud'],
        ...$rows,
    ], null, 'A1', true);
    (new Xlsx($workbook))->save($path);
    $workbook->disconnectWorksheets();
}

function provinceCorrectionPoint(array $attributes = []): PuntoVenta
{
    return PuntoVenta::create(array_replace([
        'nombre' => 'Comercio Provincial', 'direccion' => 'Calle Uno 123',
        'provincia' => 'Buenos Aires', 'localidad' => 'Ciudad de prueba',
        'latitud' => -34.6, 'longitud' => -58.5, 'activo' => true,
        'telefono' => '4444-1111', 'email' => 'existing@example.test',
        'descripcion' => 'Descripción existente',
    ], $attributes));
}

function provinceCorrectionRows(): array
{
    return DB::table('punto_ventas')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
}

function watchProvinceCorrectionMutations(array &$mutations): void
{
    DB::listen(function (QueryExecuted $query) use (&$mutations) {
        if (preg_match('/^\s*(?:insert|update|delete|replace)\b/i', $query->sql)) {
            $mutations[] = true;
        }
    });
}

beforeEach(function () {
    expect(config('database.default'))->toBe('sqlite');
    expect(config('database.connections.sqlite.database'))->toBe(':memory:');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');
    $this->provinceCorrectionOriginalStorage = $this->app->storagePath();
    $this->provinceCorrectionRoot = realpath(sys_get_temp_dir()).'/sanjusto-province-correction-'.bin2hex(random_bytes(12));
    mkdir($this->provinceCorrectionRoot, 0700);
    $this->app->useStoragePath($this->provinceCorrectionRoot);
    $this->provinceCorrectionWorkbook = $this->provinceCorrectionRoot.'/input.xlsx';
    if (! Schema::hasColumn('punto_ventas', 'descripcion')) {
        Schema::table('punto_ventas', function (Blueprint $table) {
            $table->text('descripcion')->nullable();
        });
    }
    if (! Schema::hasTable('provincias')) {
        Schema::create('provincias', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
    }
    foreach (['Buenos Aires', 'Córdoba', 'Tucumán', 'Chaco', 'Capital Federal', 'Río Negro', 'Entre Ríos'] as $province) {
        DB::table('provincias')->insert(['name' => $province]);
    }
});

afterEach(function () {
    if (! isset($this->provinceCorrectionRoot)) {
        return;
    }
    $this->app->useStoragePath($this->provinceCorrectionOriginalStorage);
    $root = $this->provinceCorrectionRoot;
    if (dirname($root) !== realpath(sys_get_temp_dir()) || is_link($root)
        || ! preg_match('/^sanjusto-province-correction-[a-f0-9]{24}$/D', basename($root))) {
        throw new RuntimeException('Refusing cleanup outside this province correction fixture.');
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $file) {
        if ($file->isLink() || $file->isFile()) {
            unlink($file->getPathname());
        } else {
            rmdir($file->getPathname());
        }
    }
    rmdir($root);
});

test('province accent corrections update the same branch without changing its other data', function (string $oldProvince, string $canonical) {
    $target = provinceCorrectionPoint(['provincia' => $oldProvince, 'activo' => false]);
    $other = provinceCorrectionPoint(['direccion' => 'Calle Dos 456', 'localidad' => 'Otra ciudad']);
    $before = $target->fresh()->getRawOriginal();
    $otherBefore = $other->fresh()->getRawOriginal();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio Provincial', 'Calle Uno 123', $canonical, 'Ciudad de prueba', null, null, -34.6, -58.5],
    ]);
    $importer = new PuntoVentaImporter;

    $plan = $importer->run($this->provinceCorrectionWorkbook);

    expect($plan['created'])->toBe(0);
    expect($plan['updated'])->toBe(1);
    expect($target->fresh()->getRawOriginal())->toBe($before);

    $result = $importer->run($this->provinceCorrectionWorkbook, true);

    expect($result['created'])->toBe(0);
    expect($result['updated'])->toBe(1);
    expect(PuntoVenta::count())->toBe(2);
    expect($target->fresh()->provincia)->toBe($canonical);
    expect(array_diff_key($target->fresh()->getRawOriginal(), ['provincia' => true, 'updated_at' => true]))
        ->toBe(array_diff_key($before, ['provincia' => true, 'updated_at' => true]));
    expect($other->fresh()->getRawOriginal())->toBe($otherBefore);
})->with([
    'Cordoba' => ['Cordoba', 'Córdoba'],
    'Tucuman' => ['Tucuman', 'Tucumán'],
    'Rio Negro' => ['Rio Negro', 'Río Negro'],
    'Entre Rios' => ['Entre Rios', 'Entre Ríos'],
]);

test('the autonomous Buenos Aires name uses the unique Capital Federal catalogue label', function () {
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio Capital', 'Calle Uno 123', 'Ciudad Autónoma de Buenos Aires', 'Buenos Aires', null, null, -34.6, -58.4],
    ]);

    $result = (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true);

    expect($result['created'])->toBe(1);
    expect(PuntoVenta::firstOrFail()->provincia)->toBe('Capital Federal');
});

test('an invalid old province is corrected only on the unique same physical branch and coordinates', function () {
    $target = provinceCorrectionPoint(['provincia' => 'Chavo', 'activo' => false]);
    $other = provinceCorrectionPoint(['direccion' => 'Calle Dos 456', 'provincia' => 'Chaco']);
    $otherBefore = $other->fresh()->getRawOriginal();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio Provincial', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5],
    ]);

    $result = (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true);

    expect($result['created'])->toBe(0);
    expect($result['updated'])->toBe(1);
    expect(PuntoVenta::count())->toBe(2);
    expect($target->fresh()->id)->toBe($target->id);
    expect($target->fresh()->provincia)->toBe('Chaco');
    expect($target->fresh()->activo)->toBeFalse();
    expect($target->fresh()->descripcion)->toBe('Descripción existente');
    expect($other->fresh()->getRawOriginal())->toBe($otherBefore);
});

test('a corrected city can reuse the unique same name address and coordinates with a compatible province', function () {
    $target = provinceCorrectionPoint(['localidad' => 'La reja, Moreno', 'provincia' => '', 'activo' => false]);
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio Provincial', 'Calle Uno 123', 'Buenos Aires', 'La Reja', null, null, -34.6, -58.5],
    ]);

    $result = (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true);

    expect($result['created'])->toBe(0);
    expect($result['updated'])->toBe(1);
    expect(PuntoVenta::count())->toBe(1);
    expect($target->fresh()->id)->toBe($target->id);
    expect($target->fresh()->localidad)->toBe('La Reja');
    expect($target->fresh()->provincia)->toBe('Buenos Aires');
    expect($target->fresh()->activo)->toBeFalse();
    expect($target->fresh()->descripcion)->toBe('Descripción existente');
});

test('city correction rejects multiple coordinate candidates instead of choosing by active status', function () {
    provinceCorrectionPoint(['localidad' => 'Ciudad anterior A', 'activo' => false]);
    provinceCorrectionPoint(['localidad' => 'Ciudad anterior B', 'activo' => true]);
    $before = provinceCorrectionRows();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio Provincial', 'Calle Uno 123', 'Buenos Aires', 'Ciudad corregida', null, null, -34.6, -58.5],
    ]);
    $mutations = [];
    watchProvinceCorrectionMutations($mutations);

    expect(fn () => (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(provinceCorrectionRows())->toBe($before);
});

test('a different city with different coordinates remains a separate branch', function () {
    $old = provinceCorrectionPoint(['localidad' => 'La reja, Moreno', 'provincia' => '', 'activo' => false]);
    $before = $old->fresh()->getRawOriginal();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio Provincial', 'Calle Uno 123', 'Buenos Aires', 'La Reja', null, null, -34.7, -58.6],
    ]);

    $result = (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true);

    expect($result['created'])->toBe(1);
    expect($result['updated'])->toBe(0);
    expect(PuntoVenta::count())->toBe(2);
    expect($old->fresh()->getRawOriginal())->toBe($before);
    expect(PuntoVenta::where('id', '!=', $old->id)->firstOrFail()->localidad)->toBe('La Reja');
});

test('conflicting valid provinces reject the whole file before any earlier valid update', function () {
    provinceCorrectionPoint(['nombre' => 'Comercio actualizable']);
    provinceCorrectionPoint(['nombre' => 'Comercio conflictivo', 'provincia' => 'Córdoba']);
    $before = provinceCorrectionRows();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio actualizable', 'Calle Uno 123', 'Buenos Aires', 'Ciudad de prueba', null, null, -34.7, -58.6],
        ['Comercio conflictivo', 'Calle Uno 123', 'Tucumán', 'Ciudad de prueba', null, null, -34.6, -58.5],
    ]);
    $mutations = [];
    watchProvinceCorrectionMutations($mutations);

    expect(fn () => (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(provinceCorrectionRows())->toBe($before);
    expect(glob($this->provinceCorrectionRoot.'/app/private/puntos-venta-backups/*.json'))->toBe([]);
});

test('an invalid old province with changed coordinates cannot silently create or overwrite a branch', function () {
    provinceCorrectionPoint(['provincia' => 'Chavo']);
    $before = provinceCorrectionRows();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio Provincial', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.7, -58.6],
    ]);
    $mutations = [];
    watchProvinceCorrectionMutations($mutations);

    expect(fn () => (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(provinceCorrectionRows())->toBe($before);
});

test('an ordinary strict identity match can still update its coordinates', function () {
    $target = provinceCorrectionPoint();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio Provincial', 'Calle Uno 123', 'Buenos Aires', 'Ciudad de prueba', null, null, -34.7, -58.6],
    ]);

    $result = (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true);

    expect($result['created'])->toBe(0);
    expect($result['updated'])->toBe(1);
    expect(PuntoVenta::count())->toBe(1);
    expect($target->fresh()->latitud)->toBe('-34.70000000');
    expect($target->fresh()->longitud)->toBe('-58.60000000');
});

test('province correction fallback never uses fuzzy names or addresses', function (array $changes) {
    $target = provinceCorrectionPoint();
    $before = $target->fresh()->getRawOriginal();
    $row = ['Comercio Provincial', 'Calle Uno 123', 'Buenos Aires', 'Ciudad de prueba', null, null, -34.6, -58.5];
    foreach ($changes as $column => $value) {
        $row[$column] = $value;
    }
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [$row]);

    $result = (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true);

    expect($result['created'])->toBe(1);
    expect($result['updated'])->toBe(0);
    expect(PuntoVenta::count())->toBe(2);
    expect($target->fresh()->getRawOriginal())->toBe($before);
})->with([
    'different name accent' => [[0 => 'Comercio Provinciál']],
    'different address punctuation' => [[1 => 'Calle Uno, 123']],
]);

test('reimporting canonical provinces stays idempotent and never reactivates archived BUFFOLO', function () {
    $archived = provinceCorrectionPoint([
        'id' => 570, 'nombre' => 'BUFFOLO ELECTRICIDAD', 'direccion' => '9 de July 0235',
        'provincia' => ' ', 'localidad' => 'Cipolletti', 'latitud' => -38.936508, 'longitud' => -67.997635,
        'activo' => false,
    ]);
    $keeper = provinceCorrectionPoint([
        'id' => 1004, 'nombre' => 'Buffolo Electricidad', 'direccion' => '9 de Julio 235',
        'provincia' => 'Rio Negro', 'localidad' => 'Cipolletti', 'latitud' => -38.936508, 'longitud' => -67.997635,
    ]);
    $archivedBefore = $archived->fresh()->getRawOriginal();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Buffolo Electricidad', '9 de Julio 235', 'Río Negro', 'Cipolletti', null, null, -38.936508, -67.997635],
    ]);
    $importer = new PuntoVentaImporter;

    $first = $importer->run($this->provinceCorrectionWorkbook, true);

    expect($first['created'])->toBe(0);
    expect($first['updated'])->toBe(1);
    expect($keeper->fresh()->provincia)->toBe('Río Negro');
    expect($archived->fresh()->getRawOriginal())->toBe($archivedBefore);
    $before = provinceCorrectionRows();
    $mutations = [];
    watchProvinceCorrectionMutations($mutations);

    $second = $importer->run($this->provinceCorrectionWorkbook, true);

    expect($second['created'])->toBe(0);
    expect($second['updated'])->toBe(0);
    expect($second['unchanged'])->toBe(1);
    expect($second['backup_path'])->toBeNull();
    expect($mutations)->toBe([]);
    expect(provinceCorrectionRows())->toBe($before);
    expect($archived->fresh()->activo)->toBeFalse();
});

test('an ambiguous old catalogue label is not treated as an invalid province eligible for correction', function () {
    DB::table('provincias')->insert(['name' => 'Cordoba']);
    provinceCorrectionPoint(['provincia' => 'CORDOBA']);
    $before = provinceCorrectionRows();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio Provincial', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5],
    ]);
    $mutations = [];
    watchProvinceCorrectionMutations($mutations);

    expect(fn () => (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(provinceCorrectionRows())->toBe($before);
});

test('two source cities converging on one existing coordinate identity reject the whole import', function () {
    provinceCorrectionPoint(['localidad' => 'Ciudad anterior']);
    $before = provinceCorrectionRows();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio Provincial', 'Calle Uno 123', 'Buenos Aires', 'Ciudad anterior', null, null, -34.6, -58.5],
        ['Comercio Provincial', 'Calle Uno 123', 'Buenos Aires', 'Ciudad corregida', null, null, -34.6, -58.5],
    ]);
    $mutations = [];
    watchProvinceCorrectionMutations($mutations);

    try {
        (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true);
        $this->fail('Two source rows must not choose the same existing branch.');
    } catch (ValidationException $error) {
        expect(implode(' ', $error->errors()['archivo']))->toContain('2', '3');
    }
    expect($mutations)->toBe([]);
    expect(provinceCorrectionRows())->toBe($before);
});

test('equivalent Capital Federal aliases deduplicate identical source branch data', function () {
    $row = ['Comercio Capital', 'Calle Uno 123', 'Capital Federal', 'Buenos Aires', null, null, -34.6, -58.4];
    $alias = $row;
    $alias[2] = 'Ciudad Autónoma de Buenos Aires';
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [$row, $alias]);

    $result = (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true);

    expect($result['created'])->toBe(1);
    expect($result['duplicate_rows'])->toBe(1);
    expect(PuntoVenta::count())->toBe(1);
    expect(PuntoVenta::firstOrFail()->provincia)->toBe('Capital Federal');
});

test('update only application rejects a mixed update and new branch before any write or backup', function () {
    provinceCorrectionPoint(['provincia' => 'Cordoba']);
    $before = provinceCorrectionRows();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        ['Comercio Provincial', 'Calle Uno 123', 'Córdoba', 'Ciudad de prueba', null, null, -34.6, -58.5],
        ['Comercio nuevo', 'Calle Dos 456', 'Córdoba', 'Ciudad nueva', null, null, -31.4, -64.2],
    ]);
    $mutations = [];
    watchProvinceCorrectionMutations($mutations);

    expect(fn () => (new PuntoVentaImporter)->run($this->provinceCorrectionWorkbook, true, true))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(provinceCorrectionRows())->toBe($before);
    expect(is_dir($this->provinceCorrectionRoot.'/app/private/puntos-venta-backups'))->toBeFalse();
});

test('update only CLI rejects new branches atomically and accepts a file containing only matching updates', function () {
    $target = provinceCorrectionPoint(['provincia' => 'Cordoba', 'activo' => false]);
    $before = provinceCorrectionRows();
    $matching = ['Comercio Provincial', 'Calle Uno 123', 'Córdoba', 'Ciudad de prueba', null, null, -34.6, -58.5];
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [
        $matching,
        ['Comercio nuevo', 'Calle Dos 456', 'Córdoba', 'Ciudad nueva', null, null, -31.4, -64.2],
    ]);
    $mutations = [];
    watchProvinceCorrectionMutations($mutations);
    $arguments = [
        'archivo' => $this->provinceCorrectionWorkbook,
        '--solo-actualizar' => true, '--aplicar' => true, '--yes' => true,
    ];

    $this->artisan('puntos:importar', $arguments)
        ->expectsOutputToContain('VALIDACION_RECHAZADA')->assertFailed();

    expect($mutations)->toBe([]);
    expect(provinceCorrectionRows())->toBe($before);
    expect(is_dir($this->provinceCorrectionRoot.'/app/private/puntos-venta-backups'))->toBeFalse();
    writeProvinceCorrectionWorkbook($this->provinceCorrectionWorkbook, [$matching]);

    $this->artisan('puntos:importar', $arguments)
        ->expectsOutputToContain('IMPORTACION_COMPLETA')->assertSuccessful();

    expect(PuntoVenta::count())->toBe(1);
    expect($target->fresh()->provincia)->toBe('Córdoba');
    expect($target->fresh()->activo)->toBeFalse();
    expect(glob($this->provinceCorrectionRoot.'/app/private/puntos-venta-backups/*.json'))->toHaveCount(1);
});
