<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SanJusto\Maintenance\BuffoloUnifier;

function buffoloUnificationTargetRows(): array
{
    return DB::table('punto_ventas')->whereIn('id', [570, 1004])->orderBy('id')
        ->get()->map(fn ($row) => (array) $row)->all();
}

function buffoloUnificationAllRows(): array
{
    return DB::table('punto_ventas')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
}

function buffoloUnificationStorageSnapshot(string $root): array
{
    $result = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $file) {
        $relative = substr($file->getPathname(), strlen($root) + 1);
        $result[$relative] = $file->isLink() ? ['link' => readlink($file->getPathname())]
            : ($file->isDir() ? ['directory' => true] : ['sha256' => hash_file('sha256', $file->getPathname())]);
    }
    ksort($result);

    return $result;
}

beforeEach(function () {
    expect(config('database.default'))->toBe('sqlite');
    expect(config('database.connections.sqlite.database'))->toBe(':memory:');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');
    require_once base_path('tools/unify-buffolo.php');

    $this->buffoloOriginalStorage = $this->app->storagePath();
    $this->buffoloTemporaryStorage = realpath(sys_get_temp_dir()).'/sanjusto-buffolo-test-'.bin2hex(random_bytes(12));
    mkdir($this->buffoloTemporaryStorage, 0700);
    $this->app->useStoragePath($this->buffoloTemporaryStorage);
    if (! Schema::hasColumn('punto_ventas', 'descripcion')) {
        Schema::table('punto_ventas', function (Blueprint $table) {
            $table->text('descripcion')->nullable();
        });
    }
    $old = [
        'id' => 570, 'nombre' => 'BUFFOLO ELECTRICIDAD', 'direccion' => '9 de July 0235',
        'provincia' => ' ', 'localidad' => 'CIPOLLETTI',
        'latitud' => '-38.93650800', 'longitud' => '-67.99763500',
        'telefono' => null, 'email' => '', 'descripcion' => null, 'activo' => 1,
        'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2025-01-02 03:04:05',
    ];
    $keeper = array_replace($old, [
        'id' => 1004, 'nombre' => 'Buffolo Electricidad', 'direccion' => '9 de Julio 235',
        'provincia' => '', 'localidad' => 'Cipolletti', 'telefono' => '', 'email' => null,
        'descripcion' => '', 'updated_at' => '2025-05-06 07:08:09',
    ]);
    DB::table('punto_ventas')->insert([
        $old, $keeper,
        array_replace($old, ['id' => 2000, 'nombre' => 'Comercio ajeno', 'direccion' => 'Calle Ajena 100']),
    ]);
    $this->buffoloUnifier = new BuffoloUnifier;
});

afterEach(function () {
    if (! isset($this->buffoloTemporaryStorage)) {
        return;
    }
    $this->app->useStoragePath($this->buffoloOriginalStorage);
    $root = $this->buffoloTemporaryStorage;
    if (dirname($root) !== realpath(sys_get_temp_dir()) || is_link($root)
        || ! preg_match('/^sanjusto-buffolo-test-[a-f0-9]{24}$/D', basename($root))) {
        throw new RuntimeException('Refusing cleanup outside this BUFFOLO fixture.');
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

test('BUFFOLO planning changes neither database nor private storage', function () {
    $before = buffoloUnificationAllRows();
    $files = buffoloUnificationStorageSnapshot($this->buffoloTemporaryStorage);

    $result = $this->buffoloUnifier->run();

    expect($result['state'])->toBe('planned');
    expect($result['backup_path'])->toBeNull();
    expect(buffoloUnificationAllRows())->toBe($before);
    expect(buffoloUnificationStorageSnapshot($this->buffoloTemporaryStorage))->toBe($files);
});

test('BUFFOLO unification archives only the old active flag with a private complete backup and is idempotent', function () {
    $before = buffoloUnificationTargetRows();
    $unrelated = (array) DB::table('punto_ventas')->find(2000);

    $result = $this->buffoloUnifier->run(true);

    expect($result['state'])->toBe('unified');
    $after = buffoloUnificationTargetRows();
    expect($after[0]['activo'])->toBe(0);
    expect($after[0]['updated_at'])->not->toBe($before[0]['updated_at']);
    expect(array_diff_key($after[0], ['activo' => true, 'updated_at' => true]))
        ->toBe(array_diff_key($before[0], ['activo' => true, 'updated_at' => true]));
    expect($after[1])->toBe($before[1]);
    expect((array) DB::table('punto_ventas')->find(2000))->toBe($unrelated);
    $path = $result['backup_path'];
    $backup = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    expect($backup['before'])->toBe($before);
    expect($backup['after'])->toBe($after);
    expect($backup['operation'])->toBe('unified');
    expect(realpath(dirname($path)))->toBe(realpath($this->buffoloTemporaryStorage.'/app/private/buffolo-backups'));
    expect(fileperms(dirname($path)) & 0777)->toBe(0700);
    expect(fileperms($path) & 0777)->toBe(0600);
    $files = buffoloUnificationStorageSnapshot($this->buffoloTemporaryStorage);

    $again = $this->buffoloUnifier->run(true);

    expect($again['state'])->toBe('already_unified');
    expect($again['backup_path'])->toBeNull();
    expect(buffoloUnificationTargetRows())->toBe($after);
    expect(buffoloUnificationStorageSnapshot($this->buffoloTemporaryStorage))->toBe($files);
});

test('BUFFOLO identity and data guards refuse changed targets without writing', function (string $change) {
    match ($change) {
        'missing' => DB::table('punto_ventas')->where('id', 570)->delete(),
        'wrong name' => DB::table('punto_ventas')->where('id', 570)->update(['nombre' => 'Otro comercio']),
        'moved' => DB::table('punto_ventas')->where('id', 570)->update(['direccion' => 'Otra Calle 235']),
        'wrong coordinates' => DB::table('punto_ventas')->where('id', 1004)->update(['latitud' => -38.9]),
        'inactive keeper' => DB::table('punto_ventas')->where('id', 1004)->update(['activo' => 0]),
        'unique old contact' => DB::table('punto_ventas')->where('id', 570)->update(['email' => 'old-only@example.test']),
    };
    $before = buffoloUnificationAllRows();
    $files = buffoloUnificationStorageSnapshot($this->buffoloTemporaryStorage);

    expect(fn () => $this->buffoloUnifier->run(true))->toThrow(RuntimeException::class);

    expect(buffoloUnificationAllRows())->toBe($before);
    expect(buffoloUnificationStorageSnapshot($this->buffoloTemporaryStorage))->toBe($files);
})->with(['missing', 'wrong name', 'moved', 'wrong coordinates', 'inactive keeper', 'unique old contact']);

test('BUFFOLO restore reinstates the exact original state while preserving the keeper and other records', function () {
    $before = buffoloUnificationAllRows();
    $unified = $this->buffoloUnifier->run(true);

    $restored = $this->buffoloUnifier->run(true, $unified['backup_path']);

    expect($restored['state'])->toBe('restored');
    expect(buffoloUnificationAllRows())->toBe($before);
    expect(DB::table('punto_ventas')->where('id', 570)->value('activo'))->toBe(1);
    expect(is_file($unified['backup_path']))->toBeTrue();
    expect(is_file($restored['backup_path']))->toBeTrue();
});

test('BUFFOLO restore refuses concurrent changes instead of overwriting newer keeper data', function () {
    $unified = $this->buffoloUnifier->run(true);
    DB::table('punto_ventas')->where('id', 1004)->update(['email' => 'newer-keeper@example.test']);
    $before = buffoloUnificationAllRows();
    $files = buffoloUnificationStorageSnapshot($this->buffoloTemporaryStorage);

    expect(fn () => $this->buffoloUnifier->run(true, $unified['backup_path']))
        ->toThrow(RuntimeException::class);

    expect(buffoloUnificationAllRows())->toBe($before);
    expect(buffoloUnificationStorageSnapshot($this->buffoloTemporaryStorage))->toBe($files);
});

test('BUFFOLO unification refuses a symlink backup directory before changing either record', function () {
    mkdir($this->buffoloTemporaryStorage.'/app/private', 0700, true);
    mkdir($this->buffoloTemporaryStorage.'/other-backups', 0700);
    symlink($this->buffoloTemporaryStorage.'/other-backups', $this->buffoloTemporaryStorage.'/app/private/buffolo-backups');
    $before = buffoloUnificationAllRows();
    $files = buffoloUnificationStorageSnapshot($this->buffoloTemporaryStorage);

    expect(fn () => $this->buffoloUnifier->run(true))->toThrow(RuntimeException::class);

    expect(buffoloUnificationAllRows())->toBe($before);
    expect(buffoloUnificationStorageSnapshot($this->buffoloTemporaryStorage))->toBe($files);
    expect(glob($this->buffoloTemporaryStorage.'/other-backups/*'))->toBe([]);
});

test('BUFFOLO update failures roll back database changes while retaining the verified original backup', function () {
    DB::statement("CREATE TRIGGER reject_buffolo_change BEFORE UPDATE ON punto_ventas WHEN OLD.id = 570 BEGIN SELECT RAISE(ABORT, 'SYNTHETIC_BUFFOLO_FAILURE'); END");
    $before = buffoloUnificationAllRows();

    expect(fn () => $this->buffoloUnifier->run(true))->toThrow(QueryException::class);

    expect(buffoloUnificationAllRows())->toBe($before);
    $backups = glob($this->buffoloTemporaryStorage.'/app/private/buffolo-backups/*.json');
    expect($backups)->toHaveCount(1);
    $saved = json_decode(file_get_contents($backups[0]), true, 512, JSON_THROW_ON_ERROR);
    expect($saved['before'])->toBe(buffoloUnificationTargetRows());
    expect($saved['after'][0]['activo'])->toBe(0);
});
