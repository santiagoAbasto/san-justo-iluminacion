<?php

use Illuminate\Encryption\Encrypter;
use SanJusto\Diagnostics\SecurityDiagnostic;

require_once __DIR__.'/../../tools/security-diagnostic.php';

class SecurityDiagnosticWakeupProbe
{
    public static bool $awakened = false;

    public function __wakeup(): void
    {
        self::$awakened = true;
    }
}

test('diagnostic decodes supported session formats without changing their data', function (string $format, bool $encrypted) {
    $expected = ['login_admin_example' => 17, 'nested' => ['value' => 'área privada']];
    $serialized = $format === 'json' ? json_encode($expected) : serialize($expected);
    $encrypter = new Encrypter(str_repeat('k', 32), 'AES-256-CBC');
    $payload = base64_encode($encrypted ? $encrypter->encrypt($serialized) : $serialized);
    $decrypt = fn (string $value): string => $encrypter->decrypt($value, false);

    expect(SecurityDiagnostic::decodeSessionPayload($payload, $encrypted, $format, $decrypt))->toBe($expected);
})->with([
    'PHP' => ['php', false],
    'JSON' => ['json', false],
    'encrypted PHP with outer serialized string' => ['php', true],
    'encrypted JSON with outer serialized string' => ['json', true],
]);

test('diagnostic rejects malformed or unsupported session payloads', function (string $payload, bool $encrypted, string $format) {
    expect(SecurityDiagnostic::decodeSessionPayload($payload, $encrypted, $format))->toBeNull();
})->with([
    'invalid base64' => ['not valid base64!', false, 'php'],
    'malformed PHP' => [base64_encode('not serialized data'), false, 'php'],
    'scalar PHP' => [base64_encode(serialize('not an array')), false, 'php'],
    'malformed JSON' => [base64_encode('{not-json}'), false, 'json'],
    'scalar JSON' => [base64_encode('17'), false, 'json'],
    'unsupported format' => [base64_encode(serialize([])), false, 'yaml'],
    'encrypted payload without decrypter' => [base64_encode('ciphertext'), true, 'php'],
]);

test('diagnostic rejects payloads larger than one MiB', function () {
    $payload = base64_encode(serialize(['large' => str_repeat('a', 1024 * 1024 + 1)]));

    expect(SecurityDiagnostic::decodeSessionPayload($payload))->toBeNull();
});

test('diagnostic limits PHP unserialization depth', function () {
    $data = [];
    for ($depth = 0; $depth < 70; $depth++) {
        $data = ['nested' => $data];
    }

    expect(SecurityDiagnostic::decodeSessionPayload(base64_encode(serialize($data))))->toBeNull();
});

test('diagnostic never awakens objects in a session payload', function () {
    SecurityDiagnosticWakeupProbe::$awakened = false;
    $object = new SecurityDiagnosticWakeupProbe;

    expect(SecurityDiagnostic::decodeSessionPayload(base64_encode(serialize($object))))->toBeNull();
    SecurityDiagnostic::decodeSessionPayload(base64_encode(serialize(['object' => $object])));
    expect(SecurityDiagnostic::decodeSessionPayload(
        base64_encode('ciphertext'),
        true,
        'php',
        fn () => serialize($object),
    ))->toBeNull();

    expect(SecurityDiagnosticWakeupProbe::$awakened)->toBeFalse();
});

test('diagnostic handles decryption failures without returning sensitive input', function () {
    $decrypt = function (): never {
        throw new RuntimeException('sensitive internal details');
    };

    expect(SecurityDiagnostic::decodeSessionPayload(base64_encode('ciphertext'), true, 'php', $decrypt))->toBeNull();
    expect(SecurityDiagnostic::decodeSessionPayload(
        base64_encode('ciphertext'),
        true,
        'php',
        fn () => serialize(['not' => 'an outer string']),
    ))->toBeNull();
});

test('diagnostic access records expose only safe fields and omit query and headers', function () {
    $ip = '198.51.100.77';
    $salt = 'unit-test-salt';
    $line = $ip.' - - [02/Dec/2026:11:34:24 -0500] "POST /admin/updateNosotrosBanner?token=query-secret HTTP/2.0" 302 0 "https://example.test/?password=referer-secret" "Cookie: header-secret"';

    $record = SecurityDiagnostic::parseAccessLine($line, '2026-12-02', $salt, $ip);

    expect($record)->toBeArray();
    expect(array_keys($record))->toEqualCanonicalizing([
        'timestamp_utc', 'method', 'path', 'status', 'ip_ref', 'matches_incident_ip',
    ]);
    expect($record['timestamp_utc'])->toBe('2026-12-02T16:34:24Z');
    expect($record['method'])->toBe('POST');
    expect($record['path'])->toBe('/admin/updateNosotrosBanner');
    expect($record['status'])->toBe(302);
    expect($record['ip_ref'])->toBe(substr(hash_hmac('sha256', $ip, $salt), 0, 16));
    expect($record['matches_incident_ip'])->toBeTrue();

    $output = json_encode($record);
    foreach ([$ip, 'query-secret', 'referer-secret', 'header-secret', 'token=', '?'] as $secret) {
        expect($output)->not->toContain($secret);
    }
});

test('diagnostic recognizes only scoped access routes', function (string $path, bool $included) {
    $line = '203.0.113.9 - - [02/Dec/2026:16:34:24 +0000] "GET '.$path.' HTTP/1.1" 200 120 "-" "unit-test"';
    $record = SecurityDiagnostic::parseAccessLine($line, '2026-12-02', 'salt');

    if ($included) {
        expect($record)->toBeArray();
        expect($record['path'])->toBe($path);
        expect($record['matches_incident_ip'])->toBeFalse();
    } else {
        expect($record)->toBeNull();
    }
})->with([
    'admin editor' => ['/admin/nosotros-banner', true],
    'admin update' => ['/admin/updateNosotrosBanner', true],
    'login' => ['/adm', true],
    'register' => ['/register', true],
    'pedido' => ['/pedido', true],
    'maintenance image paths' => ['/fix-images', true],
    'maintenance image import' => ['/imagenes-prod', true],
    'catalogue' => ['/productos', false],
    'home' => ['/', false],
    'public image' => ['/storage/images/media.png', false],
]);

test('diagnostic chooses the UTC day rather than the log local day', function (string $logTime, ?string $expectedTimestamp) {
    $line = '203.0.113.9 - - ['.$logTime.'] "POST /adm HTTP/1.1" 302 0 "-" "unit-test"';
    $record = SecurityDiagnostic::parseAccessLine($line, '2026-12-02', 'salt');

    if ($expectedTimestamp === null) {
        expect($record)->toBeNull();
    } else {
        expect($record['timestamp_utc'])->toBe($expectedTimestamp);
    }
})->with([
    'previous local date in selected UTC day' => ['01/Dec/2026:23:30:00 -0500', '2026-12-02T04:30:00Z'],
    'selected local date in following UTC day' => ['02/Dec/2026:23:30:00 -0500', null],
    'offset from the east' => ['03/Dec/2026:01:30:00 +0200', '2026-12-02T23:30:00Z'],
]);

test('diagnostic rejects malformed access lines and invalid IP addresses', function (string $line) {
    expect(SecurityDiagnostic::parseAccessLine($line, '2026-12-02', 'salt'))->toBeNull();
})->with([
    'invalid IP' => ['999.999.999.999 - - [02/Dec/2026:16:34:24 +0000] "POST /adm HTTP/1.1" 302 0 "-" "test"'],
    'IP with a port' => ['203.0.113.9:443 - - [02/Dec/2026:16:34:24 +0000] "POST /adm HTTP/1.1" 302 0 "-" "test"'],
    'invalid date' => ['203.0.113.9 - - [not-a-date] "POST /adm HTTP/1.1" 302 0 "-" "test"'],
    'incomplete log' => ['203.0.113.9 POST /adm'],
]);

test('diagnostic pseudonyms distinguish IPs and salts while supporting IPv6', function () {
    $line = '2001:db8::1 - - [02/Dec/2026:16:34:24 +0000] "GET /adm HTTP/1.1" 200 12 "-" "test"';
    $record = SecurityDiagnostic::parseAccessLine($line, '2026-12-02', 'salt-one', '203.0.113.9');
    $otherSalt = SecurityDiagnostic::parseAccessLine($line, '2026-12-02', 'salt-two');

    expect($record['ip_ref'])->toMatch('/^[a-f0-9]{16}$/');
    expect($record['ip_ref'])->not->toBe($otherSalt['ip_ref']);
    expect($record['matches_incident_ip'])->toBeFalse();
    expect(json_encode($record))->not->toContain('2001:db8::1');
});

test('diagnostic redacts unknown and dynamic paths that could contain credentials', function (string $requestPath, string $expectedPath) {
    $line = '203.0.113.9 - - [02/Dec/2026:16:34:24 +0000] "POST '.$requestPath.' HTTP/1.1" 302 0 "-" "test"';
    $record = SecurityDiagnostic::parseAccessLine($line, '2026-12-02', 'salt');

    expect($record['path'])->toBe($expectedPath);
    expect(json_encode($record))->not->toContain('CANARY', 'password=', 'session=');
})->with([
    'unknown admin route' => ['/admin/reset/CANARY-TOKEN?password=CANARY-QUERY', '/admin/[other-path-redacted]'],
    'dynamic admin identifier' => ['/admin/update/CANARY-USER', '/admin/[other-path-redacted]'],
    'known prefix with secret suffix' => ['/admin/administradores/CANARY-USER', '/admin/[other-path-redacted]'],
    'encoded admin identifier' => ['/admin/%43%41%4e%41%52%59-TOKEN', '/admin/[other-path-redacted]'],
    'dynamic order route' => ['/pedido/CANARY-ORDER?session=CANARY-QUERY', '/pedido/[path-redacted]'],
    'dynamic order item route' => ['/pedidoProducto/CANARY-ORDER', '/pedidoProducto/[path-redacted]'],
]);

describe('diagnostic media paths', function () {
    beforeEach(function () {
        $this->mediaFixtureRoot = sys_get_temp_dir().'/sanjusto-diagnostic-'.bin2hex(random_bytes(8));
        mkdir($this->mediaFixtureRoot.'/media/images', 0700, true);
        mkdir($this->mediaFixtureRoot.'/media-other', 0700);
        file_put_contents($this->mediaFixtureRoot.'/media/images/inside.png', 'fixture');
        file_put_contents($this->mediaFixtureRoot.'/outside.png', 'outside fixture');
        file_put_contents($this->mediaFixtureRoot.'/media-other/outside.png', 'sibling fixture');
    });

    afterEach(function () {
        foreach (['media/internal-link.png', 'media/external-link.png'] as $path) {
            if (is_link($this->mediaFixtureRoot.'/'.$path)) {
                unlink($this->mediaFixtureRoot.'/'.$path);
            }
        }
        unlink($this->mediaFixtureRoot.'/media/images/inside.png');
        unlink($this->mediaFixtureRoot.'/outside.png');
        unlink($this->mediaFixtureRoot.'/media-other/outside.png');
        rmdir($this->mediaFixtureRoot.'/media/images');
        rmdir($this->mediaFixtureRoot.'/media');
        rmdir($this->mediaFixtureRoot.'/media-other');
        rmdir($this->mediaFixtureRoot);
    });

    test('accepts only existing regular files within the media base', function () {
        $base = $this->mediaFixtureRoot.'/media';

        expect(SecurityDiagnostic::safeMediaPath($base, 'images/inside.png'))->toBe(realpath($base.'/images/inside.png'));
        expect(SecurityDiagnostic::safeMediaPath($base, 'images'))->toBeNull();
        expect(SecurityDiagnostic::safeMediaPath($base, 'images/missing.png'))->toBeNull();
        expect(SecurityDiagnostic::safeMediaPath($base, 'images/'.chr(0).'inside.png'))->toBeNull();
    });

    test('rejects traversal even when the normalized result would be inside the base', function () {
        $base = $this->mediaFixtureRoot.'/media';

        expect(SecurityDiagnostic::safeMediaPath($base, '../outside.png'))->toBeNull();
        expect(SecurityDiagnostic::safeMediaPath($base, '../media/images/inside.png'))->toBeNull();
        expect(SecurityDiagnostic::safeMediaPath($base, $this->mediaFixtureRoot.'/outside.png'))->toBeNull();
    });

    test('permits internal symlinks and rejects symlinks escaping the base', function () {
        $base = $this->mediaFixtureRoot.'/media';
        symlink($base.'/images/inside.png', $base.'/internal-link.png');
        symlink($this->mediaFixtureRoot.'/media-other/outside.png', $base.'/external-link.png');

        expect(SecurityDiagnostic::safeMediaPath($base, 'internal-link.png'))->toBe(realpath($base.'/images/inside.png'));
        expect(SecurityDiagnostic::safeMediaPath($base, 'external-link.png'))->toBeNull();
    });
});

describe('diagnostic known incident file copies', function () {
    beforeEach(function () {
        $this->scanFixtureRoot = realpath(sys_get_temp_dir()).'/sanjusto-incident-scan-'.bin2hex(random_bytes(8));
        mkdir($this->scanFixtureRoot.'/public/images', 0700, true);
        mkdir($this->scanFixtureRoot.'/public/logos', 0700);
        mkdir($this->scanFixtureRoot.'/private', 0700);
        $this->knownFixtureContents = str_pad('HARMLESS-SYNTHETIC-INCIDENT-FIXTURE', 3941, 'x');
        $this->knownFixtureHash = hash('sha256', $this->knownFixtureContents);
    });

    afterEach(function () {
        if (dirname($this->scanFixtureRoot) !== realpath(sys_get_temp_dir())
            || ! preg_match('/^sanjusto-incident-scan-[a-f0-9]{16}$/D', basename($this->scanFixtureRoot))
            || is_link($this->scanFixtureRoot)) {
            throw new RuntimeException('Refusing cleanup outside the exact incident scan fixture.');
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->scanFixtureRoot, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file->isLink() || $file->isFile()) {
                unlink($file->getPathname());
            } else {
                rmdir($file->getPathname());
            }
        }
        rmdir($this->scanFixtureRoot);
    });

    test('finds renamed exact copies while hashing only files of the known size', function () {
        $base = $this->scanFixtureRoot.'/public';
        $fixtures = [
            'images/first.png' => $this->knownFixtureContents,
            'logos/renamed-copy.bin' => $this->knownFixtureContents,
            'logos/different.png' => str_repeat('y', 3941),
            'images/larger.png' => $this->knownFixtureContents.'z',
            'images/smaller.png' => substr($this->knownFixtureContents, 0, 3940),
        ];
        foreach ($fixtures as $path => $contents) {
            file_put_contents($base.'/'.$path, $contents);
        }

        $method = new ReflectionMethod(SecurityDiagnostic::class, 'uploads');
        $report = $method->invoke(null, $base, $this->knownFixtureHash);

        expect(array_column($report['known_incident_hash_matches'], 'path'))->toEqualCanonicalizing(['images/first.png', 'logos/renamed-copy.bin']);
        expect($report['known_incident_candidates_hashed'])->toBe(3);
        expect($report['known_incident_candidate_bytes'])->toBe(3941);
        expect($report['possibly_incomplete'])->toBeFalse();
        expect($report['file_contents_included'])->toBeFalse();
        foreach ($report['known_incident_hash_matches'] as $match) {
            expect($match['metadata'])->toBe(['bytes' => 3941, 'sha256' => $this->knownFixtureHash]);
            expect($match['classification'])->toBe('exact_match_known_incident_file');
        }
        expect(json_encode($report, JSON_THROW_ON_ERROR))->not->toContain('HARMLESS-SYNTHETIC-INCIDENT-FIXTURE');
        foreach ($fixtures as $path => $contents) {
            expect(file_get_contents($base.'/'.$path))->toBe($contents);
        }
        expect($method->invoke(null, $base)['known_incident_hash_matches'])->toBe([]);
    });

    test('does not follow internal or escaping symlinks when finding incident copies', function () {
        $base = $this->scanFixtureRoot.'/public';
        file_put_contents($base.'/images/inside.png', $this->knownFixtureContents);
        $outside = $this->scanFixtureRoot.'/private/outside.png';
        file_put_contents($outside, $this->knownFixtureContents);
        symlink($base.'/images/inside.png', $base.'/logos/internal-link.png');
        symlink($outside, $base.'/logos/external-link.png');

        $report = (new ReflectionMethod(SecurityDiagnostic::class, 'uploads'))->invoke(null, $base, $this->knownFixtureHash);

        expect(array_column($report['known_incident_hash_matches'], 'path'))->toBe(['images/inside.png']);
        expect($report['known_incident_candidates_hashed'])->toBe(1);
        expect(json_encode($report, JSON_THROW_ON_ERROR))->not->toContain($outside, 'internal-link.png', 'external-link.png');
        expect(file_get_contents($outside))->toBe($this->knownFixtureContents);
    });

    test('caps known incident matches and marks a bounded scan as possibly incomplete', function () {
        $base = $this->scanFixtureRoot.'/public';
        for ($number = 0; $number < 101; $number++) {
            file_put_contents($base.'/images/copy-'.$number.'.png', $this->knownFixtureContents);
        }

        $report = (new ReflectionMethod(SecurityDiagnostic::class, 'uploads'))->invoke(null, $base, $this->knownFixtureHash);

        expect($report['known_incident_hash_matches'])->toHaveCount(100);
        expect($report['known_incident_candidates_hashed'])->toBe(100);
        expect($report['known_incident_match_limit'])->toBe(100);
        expect($report['possibly_incomplete'])->toBeTrue();
        expect(glob($base.'/images/*.png'))->toHaveCount(101);
    });
});

describe('private diagnostic reports', function () {
    beforeEach(function () {
        $this->reportFixtureRoot = sys_get_temp_dir().'/sanjusto-report-'.bin2hex(random_bytes(8));
        $this->reportProjectRoot = $this->reportFixtureRoot.'/project';

        foreach (['project/public/nested', 'project/storage/app/public', 'private', 'public_html', 'www'] as $directory) {
            mkdir($this->reportFixtureRoot.'/'.$directory, 0700, true);
        }
        file_put_contents($this->reportFixtureRoot.'/private/existing.json', '{"original":true}');
    });

    afterEach(function () {
        $alias = $this->reportFixtureRoot.'/private/published-alias';
        if (is_link($alias)) {
            unlink($alias);
        }
        foreach ([
            'private/report.json', 'private/existing.json', 'private/missing-target.json',
            'project/public/report.json', 'project/public/nested/report.json',
            'project/storage/app/public/report.json', 'public_html/report.json', 'www/report.json',
        ] as $relative) {
            $path = $this->reportFixtureRoot.'/'.$relative;
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
        }
        foreach ([
            'project/public/nested', 'project/public', 'project/storage/app/public',
            'project/storage/app', 'project/storage', 'project', 'private', 'public_html', 'www',
        ] as $directory) {
            rmdir($this->reportFixtureRoot.'/'.$directory);
        }
        rmdir($this->reportFixtureRoot);
    });

    test('writes parseable JSON outside published directories with mode 0600 and restores umask', function () {
        $path = $this->reportFixtureRoot.'/private/report.json';
        $report = ['status' => 'collected', 'nested' => ['value' => 'diagnóstico']];
        $json = json_encode($report, JSON_THROW_ON_ERROR);
        $originalMask = umask(0027);

        try {
            SecurityDiagnostic::writePrivateReport($this->reportProjectRoot, $path, $json);

            clearstatcache(true, $path);
            expect(fileperms($path) & 0777)->toBe(0600);
            expect(json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR))->toBe($report);
            expect(umask())->toBe(0027);
        } finally {
            umask($originalMask);
        }
    });

    test('never overwrites an existing report', function () {
        $path = $this->reportFixtureRoot.'/private/existing.json';

        expect(fn () => SecurityDiagnostic::writePrivateReport($this->reportProjectRoot, $path, '{"replacement":true}'))
            ->toThrow(RuntimeException::class);
        expect(file_get_contents($path))->toBe('{"original":true}');
    });

    test('rejects output in published directories', function (string $relative) {
        $path = $this->reportFixtureRoot.'/'.$relative;

        expect(fn () => SecurityDiagnostic::writePrivateReport($this->reportProjectRoot, $path, '{}'))
            ->toThrow(RuntimeException::class);
        expect(file_exists($path))->toBeFalse();
    })->with([
        'project public' => ['project/public/report.json'],
        'nested project public' => ['project/public/nested/report.json'],
        'public storage' => ['project/storage/app/public/report.json'],
        'hosting public_html' => ['public_html/report.json'],
        'hosting www' => ['www/report.json'],
    ]);

    test('rejects a private-looking parent symlink that resolves into a published directory', function () {
        $published = $this->reportProjectRoot.'/public/nested';
        $alias = $this->reportFixtureRoot.'/private/published-alias';
        symlink($published, $alias);

        expect(fn () => SecurityDiagnostic::writePrivateReport($this->reportProjectRoot, $alias.'/report.json', '{}'))
            ->toThrow(RuntimeException::class);
        expect(file_exists($published.'/report.json'))->toBeFalse();
    });

    test('rejects output symlinks without altering their targets', function (bool $dangling) {
        $path = $this->reportFixtureRoot.'/private/report.json';
        $target = $this->reportFixtureRoot.'/private/'.($dangling ? 'missing-target.json' : 'existing.json');
        symlink($target, $path);

        expect(fn () => SecurityDiagnostic::writePrivateReport($this->reportProjectRoot, $path, '{"replacement":true}'))
            ->toThrow(RuntimeException::class);
        expect(is_link($path))->toBeTrue();
        if ($dangling) {
            expect(file_exists($target))->toBeFalse();
        } else {
            expect(file_get_contents($target))->toBe('{"original":true}');
        }
    })->with(['existing target' => false, 'dangling target' => true]);

    test('requires an absolute JSON path with an existing parent', function () {
        expect(fn () => SecurityDiagnostic::writePrivateReport($this->reportProjectRoot, 'relative-report.json', '{}'))
            ->toThrow(InvalidArgumentException::class);
        expect(fn () => SecurityDiagnostic::writePrivateReport($this->reportProjectRoot, $this->reportFixtureRoot.'/private/report.txt', '{}'))
            ->toThrow(InvalidArgumentException::class);
        expect(fn () => SecurityDiagnostic::writePrivateReport($this->reportProjectRoot, $this->reportFixtureRoot.'/missing/report.json', '{}'))
            ->toThrow(RuntimeException::class);
    });
});
