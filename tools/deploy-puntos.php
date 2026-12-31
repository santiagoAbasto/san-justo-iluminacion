<?php

declare(strict_types=1);
use Illuminate\Validation\Validator;
use PhpOffice\PhpSpreadsheet\IOFactory;

// Standalone deployment helper. Keep the whole bundle outside public_html.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function puntosRelativePath(string $path): bool
{
    return in_array($path, [
        'app/Support/PuntoVentaImporter.php',
        'app/Console/Commands/ImportPuntosVenta.php',
        'app/Http/Controllers/ImportController.php',
    ], true);
}

function puntosTarget(string $root, string $relative): string
{
    if (! puntosRelativePath($relative)) {
        throw new RuntimeException('Ruta no admitida en el paquete.');
    }
    $current = $root;
    foreach (explode('/', $relative) as $part) {
        $current .= '/'.$part;
        if (is_link($current)) {
            throw new RuntimeException('Se detectó un enlace en un archivo de aplicación: '.$relative);
        }
    }

    return $current;
}

function puntosCopy(string $source, string $destination, string $expectedHash, int $permissions = 0644): void
{
    if (! is_dir(dirname($destination)) && ! mkdir(dirname($destination), 0755, true)) {
        throw new RuntimeException('No se pudo crear una carpeta del paquete.');
    }
    $temp = $destination.'.puntos-'.bin2hex(random_bytes(5));
    $handle = fopen($temp, 'x');
    if ($handle === false) {
        throw new RuntimeException('No se pudo preparar un archivo.');
    }
    try {
        $input = fopen($source, 'rb');
        if ($input === false) {
            throw new RuntimeException('No se pudo leer un archivo del paquete.');
        }
        try {
            if (stream_copy_to_stream($input, $handle) !== filesize($source) || ! fflush($handle)) {
                throw new RuntimeException('Copia incompleta.');
            }
        } finally {
            fclose($input);
        }
    } finally {
        fclose($handle);
    }
    if (hash_file('sha256', $temp) !== $expectedHash || ! chmod($temp, $permissions) || ! rename($temp, $destination)) {
        throw new RuntimeException('No se pudo verificar o publicar un archivo.');
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}

$options = getopt('', ['root:', 'apply']);
$applied = [];
$backup = null;
ini_set('display_errors', '0');
try {
    if (PHP_VERSION_ID < 80200) {
        throw new RuntimeException('Se requiere PHP 8.2 o superior.');
    }
    if (empty($options['root'])) {
        throw new RuntimeException('Indicá la ruta del proyecto con --root.');
    }
    $root = realpath((string) $options['root']);
    if ($root === false || ! is_file($root.'/artisan') || ! is_file($root.'/vendor/autoload.php')) {
        throw new RuntimeException('Usá --root=/home/zjuhyozy/San-Justo-Iluminacion para indicar el proyecto.');
    }
    foreach ([$root.'/public', $root.'/storage/app/public', dirname($root).'/public_html', dirname($root).'/www'] as $published) {
        $published = realpath($published);
        if ($published !== false && ($published === __DIR__ || str_starts_with(__DIR__, $published.'/'))) {
            throw new RuntimeException('El paquete debe extraerse fuera de todas las carpetas publicadas.');
        }
    }
    $manifest = json_decode(file_get_contents(__DIR__.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    if (($manifest['version'] ?? null) !== 1 || ($manifest['release'] ?? null) !== 'puntos-venta-20261209' || count($manifest['files'] ?? []) !== 3) {
        throw new RuntimeException('Manifest no válido.');
    }
    if (! hash_equals($manifest['composer_lock_sha256'], hash_file('sha256', $root.'/composer.lock'))) {
        throw new RuntimeException('composer.lock no coincide con la versión probada. No se instaló nada.');
    }
    $loader = require $root.'/vendor/autoload.php';
    if ($loader->isClassMapAuthoritative()) {
        throw new RuntimeException('Composer está en modo classmap-authoritative. Revisar autoload antes de instalar; no se modificó nada.');
    }
    if (! method_exists(IOFactory::class, 'createReaderForFile')
        || ! method_exists(Validator::class, 'validateExtensions')) {
        throw new RuntimeException('La versión instalada no tiene las APIs requeridas para importar Excel. No se modificó nada.');
    }
    if (count(array_unique(array_column($manifest['files'], 'path'))) !== 3) {
        throw new RuntimeException('El paquete contiene rutas repetidas. No se instaló nada.');
    }
    $targets = [];
    foreach ($manifest['files'] as $entry) {
        $relative = $entry['path'];
        $target = puntosTarget($root, $relative);
        $source = puntosTarget(__DIR__.'/payload', $relative);
        if (! is_file($source) || ! hash_equals($entry['sha256'], hash_file('sha256', $source))) {
            throw new RuntimeException('Archivo de paquete alterado o incompleto: '.$relative);
        }
        $actual = is_file($target) ? hash_file('sha256', $target) : null;
        $allowedBefore = is_array($entry['before_sha256']) ? $entry['before_sha256'] : [$entry['before_sha256']];
        if (! in_array($actual, $allowedBefore, true) && $actual !== $entry['sha256']) {
            throw new RuntimeException('Hay cambios de producción no reconocidos; no se sobrescribieron: '.$relative);
        }
        if ($actual !== $entry['sha256']) {
            $targets[] = ['entry' => $entry, 'source' => $source, 'target' => $target, 'before' => $actual];
        }
    }
    echo 'PRECHECK_OK: '.count($manifest['files']).' archivos verificados; '.count($targets)." por instalar.\n";
    if (! isset($options['apply'])) {
        echo "No se modificó la aplicación. Repetí el comando con --apply para instalar.\n";
        exit(0);
    }
    if ($targets === []) {
        echo "ALREADY_INSTALLED: los archivos ya coinciden. No se sobrescribió nada.\n";
        exit(0);
    }
    $backup = dirname($root).'/backup-puntos-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(5));
    if (! mkdir($backup, 0700)) {
        throw new RuntimeException('No se pudo crear el respaldo privado.');
    }
    $originals = [];
    foreach ($targets as $item) {
        $entry = $item['entry'];
        if ($item['before'] !== null) {
            $destination = $backup.'/originals/'.$entry['path'];
            puntosCopy($item['target'], $destination, $item['before'], 0600);
        }
        $originals[] = ['path' => $entry['path'], 'before_sha256' => $item['before'], 'after_sha256' => $entry['sha256']];
    }
    $previousMask = umask(0077);
    try {
        $handle = fopen($backup.'/backup-manifest.json', 'x');
        if ($handle === false) {
            throw new RuntimeException('No se pudo guardar el manifest del respaldo.');
        }
        try {
            $json = json_encode(['root' => $root, 'files' => $originals], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
            if (fwrite($handle, $json) !== strlen($json) || ! fflush($handle)) {
                throw new RuntimeException('El manifest del respaldo quedó incompleto.');
            }
        } finally {
            fclose($handle);
        }
    } finally {
        umask($previousMask);
    }
    echo 'BACKUP: '.$backup.PHP_EOL;
    foreach ($targets as $item) {
        $actual = is_file($item['target']) ? hash_file('sha256', $item['target']) : null;
        if ($actual !== $item['before']) {
            throw new RuntimeException('El archivo cambió durante el respaldo; abortando: '.$item['entry']['path']);
        }
        puntosCopy($item['source'], $item['target'], $item['entry']['sha256']);
        $applied[] = $item;
    }
    echo "INSTALLED: no se ejecutaron migraciones, actualizaciones de paquetes ni cambios de base.\n",
    "Para validar un Excel sin guardar: php artisan puntos:importar /ruta/al/archivo.xlsx\n",
    "Verificar la web; si OPcache web no revalida archivos, solicitar recarga al hosting (CLI opcache_reset no la sustituye).\n";
} catch (Throwable $error) {
    foreach (array_reverse($applied) as $item) {
        if ($item['before'] === null) {
            continue; // New helpers stay inert; do not remove potentially used files.
        }
        try {
            if (hash_file('sha256', $item['target']) === $item['entry']['sha256']) {
                puntosCopy($backup.'/originals/'.$item['entry']['path'], $item['target'], $item['before']);
            }
        } catch (Throwable) {
            fwrite(STDERR, "ROLLBACK_INCOMPLETE: conservar respaldos y revisar antes de continuar.\n");
        }
    }
    fwrite(STDERR, get_class($error) === RuntimeException::class ? $error->getMessage().PHP_EOL : 'DEPLOY_FAILED '.get_class($error).PHP_EOL);
    if ($backup !== null) {
        fwrite(STDERR, 'Respaldo disponible: '.$backup.PHP_EOL);
    }
    exit(1);
}
