<?php

declare(strict_types=1);

namespace SanJusto\Maintenance;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

// Upload outside public_html. This tool never handles HTTP requests.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class BuffoloUnifier
{
    private const OLD_ID = 570;
    private const KEEP_ID = 1004;

    public function run(bool $apply = false, ?string $restore = null): array
    {
        $connection = DB::connection();
        if ($apply && $connection->getDriverName() === 'mysql') {
            $table = $connection->getTablePrefix().'punto_ventas';
            $engine = $connection->selectOne('SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]);
            if (strtolower((string) ($engine->engine ?? '')) !== 'innodb') {
                throw new RuntimeException('La tabla debe usar InnoDB para garantizar la transacción. No se modificó nada.');
            }
        } elseif ($apply && $connection->getDriverName() !== 'sqlite') {
            throw new RuntimeException('Motor de base de datos no verificado. No se modificó nada.');
        }

        return $connection->transaction(function () use ($apply, $restore): array {
            $query = DB::table('punto_ventas')->whereIn('id', [self::OLD_ID, self::KEEP_ID])->orderBy('id');
            $rows = ($apply ? $query->lockForUpdate() : $query)->get()->map(fn ($row) => (array) $row)->all();
            $this->validate($rows);
            $before = $rows;
            $after = $rows;
            $backup = null;
            $state = 'unified';

            if ($restore !== null) {
                $saved = $this->loadBackup($restore);
                if ($this->same($rows, $saved['before'])) {
                    return $this->summary('already_restored', null);
                }
                if (! $this->same($rows, $saved['after'])) {
                    throw new RuntimeException('Las fichas cambiaron después de la unificación. Restauración cancelada sin cambios.');
                }
                $after = $saved['before'];
                $state = 'restored';
            } else {
                if (! $this->active($rows[0]['activo'])) {
                    return $this->summary('already_unified', null);
                }
                $after[0]['activo'] = 0;
                $after[0]['updated_at'] = now()->format('Y-m-d H:i:s');
            }

            if (! $apply) {
                return $this->summary($restore === null ? 'planned' : 'restore_planned', null);
            }
            // Save and verify both complete records BEFORE the only SQL update.
            $backup = $this->saveBackup($before, $after, $state);
            $changed = DB::table('punto_ventas')->where('id', self::OLD_ID)->update([
                'activo' => $after[0]['activo'],
                'updated_at' => $after[0]['updated_at'],
            ]);
            $actual = DB::table('punto_ventas')->whereIn('id', [self::OLD_ID, self::KEEP_ID])->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
            if ($changed !== 1 || ! $this->same($actual, $after)) {
                throw new RuntimeException('La verificación final falló; la transacción se revierte.');
            }

            return $this->summary($state, $backup);
        });
    }

    private function summary(string $state, ?string $backup): array
    {
        return ['state' => $state, 'keep_id' => self::KEEP_ID, 'keep_address' => '9 de Julio 235', 'archive_id' => self::OLD_ID, 'backup_path' => $backup];
    }

    private function active(mixed $value): bool
    {
        if (! in_array($value, [true, false, 0, 1, '0', '1'], true)) {
            throw new RuntimeException('Estado activo inesperado. No se modificó nada.');
        }

        return (bool) $value;
    }

    private function validate(array $rows): void
    {
        if (count($rows) !== 2) {
            throw new RuntimeException('No se encontraron exactamente las fichas 570 y 1004. No se modificó nada.');
        }
        foreach ($rows as $index => $row) {
            $id = $index === 0 ? self::OLD_ID : self::KEEP_ID;
            $address = $index === 0 ? '9 de July 0235' : '9 de Julio 235';
            foreach (['id', 'nombre', 'direccion', 'provincia', 'localidad', 'latitud', 'longitud', 'activo', 'updated_at'] as $field) {
                if (! array_key_exists($field, $row)) {
                    throw new RuntimeException('Falta un campo requerido. No se modificó nada.');
                }
            }
            if ((string) $row['id'] !== (string) $id
                || strtolower(trim((string) $row['nombre'])) !== 'buffolo electricidad'
                || trim((string) $row['direccion']) !== $address
                || strtolower(trim((string) $row['localidad'])) !== 'cipolletti'
                || ! is_numeric($row['latitud']) || ! is_numeric($row['longitud'])
                || number_format((float) $row['latitud'], 8, '.', '') !== '-38.93650800'
                || number_format((float) $row['longitud'], 8, '.', '') !== '-67.99763500') {
                throw new RuntimeException('La identidad o ubicación de BUFFOLO cambió. No se modificó nada.');
            }
            $this->active($row['activo']);
        }
        if (! $this->active($rows[1]['activo'])) {
            throw new RuntimeException('La ficha que se debe conservar no está activa. No se modificó nada.');
        }
        foreach (['telefono', 'email', 'descripcion', 'provincia'] as $field) {
            $old = trim((string) ($rows[0][$field] ?? ''));
            $keep = trim((string) ($rows[1][$field] ?? ''));
            if ($old !== '' && $old !== $keep) {
                throw new RuntimeException('La ficha antigua tiene datos distintos que requieren revisión: '.$field.'. No se modificó nada.');
            }
        }
    }

    private function same(array $first, array $second): bool
    {
        $canonical = static function (array $rows): array {
            return array_map(static function (array $row): array {
                ksort($row);
                return array_map(static fn ($value) => $value === null ? null : (string) $value, $row);
            }, $rows);
        };

        return $canonical($first) === $canonical($second);
    }

    private function backupDirectory(): string
    {
        $root = realpath(storage_path());
        if ($root === false) {
            throw new RuntimeException('No se pudo acceder al almacenamiento privado.');
        }
        $directory = $root.'/app/private/buffolo-backups';
        foreach ([public_path(), config('filesystems.disks.public.root'), dirname(base_path()).'/public_html', dirname(base_path()).'/www'] as $published) {
            $published = is_string($published) ? realpath($published) : false;
            if ($published !== false && ($directory === $published || str_starts_with($directory, $published.'/'))) {
                throw new RuntimeException('El respaldo no puede guardarse en una carpeta pública.');
            }
        }
        $current = $root;
        foreach (['app', 'private', 'buffolo-backups'] as $part) {
            $current .= '/'.$part;
            if (is_link($current) || (! is_dir($current) && ! mkdir($current, 0700))) {
                throw new RuntimeException('Carpeta de respaldo insegura o no disponible.');
            }
        }
        if ((fileperms($directory) & 0077) !== 0) {
            throw new RuntimeException('El respaldo requiere carpeta privada con permisos 700.');
        }

        return $directory;
    }

    private function saveBackup(array $before, array $after, string $operation): string
    {
        $directory = $this->backupDirectory();
        $json = json_encode(['version' => 1, 'operation' => $operation, 'recorded_at_utc' => gmdate('c'), 'table' => 'punto_ventas', 'before' => $before, 'after' => $after], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
        $path = $directory.'/buffolo-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(8)).'.json';
        $mask = umask(0077);
        try {
            $handle = fopen($path, 'x');
            if ($handle === false) {
                throw new RuntimeException('No se pudo crear el respaldo.');
            }
            try {
                if (! chmod($path, 0600) || fwrite($handle, $json) !== strlen($json) || ! fflush($handle)) {
                    throw new RuntimeException('El respaldo quedó incompleto. No se modificó nada.');
                }
            } finally {
                fclose($handle);
            }
        } finally {
            umask($mask);
        }
        if (! hash_equals(hash('sha256', $json), (string) hash_file('sha256', $path))) {
            throw new RuntimeException('No se pudo verificar el respaldo. No se modificó nada.');
        }

        return $path;
    }

    private function loadBackup(string $path): array
    {
        $directory = $this->backupDirectory();
        if (is_link($path) || dirname($path) !== $directory || ! is_file($path)
            || ! preg_match('/^buffolo-\d{8}-\d{6}-[a-f0-9]{16}\.json$/D', basename($path))
            || (fileperms($path) & 0077) !== 0 || filesize($path) > 1048576) {
            throw new RuntimeException('Seleccioná el respaldo privado generado por esta herramienta.');
        }
        $saved = json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        if (($saved['version'] ?? null) !== 1 || ($saved['table'] ?? null) !== 'punto_ventas' || ($saved['operation'] ?? null) !== 'unified'
            || ! is_array($saved['before'] ?? null) || ! is_array($saved['after'] ?? null)) {
            throw new RuntimeException('Formato de respaldo no válido para restaurar.');
        }
        $this->validate($saved['before']);
        $this->validate($saved['after']);
        $expected = $saved['before'];
        $expected[0]['activo'] = 0;
        $expected[0]['updated_at'] = $saved['after'][0]['updated_at'];
        if (! $this->active($saved['before'][0]['activo']) || $this->active($saved['after'][0]['activo']) || ! $this->same($expected, $saved['after'])) {
            throw new RuntimeException('El respaldo no corresponde a esta unificación.');
        }

        return $saved;
    }
}

// Requiring the file in isolated tests defines the helper without bootstrapping.
if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}

ini_set('display_errors', '0');
try {
    $options = getopt('', ['root:', 'apply', 'yes', 'restore:']);
    if (PHP_VERSION_ID < 80200 || empty($options['root'])) {
        throw new RuntimeException('Usá PHP 8.2+ e indicá --root=/home/zjuhyozy/San-Justo-Iluminacion.');
    }
    $root = realpath((string) $options['root']);
    if ($root === false || ! is_file($root.'/artisan') || ! is_file($root.'/bootstrap/app.php') || ! is_file($root.'/vendor/autoload.php')) {
        throw new RuntimeException('No se encontró el proyecto Laravel indicado.');
    }
    foreach ([$root.'/public', $root.'/storage/app/public', dirname($root).'/public_html', dirname($root).'/www'] as $published) {
        $published = realpath($published);
        if ($published !== false && (__DIR__ === $published || str_starts_with(__DIR__, $published.'/'))) {
            throw new RuntimeException('Subí esta herramienta fuera de las carpetas públicas.');
        }
    }
    $apply = array_key_exists('apply', $options);
    if ($apply && ! array_key_exists('yes', $options)) {
        throw new RuntimeException('Para confirmar la modificación, usá --apply --yes.');
    }
    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $result = (new BuffoloUnifier)->run($apply, $options['restore'] ?? null);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
    echo $apply ? 'OPERACION_OK'.PHP_EOL : 'VALIDACION_OK: no se modificaron datos. Repetir con --apply --yes para aplicar.'.PHP_EOL;
} catch (Throwable $error) {
    $message = $error instanceof RuntimeException && ! $error instanceof \PDOException ? $error->getMessage() : 'Error de verificación o base de datos. No se confirmó ningún cambio.';
    fwrite(STDERR, 'OPERACION_RECHAZADA: '.$message.PHP_EOL);
    exit(1);
}
