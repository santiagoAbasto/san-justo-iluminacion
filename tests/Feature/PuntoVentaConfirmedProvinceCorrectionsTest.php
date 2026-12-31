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

function writeConfirmedProvinceWorkbook(string $path, array $rows): void
{
    $workbook = new Spreadsheet;
    $workbook->getActiveSheet()->fromArray([
        ['Nombre', 'Dirección', 'Provincia', 'Ciudad', 'Teléfono', 'Mail', 'Latitud', 'Longitud'],
        ...$rows,
    ], null, 'A1', true);
    (new Xlsx($workbook))->save($path);
    $workbook->disconnectWorksheets();
}

function confirmedProvincePoint(array $attributes = []): PuntoVenta
{
    $point = new PuntoVenta;
    $point->forceFill(array_replace([
        'id' => 537, 'nombre' => 'Comercio confirmado', 'direccion' => 'Calle Uno 123',
        'provincia' => 'Buenos Aires', 'localidad' => 'Ciudad de prueba',
        'latitud' => -34.6, 'longitud' => -58.5, 'activo' => false,
        'telefono' => '4444-1111', 'email' => 'existing@example.test',
        'descripcion' => 'Descripción conservada',
    ], $attributes));
    $point->save();

    return $point;
}

function confirmedProvinceRows(): array
{
    return DB::table('punto_ventas')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
}

function watchConfirmedProvinceMutations(array &$mutations): void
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
    $this->confirmedProvinceOriginalStorage = $this->app->storagePath();
    $this->confirmedProvinceRoot = realpath(sys_get_temp_dir()).'/sanjusto-confirmed-province-'.bin2hex(random_bytes(12));
    mkdir($this->confirmedProvinceRoot, 0700);
    $this->app->useStoragePath($this->confirmedProvinceRoot);
    $this->confirmedProvinceWorkbook = $this->confirmedProvinceRoot.'/input.xlsx';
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
    foreach (['Buenos Aires', 'Córdoba', 'Chaco', 'Tucumán', 'Capital Federal'] as $name) {
        DB::table('provincias')->insert(['name' => $name]);
    }
});

afterEach(function () {
    if (! isset($this->confirmedProvinceRoot)) {
        return;
    }
    $this->app->useStoragePath($this->confirmedProvinceOriginalStorage);
    $root = $this->confirmedProvinceRoot;
    if (dirname($root) !== realpath(sys_get_temp_dir()) || is_link($root)
        || ! preg_match('/^sanjusto-confirmed-province-[a-f0-9]{24}$/D', basename($root))) {
        throw new RuntimeException('Refusing cleanup outside this confirmed province fixture.');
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

test('changing one valid province to another requires confirmation of the actual target id', function (array $confirmedIds) {
    confirmedProvincePoint();
    $before = confirmedProvinceRows();
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio confirmado', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5],
    ]);
    $mutations = [];
    watchConfirmedProvinceMutations($mutations);

    expect(fn () => (new PuntoVentaImporter)->run($this->confirmedProvinceWorkbook, true, true, $confirmedIds))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(confirmedProvinceRows())->toBe($before);
    expect(is_dir($this->confirmedProvinceRoot.'/app/private/puntos-venta-backups'))->toBeFalse();
})->with(['default without confirmation' => [[]], 'wrong target id' => [[999]]]);

test('confirmed province correction preserves the branch and reports only actual authorized changes', function () {
    $target = confirmedProvincePoint();
    $other = confirmedProvincePoint(['id' => 545, 'direccion' => 'Calle Dos 456', 'activo' => true]);
    $before = $target->fresh()->getRawOriginal();
    $otherBefore = $other->fresh()->getRawOriginal();
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio confirmado', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5],
    ]);
    $importer = new PuntoVentaImporter;
    $expectedCorrection = [['row' => 2, 'id' => 537, 'from' => 'Buenos Aires', 'to' => 'Chaco']];

    $plan = $importer->run($this->confirmedProvinceWorkbook, false, true, [537]);

    expect($plan['province_corrections'])->toBe($expectedCorrection);
    expect($plan['backup_path'])->toBeNull();
    expect($target->fresh()->getRawOriginal())->toBe($before);

    $result = $importer->run($this->confirmedProvinceWorkbook, true, true, [537]);

    expect($result['created'])->toBe(0);
    expect($result['updated'])->toBe(1);
    expect($result['province_corrections'])->toBe($expectedCorrection);
    expect(PuntoVenta::count())->toBe(2);
    expect($target->fresh()->provincia)->toBe('Chaco');
    expect(array_diff_key($target->fresh()->getRawOriginal(), ['provincia' => true, 'updated_at' => true]))
        ->toBe(array_diff_key($before, ['provincia' => true, 'updated_at' => true]));
    expect($other->fresh()->getRawOriginal())->toBe($otherBefore);
    expect(is_file($result['backup_path']))->toBeTrue();
    $after = confirmedProvinceRows();
    $mutations = [];
    watchConfirmedProvinceMutations($mutations);

    $again = $importer->run($this->confirmedProvinceWorkbook, true, true, [537]);

    expect($again['province_corrections'])->toBe([]);
    expect($again['created'])->toBe(0);
    expect($again['updated'])->toBe(0);
    expect($again['unchanged'])->toBe(1);
    expect($again['backup_path'])->toBeNull();
    expect($mutations)->toBe([]);
    expect(confirmedProvinceRows())->toBe($after);
    expect($importer->run($this->confirmedProvinceWorkbook, false, true))->not->toHaveKey('province_corrections');
});

test('province confirmations require unique positive integer ids in the service API', function (array $ids) {
    confirmedProvincePoint();
    $before = confirmedProvinceRows();
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio confirmado', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5],
    ]);

    expect(fn () => (new PuntoVentaImporter)->run($this->confirmedProvinceWorkbook, true, true, $ids))
        ->toThrow(ValidationException::class);

    expect(confirmedProvinceRows())->toBe($before);
    expect(is_dir($this->confirmedProvinceRoot.'/app/private/puntos-venta-backups'))->toBeFalse();
})->with(['numeric string' => [['537']], 'zero id' => [[0]], 'repeated id' => [[537, 537]]]);

test('province confirmation cannot authorize a change to city or coordinates', function (array $changes) {
    confirmedProvincePoint();
    $before = confirmedProvinceRows();
    $row = ['Comercio confirmado', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5];
    foreach ($changes as $column => $value) {
        $row[$column] = $value;
    }
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [$row]);
    $mutations = [];
    watchConfirmedProvinceMutations($mutations);

    expect(fn () => (new PuntoVentaImporter)->run($this->confirmedProvinceWorkbook, true, true, [537]))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(confirmedProvinceRows())->toBe($before);
})->with(['different city' => [[3 => 'Otra ciudad']], 'different coordinates' => [[6 => -34.7]]]);

test('an allowlisted id does not choose between ambiguous province correction candidates', function () {
    confirmedProvincePoint();
    confirmedProvincePoint(['id' => 545, 'provincia' => 'Córdoba', 'activo' => true]);
    confirmedProvincePoint(['id' => 600, 'nombre' => 'Comercio actualizable', 'activo' => true]);
    $before = confirmedProvinceRows();
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio actualizable', 'Calle Uno 123', 'Buenos Aires', 'Ciudad de prueba', null, null, -34.7, -58.6],
        ['Comercio confirmado', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5],
    ]);
    $mutations = [];
    watchConfirmedProvinceMutations($mutations);

    expect(fn () => (new PuntoVentaImporter)->run($this->confirmedProvinceWorkbook, true, true, [537]))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(confirmedProvinceRows())->toBe($before);
});

test('the CLI rejects malformed province confirmation lists and forwards a valid confirmed id', function () {
    $target = confirmedProvincePoint();
    $before = confirmedProvinceRows();
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio confirmado', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5],
    ]);
    $arguments = [
        'archivo' => $this->confirmedProvinceWorkbook, '--aplicar' => true,
        '--yes' => true, '--solo-actualizar' => true,
    ];
    $mutations = [];
    watchConfirmedProvinceMutations($mutations);
    foreach (['537,unknown', '537,537', '537,,545'] as $invalidList) {
        $this->artisan('puntos:importar', [...$arguments, '--confirmar-provincias' => $invalidList])->assertFailed();
        expect(confirmedProvinceRows())->toBe($before);
    }
    expect($mutations)->toBe([]);
    expect(is_dir($this->confirmedProvinceRoot.'/app/private/puntos-venta-backups'))->toBeFalse();

    $this->artisan('puntos:importar', [...$arguments, '--confirmar-provincias' => '537'])
        ->expectsOutputToContain('IMPORTACION_COMPLETA')->assertSuccessful();

    expect(PuntoVenta::count())->toBe(1);
    expect($target->fresh()->provincia)->toBe('Chaco');
    expect($target->fresh()->activo)->toBeFalse();
});

test('a file with only some required province corrections confirmed is rejected atomically', function () {
    confirmedProvincePoint();
    confirmedProvincePoint(['id' => 545, 'nombre' => 'Segundo comercio', 'provincia' => 'Córdoba']);
    $before = confirmedProvinceRows();
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio confirmado', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5],
        ['Segundo comercio', 'Calle Uno 123', 'Tucumán', 'Ciudad de prueba', null, null, -34.6, -58.5],
    ]);
    $mutations = [];
    watchConfirmedProvinceMutations($mutations);

    expect(fn () => (new PuntoVentaImporter)->run($this->confirmedProvinceWorkbook, true, true, [537]))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(confirmedProvinceRows())->toBe($before);
    expect(is_dir($this->confirmedProvinceRoot.'/app/private/puntos-venta-backups'))->toBeFalse();
});

test('province confirmation cannot bypass the update only restriction on new branches', function () {
    confirmedProvincePoint();
    $before = confirmedProvinceRows();
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio confirmado', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5],
        ['Comercio nuevo', 'Calle Dos 456', 'Chaco', 'Ciudad nueva', null, null, -27.5, -59.0],
    ]);
    $mutations = [];
    watchConfirmedProvinceMutations($mutations);

    expect(fn () => (new PuntoVentaImporter)->run($this->confirmedProvinceWorkbook, true, true, [537]))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(confirmedProvinceRows())->toBe($before);
    expect(is_dir($this->confirmedProvinceRoot.'/app/private/puntos-venta-backups'))->toBeFalse();
});

test('confirmed update only mode refuses changes outside the approved province fields and ids', function (string $scenario) {
    confirmedProvincePoint();
    confirmedProvincePoint(['id' => 545, 'nombre' => 'Otro comercio', 'activo' => true]);
    $before = confirmedProvinceRows();
    $approved = ['Comercio confirmado', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5];
    if ($scenario === 'confirmed email') {
        $approved[5] = 'changed-contact@example.test';
        $rows = [$approved];
    } else {
        $rows = [
            $approved,
            ['Otro comercio', 'Calle Uno 123', 'Buenos Aires', 'Ciudad de prueba', null, null, -34.7, -58.6],
        ];
    }
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, $rows);
    $mutations = [];
    watchConfirmedProvinceMutations($mutations);

    expect(fn () => (new PuntoVentaImporter)->run($this->confirmedProvinceWorkbook, true, true, [537]))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(confirmedProvinceRows())->toBe($before);
    expect(is_dir($this->confirmedProvinceRoot.'/app/private/puntos-venta-backups'))->toBeFalse();
})->with(['another id coordinates' => 'other coordinates', 'confirmed id contact field' => 'confirmed email']);

function seedConfirmedProvinceLocalities(array $catalogue): void
{
    if (! Schema::hasTable('localidads')) {
        Schema::create('localidads', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('provincia_id');
        });
    }
    foreach ($catalogue as $province => $cities) {
        $provinceId = DB::table('provincias')->where('name', $province)->value('id');
        if ($provinceId === null) {
            $provinceId = DB::table('provincias')->insertGetId(['name' => $province]);
        }
        foreach ($cities as $city) {
            DB::table('localidads')->insert(['name' => $city, 'provincia_id' => $provinceId]);
        }
    }
}

test('restricted province correction preserves an existing city case variant despite the destination catalogue label', function () {
    seedConfirmedProvinceLocalities(['Santa Fe' => [], 'Salta' => ['Rosario de La Frontera']]);
    $target = confirmedProvincePoint([
        'provincia' => 'Santa Fe', 'localidad' => 'Rosario de la Frontera',
        'latitud' => -25.8, 'longitud' => -64.97,
    ]);
    $before = $target->fresh()->getRawOriginal();
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio confirmado', 'Calle Uno 123', 'Salta', 'Rosario de la Frontera', null, null, -25.8, -64.97],
    ]);
    $importer = new PuntoVentaImporter;

    $plan = $importer->run($this->confirmedProvinceWorkbook, false, true, [537]);

    expect($plan['created'])->toBe(0);
    expect($plan['updated'])->toBe(1);
    expect($plan['province_corrections'])->toBe([['row' => 2, 'id' => 537, 'from' => 'Santa Fe', 'to' => 'Salta']]);
    expect($plan['backup_path'])->toBeNull();
    expect($target->fresh()->getRawOriginal())->toBe($before);

    $result = $importer->run($this->confirmedProvinceWorkbook, true, true, [537]);

    expect($result['updated'])->toBe(1);
    expect($target->fresh()->provincia)->toBe('Salta');
    expect($target->fresh()->localidad)->toBe('Rosario de la Frontera');
    expect(array_diff_key($target->fresh()->getRawOriginal(), ['provincia' => true, 'updated_at' => true]))
        ->toBe(array_diff_key($before, ['provincia' => true, 'updated_at' => true]));
    $after = confirmedProvinceRows();
    $mutations = [];
    watchConfirmedProvinceMutations($mutations);

    $again = $importer->run($this->confirmedProvinceWorkbook, true, true, [537]);

    expect($again['updated'])->toBe(0);
    expect($again['unchanged'])->toBe(1);
    expect($again['province_corrections'])->toBe([]);
    expect($again['backup_path'])->toBeNull();
    expect($mutations)->toBe([]);
    expect(confirmedProvinceRows())->toBe($after);
});

test('restricted mode leaves an unlisted branch city spelling intact while applying an approved province change', function () {
    seedConfirmedProvinceLocalities(['Salta' => ['Rosario de La Frontera']]);
    $target = confirmedProvincePoint();
    $other = confirmedProvincePoint([
        'id' => 545, 'nombre' => 'Otro comercio', 'direccion' => 'Calle Dos 456',
        'provincia' => 'Salta', 'localidad' => 'Rosario de la Frontera',
        'latitud' => -25.8, 'longitud' => -64.97, 'activo' => true,
    ]);
    $otherBefore = $other->fresh()->getRawOriginal();
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio confirmado', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, null, -34.6, -58.5],
        ['Otro comercio', 'Calle Dos 456', 'Salta', 'Rosario de la Frontera', null, null, -25.8, -64.97],
    ]);
    $importer = new PuntoVentaImporter;

    $plan = $importer->run($this->confirmedProvinceWorkbook, false, true, [537]);

    expect($plan['updated'])->toBe(1);
    expect($plan['unchanged'])->toBe(1);

    $result = $importer->run($this->confirmedProvinceWorkbook, true, true, [537]);

    expect($result['created'])->toBe(0);
    expect($result['updated'])->toBe(1);
    expect($result['unchanged'])->toBe(1);
    expect($target->fresh()->provincia)->toBe('Chaco');
    expect($other->fresh()->getRawOriginal())->toBe($otherBefore);
});

test('normal import still canonicalizes existing city labels from the province catalogue', function () {
    seedConfirmedProvinceLocalities(['Salta' => ['Rosario de La Frontera']]);
    $target = confirmedProvincePoint([
        'provincia' => 'Salta', 'localidad' => 'Rosario de la Frontera',
        'latitud' => -25.8, 'longitud' => -64.97,
    ]);
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio confirmado', 'Calle Uno 123', 'Salta', 'Rosario de la Frontera', null, null, -25.8, -64.97],
    ]);

    $result = (new PuntoVentaImporter)->run($this->confirmedProvinceWorkbook, true);

    expect($result['created'])->toBe(0);
    expect($result['updated'])->toBe(1);
    expect($target->fresh()->localidad)->toBe('Rosario de La Frontera');
    expect($target->fresh()->activo)->toBeFalse();
});

test('restricted mode rejects a real city rename instead of silently ignoring its proposed change', function () {
    seedConfirmedProvinceLocalities(['Salta' => ['Rosario de La Frontera']]);
    confirmedProvincePoint([
        'provincia' => 'Salta', 'localidad' => 'Rosario de la Frontera',
        'latitud' => -25.8, 'longitud' => -64.97,
    ]);
    $before = confirmedProvinceRows();
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio confirmado', 'Calle Uno 123', 'Salta', 'Ciudad realmente distinta', null, null, -25.8, -64.97],
    ]);
    $mutations = [];
    watchConfirmedProvinceMutations($mutations);

    try {
        (new PuntoVentaImporter)->run($this->confirmedProvinceWorkbook, true, true, [537]);
        $this->fail('A real city rename must remain visible to the province-only scope guard.');
    } catch (ValidationException $error) {
        $message = implode(' ', $error->errors()['archivo']);
        expect($message)->toContain('ID 537', 'localidad');
        expect($message)->not->toContain('Ciudad realmente distinta');
    }
    expect($mutations)->toBe([]);
    expect(confirmedProvinceRows())->toBe($before);
    expect(is_dir($this->confirmedProvinceRoot.'/app/private/puntos-venta-backups'))->toBeFalse();
});

test('province-only scope errors identify the id and field without disclosing changed contact values', function () {
    confirmedProvincePoint();
    $before = confirmedProvinceRows();
    $sensitiveEmail = 'PRIVATE-CORRECTION-CANARY@example.test';
    writeConfirmedProvinceWorkbook($this->confirmedProvinceWorkbook, [
        ['Comercio confirmado', 'Calle Uno 123', 'Chaco', 'Ciudad de prueba', null, $sensitiveEmail, -34.6, -58.5],
    ]);
    $mutations = [];
    watchConfirmedProvinceMutations($mutations);

    try {
        (new PuntoVentaImporter)->run($this->confirmedProvinceWorkbook, true, true, [537]);
        $this->fail('Contact changes must not be accepted by a province-only confirmation.');
    } catch (ValidationException $error) {
        $message = implode(' ', $error->errors()['archivo']);
        expect($message)->toContain('ID 537', 'email', 'Esta confirmación solo permite cambiar la provincia');
        expect($message)->not->toContain($sensitiveEmail, 'PRIVATE-CORRECTION-CANARY');
    }
    expect($mutations)->toBe([]);
    expect(confirmedProvinceRows())->toBe($before);
    expect(is_dir($this->confirmedProvinceRoot.'/app/private/puntos-venta-backups'))->toBeFalse();
});
