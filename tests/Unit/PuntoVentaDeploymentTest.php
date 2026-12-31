<?php

use Symfony\Component\Process\Process;

final class PuntoVentaDeploymentFixture
{
    public const CONTROLLER = 'app/Http/Controllers/ImportController.php';

    public const PATHS = [
        'app/Support/PuntoVentaImporter.php',
        'app/Console/Commands/ImportPuntosVenta.php',
        self::CONTROLLER,
    ];

    public readonly string $directory;

    public readonly string $project;

    public readonly string $release;

    public readonly string $originalController;

    public readonly array $allowedControllerHashes;

    public array $manifest;

    public function __construct(string $lineEnding)
    {
        $repository = dirname(__DIR__, 2);
        $temporaryParent = realpath(sys_get_temp_dir());
        if ($temporaryParent === false) {
            throw new RuntimeException('The temporary directory is unavailable.');
        }
        $this->directory = $temporaryParent.'/sanjusto-puntos-deploy-test-'.bin2hex(random_bytes(12));
        $this->project = $this->directory.'/application';
        $this->release = $this->directory.'/release';
        mkdir($this->directory, 0700);

        try {
            $build = $this->process([PHP_BINARY, $repository.'/tools/build-puntos-release.php', $this->release], $repository);
            if ($build['exit'] !== 0) {
                throw new RuntimeException('The points release builder failed: '.$build['stderr']);
            }
            $this->manifest = json_decode(file_get_contents($this->release.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            $baseline = $this->process(['git', '-c', 'core.fsmonitor=false', 'show', '051f11b478f2c479f4344327f0313ce83490731c:'.self::CONTROLLER], $repository);
            if ($baseline['exit'] !== 0) {
                throw new RuntimeException('The Git controller baseline is unavailable.');
            }
            $lf = str_replace("\r\n", "\n", $baseline['stdout']);
            $crlf = str_replace("\n", "\r\n", $lf);
            $this->originalController = $lineEnding === "\r\n" ? $crlf : $lf;
            $this->allowedControllerHashes = array_values(array_unique([hash('sha256', $lf), hash('sha256', $crlf)]));

            mkdir($this->project, 0700);
            mkdir($this->project.'/public', 0755);
            mkdir($this->project.'/storage/app/public', 0755, true);
            symlink($repository.'/vendor', $this->project.'/vendor');
            copy($repository.'/composer.lock', $this->project.'/composer.lock');
            $this->writeProjectFile(self::CONTROLLER, $this->originalController);
            // Deploy must not execute either entry point or read this synthetic environment.
            $this->writeProjectFile('artisan', '<?php throw new RuntimeException("The fixture artisan must never run.");');
            $this->writeProjectFile('bootstrap/app.php', '<?php throw new RuntimeException("The fixture application must never bootstrap.");');
            $this->writeProjectFile('.env', "APP_KEY=synthetic-fixture-only\nDB_CONNECTION=do-not-connect\n");
            $this->writeProjectFile('app/Http/Controllers/ProductoController.php', "<?php\n// Preserve unrelated catalog changes.\n");
            $this->writeProjectFile('resources/views/home.blade.php', 'Preserve the unrelated home page.');
            $this->writeProjectFile('routes/web.php', '<?php // Preserve routes.');
        } catch (Throwable $error) {
            $this->cleanup();
            throw $error;
        }
    }

    public function process(array $command, ?string $workingDirectory = null): array
    {
        $process = new Process($command, $workingDirectory);
        $process->setTimeout(30);
        $process->run();

        return ['exit' => $process->getExitCode(), 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput()];
    }

    public function deploy(bool $apply = false): array
    {
        $command = [PHP_BINARY, $this->release.'/deploy-puntos.php', '--root='.$this->project];
        if ($apply) {
            $command[] = '--apply';
        }

        return $this->process($command, $this->directory);
    }

    public function writeProjectFile(string $relative, string $contents): void
    {
        $path = $this->project.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $contents);
    }

    public function snapshot(string $directory): array
    {
        $snapshot = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen($directory) + 1);
            if ($file->isLink()) {
                $snapshot[$relative] = ['link' => readlink($file->getPathname())];
            } elseif ($file->isFile()) {
                $snapshot[$relative] = ['sha256' => hash_file('sha256', $file->getPathname()), 'mode' => $file->getPerms() & 0777];
            } else {
                $snapshot[$relative] = ['directory' => true, 'mode' => $file->getPerms() & 0777];
            }
        }
        ksort($snapshot);

        return $snapshot;
    }

    public function backups(): array
    {
        return glob($this->directory.'/backup-puntos-*', GLOB_ONLYDIR) ?: [];
    }

    public function cleanup(): void
    {
        if (dirname($this->directory) !== realpath(sys_get_temp_dir())
            || ! preg_match('/^sanjusto-puntos-deploy-test-[a-f0-9]{24}$/D', basename($this->directory))
            || is_link($this->directory)) {
            throw new RuntimeException('Refusing cleanup outside the exact temporary points fixture.');
        }
        if (! is_dir($this->directory)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            // No FOLLOW_SYMLINKS: unlink vendor itself, never descend into the repository.
            if ($file->isLink() || $file->isFile()) {
                unlink($file->getPathname());
            } else {
                rmdir($file->getPathname());
            }
        }
        rmdir($this->directory);
    }
}

test('points release check accepts only the known LF and CRLF baselines without writing', function (string $lineEnding) {
    $fixture = new PuntoVentaDeploymentFixture($lineEnding);
    try {
        expect($fixture->manifest['version'])->toBe(1);
        expect($fixture->manifest['release'])->toBe('puntos-venta-20261209');
        expect(array_column($fixture->manifest['files'], 'path'))->toBe(PuntoVentaDeploymentFixture::PATHS);
        expect($fixture->manifest['composer_lock_sha256'])->toBe(hash_file('sha256', $fixture->project.'/composer.lock'));
        foreach ($fixture->manifest['files'] as $entry) {
            expect(hash_file('sha256', $fixture->release.'/payload/'.$entry['path']))->toBe($entry['sha256']);
            if ($entry['path'] === PuntoVentaDeploymentFixture::CONTROLLER) {
                expect($entry['before_sha256'])->toEqualCanonicalizing($fixture->allowedControllerHashes);
                expect($entry['before_sha256'])->toHaveCount(2);
                expect($entry['before_sha256'])->toContain(hash('sha256', $fixture->originalController));
            } else {
                expect($entry['before_sha256'])->toBeNull();
                expect(file_exists($fixture->project.'/'.$entry['path']))->toBeFalse();
            }
        }
        $before = $fixture->snapshot($fixture->directory);

        $result = $fixture->deploy();

        expect($result['exit'])->toBe(0);
        expect($result['stdout'])->toContain('PRECHECK_OK: 3 archivos verificados; 3 por instalar.', 'No se modificó la aplicación.');
        expect($result['stderr'])->toBe('');
        expect($fixture->snapshot($fixture->directory))->toBe($before);
        expect($fixture->backups())->toBe([]);
    } finally {
        $fixture->cleanup();
    }
})->with(['LF' => ["\n"], 'CRLF' => ["\r\n"]]);

test('points release apply backs up the exact controller and remains idempotent', function (string $lineEnding) {
    $fixture = new PuntoVentaDeploymentFixture($lineEnding);
    try {
        $before = $fixture->snapshot($fixture->project);
        $packageBefore = $fixture->snapshot($fixture->release);

        $result = $fixture->deploy(true);

        expect($result['exit'])->toBe(0);
        expect($result['stdout'])->toContain('PRECHECK_OK: 3 archivos verificados; 3 por instalar.', 'BACKUP:', 'INSTALLED:');
        expect($result['stderr'])->toBe('');
        expect($fixture->backups())->toHaveCount(1);
        $backup = $fixture->backups()[0];
        expect(fileperms($backup) & 0777)->toBe(0700);
        expect(fileperms($backup.'/backup-manifest.json') & 0777)->toBe(0600);
        $manifest = json_decode(file_get_contents($backup.'/backup-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($manifest['root'])->toBe($fixture->project);
        expect(array_column($manifest['files'], 'path'))->toBe(PuntoVentaDeploymentFixture::PATHS);
        foreach ($fixture->manifest['files'] as $entry) {
            expect(hash_file('sha256', $fixture->project.'/'.$entry['path']))->toBe($entry['sha256']);
            $original = $backup.'/originals/'.$entry['path'];
            if ($entry['path'] === PuntoVentaDeploymentFixture::CONTROLLER) {
                expect(fileperms($original) & 0777)->toBe(0600);
                expect(file_get_contents($original))->toBe($fixture->originalController);
                expect(hash_file('sha256', $original))->toBe(hash('sha256', $fixture->originalController));
                expect($manifest['files'][2]['before_sha256'])->toBe(hash('sha256', $fixture->originalController));
            } else {
                expect(file_exists($original))->toBeFalse();
            }
        }
        $after = $fixture->snapshot($fixture->project);
        foreach ($before as $relative => $metadata) {
            if ($relative !== PuntoVentaDeploymentFixture::CONTROLLER) {
                expect($after[$relative])->toBe($metadata);
            }
        }
        $expectedFiles = array_values(array_unique([...array_keys($before), ...PuntoVentaDeploymentFixture::PATHS, 'app/Support', 'app/Console', 'app/Console/Commands']));
        expect(array_keys($after))->toEqualCanonicalizing($expectedFiles);
        expect($fixture->snapshot($fixture->release))->toBe($packageBefore);
        $installed = $fixture->snapshot($fixture->directory);

        $repeat = $fixture->deploy(true);

        expect($repeat['exit'])->toBe(0);
        expect($repeat['stdout'])->toContain('ALREADY_INSTALLED:');
        expect($repeat['stdout'])->not->toContain('BACKUP:');
        expect($repeat['stderr'])->toBe('');
        expect($fixture->snapshot($fixture->directory))->toBe($installed);
        expect($fixture->backups())->toHaveCount(1);
    } finally {
        $fixture->cleanup();
    }
})->with(['LF' => ["\n"], 'CRLF' => ["\r\n"]]);

test('points release rejects a third controller hash before any deployment writes', function (string $lineEnding) {
    $fixture = new PuntoVentaDeploymentFixture($lineEnding);
    try {
        $unknown = $fixture->originalController.$lineEnding.'// Unknown production controller change.'.$lineEnding;
        $fixture->writeProjectFile(PuntoVentaDeploymentFixture::CONTROLLER, $unknown);
        expect($fixture->allowedControllerHashes)->not->toContain(hash('sha256', $unknown));
        $before = $fixture->snapshot($fixture->directory);

        $result = $fixture->deploy(true);

        expect($result['exit'])->toBe(1);
        expect($result['stderr'])->toContain('cambios de producción no reconocidos', PuntoVentaDeploymentFixture::CONTROLLER);
        expect($result['stdout'])->not->toContain('BACKUP:', 'INSTALLED:');
        expect($fixture->snapshot($fixture->directory))->toBe($before);
        expect($fixture->backups())->toBe([]);
        foreach (array_slice(PuntoVentaDeploymentFixture::PATHS, 0, 2) as $helper) {
            expect(file_exists($fixture->project.'/'.$helper))->toBeFalse();
        }
    } finally {
        $fixture->cleanup();
    }
})->with(['LF' => ["\n"], 'CRLF' => ["\r\n"]]);

final class PuntoVentaUpgradeFixture
{
    public const PREFIX = 'sanjusto-importador-puntos-20261209/';

    public const CHANGED_HELPER = 'app/Support/PuntoVentaImporter.php';

    public readonly PuntoVentaDeploymentFixture $base;

    public readonly string $archive;

    public readonly string $upgrade;

    public readonly array $priorManifest;

    public readonly array $priorContents;

    public ?array $manifest = null;

    public function __construct(
        bool $buildUpgrade = true,
        public readonly string $prefix = self::PREFIX,
        public readonly array $changedPaths = [self::CHANGED_HELPER],
    ) {
        $this->base = new PuntoVentaDeploymentFixture("\n");
        $this->archive = $this->base->directory.'/previous-release.zip';
        $this->upgrade = $this->base->directory.'/upgrade';

        try {
            $priorManifest = $this->base->manifest;
            $priorContents = [];
            foreach ($priorManifest['files'] as &$entry) {
                $contents = file_get_contents($this->base->release.'/payload/'.$entry['path']);
                if (in_array($entry['path'], $this->changedPaths, true)) {
                    $contents .= "\n// Synthetic prior revision for the points upgrade fixture.\n";
                }
                $priorContents[$entry['path']] = $contents;
                $entry['sha256'] = hash('sha256', $contents);
                $this->base->writeProjectFile($entry['path'], $contents);
            }
            unset($entry);
            $this->priorManifest = $priorManifest;
            $this->priorContents = $priorContents;
            $zip = new ZipArchive;
            if ($zip->open($this->archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new RuntimeException('Cannot create the synthetic previous release.');
            }
            try {
                $zip->addEmptyDir(rtrim($this->prefix, '/'));
                $zip->addFromString($this->prefix.'manifest.json', json_encode($priorManifest, JSON_THROW_ON_ERROR));
                foreach ($priorContents as $relative => $contents) {
                    $zip->addFromString($this->prefix.'payload/'.$relative, $contents);
                }
            } finally {
                $zip->close();
            }

            if ($buildUpgrade) {
                $built = $this->build();
                if ($built['exit'] !== 0) {
                    throw new RuntimeException('The upgrade builder failed: '.$built['stderr']);
                }
                $this->manifest = json_decode(file_get_contents($this->upgrade.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            }
        } catch (Throwable $error) {
            $this->base->cleanup();
            throw $error;
        }
    }

    public function build(): array
    {
        $repository = dirname(__DIR__, 2);

        return $this->base->process([
            PHP_BINARY, $repository.'/tools/build-puntos-release.php', $this->upgrade, '--previous='.$this->archive,
        ], $repository);
    }

    public function deploy(bool $apply = false): array
    {
        $command = [PHP_BINARY, $this->upgrade.'/deploy-puntos.php', '--root='.$this->base->project];
        if ($apply) {
            $command[] = '--apply';
        }

        return $this->base->process($command, $this->base->directory);
    }
}

test('points upgrade accepts a verified previous archive and updates only its changed files', function (string $prefix, string $expectedUpgrade, array $changedPaths) {
    $fixture = new PuntoVentaUpgradeFixture(prefix: $prefix, changedPaths: $changedPaths);
    try {
        expect($fixture->manifest['upgrade'])->toBe($expectedUpgrade);
        expect(array_column($fixture->manifest['files'], 'path'))->toBe(PuntoVentaDeploymentFixture::PATHS);
        foreach ($fixture->manifest['files'] as $entry) {
            expect($entry['before_sha256'])->toBe(hash('sha256', $fixture->priorContents[$entry['path']]));
            if (in_array($entry['path'], $changedPaths, true)) {
                expect($entry['before_sha256'])->not->toBe($entry['sha256']);
            } else {
                expect($entry['before_sha256'])->toBe($entry['sha256']);
            }
        }
        $before = $fixture->base->snapshot($fixture->base->directory);

        $check = $fixture->deploy();

        expect($check['exit'])->toBe(0);
        expect($check['stdout'])->toContain('PRECHECK_OK: 3 archivos verificados; '.count($changedPaths).' por instalar.');
        expect($check['stderr'])->toBe('');
        expect($fixture->base->snapshot($fixture->base->directory))->toBe($before);
        expect($fixture->base->backups())->toBe([]);
        $applicationBefore = $fixture->base->snapshot($fixture->base->project);

        $result = $fixture->deploy(true);

        expect($result['exit'])->toBe(0);
        expect($result['stdout'])->toContain('BACKUP:', 'INSTALLED:');
        expect($result['stderr'])->toBe('');
        expect($fixture->base->backups())->toHaveCount(1);
        $backup = $fixture->base->backups()[0];
        expect(fileperms($backup) & 0777)->toBe(0700);
        expect(fileperms($backup.'/backup-manifest.json') & 0777)->toBe(0600);
        $backupManifest = json_decode(file_get_contents($backup.'/backup-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        expect(array_column($backupManifest['files'], 'path'))->toBe($changedPaths);
        foreach ($changedPaths as $relative) {
            $original = $backup.'/originals/'.$relative;
            expect(fileperms($original) & 0777)->toBe(0600);
            expect(file_get_contents($original))->toBe($fixture->priorContents[$relative]);
        }
        $applicationAfter = $fixture->base->snapshot($fixture->base->project);
        expect(array_keys($applicationAfter))->toBe(array_keys($applicationBefore));
        foreach ($applicationBefore as $relative => $metadata) {
            if (! in_array($relative, $changedPaths, true)) {
                expect($applicationAfter[$relative])->toBe($metadata);
            }
        }
        foreach ($fixture->manifest['files'] as $entry) {
            expect(hash_file('sha256', $fixture->base->project.'/'.$entry['path']))->toBe($entry['sha256']);
        }
        $installed = $fixture->base->snapshot($fixture->base->directory);

        $repeat = $fixture->deploy(true);

        expect($repeat['exit'])->toBe(0);
        expect($repeat['stdout'])->toContain('ALREADY_INSTALLED:');
        expect($repeat['stderr'])->toBe('');
        expect($fixture->base->snapshot($fixture->base->directory))->toBe($installed);
        expect($fixture->base->backups())->toHaveCount(1);
    } finally {
        $fixture->base->cleanup();
    }
})->with([
    'initial points release' => [PuntoVentaUpgradeFixture::PREFIX, 'coordenadas-en-una-celda', [PuntoVentaUpgradeFixture::CHANGED_HELPER]],
    'coordinates release with current controller' => [
        'sanjusto-importador-coordenadas-20261209/', 'correcciones-de-provincia',
        [PuntoVentaUpgradeFixture::CHANGED_HELPER, 'app/Console/Commands/ImportPuntosVenta.php'],
    ],
    'province release with current controller' => [
        'sanjusto-importador-provincias-20261209/', 'correcciones-de-provincia',
        [PuntoVentaUpgradeFixture::CHANGED_HELPER, 'app/Console/Commands/ImportPuntosVenta.php'],
    ],
    'December 10 corrections with current command and controller' => [
        'sanjusto-correcciones-provincias-20261210/', 'correcciones-de-provincia',
        [PuntoVentaUpgradeFixture::CHANGED_HELPER],
    ],
    'December 10 corrections v2 with current command and controller' => [
        'sanjusto-correcciones-provincias-20261210-v2/', 'correcciones-de-provincia',
        [PuntoVentaUpgradeFixture::CHANGED_HELPER],
    ],
]);

test('points upgrade rejects an unknown helper hash before changing or backing up files', function () {
    $fixture = new PuntoVentaUpgradeFixture;
    try {
        $unknown = $fixture->priorContents[PuntoVentaUpgradeFixture::CHANGED_HELPER]."\n// Unknown production helper change.\n";
        $fixture->base->writeProjectFile(PuntoVentaUpgradeFixture::CHANGED_HELPER, $unknown);
        foreach ($fixture->manifest['files'] as $entry) {
            if ($entry['path'] === PuntoVentaUpgradeFixture::CHANGED_HELPER) {
                expect(hash('sha256', $unknown))->not->toBe($entry['before_sha256']);
                expect(hash('sha256', $unknown))->not->toBe($entry['sha256']);
            }
        }
        $before = $fixture->base->snapshot($fixture->base->directory);

        $result = $fixture->deploy(true);

        expect($result['exit'])->toBe(1);
        expect($result['stderr'])->toContain('cambios de producción no reconocidos', PuntoVentaUpgradeFixture::CHANGED_HELPER);
        expect($result['stdout'])->not->toContain('BACKUP:', 'INSTALLED:');
        expect($fixture->base->snapshot($fixture->base->directory))->toBe($before);
        expect($fixture->base->backups())->toBe([]);
    } finally {
        $fixture->base->cleanup();
    }
});

test('points upgrade builder rejects an altered previous payload before creating output', function () {
    $fixture = new PuntoVentaUpgradeFixture(false);
    try {
        $zip = new ZipArchive;
        expect($zip->open($fixture->archive))->toBeTrue();
        try {
            $zip->addFromString(PuntoVentaUpgradeFixture::PREFIX.'payload/'.PuntoVentaUpgradeFixture::CHANGED_HELPER, '<?php // Altered previous payload.');
        } finally {
            $zip->close();
        }
        $before = $fixture->base->snapshot($fixture->base->directory);

        $result = $fixture->build();

        expect($result['exit'])->not->toBe(0);
        expect($result['stderr'])->toContain('previous release payload is incomplete or changed');
        expect(is_dir($fixture->upgrade))->toBeFalse();
        expect($fixture->base->snapshot($fixture->base->directory))->toBe($before);
        expect($fixture->base->backups())->toBe([]);
    } finally {
        $fixture->base->cleanup();
    }
});

test('points upgrade builder rejects multiple recognized previous manifests without creating output', function (string $firstPrefix, string $secondPrefix) {
    $fixture = new PuntoVentaUpgradeFixture(false, prefix: $firstPrefix);
    try {
        $zip = new ZipArchive;
        expect($zip->open($fixture->archive))->toBeTrue();
        try {
            $zip->addFromString(
                $secondPrefix.'manifest.json',
                json_encode($fixture->priorManifest, JSON_THROW_ON_ERROR),
            );
        } finally {
            $zip->close();
        }
        $before = $fixture->base->snapshot($fixture->base->directory);

        $result = $fixture->build();

        expect($result['exit'])->not->toBe(0);
        expect($result['stderr'])->toContain('exactly one recognized manifest');
        expect(is_dir($fixture->upgrade))->toBeFalse();
        expect($fixture->base->snapshot($fixture->base->directory))->toBe($before);
        expect($fixture->base->backups())->toBe([]);
    } finally {
        $fixture->base->cleanup();
    }
})->with([
    'points and coordinates manifests' => [PuntoVentaUpgradeFixture::PREFIX, 'sanjusto-importador-coordenadas-20261209/'],
    'December 10 original and v2 manifests' => ['sanjusto-correcciones-provincias-20261210/', 'sanjusto-correcciones-provincias-20261210-v2/'],
]);
