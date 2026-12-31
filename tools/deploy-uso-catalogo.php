<?php

declare(strict_types=1);

// Instala únicamente el controlador del catálogo incluido en este paquete.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$relativePath = 'app/Http/Controllers/ProductoController.php';
$options = getopt('', ['root:', 'apply']);
$temporaryFile = null;

try {
    if (PHP_VERSION_ID < 80200) {
        throw new RuntimeException('Se requiere PHP 8.2 o superior.');
    }

    $root = realpath((string) ($options['root'] ?? ''));
    if ($root === false || ! is_file($root.'/artisan')) {
        throw new RuntimeException('Indicá la aplicación Laravel con --root=/home/zjuhyozy/San-Justo-Iluminacion.');
    }

    foreach ([$root, $root.'/public', dirname($root).'/public_html', dirname($root).'/www'] as $published) {
        $published = realpath($published);
        if ($published !== false && (__DIR__ === $published || str_starts_with(__DIR__, $published.'/'))) {
            throw new RuntimeException('Extraé el paquete fuera de la aplicación y de las carpetas públicas.');
        }
    }

    $manifest = json_decode((string) file_get_contents(__DIR__.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['version'] ?? null) !== 1 || ($manifest['path'] ?? null) !== $relativePath) {
        throw new RuntimeException('Manifest del paquete no válido.');
    }
    $beforeHash = $manifest['before_sha256'] ?? null;
    $afterHash = $manifest['after_sha256'] ?? null;
    foreach ([$beforeHash, $afterHash] as $hash) {
        if (! is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1) {
            throw new RuntimeException('Hashes del paquete no válidos.');
        }
    }

    $source = __DIR__.'/payload/'.$relativePath;
    $target = $root.'/'.$relativePath;
    foreach ([$root.'/app', $root.'/app/Http', $root.'/app/Http/Controllers', $target, $source] as $path) {
        if (is_link($path)) {
            throw new RuntimeException('Hay un enlace simbólico en un archivo necesario; no se modificó nada.');
        }
    }
    if (! is_file($source) || ! is_file($target) || ! hash_equals($afterHash, (string) hash_file('sha256', $source))) {
        throw new RuntimeException('Falta un archivo del paquete o su contenido no coincide.');
    }

    $currentHash = hash_file('sha256', $target);
    if (hash_equals($afterHash, (string) $currentHash)) {
        echo "ALREADY_INSTALLED: el controlador ya coincide; no se modificó nada.\n";
        exit(0);
    }
    if (! hash_equals($beforeHash, (string) $currentHash)) {
        throw new RuntimeException('PRECHECK_ABORT: el controlador de producción tiene otros cambios. No se sobrescribió. SHA256 actual: '.$currentHash);
    }

    echo "PRECHECK_OK: 1 archivo verificado; 1 por instalar.\n";
    if (! isset($options['apply'])) {
        echo "No se modificó la aplicación. Repetí con --apply para instalar.\n";
        exit(0);
    }

    $backupParent = $root.'/storage/app/private/deploy-backups';
    foreach ([$root.'/storage', $root.'/storage/app', $root.'/storage/app/private', $backupParent] as $path) {
        if (is_link($path)) {
            throw new RuntimeException('La ruta de respaldos contiene un enlace simbólico; no se modificó nada.');
        }
        if (! is_dir($path) && ! mkdir($path, 0700)) {
            throw new RuntimeException('No se pudo preparar el directorio de respaldos.');
        }
    }
    $backup = $backupParent.'/ProductoController-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(5)).'.php';
    if (! copy($target, $backup) || ! chmod($backup, 0600) || ! hash_equals($beforeHash, (string) hash_file('sha256', $backup))) {
        throw new RuntimeException('No se pudo verificar el respaldo; no se instaló nada.');
    }
    echo 'BACKUP: '.$backup.PHP_EOL;

    $temporaryFile = $target.'.catalogo-'.bin2hex(random_bytes(5));
    $mode = fileperms($target) & 0777;
    if (! copy($source, $temporaryFile)
        || ! chmod($temporaryFile, $mode)
        || ! hash_equals($afterHash, (string) hash_file('sha256', $temporaryFile))
        || ! hash_equals($beforeHash, (string) hash_file('sha256', $target))
        || ! rename($temporaryFile, $target)) {
        throw new RuntimeException('No se pudo publicar el controlador; el respaldo quedó disponible.');
    }
    $temporaryFile = null;
    echo "INSTALLED: filtro de Uso corregido. No se modificaron datos, migraciones ni paquetes.\n";
} catch (Throwable $error) {
    if ($temporaryFile !== null && is_file($temporaryFile)) {
        unlink($temporaryFile);
    }
    fwrite(STDERR, $error instanceof RuntimeException ? $error->getMessage().PHP_EOL : 'DEPLOY_FAILED: '.get_class($error).PHP_EOL);
    exit(1);
}
