<?php

use App\Models\Admin;
use App\Models\PuntoVenta;
use App\Support\PuntoVentaImporter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function writePuntoVentaImportWorkbook(string $path, array $rows, array $formats = [], ?array $headers = null, ?int $formattedLastRow = null): void
{
    $workbook = new Spreadsheet;
    $sheet = $workbook->getActiveSheet();
    $sheet->setTitle('Hoja 1');
    $sheet->fromArray([
        $headers ?? ['NOMBRE', 'DIRECCIÓN', 'PROVINCIA', 'CIUDAD', 'TELÉFONO', 'MAIL', 'LATITUD', 'LONGITUD'],
        ...$rows,
    ], null, 'A1', true);
    foreach ($formats as $coordinate => $format) {
        $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode($format);
    }
    if ($formattedLastRow !== null) {
        $sheet->getStyle('A'.$formattedLastRow.':H'.$formattedLastRow)->getFont()->setBold(true);
    }
    (new Xlsx($workbook))->save($path);
    $workbook->disconnectWorksheets();
}

function existingPuntoVentaForImport(array $attributes = []): PuntoVenta
{
    return PuntoVenta::create(array_replace([
        'nombre' => 'Cadena Central',
        'direccion' => 'Avenida Uno 123',
        'provincia' => 'Buenos Aires',
        'localidad' => 'San Justo',
        'telefono' => '4444-1111',
        'email' => 'existing@example.test',
        'latitud' => -34.6,
        'longitud' => -58.5,
        'activo' => true,
    ], $attributes));
}

beforeEach(function () {
    expect(config('database.default'))->toBe('sqlite');
    expect(config('database.connections.sqlite.database'))->toBe(':memory:');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');

    $this->puntoVentaImportStorage = $this->app->storagePath();
    $this->puntoVentaImportRoot = realpath(sys_get_temp_dir()).'/sanjusto-puntos-import-'.bin2hex(random_bytes(12));
    mkdir($this->puntoVentaImportRoot, 0700);
    $this->app->useStoragePath($this->puntoVentaImportRoot);
    $this->puntoVentaWorkbook = $this->puntoVentaImportRoot.'/input.xlsx';
});

afterEach(function () {
    if (! isset($this->puntoVentaImportRoot)) {
        return;
    }
    $this->app->useStoragePath($this->puntoVentaImportStorage);
    $root = $this->puntoVentaImportRoot;
    if (dirname($root) !== realpath(sys_get_temp_dir())
        || ! preg_match('/^sanjusto-puntos-import-[a-f0-9]{24}$/D', basename($root))
        || is_link($root)) {
        throw new RuntimeException('Refusing cleanup outside this temporary import fixture.');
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

test('point import ignores formatted blank rows and keeps namesake branches at different locations', function (string $secondCity) {
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Cadena Demo', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.62, -58.58],
        ['Cadena Demo', 'Calle Dos 456', 'Buenos Aires', $secondCity, null, null, -34.92, -57.95],
    ], formattedLastRow: 1000);
    $importer = new PuntoVentaImporter;

    $plan = $importer->run($this->puntoVentaWorkbook);

    expect($plan['state'])->toBe('planned');
    expect($plan['created'])->toBe(2);
    expect($plan['blank_rows'])->toBe(997);
    expect($plan['backup_path'])->toBeNull();
    expect(PuntoVenta::count())->toBe(0);

    $result = $importer->run($this->puntoVentaWorkbook, true);

    expect($result['state'])->toBe('imported');
    expect($result['created'])->toBe(2);
    expect($result['blank_rows'])->toBe(997);
    expect(PuntoVenta::count())->toBe(2);
    expect(PuntoVenta::orderBy('id')->pluck('localidad')->all())->toBe(['San Justo', $secondCity]);
    expect(is_file($result['backup_path']))->toBeTrue();
    expect(fileperms($result['backup_path']) & 0777)->toBe(0600);
})->with(['same city, different address' => 'San Justo', 'different city' => 'La Plata']);

test('point import reimport is idempotent without touching stored rows', function () {
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Comercio Demo', 'Calle Uno 123', 'Buenos Aires', 'San Justo', '4444-2222', 'demo@example.test', -34.12345678, -58.87654321],
    ]);
    $importer = new PuntoVentaImporter;
    $importer->run($this->puntoVentaWorkbook, true);
    $before = DB::table('punto_ventas')->orderBy('id')->get()->all();
    $mutations = [];
    DB::listen(function (QueryExecuted $query) use (&$mutations) {
        if (preg_match('/^\s*(?:insert|update|delete|replace)\b/i', $query->sql)) {
            $mutations[] = true;
        }
    });

    $result = $importer->run($this->puntoVentaWorkbook, true);

    expect($result['created'])->toBe(0);
    expect($result['updated'])->toBe(0);
    expect($result['unchanged'])->toBe(1);
    expect($result['backup_path'])->toBeNull();
    expect($mutations)->toBe([]);
    expect(DB::table('punto_ventas')->orderBy('id')->get()->all())->toEqual($before);
});

test('point import updates the matching physical branch and preserves other namesakes and blank fields', function () {
    Schema::table('punto_ventas', function (Blueprint $table) {
        $table->text('descripcion')->nullable();
    });
    $target = existingPuntoVentaForImport(['activo' => false, 'descripcion' => 'Descripción existente']);
    $other = existingPuntoVentaForImport([
        'direccion' => 'Avenida Dos 456', 'localidad' => 'San Justo', 'latitud' => -34.9, 'longitud' => -57.9,
    ]);
    $otherBefore = $other->fresh()->getRawOriginal();
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['  cadena   central  ', ' avenida uno 123 ', '', ' san justo ', '', '', -34.65432198, -58.54321987],
    ]);

    $result = (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true);

    expect($result['updated'])->toBe(1);
    expect($result['created'])->toBe(0);
    expect(PuntoVenta::count())->toBe(2);
    $updated = $target->fresh();
    expect($updated->id)->toBe($target->id);
    expect($updated->nombre)->toBe('Cadena Central');
    expect($updated->direccion)->toBe('Avenida Uno 123');
    expect($updated->localidad)->toBe('San Justo');
    expect($updated->provincia)->toBe('Buenos Aires');
    expect($updated->telefono)->toBe('4444-1111');
    expect($updated->email)->toBe('existing@example.test');
    expect($updated->activo)->toBeFalse();
    expect($updated->descripcion)->toBe('Descripción existente');
    expect($updated->latitud)->toBe('-34.65432198');
    expect($updated->longitud)->toBe('-58.54321987');
    expect($other->fresh()->getRawOriginal())->toBe($otherBefore);
});

test('point import warns about a missing new province without guessing it from the city', function () {
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Comercio sin provincia', 'Calle Uno 123', '', 'Córdoba', null, null, -31.42, -64.18],
    ]);

    $result = (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true);

    expect($result['warnings'])->not->toBeEmpty();
    expect(PuntoVenta::count())->toBe(1);
    expect(trim(PuntoVenta::firstOrFail()->provincia))->toBe('');
});

test('point import rejects ambiguous existing matches before writing any row', function () {
    existingPuntoVentaForImport(['localidad' => 'San Pedro']);
    existingPuntoVentaForImport(['localidad' => 'San Pedro', 'provincia' => 'Córdoba']);
    $before = DB::table('punto_ventas')->orderBy('id')->get()->all();
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Comercio nuevo', 'Calle Nueva 123', 'Buenos Aires', 'San Justo', null, null, -34.6, -58.5],
        ['Cadena Central', 'Avenida Uno 123', '', 'San Pedro', null, null, -34.7, -58.6],
    ]);
    $mutations = [];
    DB::listen(function (QueryExecuted $query) use (&$mutations) {
        if (preg_match('/^\s*(?:insert|update|delete|replace)\b/i', $query->sql)) {
            $mutations[] = true;
        }
    });

    expect(fn () => (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(DB::table('punto_ventas')->orderBy('id')->get()->all())->toEqual($before);
});

test('point import validates later rows before changing earlier valid branches', function () {
    existingPuntoVentaForImport();
    $before = DB::table('punto_ventas')->orderBy('id')->get()->all();
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Cadena Central', 'Avenida Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.7, -58.6],
        ['Comercio inválido', 'Calle Dos 456', 'Buenos Aires', 'La Plata', null, null, null, -57.9],
    ]);
    $mutations = [];
    DB::listen(function (QueryExecuted $query) use (&$mutations) {
        if (preg_match('/^\s*(?:insert|update|delete|replace)\b/i', $query->sql)) {
            $mutations[] = true;
        }
    });

    expect(fn () => (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(DB::table('punto_ventas')->orderBy('id')->get()->all())->toEqual($before);
});

test('point import rejects unexpected column headers', function () {
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Comercio Demo', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.6, -58.5],
    ], headers: ['NOMBRE', 'DIRECCIÓN', 'PROVINCIA', 'CIUDAD', 'TELÉFONO', 'MAIL', 'OTRO DATO', 'LONGITUD']);

    expect(fn () => (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true))
        ->toThrow(ValidationException::class);
    expect(PuntoVenta::count())->toBe(0);
});

test('point import repairs only the legacy grouped integer coordinate format', function () {
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Comercio Legacy', 'Calle Uno 123', 'Chubut', 'Puerto Madryn', null, null, -42767033, -65129427],
    ], formats: ['G2' => '#,##0', 'H2' => '#,##0']);

    (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true);

    expect(PuntoVenta::firstOrFail()->latitud)->toBe('-42.76703300');
    expect(PuntoVenta::firstOrFail()->longitud)->toBe('-65.12942700');
});

test('point import keeps raw numeric precision when display formatting rounds to two decimals', function () {
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Comercio Preciso', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.123456789, -58.987654321],
    ], formats: ['G2' => '0.00', 'H2' => '0.00']);

    (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true);

    expect(PuntoVenta::firstOrFail()->latitud)->toBe('-34.12345679');
    expect(PuntoVenta::firstOrFail()->longitud)->toBe('-58.98765432');
});

test('point import keeps the Dunelec coordinate order and negative signs', function () {
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Dunelec fixture', 'Ruta 11 kilómetro 1', 'Buenos Aires', 'Ciudad de prueba', null, null, -37.246076800528, -56.9701249619384],
    ]);

    (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true);

    expect(PuntoVenta::firstOrFail()->latitud)->toBe('-37.24607680');
    expect(PuntoVenta::firstOrFail()->longitud)->toBe('-56.97012496');
});

test('point import never swaps coordinates to make an invalid latitude fit its range', function () {
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Comercio Invertido', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -120, -35],
    ]);

    expect(fn () => (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true))
        ->toThrow(ValidationException::class);
    expect(PuntoVenta::count())->toBe(0);
});

test('point import works with the original schema without a descripcion column', function () {
    expect(Schema::hasColumn('punto_ventas', 'descripcion'))->toBeFalse();
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Comercio Original', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.6, -58.5],
    ]);

    $result = (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true);

    expect($result['created'])->toBe(1);
    expect(PuntoVenta::firstOrFail()->nombre)->toBe('Comercio Original');
    expect(Schema::hasColumn('punto_ventas', 'descripcion'))->toBeFalse();
});

test('point import skips identical duplicates but rejects conflicting coordinates for one physical branch', function () {
    $row = ['Comercio Duplicado', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.6, -58.5];
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [$row, $row]);
    $importer = new PuntoVentaImporter;

    $result = $importer->run($this->puntoVentaWorkbook, true);

    expect($result['created'])->toBe(1);
    expect($result['duplicate_rows'])->toBe(1);
    expect(PuntoVenta::count())->toBe(1);
    $before = DB::table('punto_ventas')->get()->all();
    $conflict = $row;
    $conflict[6] = -35.1;
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [$row, $conflict]);

    try {
        $importer->run($this->puntoVentaWorkbook, true);
        $this->fail('Conflicting physical branch rows must be rejected.');
    } catch (ValidationException $error) {
        expect($error->errors())->toHaveKey('archivo');
        $messages = implode(' ', $error->errors()['archivo']);
        expect($messages)->toContain('2', '3');
    }
    expect(DB::table('punto_ventas')->get()->all())->toEqual($before);
});

test('point import requires a safe backup location before any database mutation', function (bool $symlink) {
    existingPuntoVentaForImport();
    $before = DB::table('punto_ventas')->orderBy('id')->get()->all();
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Cadena Central', 'Avenida Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.7, -58.6],
        ['Comercio nuevo', 'Calle Nueva 456', 'Buenos Aires', 'San Justo', null, null, -34.8, -58.7],
    ]);
    mkdir($this->puntoVentaImportRoot.'/app/private', 0700, true);
    $backupDirectory = $this->puntoVentaImportRoot.'/app/private/puntos-venta-backups';
    if ($symlink) {
        mkdir($this->puntoVentaImportRoot.'/outside-backups', 0700);
        symlink($this->puntoVentaImportRoot.'/outside-backups', $backupDirectory);
    } else {
        file_put_contents($backupDirectory, 'existing-file-must-survive');
    }
    $mutations = [];
    DB::listen(function (QueryExecuted $query) use (&$mutations) {
        if (preg_match('/^\s*(?:insert|update|delete|replace)\b/i', $query->sql)) {
            $mutations[] = true;
        }
    });

    expect(fn () => (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(DB::table('punto_ventas')->orderBy('id')->get()->all())->toEqual($before);
    if ($symlink) {
        expect(is_link($backupDirectory))->toBeTrue();
        expect(glob($this->puntoVentaImportRoot.'/outside-backups/*'))->toBe([]);
    } else {
        expect(file_get_contents($backupDirectory))->toBe('existing-file-must-survive');
    }
})->with(['occupied file' => false, 'symlink directory' => true]);

test('point import backs up every original column and row privately before updating a branch', function () {
    Schema::table('punto_ventas', function (Blueprint $table) {
        $table->text('descripcion')->nullable();
    });
    existingPuntoVentaForImport(['activo' => false, 'descripcion' => 'Descripción original completa']);
    existingPuntoVentaForImport(['nombre' => 'Otro comercio', 'direccion' => 'Calle Lejana 456']);
    $before = DB::table('punto_ventas')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Cadena Central', 'Avenida Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.7, -58.6],
    ]);
    $publicDirectory = $this->puntoVentaImportRoot.'/public-storage';
    mkdir($publicDirectory, 0755);
    config(['filesystems.disks.public.root' => $publicDirectory]);

    $result = (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true);

    $path = $result['backup_path'];
    $backup = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    expect($backup['table'])->toBe('punto_ventas');
    expect($backup['rows'])->toBe($before);
    expect(realpath(dirname($path)))->toBe(realpath($this->puntoVentaImportRoot.'/app/private/puntos-venta-backups'));
    expect(str_starts_with(realpath($path), realpath($publicDirectory).DIRECTORY_SEPARATOR))->toBeFalse();
    expect(fileperms(dirname($path)) & 0777)->toBe(0700);
    expect(fileperms($path) & 0777)->toBe(0600);
    expect(PuntoVenta::count())->toBe(2);
    expect($result['updated'])->toBe(1);
});

test('point import CLI validates without writing and applies only with its explicit flag', function () {
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Comercio CLI', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.6, -58.5],
    ], formattedLastRow: 1000);

    $this->artisan('puntos:importar', ['archivo' => $this->puntoVentaWorkbook])
        ->expectsOutputToContain('VALIDACION_OK')->assertSuccessful();
    expect(PuntoVenta::count())->toBe(0);
    expect(glob($this->puntoVentaImportRoot.'/app/private/puntos-venta-backups/*.json'))->toBe([]);

    $this->artisan('puntos:importar', ['archivo' => $this->puntoVentaWorkbook, '--aplicar' => true, '--yes' => true])
        ->expectsOutputToContain('IMPORTACION_COMPLETA')->assertSuccessful();
    expect(PuntoVenta::count())->toBe(1);
});

test('point import CLI reports conflicting row numbers without writing', function () {
    $row = ['Comercio CLI', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.6, -58.5];
    $other = $row;
    $other[6] = -35.1;
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [$row, $other]);

    $this->artisan('puntos:importar', ['archivo' => $this->puntoVentaWorkbook, '--aplicar' => true, '--yes' => true])
        ->expectsOutputToContain('VALIDACION_RECHAZADA')
        ->expectsOutputToContain('Filas 2 y 3')->assertFailed();
    expect(PuntoVenta::count())->toBe(0);
});

test('admin point import uses the guarded endpoint and cleans up its temporary upload', function () {
    Storage::fake('local');
    config(['filesystems.default' => 'local']);
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Comercio Web', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.6, -58.5],
    ], formattedLastRow: 1000);
    $admin = Admin::create(['name' => 'point-import-test', 'password' => 'test-password']);

    $this->actingAs($admin, 'admin')->withSession(['password_hash_admin' => $admin->getAuthPassword()])
        ->from('/admin/donde-comprar')->post('/importar-excel/clientes', [
            'archivo' => UploadedFile::fake()->createWithContent('puntos.xlsx', file_get_contents($this->puntoVentaWorkbook)),
        ])->assertRedirect('/admin/donde-comprar')->assertSessionHasNoErrors();

    expect(PuntoVenta::count())->toBe(1);
    expect(Storage::disk('local')->allFiles('importaciones'))->toBe([]);
});

test('admin point import exposes validation row errors and leaves the table intact', function () {
    Storage::fake('local');
    config(['filesystems.default' => 'local']);
    existingPuntoVentaForImport();
    $before = DB::table('punto_ventas')->get()->all();
    $row = ['Comercio Web', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.6, -58.5];
    $other = $row;
    $other[6] = -35.1;
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [$row, $other]);
    $admin = Admin::create(['name' => 'point-import-validation-test', 'password' => 'test-password']);

    $this->actingAs($admin, 'admin')->withSession(['password_hash_admin' => $admin->getAuthPassword()])
        ->from('/admin/donde-comprar')->post('/importar-excel/clientes', [
            'archivo' => UploadedFile::fake()->createWithContent('puntos.xlsx', file_get_contents($this->puntoVentaWorkbook)),
        ])->assertRedirect('/admin/donde-comprar')->assertSessionHasErrors('archivo');

    expect(DB::table('punto_ventas')->get()->all())->toEqual($before);
    expect(Storage::disk('local')->allFiles('importaciones'))->toBe([]);
});

test('point import canonicalizes existing geographic labels only when the catalogue confirms them', function () {
    if (! Schema::hasTable('provincias')) {
        Schema::create('provincias', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
    }
    if (! Schema::hasTable('localidads')) {
        Schema::create('localidads', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('provincia_id');
        });
    }
    $buenosAires = DB::table('provincias')->insertGetId(['name' => 'Buenos Aires']);
    $cordoba = DB::table('provincias')->insertGetId(['name' => 'Córdoba']);
    DB::table('localidads')->insert([
        ['name' => 'Villa Gesell', 'provincia_id' => $buenosAires],
        ['name' => 'VILLA GESELL', 'provincia_id' => $cordoba],
    ]);
    $target = existingPuntoVentaForImport([
        'provincia' => 'BUENOS AIRES', 'localidad' => 'VILLA GESELL', 'activo' => false,
    ]);
    $unknownProvince = existingPuntoVentaForImport([
        'nombre' => 'Sucursal sin provincia', 'direccion' => 'Avenida Dos 456',
        'provincia' => '', 'localidad' => 'VILLA GESELL',
    ]);
    $unknownBefore = $unknownProvince->fresh()->getRawOriginal();
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['cadena central', 'avenida uno 123', '', 'villa gesell', null, null, -34.6, -58.5],
        ['Sucursal sin provincia', 'Avenida Dos 456', '', 'VILLA GESELL', null, null, -34.6, -58.5],
    ]);

    $result = (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true);

    expect($result['created'])->toBe(0);
    expect($result['updated'])->toBe(1);
    expect(PuntoVenta::count())->toBe(2);
    $updated = $target->fresh();
    expect($updated->id)->toBe($target->id);
    expect($updated->nombre)->toBe('Cadena Central');
    expect($updated->direccion)->toBe('Avenida Uno 123');
    expect($updated->provincia)->toBe('Buenos Aires');
    expect($updated->localidad)->toBe('Villa Gesell');
    expect($updated->activo)->toBeFalse();
    expect($unknownProvince->fresh()->getRawOriginal())->toBe($unknownBefore);
});

test('point import canonicalizes new geographic labels only with a unique province scoped catalogue match', function () {
    if (! Schema::hasTable('provincias')) {
        Schema::create('provincias', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
    }
    if (! Schema::hasTable('localidads')) {
        Schema::create('localidads', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('provincia_id');
        });
    }
    $buenosAires = DB::table('provincias')->insertGetId(['name' => 'Buenos Aires']);
    $cordoba = DB::table('provincias')->insertGetId(['name' => 'Córdoba']);
    $chubut = DB::table('provincias')->insertGetId(['name' => 'Chubut']);
    DB::table('provincias')->insert(['name' => 'CHUBUT']);
    DB::table('localidads')->insert([
        ['name' => 'Villa Gesell', 'provincia_id' => $buenosAires],
        ['name' => 'VILLA GESELL', 'provincia_id' => $cordoba],
        ['name' => 'San Pedro', 'provincia_id' => $buenosAires],
        ['name' => 'SAN PEDRO', 'provincia_id' => $buenosAires],
        ['name' => 'Trelew', 'provincia_id' => $chubut],
    ]);
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Sucursal acreditada', 'Calle Uno 123', 'BUENOS AIRES', 'VILLA GESELL', null, null, -34.6, -58.5],
        ['Sucursal otra provincia', 'Calle Dos 456', 'CÓRDOBA', 'VILLA GESELL', null, null, -34.6, -58.5],
        ['Sucursal localidad ambigua', 'Calle Tres 789', 'BUENOS AIRES', 'SAN PEDRO', null, null, -34.6, -58.5],
        ['Sucursal provincia ambigua', 'Calle Cuatro 101', 'chubut', 'TRELEW', null, null, -34.6, -58.5],
        ['Sucursal sin provincia', 'Calle Cinco 112', '', 'VILLA GESELL', null, null, -34.6, -58.5],
    ]);

    $result = (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true);

    expect($result['created'])->toBe(5);
    expect(PuntoVenta::where('nombre', 'Sucursal acreditada')->firstOrFail()->provincia)->toBe('Buenos Aires');
    expect(PuntoVenta::where('nombre', 'Sucursal acreditada')->firstOrFail()->localidad)->toBe('Villa Gesell');
    expect(PuntoVenta::where('nombre', 'Sucursal otra provincia')->firstOrFail()->provincia)->toBe('Córdoba');
    expect(PuntoVenta::where('nombre', 'Sucursal otra provincia')->firstOrFail()->localidad)->toBe('VILLA GESELL');
    expect(PuntoVenta::where('nombre', 'Sucursal localidad ambigua')->firstOrFail()->localidad)->toBe('SAN PEDRO');
    expect(PuntoVenta::where('nombre', 'Sucursal provincia ambigua')->firstOrFail()->provincia)->toBe('chubut');
    expect(PuntoVenta::where('nombre', 'Sucursal provincia ambigua')->firstOrFail()->localidad)->toBe('TRELEW');
    expect(trim(PuntoVenta::where('nombre', 'Sucursal sin provincia')->firstOrFail()->provincia))->toBe('');
    expect(PuntoVenta::where('nombre', 'Sucursal sin provincia')->firstOrFail()->localidad)->toBe('VILLA GESELL');
});

test('point import rolls back earlier updates when a later database write fails', function () {
    existingPuntoVentaForImport();
    $before = DB::table('punto_ventas')->orderBy('id')->get()->all();
    writePuntoVentaImportWorkbook($this->puntoVentaWorkbook, [
        ['Cadena Central', 'Avenida Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.7, -58.6],
        ['Fail SQL fixture', 'Calle Dos 456', 'Buenos Aires', 'San Justo', null, null, -34.8, -58.7],
    ]);
    DB::unprepared("CREATE TRIGGER reject_point_fixture BEFORE INSERT ON punto_ventas WHEN NEW.nombre = 'Fail SQL fixture' BEGIN SELECT RAISE(ABORT, 'Synthetic database failure'); END");

    expect(fn () => (new PuntoVentaImporter)->run($this->puntoVentaWorkbook, true))
        ->toThrow(QueryException::class);

    expect(DB::table('punto_ventas')->orderBy('id')->get()->all())->toEqual($before);
    $backups = glob($this->puntoVentaImportRoot.'/app/private/puntos-venta-backups/*.json');
    expect($backups)->toHaveCount(1);
    $backup = json_decode(file_get_contents($backups[0]), true, 512, JSON_THROW_ON_ERROR);
    expect($backup['rows'])->toEqual(array_map(fn ($row) => (array) $row, $before));
});
