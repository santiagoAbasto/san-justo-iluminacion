<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$output = $argv[1] ?? '';
$logoOverlay = in_array('--logo-overlay', $argv, true);
if (! str_starts_with($output, '/') || file_exists($output) || ! is_dir(dirname($output))) {
    fwrite(STDERR, "Specify a new absolute bundle directory with an existing parent.\n");
    exit(1);
}

// Exact allowlist. Do not include unrelated, pre-existing catalog changes.
$paths = [
    'app/Support/SecurityAudit.php',
    'app/Support/MediaUploadRules.php',
    'app/Support/IncidentContainment.php',
    'app/Support/OrderAccess.php',
    'app/Http/Middleware/AuthenticateAdminSession.php',
    'app/Http/Middleware/PrivadaMiddleware.php',
    'app/Console/Commands/ContainSecurityIncident.php',
    'app/Http/Controllers/AdminAuthController.php',
    'app/Http/Controllers/AdminController.php',
    'app/Http/Controllers/Auth/AuthenticatedSessionController.php',
    'app/Http/Controllers/Auth/RegisteredUserController.php',
    'app/Http/Controllers/BannerPortadaController.php',
    'app/Http/Controllers/CartController.php',
    'app/Http/Controllers/ComercioExteriorController.php',
    'app/Http/Controllers/LogosController.php',
    'app/Http/Controllers/NosotrosController.php',
    'app/Http/Controllers/PedidoController.php',
    'app/Http/Controllers/PedidoProductoController.php',
    'app/Http/Controllers/PrivadaController.php',
    'app/Http/Controllers/SendPedidoController.php',
    'app/Http/Controllers/TrabajaConNosotrosController.php',
    'resources/views/empresa.blade.php',
    'routes/admin_auth.php',
    'routes/web.php',
];
if ($logoOverlay) {
    // Keep the original 24 deployed files byte-identical; append only new code.
    array_splice($paths, 4, 0, ['app/Support/RestoreIncidentLogo.php']);
    array_splice($paths, 8, 0, ['app/Console/Commands/RestoreIncidentLogo.php']);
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
    $destination = $output.'/payload/'.$relative;
    if (! is_dir(dirname($destination))) {
        mkdir(dirname($destination), 0755, true);
    }
    copy($source, $destination);
    $entries[] = ['path' => $relative, 'sha256' => hash_file('sha256', $source), 'before_sha256' => $status === 0 ? hash('sha256', $before) : null];
}
$manifest = ['version' => 1, 'release' => $logoOverlay ? 'logo-recovery-20261202' : 'security-20261202', 'composer_lock_sha256' => hash_file('sha256', $root.'/composer.lock'), 'files' => $entries];
file_put_contents($output.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL);
file_put_contents($output.'/ARCHIVOS.txt', implode(PHP_EOL, $paths).PHP_EOL);
copy(__DIR__.'/deploy-security.php', $output.'/deploy-security.php');
copy(__DIR__.'/security-diagnostic.php', $output.'/security-diagnostic.php');
if ($logoOverlay) {
    $original = $root.'/resources/images/logos/logo principal.png';
    if (! is_file($original) || hash_file('sha256', $original) !== 'c15dd295cbfbe54eb36165958dc9cc225b6ba30fe9f3e96cf0b970ee3b3216ab') {
        throw new RuntimeException('The original brand image does not match its verified hash.');
    }
    mkdir($output.'/originales', 0755);
    copy($original, $output.'/originales/logo-principal-original.png');
}
echo 'BUILT '.count($entries).' application files: '.$output.PHP_EOL;
