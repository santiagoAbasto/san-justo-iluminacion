<?php

declare(strict_types=1);

namespace SanJusto\Diagnostics;

/**
 * Diagnóstico acotado de San Justo. PHP 8.2+, solo CLI, sin dependencias nuevas.
 * Subir FUERA de public_html y storage/app/public. No importa un dump de la BD.
 * --include-admin-names agrega los nombres actuales de las cuentas administrativas.
 * --output exige un JSON NUEVO en una carpeta privada; nunca sobrescribe archivos.
 * --no-db omite también el bootstrap de Laravel (análisis estático y archivos).
 * No repara, instala, migra, borra, rota claves ni ejecuta solicitudes HTTP.
 */

use DateTimeImmutable;
use DateTimeZone;
use FilesystemIterator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Throwable;

// CLI only: never expose the report or session inspection through HTTP.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

final class SecurityDiagnostic
{
    private const KNOWN_INCIDENT_BYTES = 3941;

    private const KNOWN_INCIDENT_SHA256 = '7c3d0fb4cb33a7d23d302c256d286761e9271e7a2fdba65ecd8b9b8bc5b23108';

    private static function unserializeSafely(string $value): mixed
    {
        set_error_handler(static fn (): bool => true, E_WARNING | E_NOTICE | E_DEPRECATED);
        try {
            return unserialize($value, ['allowed_classes' => false, 'max_depth' => 64]);
        } finally {
            restore_error_handler();
        }
    }

    public static function decodeSessionPayload(string $payload, bool $encrypted = false, string $serialization = 'php', ?callable $decrypt = null): ?array
    {
        if (strlen($payload) > 1048576 || ! in_array($serialization, ['php', 'json'], true)) {
            return null;
        }

        try {
            $raw = base64_decode($payload, true);
            if ($raw === false) {
                return null;
            }
            if ($encrypted) {
                if ($decrypt === null) {
                    return null;
                }
                // Laravel encrypt($data) serializes the session string once more.
                $raw = self::unserializeSafely($decrypt($raw));
            }
            if (! is_string($raw)) {
                return null;
            }
            $data = $serialization === 'json'
                ? json_decode($raw, true, 64, JSON_THROW_ON_ERROR)
                : self::unserializeSafely($raw);

            return is_array($data) ? $data : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function parseAccessLine(string $line, string $day, string $salt, ?string $incidentIp = null): ?array
    {
        if (strlen($line) > 32768 || ! preg_match('/^(\S+)\s+\S+\s+\S+\s+\[([^\]]+)\]\s+"([A-Z]+)\s+(\S+)\s+HTTP\/[^\"]+"\s+(\d{3})(?:\s|$)/', $line, $match)) {
            return null;
        }
        if (! filter_var($match[1], FILTER_VALIDATE_IP)) {
            return null;
        }
        if (! in_array($match[3], ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], true)) {
            return null;
        }
        $time = DateTimeImmutable::createFromFormat('!d/M/Y:H:i:s O', $match[2]);
        $errors = DateTimeImmutable::getLastErrors();
        if ($time === false || (is_array($errors) && ($errors['warning_count'] || $errors['error_count']))) {
            return null;
        }
        $time = $time->setTimezone(new DateTimeZone('UTC'));
        if ($time->format('Y-m-d') !== $day) {
            return null;
        }
        $path = parse_url($match[4], PHP_URL_PATH);
        if (! is_string($path)) {
            return null;
        }
        $path = rawurldecode($path);
        if (strlen($path) > 512 || preg_match('/[\x00-\x1f\x7f]/', $path)
            || ! preg_match('#^/(?:admin(?:/|$)|adm$|register$|pedido(?:/|$)|pedidoProducto(?:/|$)|fix-images$|imagenes-prod$)#', $path)) {
            return null;
        }
        // Unknown/dynamic admin path segments could contain a name or token.
        if (str_starts_with($path, '/admin/') && ! in_array($path, [
            '/admin/dashboard', '/admin/nosotros-banner', '/admin/updateNosotrosBanner',
            '/admin/bannerportada', '/admin/nosotros', '/admin/nosotros/update',
            '/admin/comercio-exterior', '/admin/administradores', '/admin/store',
            '/admin/productos', '/admin/productos/update', '/admin/productos/destroy',
            '/admin/productos/imagenes/store', '/admin/productos/imagenes/update',
            '/admin/archivos', '/admin/clientes', '/admin/recursos', '/admin/logos',
        ], true)) {
            $path = '/admin/[other-path-redacted]';
        } elseif (preg_match('#^/(pedido|pedidoProducto)/#', $path, $prefix)) {
            $path = '/'.$prefix[1].'/[path-redacted]';
        }

        return [
            'timestamp_utc' => $time->format('Y-m-d\TH:i:s\Z'),
            'method' => $match[3],
            'path' => $path,
            'status' => (int) $match[5],
            'ip_ref' => self::ipReference($match[1], $salt),
            'matches_incident_ip' => $incidentIp !== null && self::sameIp($incidentIp, $match[1]),
        ];
    }

    public static function safeMediaPath(string $base, string $relative): ?string
    {
        if ($relative === '' || strlen($relative) > 512 || str_contains($relative, "\0")
            || str_contains($relative, '\\') || str_starts_with($relative, '/')
            || preg_match('#(?:^|/)\.\.(?:/|$)#', $relative) || str_contains($relative, ':')) {
            return null;
        }
        $base = realpath($base);
        $path = $base === false ? false : realpath($base.DIRECTORY_SEPARATOR.$relative);

        return $base !== false && $path !== false && str_starts_with($path, $base.DIRECTORY_SEPARATOR)
            && is_file($path) ? $path : null;
    }

    private static function sameIp(string $left, string $right): bool
    {
        $left = @inet_pton($left);
        $right = @inet_pton($right);

        return $left !== false && $right !== false && $left === $right;
    }

    private static function ipReference(string $ip, string $salt): string
    {
        $packed = @inet_pton($ip);

        return substr(hash_hmac('sha256', $packed !== false ? inet_ntop($packed) : $ip, $salt), 0, 16);
    }

    private static function fileInfo(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return ['available' => false];
        }
        $size = filesize($path);

        return [
            'available' => true,
            'bytes' => $size,
            'mtime_utc' => gmdate('Y-m-d\TH:i:s\Z', (int) filemtime($path)),
            'ctime_utc' => gmdate('Y-m-d\TH:i:s\Z', (int) filectime($path)),
            'permissions' => substr(sprintf('%o', fileperms($path)), -4),
            'sha256' => $size <= 33554432 ? hash_file('sha256', $path) : null,
            'hash_skipped_over_32_mib' => $size > 33554432,
        ];
    }

    private static function section(callable $read): array
    {
        try {
            return ['status' => 'collected', 'data' => $read()];
        } catch (Throwable $error) {
            // SQL/driver exception messages can contain credentials or payloads.
            return ['status' => 'unavailable', 'error_class' => get_class($error)];
        }
    }

    private static function sources(string $root): array
    {
        $rules = [
            ['self_approval', 'high', 'app/Http/Controllers/Auth/RegisteredUserController.php', '/[\x27"]autorizado[\x27"]\s*=>\s*\$request->autorizado/', 'El registro acepta el estado autorizado aportado por el solicitante.'],
            ['client_role_assignment', 'high', 'app/Http/Controllers/Auth/RegisteredUserController.php', '/[\x27"]rol[\x27"]\s*=>\s*\$request->rol/', 'El registro acepta un rol aportado por el solicitante; revisar el privilegio que concede.'],
            ['order_owner_input', 'high', 'app/Http/Controllers/PedidoController.php', '/[\x27"]user_id[\x27"]\s*=>\s*[\x27"]nullable\s*\|\s*exists:users,id[\x27"]/', 'El pedido acepta un usuario aportado por el cliente; comprobar autorización de propiedad antes de crear.'],
            ['unrestricted_order_upload', 'high_conditional', 'app/Http/Controllers/PedidoController.php', '/[\x27"]archivo[\x27"]\s*=>\s*[\x27"](?![^\x27"]*\b(?:mimes|mimetypes|image)\b[^\x27"]*\bmax:)[^\x27"]*\bfile\b[^\x27"]*[\x27"]/', 'Revisar allowlist y tamaño de adjuntos; publicar contenido activo es un riesgo, no prueba ejecución de PHP.'],
            ['unrestricted_banner_upload', 'medium', 'app/Http/Controllers/NosotrosController.php', '/[\x27"]media[\x27"]\s*=>\s*[\x27"]nullable\|sometimes\|file[\x27"]/', 'El banner acepta archivos sin allowlist ni límite de tamaño en esta regla.'],
            ['unrestricted_commerce_upload', 'medium', 'app/Http/Controllers/ComercioExteriorController.php', '/[\x27"][^\x27"]+[\x27"]\s*=>\s*[\x27"]nullable\|sometimes\|file[\x27"]/', 'Revisar allowlist de medios y tamaño.'],
        ];
        $evidence = [];
        $hashes = [];
        foreach ($rules as [$id, $severity, $relative, $pattern, $description]) {
            $path = self::safeMediaPath($root, $relative);
            if ($path === null || filesize($path) > 1048576) {
                continue;
            }
            $content = file_get_contents($path);
            $hashes[$relative] = hash('sha256', $content);
            if (preg_match($pattern, $content, $match, PREG_OFFSET_CAPTURE)) {
                $evidence[] = [
                    'id' => $id, 'severity' => $severity, 'file' => $relative,
                    'line' => substr_count(substr($content, 0, $match[0][1]), "\n") + 1,
                    'description' => $description,
                    'classification' => 'static_pattern_requires_context_review',
                    'proves_incident_cause' => false,
                ];
            }
        }
        foreach (['app/Http/Controllers/ProductoController.php', 'app/Http/Controllers/BannerPortadaController.php', 'app/Http/Controllers/AdminAuthController.php', 'routes/web.php', 'routes/admin_auth.php', 'routes/auth.php', 'resources/views/home.blade.php', 'resources/views/empresa.blade.php', 'bootstrap/app.php'] as $relative) {
            $path = self::safeMediaPath($root, $relative);
            if ($path !== null && filesize($path) < 1048576) {
                $hashes[$relative] = hash_file('sha256', $path);
            }
        }

        $loginPath = self::safeMediaPath($root, 'app/Http/Controllers/AdminAuthController.php');
        $loginContent = $loginPath !== null && filesize($loginPath) < 1048576 ? file_get_contents($loginPath) : '';

        return ['findings' => $evidence, 'source_sha256' => $hashes, 'source_contents_included' => false,
            'admin_controller_rate_limit_pattern_detected' => str_contains($loginContent, 'RateLimiter::tooManyAttempts(') && str_contains($loginContent, 'RateLimiter::hit(')];
    }

    private static function routes(object $app): array
    {
        $router = $app->make('router');
        $rows = [];
        foreach ($router->getRoutes() as $route) {
            $uri = $route->uri();
            if (! preg_match('#^(?:adm$|admin(?:/|$)|register$|pedido(?:/|$)|pedidoProducto(?:/|$)|seleccionarCliente$|fix-images$|imagenes-prod$|trabaja-con-nosotros/enviar$)#', $uri)) {
                continue;
            }
            // DO NOT gatherMiddleware()/getController(): constructors may restore carts/sessions.
            $declared = (array) $route->getAction('middleware');
            $expanded = $router->resolveMiddleware($declared, $route->excludedMiddleware());
            $rows[] = [
                'uri' => $uri, 'methods' => $route->methods(),
                'action' => $route->getActionName(), 'middleware' => $expanded,
                'has_auth' => (bool) preg_grep('/(?:^auth(?::|$)|\\\\Authenticate(?::|$))/', $expanded),
                'has_throttle' => (bool) preg_grep('/(?:^throttle(?::|$)|ThrottleRequests)/', $expanded),
            ];
            if (count($rows) >= 200) {
                break;
            }
        }

        return ['routes' => $rows, 'authorization_executed' => false, 'limit' => 200];
    }

    private static function banners(): array
    {
        $definitions = [
            'nosotros_banners' => ['media'],
            'banner_portadas' => ['image_banner', 'custom_image_es'],
            'logos' => ['logo_principal', 'logo_secundario', 'logo_tres'],
            'nosotros' => ['media_banner', 'image_seccion_dos'],
            'comercio_exteriors' => ['image_seccion_dos', 'image_seccion_tres', 'image_seccion_tres_dos', 'image_seccion_tres_tres'],
            'sliders' => ['media'],
        ];
        $result = [];
        $publicRoot = config('filesystems.disks.public.root');
        foreach ($definitions as $table => $mediaFields) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            $columns = Schema::getColumnListing($table);
            $selected = array_values(array_intersect(['id', 'created_at', 'updated_at', ...$mediaFields], $columns));
            $rows = DB::table($table)->orderBy('id')->limit(20)->get($selected);
            $items = [];
            foreach ($rows as $row) {
                $item = array_intersect_key((array) $row, array_flip(['id', 'created_at', 'updated_at']));
                foreach (array_intersect($mediaFields, $selected) as $field) {
                    $relative = (string) ($row->{$field} ?? '');
                    if ($relative === '') {
                        continue;
                    }
                    // Only print ordinary public image paths, never arbitrary DB strings/URLs.
                    if (! preg_match('#^[a-zA-Z0-9_./ -]{1,512}$#D', $relative) || preg_match('#(?:^|/)\.\.(?:/|$)#', $relative)) {
                        $item[$field] = ['unexpected_path_redacted' => true];

                        continue;
                    }
                    $path = is_string($publicRoot) ? self::safeMediaPath($publicRoot, $relative) : null;
                    $item[$field] = ['relative_path' => $relative, 'file' => $path ? self::fileInfo($path) : ['available' => false]];
                }
                $items[] = $item;
            }
            $result[$table] = ['columns' => $selected, 'rows' => $items, 'limit' => 20];
        }

        return $result;
    }

    private static function sessions(object $app, string $salt, ?string $incidentIp, bool $includeNames): array
    {
        $driver = config('session.driver');
        $config = [
            'driver' => $driver, 'encrypt' => (bool) config('session.encrypt', false),
            'serialization' => config('session.serialization', 'php'),
            'lifetime_minutes' => (int) config('session.lifetime', 120),
        ];
        if ($driver !== 'database') {
            return ['configuration' => $config, 'skipped' => 'Only database sessions are inspected.'];
        }
        $guardKey = Auth::guard('admin')->getName();
        $connection = DB::connection(config('session.connection'));
        $table = config('session.table', 'sessions');
        $rows = $connection->table($table)->select(['ip_address', 'last_activity'])
            ->selectRaw('CASE WHEN LENGTH(payload) <= ? THEN payload ELSE NULL END AS payload', [65536])
            ->when($incidentIp !== null, static fn ($query) => $query->where('ip_address', $incidentIp))
            ->orderByDesc('last_activity')->limit(500)->cursor();
        $matches = [];
        $unreadable = 0;
        $examined = 0;
        $oversized = 0;
        foreach ($rows as $row) {
            $examined++;
            if ($row->payload === null) {
                $oversized++;

                continue;
            }
            $data = self::decodeSessionPayload((string) $row->payload, $config['encrypt'], (string) $config['serialization'],
                static fn (string $raw): string => $app->make('encrypter')->decrypt($raw, false));
            if ($data === null) {
                $unreadable++;

                continue;
            }
            $adminId = $data[$guardKey] ?? null;
            if (! is_int($adminId) && ! (is_string($adminId) && ctype_digit($adminId))) {
                continue;
            }
            $ip = (string) $row->ip_address;
            $matches[] = [
                'admin_id' => (string) $adminId,
                'ip_ref' => filter_var($ip, FILTER_VALIDATE_IP) ? self::ipReference($ip, $salt) : null,
                'matches_incident_ip' => $incidentIp !== null && self::sameIp($ip, $incidentIp),
                'last_activity_utc' => gmdate('Y-m-d\TH:i:s\Z', (int) $row->last_activity),
                'possibly_expired' => (int) $row->last_activity < time() - $config['lifetime_minutes'] * 60,
            ];
        }
        if ($includeNames && $matches !== []) {
            $names = DB::table('admins')->whereIn('id', array_column($matches, 'admin_id'))->pluck('name', 'id');
            foreach ($matches as &$match) {
                $match['admin_name'] = $names[$match['admin_id']] ?? null;
            }
            unset($match);
        }

        return [
            'configuration' => $config, 'examined' => $examined, 'limit' => 500,
            'unreadable' => $unreadable, 'admin_sessions' => $matches, 'limit_reached' => $examined >= 500,
            'oversized_or_null_payloads_omitted_in_window' => $oversized,
            'query_scope' => $incidentIp !== null ? 'retained sessions with the exact incident IP' : 'latest retained sessions across all IPs',
            'caution' => 'Current retained sessions only. IP/last_activity are not historical proof of who uploaded a file. Names, if requested, are current account names.',
        ];
    }

    private static function accessLogs(string $root, string $day, string $salt, ?string $incidentIp): array
    {
        $home = dirname($root);
        $result = [];
        foreach (['sanjustoiluminacion.com', 'sanjustoiluminacion.com-ssl_log'] as $name) {
            $path = $home.'/access-logs/'.$name;
            if (! is_file($path) || ! is_readable($path)) {
                $result[$name] = ['available' => false];

                continue;
            }
            $handle = fopen($path, 'rb');
            if ($handle === false) {
                continue;
            }
            try {
                $size = (int) fstat($handle)['size'];
                $start = max(0, $size - 16777216);
                fseek($handle, $start);
                $deadline = microtime(true) + 5;
                $readLine = static function () use ($handle, $size, $deadline): string|false {
                    $remaining = $size - ftell($handle);
                    if ($remaining <= 0 || microtime(true) >= $deadline) {
                        return false;
                    }

                    return fgets($handle, min(32770, $remaining + 1));
                };
                if ($start > 0) {
                    while (($partial = $readLine()) !== false && ! str_ends_with($partial, "\n")) {
                    }
                }
                $events = [];
                $bannerPosts = [];
                $counts = [];
                $skippedLong = 0;
                $otherCounts = 0;
                while (($line = $readLine()) !== false) {
                    if (! str_ends_with($line, "\n") && ftell($handle) < $size) {
                        while (($remainder = $readLine()) !== false && ! str_ends_with($remainder, "\n")) {
                        }
                        $skippedLong++;

                        continue;
                    }
                    $event = self::parseAccessLine($line, $day, $salt, $incidentIp);
                    if ($event === null) {
                        continue;
                    }
                    if ($event['method'] === 'POST' && $event['path'] === '/admin/updateNosotrosBanner') {
                        $bannerPosts[] = $event;
                        if (count($bannerPosts) > 50) {
                            array_shift($bannerPosts);
                        }
                    }
                    $key = $event['method'].' '.$event['path'].' '.$event['status'];
                    if (isset($counts[$key]) || count($counts) < 256) {
                        $counts[$key] = ($counts[$key] ?? 0) + 1;
                    } else {
                        $otherCounts++;
                    }
                    $events[] = $event;
                    if (count($events) > 200) {
                        array_shift($events);
                    }
                }
                $result[$name] = [
                    'available' => true, 'bytes' => $size, 'tail_only' => $start > 0,
                    'matching_counts' => $counts, 'last_events' => $events,
                    'banner_update_posts' => $bannerPosts, 'banner_post_limit' => 50,
                    'event_limit' => 200, 'skipped_long_lines' => $skippedLong,
                    'count_key_limit' => 256, 'other_matching_count' => $otherCounts,
                    'stopped_before_initial_end' => ftell($handle) < $size,
                    'initial_bytes_read' => ftell($handle) - $start,
                ];
            } finally {
                fclose($handle);
            }
        }

        return $result;
    }

    private static function uploads(string $base, string $knownIncidentHash = self::KNOWN_INCIDENT_SHA256): array
    {
        $base = realpath($base);
        if ($base === false || ! is_dir($base)) {
            return ['available' => false];
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST, RecursiveIteratorIterator::CATCH_GET_CHILD);
        $iterator->setMaxDepth(8);
        $examined = 0;
        $suspects = [];
        $knownMatches = [];
        $knownCandidatesHashed = 0;
        $start = microtime(true);
        $depthLimited = false;
        foreach ($iterator as $file) {
            if ($examined++ >= 10000 || microtime(true) - $start > 8) {
                break;
            }
            if ($file->isDir() && $iterator->getDepth() >= 8) {
                $depthLimited = true;
            }
            if ($file->isLink() || ! $file->isFile()) {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($base) + 1);
            $name = strtolower($file->getFilename());
            $knownCandidate = $file->getSize() === self::KNOWN_INCIDENT_BYTES;
            $executableCandidate = preg_match('/\.(?:php\d*|phtml|pht|phar|cgi|pl|py|sh)(?:\.|$)/i', $name)
                || in_array($name, ['.htaccess', '.user.ini', 'web.config'], true);
            if (! $knownCandidate && ! $executableCandidate) {
                continue;
            }
            $path = self::safeMediaPath($base, $relative);
            if ($path === null) {
                continue;
            }
            if ($knownCandidate) {
                // Bound reads even if a file changes after the directory metadata was read.
                $contents = @file_get_contents($path, false, null, 0, self::KNOWN_INCIDENT_BYTES + 1);
                if (is_string($contents) && strlen($contents) === self::KNOWN_INCIDENT_BYTES) {
                    $knownCandidatesHashed++;
                    $hash = hash('sha256', $contents);
                    if (hash_equals($knownIncidentHash, $hash)) {
                        $knownMatches[] = ['path' => $relative,
                            'metadata' => ['bytes' => self::KNOWN_INCIDENT_BYTES, 'sha256' => $hash],
                            'classification' => 'exact_match_known_incident_file'];
                    }
                }
            }
            if ($executableCandidate) {
                $suspects[] = ['path' => $relative, 'metadata' => self::fileInfo($path), 'classification' => 'needs_review_not_proof_of_malware'];
            }
            if (count($suspects) >= 100 || count($knownMatches) >= 100) {
                break;
            }
        }

        return ['available' => true, 'examined' => $examined, 'time_limit_seconds' => 8, 'file_limit' => 10000,
            'depth_limit' => 8,
            'possibly_incomplete' => $depthLimited || $examined >= 10000 || microtime(true) - $start > 8 || count($suspects) >= 100 || count($knownMatches) >= 100,
            'executable_or_server_config_candidates' => $suspects,
            'known_incident_hash_matches' => $knownMatches,
            'known_incident_candidate_bytes' => self::KNOWN_INCIDENT_BYTES,
            'known_incident_candidates_hashed' => $knownCandidatesHashed,
            'known_incident_match_limit' => 100,
            'known_incident_scan_scope' => 'Exact SHA-256 matches to the known 3941-byte incident file only; not a general malware scan.',
            'php_execution_by_web_server' => 'not_tested', 'file_contents_included' => false];
    }

    public static function writePrivateReport(string $root, string $destination, string $json): void
    {
        if (! str_starts_with($destination, '/') || str_contains($destination, "\0") || ! str_ends_with($destination, '.json')) {
            throw new \InvalidArgumentException('Output must be an absolute .json path.');
        }
        $parent = realpath(dirname($destination));
        $root = realpath($root);
        if ($parent === false || $root === false || is_link($destination) || file_exists($destination)) {
            throw new \RuntimeException('Output must be a new file in an existing private directory.');
        }
        foreach ([$root.'/public', $root.'/storage/app/public', dirname($root).'/public_html', dirname($root).'/www'] as $webRoot) {
            $webRoot = realpath($webRoot);
            if ($webRoot !== false && ($parent === $webRoot || str_starts_with($parent, $webRoot.DIRECTORY_SEPARATOR))) {
                throw new \RuntimeException('Output under a published directory is forbidden.');
            }
        }
        $destination = $parent.DIRECTORY_SEPARATOR.basename($destination);
        $oldMask = umask(0077);
        try {
            $handle = @fopen($destination, 'x');
            if ($handle === false) {
                throw new \RuntimeException('Unable to create private output.');
            }
            try {
                if (! chmod($destination, 0600)) {
                    throw new \RuntimeException('Unable to restrict output permissions.');
                }
                for ($written = 0, $length = strlen($json); $written < $length;) {
                    $bytes = fwrite($handle, substr($json, $written));
                    if ($bytes === false || $bytes === 0) {
                        throw new \RuntimeException('Incomplete report write.');
                    }
                    $written += $bytes;
                }
            } finally {
                fclose($handle);
            }
        } finally {
            umask($oldMask);
        }
    }

    private static function summary(array $report): array
    {
        $findings = $report['source_review']['data']['findings'] ?? [];
        foreach ($report['laravel']['data']['routes']['data']['routes'] ?? [] as $route) {
            if ($route['uri'] === 'adm' && in_array('POST', $route['methods'], true) && ! $route['has_throttle']
                && ! ($report['source_review']['data']['admin_controller_rate_limit_pattern_detected'] ?? false)) {
                $findings[] = ['id' => 'admin_login_rate_limit', 'severity' => 'medium',
                    'description' => 'No se encontró throttle en los metadatos del login administrativo; comprobar también WAF/hosting.',
                    'proves_incident_cause' => false];
            }
            if (in_array($route['uri'], ['fix-images', 'imagenes-prod'], true)
                && in_array('GET', $route['methods'], true) && ! $route['has_auth'] && ($route['action'] ?? '') !== 'Closure') {
                $findings[] = ['id' => 'public_image_maintenance_route', 'severity' => 'high', 'uri' => $route['uri'],
                    'description' => 'Ruta GET sin auth declarada: revisar y restringir la utilidad que modifica imágenes.',
                    'proves_incident_cause' => false];
            }
        }
        if (($report['laravel']['data']['configuration']['app_debug'] ?? false) === true) {
            $findings[] = ['id' => 'app_debug_enabled', 'severity' => 'high',
                'description' => 'APP_DEBUG está activado en la configuración efectiva leída desde CLI.', 'proves_incident_cause' => false];
        }

        return ['findings' => $findings, 'no_findings_does_not_mean_secure' => true,
            'incident_attribution' => 'not_established; compare banner_update_posts with retained admin_sessions only as circumstantial evidence'];
    }

    public static function run(array $options): array
    {
        $root = realpath((string) ($options['root'] ?? getcwd()));
        $day = (string) ($options['date'] ?? gmdate('Y-m-d'));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $day, new DateTimeZone('UTC'));
        if ($root === false || ! is_file($root.'/bootstrap/app.php') || ! is_file($root.'/vendor/autoload.php')
            || $date === false || $date->format('Y-m-d') !== $day) {
            throw new \InvalidArgumentException('Invalid Laravel root or ISO date.');
        }
        $incidentIp = isset($options['incident-ip']) ? (string) $options['incident-ip'] : null;
        if ($incidentIp !== null && ! filter_var($incidentIp, FILTER_VALIDATE_IP)) {
            throw new \InvalidArgumentException('Invalid incident IP.');
        }
        $salt = random_bytes(32); // Never output the correlation secret or raw IPs.
        $report = [
            'report_version' => 1, 'observed_at_utc' => gmdate('Y-m-d\TH:i:s\Z'), 'incident_day_utc' => $day,
            'scope' => 'Bounded read-only diagnostic; no SQL mutations, HTTP requests, uploads, fixes or dependency updates.',
            'limitations' => [
                'Not a complete security audit or proof that a site is uncompromised.',
                'Source patterns and suspicious filenames require manual review; neither proves exploitation.',
                'Framework bootstrap executes installed application/providers. Run from a trusted environment if system compromise is suspected.',
                'SQL reads and filesystem inspection may produce normal application/logging side effects; no intentional application writes.',
                'Access logs may be incomplete/rotated. A 302 response is a redirect, not proof of authenticated success.',
                'Session IP correlation identifies candidates, not a person or historical attribution.',
                'HMAC IP references are comparable only within this report. No session IDs, cookies, payloads, passwords, .env contents or customer rows are output.',
                'Preserve forensic copies separately. This redacted report does not replace raw evidence.',
            ],
            'php' => ['version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'display_errors_before_diagnostic' => $options['observed_display_errors'] ?? ini_get('display_errors'), 'allow_url_include' => ini_get('allow_url_include')],
        ];
        $report['source_review'] = self::section(static fn () => self::sources($root));
        $report['access_logs'] = self::section(static fn () => self::accessLogs($root, $day, $salt, $incidentIp));
        $report['uploads'] = self::section(static fn () => self::uploads($root.'/storage/app/public'));
        $report['deployment_files'] = self::section(static function () use ($root) {
            $files = [];
            foreach (['composer.lock', 'package-lock.json', 'public/index.php', 'public/.htaccess'] as $relative) {
                $path = self::safeMediaPath($root, $relative);
                $files[$relative] = $path ? self::fileInfo($path) : ['available' => false];
            }

            return ['files' => $files, 'public_storage_target' => realpath($root.'/public/storage') ?: null,
                'cpanel_storage_target' => realpath(dirname($root).'/public_html/storage') ?: null,
                'dependency_advisories' => 'not_checked; use composer audit --locked --no-dev separately'];
        });
        if (isset($options['no-db'])) {
            $report['laravel'] = ['status' => 'skipped', 'reason' => '--no-db skips all framework bootstrap, runtime routes, DB and sessions.'];
            $report['summary'] = self::summary($report);

            return $report;
        }
        $report['laravel'] = self::section(static function () use ($root, $salt, $incidentIp, $options) {
            require_once $root.'/vendor/autoload.php';
            $app = require $root.'/bootstrap/app.php';
            $app->make(Kernel::class)->bootstrap();

            return [
                'configuration' => [
                    'app_env' => config('app.env'), 'app_debug' => (bool) config('app.debug'),
                    'app_key_present' => (bool) config('app.key'),
                    'session_secure' => config('session.secure'), 'session_http_only' => config('session.http_only'),
                    'session_same_site' => config('session.same_site'), 'public_disk_driver' => config('filesystems.disks.public.driver'),
                    'php_cli_does_not_prove_web_sapi_settings' => true,
                ],
                'routes' => self::section(static fn () => self::routes($app)),
                'banner_records' => self::section(static fn () => self::banners()),
                'admin_sessions' => self::section(static fn () => self::sessions($app, $salt, $incidentIp, isset($options['include-admin-names']))),
            ];
        });
        $report['summary'] = self::summary($report);

        return $report;
    }
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $options = getopt('', ['root:', 'date:', 'incident-ip:', 'include-admin-names', 'no-db', 'output:', 'help']);
    if (isset($options['help'])) {
        echo "CLI only. Run outside public_html. Writes JSON to stdout; redirect to a private file.\n",
        "php security-diagnostic.php --root=/absolute/project --date=YYYY-MM-DD [--incident-ip=IP] [--include-admin-names] [--output=/private/new-report.json] [--no-db]\n";
        exit(0);
    }
    $options['observed_display_errors'] = ini_get('display_errors');
    ini_set('display_errors', '0');
    $bufferLevel = ob_get_level();
    $suppressedBytes = 0;
    ob_start(static function (string $output) use (&$suppressedBytes): string {
        $suppressedBytes += strlen($output);

        return '';
    }, 4096);
    try {
        $report = SecurityDiagnostic::run($options);
        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
        $report['suppressed_bootstrap_output_bytes'] = $suppressedBytes;
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR).PHP_EOL;
        if (isset($options['output'])) {
            SecurityDiagnostic::writePrivateReport((string) ($options['root'] ?? getcwd()), (string) $options['output'], $json);
            echo "REPORT_SAVED (private JSON; existing files are never overwritten)\n";
        } else {
            echo $json;
        }
    } catch (Throwable $error) {
        while (ob_get_level() > $bufferLevel) {
            ob_end_clean();
        }
        fwrite(STDERR, 'READ_FAILED '.get_class($error).PHP_EOL);
        exit(1);
    }
}
