<?php

use App\Models\PuntoVenta;
use App\Support\PuntoVentaImporter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function writeCombinedPuntoVentaWorkbook(string $path, array $rows, string $headerMode = 'legacy', array $formats = [], bool $formattedTail = false): void
{
    $headers = ['Nombre', 'Dirección', 'Provincia', 'Ciudad', 'Teléfono', 'Mail'];
    $headers = match ($headerMode) {
        'combined-seven' => [...$headers, 'Coordenadas'],
        'combined-longitude' => [...$headers, 'Coordenadas', 'Longitud'],
        default => [...$headers, 'Latitud', 'Longitud'],
    };
    $workbook = new Spreadsheet;
    $sheet = $workbook->getActiveSheet();
    $sheet->setTitle('Hoja 1');
    $sheet->fromArray([$headers, ...$rows], null, 'A1', true);
    foreach ($formats as $coordinate => $format) {
        $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode($format);
    }
    if ($formattedTail) {
        $sheet->getStyle('A1000:H1000')->getFont()->setBold(true);
    }
    (new Xlsx($workbook))->save($path);
    $workbook->disconnectWorksheets();
}

beforeEach(function () {
    expect(config('database.default'))->toBe('sqlite');
    expect(config('database.connections.sqlite.database'))->toBe(':memory:');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');
    $this->combinedCoordinatesStorage = $this->app->storagePath();
    $this->combinedCoordinatesRoot = realpath(sys_get_temp_dir()).'/sanjusto-combined-puntos-'.bin2hex(random_bytes(12));
    mkdir($this->combinedCoordinatesRoot, 0700);
    $this->app->useStoragePath($this->combinedCoordinatesRoot);
    $this->combinedCoordinatesWorkbook = $this->combinedCoordinatesRoot.'/input.xlsx';
});

afterEach(function () {
    if (! isset($this->combinedCoordinatesRoot)) {
        return;
    }
    $this->app->useStoragePath($this->combinedCoordinatesStorage);
    $root = $this->combinedCoordinatesRoot;
    if (dirname($root) !== realpath(sys_get_temp_dir())
        || ! preg_match('/^sanjusto-combined-puntos-[a-f0-9]{24}$/D', basename($root))
        || is_link($root)) {
        throw new RuntimeException('Refusing cleanup outside this combined coordinate fixture.');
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

test('combined coordinate headers accept a single pair and skip a formatted blank tail', function (string $headerMode) {
    writeCombinedPuntoVentaWorkbook($this->combinedCoordinatesWorkbook, [
        ['Comercio combinado', 'Calle Uno 123', 'Buenos Aires', 'Villa Gesell', null, null, '-37.2460768, -56.97012496'],
    ], $headerMode, formattedTail: true);

    $result = (new PuntoVentaImporter)->run($this->combinedCoordinatesWorkbook, true);

    expect($result['created'])->toBe(1);
    expect($result['blank_rows'])->toBe(998);
    expect(PuntoVenta::count())->toBe(1);
    expect(PuntoVenta::firstOrFail()->latitud)->toBe('-37.24607680');
    expect(PuntoVenta::firstOrFail()->longitud)->toBe('-56.97012496');
})->with(['seven columns' => 'combined-seven', 'optional longitude header' => 'combined-longitude']);

test('legacy headers accept mixed raw numeric legacy integer and combined pair rows', function () {
    writeCombinedPuntoVentaWorkbook($this->combinedCoordinatesWorkbook, [
        ['Comercio numérico', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -34.123456789, -58.987654321],
        ['Comercio histórico', 'Calle Dos 456', 'Chubut', 'Puerto Madryn', null, null, -42767033, -65129427],
        ['Comercio combinado', 'Calle Tres 789', 'Buenos Aires', 'Villa Gesell', null, null, ' -37.2460768 , -56.97012496 ', null],
    ], formats: ['G2' => '0.00', 'H2' => '0.00', 'G3' => '#,##0', 'H3' => '#,##0']);

    $result = (new PuntoVentaImporter)->run($this->combinedCoordinatesWorkbook, true);

    expect($result['created'])->toBe(3);
    $numeric = PuntoVenta::where('nombre', 'Comercio numérico')->firstOrFail();
    expect([$numeric->latitud, $numeric->longitud])->toBe(['-34.12345679', '-58.98765432']);
    $legacy = PuntoVenta::where('nombre', 'Comercio histórico')->firstOrFail();
    expect([$legacy->latitud, $legacy->longitud])->toBe(['-42.76703300', '-65.12942700']);
    $combined = PuntoVenta::where('nombre', 'Comercio combinado')->firstOrFail();
    expect([$combined->latitud, $combined->longitud])->toBe(['-37.24607680', '-56.97012496']);
});

test('combined coordinate input rejects malformed nonfinite or out of range pairs before SQL writes', function (string $pair) {
    writeCombinedPuntoVentaWorkbook($this->combinedCoordinatesWorkbook, [
        ['Comercio inválido', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, $pair],
    ], 'combined-seven');
    $mutations = [];
    DB::listen(function (QueryExecuted $query) use (&$mutations) {
        if (preg_match('/^\s*(?:insert|update|delete|replace)\b/i', $query->sql)) {
            $mutations[] = true;
        }
    });

    expect(fn () => (new PuntoVentaImporter)->run($this->combinedCoordinatesWorkbook, true))
        ->toThrow(ValidationException::class);

    expect($mutations)->toBe([]);
    expect(PuntoVenta::count())->toBe(0);
})->with([
    'missing longitude' => '-37.2460768',
    'empty longitude' => '-37.2460768,',
    'missing latitude' => ', -56.97012496',
    'three values' => '-37.24, -56.97, -57.01',
    'map URL' => 'https://maps.example.test/?q=-37.24,-56.97',
    'not a number' => 'NaN, -56.97',
    'infinite latitude' => 'INF, -56.97',
    'infinite longitude' => '-37.24, -INF',
    'overflowing scientific notation' => '1e309, -56.97',
    'latitude outside range' => '-91.0, -56.97',
    'longitude outside range' => '-37.24, -181.0',
    'reversed values must not be swapped' => '-120.0, -35.0',
]);

test('a coordinate pair plus a nonblank longitude column is rejected even if the longitude agrees', function (string $headerMode) {
    writeCombinedPuntoVentaWorkbook($this->combinedCoordinatesWorkbook, [
        ['Comercio ambiguo', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, '-37.2460768, -56.97012496', -56.97012496],
    ], $headerMode);
    $mutations = [];
    DB::listen(function (QueryExecuted $query) use (&$mutations) {
        if (preg_match('/^\s*(?:insert|update|delete|replace)\b/i', $query->sql)) {
            $mutations[] = true;
        }
    });

    expect(fn () => (new PuntoVentaImporter)->run($this->combinedCoordinatesWorkbook, true))
        ->toThrow(ValidationException::class);
    expect($mutations)->toBe([]);
    expect(PuntoVenta::count())->toBe(0);
})->with(['old latitude header' => 'legacy', 'declared combined header' => 'combined-longitude']);

test('a declared combined coordinate column never silently falls back to separate scalar columns', function () {
    writeCombinedPuntoVentaWorkbook($this->combinedCoordinatesWorkbook, [
        ['Comercio ambiguo', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, -37.2460768, -56.97012496],
    ], 'combined-longitude');

    expect(fn () => (new PuntoVentaImporter)->run($this->combinedCoordinatesWorkbook, true))
        ->toThrow(ValidationException::class);
    expect(PuntoVenta::count())->toBe(0);
});

test('legacy decimal comma values remain separate coordinates when longitude is present', function () {
    writeCombinedPuntoVentaWorkbook($this->combinedCoordinatesWorkbook, [
        ['Comercio decimal coma', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, '-37,246', '-56,97'],
    ]);

    (new PuntoVentaImporter)->run($this->combinedCoordinatesWorkbook, true);

    expect(PuntoVenta::firstOrFail()->latitud)->toBe('-37.24600000');
    expect(PuntoVenta::firstOrFail()->longitud)->toBe('-56.97000000');
});

test('an ambiguous legacy decimal comma latitude without longitude is not guessed as a coordinate pair', function () {
    writeCombinedPuntoVentaWorkbook($this->combinedCoordinatesWorkbook, [
        ['Comercio ambiguo', 'Calle Uno 123', 'Buenos Aires', 'San Justo', null, null, '-37,24', null],
    ]);

    expect(fn () => (new PuntoVentaImporter)->run($this->combinedCoordinatesWorkbook, true))
        ->toThrow(ValidationException::class);
    expect(PuntoVenta::count())->toBe(0);
});

test('identical separate and combined representations deduplicate and reimport without touching the branch', function () {
    $row = ['Comercio equivalente', 'Calle Uno 123', 'Buenos Aires', 'Villa Gesell', null, null, -37.2460768, -56.97012496];
    $combined = $row;
    $combined[6] = '-37.2460768, -56.97012496';
    $combined[7] = null;
    writeCombinedPuntoVentaWorkbook($this->combinedCoordinatesWorkbook, [$row, $combined]);
    $importer = new PuntoVentaImporter;

    $first = $importer->run($this->combinedCoordinatesWorkbook, true);

    expect($first['created'])->toBe(1);
    expect($first['duplicate_rows'])->toBe(1);
    $before = DB::table('punto_ventas')->get()->all();
    $mutations = [];
    DB::listen(function (QueryExecuted $query) use (&$mutations) {
        if (preg_match('/^\s*(?:insert|update|delete|replace)\b/i', $query->sql)) {
            $mutations[] = true;
        }
    });

    $second = $importer->run($this->combinedCoordinatesWorkbook, true);

    expect($second['created'])->toBe(0);
    expect($second['updated'])->toBe(0);
    expect($second['unchanged'])->toBe(1);
    expect($second['duplicate_rows'])->toBe(1);
    expect($second['backup_path'])->toBeNull();
    expect($mutations)->toBe([]);
    expect(DB::table('punto_ventas')->get()->all())->toEqual($before);
});

test('a later conflicting pair rejects the complete import before updating the earlier branch', function () {
    PuntoVenta::create([
        'nombre' => 'Comercio conflictivo', 'direccion' => 'Calle Uno 123',
        'provincia' => 'Buenos Aires', 'localidad' => 'Villa Gesell',
        'latitud' => -34.6, 'longitud' => -58.5, 'activo' => true,
    ]);
    $before = DB::table('punto_ventas')->get()->all();
    writeCombinedPuntoVentaWorkbook($this->combinedCoordinatesWorkbook, [
        ['Comercio conflictivo', 'Calle Uno 123', 'Buenos Aires', 'Villa Gesell', null, null, -37.2460768, -56.97012496],
        ['Comercio conflictivo', 'Calle Uno 123', 'Buenos Aires', 'Villa Gesell', null, null, '-38.0, -57.0', null],
    ]);
    $mutations = [];
    DB::listen(function (QueryExecuted $query) use (&$mutations) {
        if (preg_match('/^\s*(?:insert|update|delete|replace)\b/i', $query->sql)) {
            $mutations[] = true;
        }
    });

    try {
        (new PuntoVentaImporter)->run($this->combinedCoordinatesWorkbook, true);
        $this->fail('Conflicting representations must reject the full import.');
    } catch (ValidationException $error) {
        expect(implode(' ', $error->errors()['archivo']))->toContain('2', '3');
    }
    expect($mutations)->toBe([]);
    expect(DB::table('punto_ventas')->get()->all())->toEqual($before);
});

test('combined coordinates accept nonbreaking browser whitespace and balanced parentheses', function () {
    writeCombinedPuntoVentaWorkbook($this->combinedCoordinatesWorkbook, [
        ['Comercio copiado', 'Calle Uno 123', 'Buenos Aires', 'Villa Gesell', null, null, "( -37.2460768,\u{00A0}-56.97012496 )", null],
    ]);

    (new PuntoVentaImporter)->run($this->combinedCoordinatesWorkbook, true);

    expect(PuntoVenta::count())->toBe(1);
    expect(PuntoVenta::firstOrFail()->latitud)->toBe('-37.24607680');
    expect(PuntoVenta::firstOrFail()->longitud)->toBe('-56.97012496');
});
