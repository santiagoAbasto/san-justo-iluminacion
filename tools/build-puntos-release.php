<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$output = $argv[1] ?? '';
if (! str_starts_with($output, '/') || file_exists($output) || ! is_dir(dirname($output))) {
    fwrite(STDERR, "Specify a new absolute bundle directory with an existing parent.\n");
    exit(1);
}
$paths = [
    'app/Support/PuntoVentaImporter.php',
    'app/Console/Commands/ImportPuntosVenta.php',
    'app/Http/Controllers/ImportController.php',
];
$previousFiles = [];
if (isset($argv[2])) {
    if (! str_starts_with($argv[2], '--previous=')) {
        throw new RuntimeException('Expected --previous=/absolute/previous-release.zip');
    }
    $archivePath = substr($argv[2], strlen('--previous='));
    $archive = new ZipArchive;
    if (! is_file($archivePath) || $archive->open($archivePath) !== true) {
        throw new RuntimeException('The previous release archive is unavailable.');
    }
    try {
        $prefixes = array_values(array_filter([
            'sanjusto-importador-puntos-20261209/',
            'sanjusto-importador-coordenadas-20261209/',
            'sanjusto-importador-provincias-20261209/',
            'sanjusto-correcciones-provincias-20261210/',
            'sanjusto-correcciones-provincias-20261210-v2/',
        ], static fn ($prefix) => $archive->locateName($prefix.'manifest.json') !== false));
        if (count($prefixes) !== 1) {
            throw new RuntimeException('The previous release must have exactly one recognized manifest.');
        }
        $prefix = $prefixes[0];
        $previous = json_decode($archive->getFromName($prefix.'manifest.json') ?: '', true, 512, JSON_THROW_ON_ERROR);
        if (($previous['version'] ?? null) !== 1 || ($previous['release'] ?? null) !== 'puntos-venta-20261209'
            || ($previous['composer_lock_sha256'] ?? null) !== hash_file('sha256', $root.'/composer.lock')
            || array_column($previous['files'] ?? [], 'path') !== $paths) {
            throw new RuntimeException('The previous release does not match this application.');
        }
        foreach ($previous['files'] as $entry) {
            $content = $archive->getFromName($prefix.'payload/'.$entry['path']);
            if ($content === false || hash('sha256', $content) !== $entry['sha256']) {
                throw new RuntimeException('The previous release payload is incomplete or changed.');
            }
            $previousFiles[$entry['path']] = $entry['sha256'];
        }
    } finally {
        $archive->close();
    }
}
mkdir($output, 0700);
$entries = [];
foreach ($paths as $relative) {
    $source = $root.'/'.$relative;
    if (! is_file($source) || is_link($source)) {
        throw new RuntimeException('Missing source: '.$relative);
    }
    $pipes = [];
    $process = proc_open(['git', '-c', 'core.fsmonitor=false', 'show', '051f11b478f2c479f4344327f0313ce83490731c:'.$relative], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root);
    if (! is_resource($process)) {
        throw new RuntimeException('Cannot read baseline.');
    }
    fclose($pipes[0]);
    $before = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    $beforeHash = null;
    if ($status === 0) {
        $beforeHash = hash('sha256', $before);
        if ($relative === 'app/Http/Controllers/ImportController.php') {
            // Admit only the two byte-exact line-ending variants of the known source.
            $lf = str_replace("\r\n", "\n", $before);
            $beforeHash = array_values(array_unique([hash('sha256', $lf), hash('sha256', str_replace("\n", "\r\n", $lf))]));
        }
    }
    if ($previousFiles !== []) {
        // Upgrades use the verified prior payload, not HEAD for uncommitted helpers.
        $beforeHash = $previousFiles[$relative];
    }
    $destination = $output.'/payload/'.$relative;
    if (! is_dir(dirname($destination))) {
        mkdir(dirname($destination), 0755, true);
    }
    copy($source, $destination);
    $entries[] = ['path' => $relative, 'sha256' => hash_file('sha256', $source), 'before_sha256' => $beforeHash];
}
$manifest = ['version' => 1, 'release' => 'puntos-venta-20261209', 'composer_lock_sha256' => hash_file('sha256', $root.'/composer.lock'), 'files' => $entries];
if ($previousFiles !== []) {
    $manifest['upgrade'] = $prefix === 'sanjusto-importador-puntos-20261209/'
        ? 'coordenadas-en-una-celda' : 'correcciones-de-provincia';
}
file_put_contents($output.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
file_put_contents($output.'/ARCHIVOS.txt', implode(PHP_EOL, $paths).PHP_EOL);
copy(__DIR__.'/deploy-puntos.php', $output.'/deploy-puntos.php');
echo 'BUILT '.count($entries).' application files: '.$output.PHP_EOL;
