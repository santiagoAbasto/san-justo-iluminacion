<?php

use Symfony\Component\Process\Process;

final class SecurityDeploymentFixture
{
    public readonly string $directory;

    public readonly string $project;

    public readonly string $release;

    public array $manifest;

    private string $repository;

    public function __construct(bool $logoOverlay = false)
    {
        $this->repository = dirname(__DIR__, 2);
        $temporaryParent = realpath(sys_get_temp_dir());
        if ($temporaryParent === false) {
            throw new RuntimeException('The temporary directory is unavailable.');
        }
        $this->directory = $temporaryParent.'/sanjusto-deployment-test-'.bin2hex(random_bytes(12));
        $this->project = $this->directory.'/application';
        $this->release = $this->directory.'/release';
        mkdir($this->directory, 0700);

        try {
            $buildCommand = [PHP_BINARY, $this->repository.'/tools/build-security-release.php', $this->release];
            if ($logoOverlay) {
                $buildCommand[] = '--logo-overlay';
            }
            $build = $this->process($buildCommand, $this->repository);
            if ($build['exit'] !== 0) {
                throw new RuntimeException('The release builder failed: '.$build['stderr']);
            }
            $this->manifest = json_decode(file_get_contents($this->release.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            mkdir($this->project, 0700);
            mkdir($this->project.'/public', 0755);
            mkdir($this->project.'/storage/app/public', 0755, true);
            symlink($this->repository.'/vendor', $this->project.'/vendor');
            copy($this->repository.'/composer.lock', $this->project.'/composer.lock');

            foreach ($this->manifest['files'] as $entry) {
                if ($entry['before_sha256'] === null) {
                    continue;
                }
                $baseline = $this->process(['git', '-c', 'core.fsmonitor=false', 'show', '051f11b478f2c479f4344327f0313ce83490731c:'.$entry['path']], $this->repository);
                if ($baseline['exit'] !== 0 || hash('sha256', $baseline['stdout']) !== $entry['before_sha256']) {
                    throw new RuntimeException('The Git baseline does not match the release manifest.');
                }
                $this->writeProjectFile($entry['path'], $baseline['stdout']);
            }

            // These files must neither run nor be installed/overwritten by this release.
            $this->writeProjectFile('artisan', '<?php throw new RuntimeException("The fixture artisan must never run.");');
            $this->writeProjectFile('bootstrap/app.php', '<?php throw new RuntimeException("The fixture application must never bootstrap.");');
            $this->writeProjectFile('.env', "APP_KEY=synthetic-fixture-only\nDB_CONNECTION=do-not-connect\n");
            $this->writeProjectFile('app/Http/Controllers/ProductoController.php', "<?php\n// Unrelated server catalog change.\n");
            $this->writeProjectFile('resources/views/home.blade.php', 'Unrelated server home change.');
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
        $command = [PHP_BINARY, $this->release.'/deploy-security.php', '--root='.$this->project];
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
            // Do not follow the vendor symlink into the real workspace.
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
        return glob($this->directory.'/backup-seguridad-*', GLOB_ONLYDIR) ?: [];
    }

    public function ensurePendingChange(): void
    {
        foreach ($this->manifest['files'] as $entry) {
            if ($entry['before_sha256'] !== $entry['sha256']) {
                return;
            }
        }

        // Keep exercising an actual install after this release itself becomes HEAD.
        // Only the disposable fixture and its trusted manifest are adjusted.
        foreach ($this->manifest['files'] as &$entry) {
            if ($entry['before_sha256'] !== null) {
                $prior = file_get_contents($this->project.'/'.$entry['path'])."\n// Synthetic prior revision for deployment testing.\n";
                $this->writeProjectFile($entry['path'], $prior);
                $entry['before_sha256'] = hash('sha256', $prior);
                unset($entry);
                file_put_contents($this->release.'/manifest.json', json_encode($this->manifest, JSON_THROW_ON_ERROR));

                return;
            }
        }
        unset($entry);
        throw new RuntimeException('The release has no existing file to exercise installation.');
    }

    public function cleanup(): void
    {
        $temporaryParent = realpath(sys_get_temp_dir());
        if (dirname($this->directory) !== $temporaryParent
            || ! preg_match('/^sanjusto-deployment-test-[a-f0-9]{24}$/D', basename($this->directory))
            || is_link($this->directory)) {
            throw new RuntimeException('Refusing cleanup outside the exact temporary fixture.');
        }
        if (! is_dir($this->directory)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            if ($file->isLink() || $file->isFile()) {
                unlink($file->getPathname());
            } else {
                rmdir($file->getPathname());
            }
        }
        rmdir($this->directory);
    }
}

describe('standalone security release deployment', function () {
    beforeEach(function () {
        $this->deploymentFixture = new SecurityDeploymentFixture;
    });

    afterEach(function () {
        if (isset($this->deploymentFixture)) {
            $this->deploymentFixture->cleanup();
        }
    });

    test('builder packages only the security allowlist and dry run does not mutate the fixture', function () {
        $fixture = $this->deploymentFixture;
        $manifest = $fixture->manifest;
        $paths = array_column($manifest['files'], 'path');
        expect($manifest['version'])->toBe(1);
        expect($manifest['composer_lock_sha256'])->toBe(hash_file('sha256', $fixture->project.'/composer.lock'));
        expect($paths)->toHaveCount(count(array_unique($paths)));
        expect($paths)->not->toContain('app/Http/Controllers/ProductoController.php', 'resources/views/home.blade.php', '.env');
        expect($paths)->toContain('app/Support/IncidentContainment.php', 'app/Http/Middleware/AuthenticateAdminSession.php', 'routes/admin_auth.php');
        expect(array_search('app/Support/SecurityAudit.php', $paths, true))->toBeLessThan(array_search('app/Http/Controllers/AdminAuthController.php', $paths, true));
        expect(array_search('app/Http/Middleware/AuthenticateAdminSession.php', $paths, true))->toBeLessThan(array_search('routes/admin_auth.php', $paths, true));
        foreach ($manifest['files'] as $entry) {
            expect(hash_file('sha256', $fixture->release.'/payload/'.$entry['path']))->toBe($entry['sha256']);
            expect(str_starts_with($entry['path'], 'vendor/') || str_starts_with($entry['path'], 'public/') || str_starts_with($entry['path'], 'tests/'))->toBeFalse();
        }
        $before = $fixture->snapshot($fixture->directory);

        $result = $fixture->deploy();

        expect($result['exit'])->toBe(0);
        expect($result['stdout'])->toContain('PRECHECK_OK', 'No se modificó la aplicación.');
        expect($result['stderr'])->toBe('');
        expect($fixture->snapshot($fixture->directory))->toBe($before);
        expect($fixture->backups())->toBe([]);
    });

    test('unknown production changes abort apply before any file or backup is written', function () {
        $fixture = $this->deploymentFixture;
        $existing = array_values(array_filter($fixture->manifest['files'], static fn ($file) => $file['before_sha256'] !== null));
        $entry = $existing[0] ?? null;
        expect($entry)->toBeArray();
        $fixture->writeProjectFile($entry['path'], file_get_contents($fixture->project.'/'.$entry['path'])."\n// Unknown production change.\n");
        $before = $fixture->snapshot($fixture->directory);

        $result = $fixture->deploy(true);

        expect($result['exit'])->toBe(1);
        expect($result['stderr'])->toContain('cambios de producción no reconocidos', $entry['path']);
        expect($result['stdout'])->not->toContain('INSTALLED');
        expect($fixture->snapshot($fixture->directory))->toBe($before);
        expect($fixture->backups())->toBe([]);
    });

    test('apply installs verified hashes and preserves original bytes in a private backup', function () {
        $fixture = $this->deploymentFixture;
        $fixture->ensurePendingChange();
        $releaseBefore = $fixture->snapshot($fixture->release);
        $preserved = [];
        foreach (['.env', 'artisan', 'bootstrap/app.php', 'app/Http/Controllers/ProductoController.php', 'resources/views/home.blade.php', 'composer.lock'] as $path) {
            $preserved[$path] = hash_file('sha256', $fixture->project.'/'.$path);
        }

        $result = $fixture->deploy(true);

        expect($result['exit'])->toBe(0);
        expect($result['stdout'])->toContain('PRECHECK_OK', 'BACKUP:', 'INSTALLED:');
        expect($result['stderr'])->toBe('');
        expect($fixture->backups())->toHaveCount(1);
        $backup = $fixture->backups()[0];
        expect(fileperms($backup) & 0777)->toBe(0700);
        expect(fileperms($backup.'/backup-manifest.json') & 0777)->toBe(0600);
        $backupManifest = json_decode(file_get_contents($backup.'/backup-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($backupManifest['root'])->toBe($fixture->project);
        $changed = array_values(array_filter($fixture->manifest['files'], static fn ($entry) => $entry['before_sha256'] !== $entry['sha256']));
        expect($backupManifest['files'])->toHaveCount(count($changed));
        foreach ($fixture->manifest['files'] as $entry) {
            expect(hash_file('sha256', $fixture->project.'/'.$entry['path']))->toBe($entry['sha256']);
            if ($entry['before_sha256'] !== null && $entry['before_sha256'] !== $entry['sha256']) {
                $original = $backup.'/originals/'.$entry['path'];
                expect(hash_file('sha256', $original))->toBe($entry['before_sha256']);
                expect(fileperms($original) & 0777)->toBe(0600);
            } elseif ($entry['before_sha256'] === null) {
                expect(file_exists($backup.'/originals/'.$entry['path']))->toBeFalse();
            }
        }
        foreach ($preserved as $path => $hash) {
            expect(hash_file('sha256', $fixture->project.'/'.$path))->toBe($hash);
        }
        expect(readlink($fixture->project.'/vendor'))->toBe(dirname(__DIR__, 2).'/vendor');
        expect($fixture->snapshot($fixture->release))->toBe($releaseBefore);
    });

    test('repeating apply is idempotent and creates no additional backup', function () {
        $fixture = $this->deploymentFixture;
        $fixture->ensurePendingChange();
        expect($fixture->deploy(true)['exit'])->toBe(0);
        $before = $fixture->snapshot($fixture->directory);

        $result = $fixture->deploy(true);

        expect($result['exit'])->toBe(0);
        expect($result['stdout'])->toContain('ALREADY_INSTALLED:');
        expect($result['stdout'])->not->toContain('BACKUP:');
        expect($result['stderr'])->toBe('');
        expect($fixture->snapshot($fixture->directory))->toBe($before);
        expect($fixture->backups())->toHaveCount(1);
    });

    test('logo overlay accepts the installed first patch and installs only two new files', function () {
        $fixture = new SecurityDeploymentFixture(true);
        try {
            $newFiles = ['app/Support/RestoreIncidentLogo.php', 'app/Console/Commands/RestoreIncidentLogo.php'];
            foreach ($fixture->manifest['files'] as $entry) {
                if (! in_array($entry['path'], $newFiles, true)) {
                    $fixture->writeProjectFile($entry['path'], file_get_contents($fixture->release.'/payload/'.$entry['path']));
                }
            }
            expect($fixture->manifest['files'])->toHaveCount(26);
            expect(hash_file('sha256', $fixture->release.'/originales/logo-principal-original.png'))
                ->toBe('c15dd295cbfbe54eb36165958dc9cc225b6ba30fe9f3e96cf0b970ee3b3216ab');

            $check = $fixture->deploy();
            expect($check['exit'])->toBe(0);
            expect($check['stdout'])->toContain('26 archivos verificados; 2 por instalar.');

            $result = $fixture->deploy(true);
            expect($result['exit'])->toBe(0);
            expect($result['stdout'])->toContain('INSTALLED:');
            $backup = $fixture->backups()[0];
            $backupManifest = json_decode(file_get_contents($backup.'/backup-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
            expect(array_column($backupManifest['files'], 'path'))->toEqualCanonicalizing($newFiles);
            foreach ($fixture->manifest['files'] as $entry) {
                expect(hash_file('sha256', $fixture->project.'/'.$entry['path']))->toBe($entry['sha256']);
            }
            expect($fixture->deploy(true)['stdout'])->toContain('ALREADY_INSTALLED:');
        } finally {
            $fixture->cleanup();
        }
    });
});
