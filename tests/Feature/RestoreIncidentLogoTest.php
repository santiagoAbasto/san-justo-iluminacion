<?php

use App\Models\Logos;
use App\Models\NosotrosBanner;
use App\Support\RestoreIncidentLogo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');
    Storage::fake('public');
    $this->logoPublicRoot = Storage::disk('public')->path('');
    $this->logoPrivateParent = sys_get_temp_dir().'/sanjusto-logo-test-'.bin2hex(random_bytes(8));
    mkdir($this->logoPrivateParent, 0700);
    $this->incidentBytes = 'harmless synthetic incident logo';
    $this->originalBytes = 'harmless synthetic verified brand logo';
    $this->logoOriginalPath = $this->logoPrivateParent.'/original.png';
    file_put_contents($this->logoOriginalPath, $this->originalBytes);
    Storage::disk('public')->put(RestoreIncidentLogo::MEDIA_PATH, $this->incidentBytes);
    Storage::disk('public')->put('logos/keep-footer.png', 'legitimate footer');
    Storage::disk('public')->put('logos/keep-scroll.png', 'legitimate scroll');
    $this->logoRow = Logos::create([
        'id' => 17, 'logo_principal' => RestoreIncidentLogo::MEDIA_PATH,
        'logo_secundario' => 'logos/keep-footer.png', 'logo_tres' => 'logos/keep-scroll.png',
    ]);
    $this->logoServiceArgs = [
        $this->logoPublicRoot, $this->logoPrivateParent.'/evidence', $this->logoOriginalPath,
        hash('sha256', $this->incidentBytes), hash('sha256', $this->originalBytes),
    ];
    $this->logoRestoration = new RestoreIncidentLogo(...$this->logoServiceArgs);
});

afterEach(function () {
    File::deleteDirectory($this->logoPrivateParent);
});

test('logo restoration plan changes neither database nor files', function () {
    $before = DB::table('logos')->first();
    expect($this->logoRestoration->plan()['state'])->toBe('ready');
    expect(DB::table('logos')->first())->toEqual($before);
    Storage::disk('public')->assertMissing(RestoreIncidentLogo::REPLACEMENT_PATH);
    expect(Storage::disk('public')->get(RestoreIncidentLogo::MEDIA_PATH))->toBe($this->incidentBytes);
    expect(is_dir($this->logoPrivateParent.'/evidence'))->toBeFalse();
});

test('logo restoration updates only the identified primary logo and preserves private evidence', function () {
    $before = DB::table('logos')->first();
    $result = $this->logoRestoration->apply();
    $after = DB::table('logos')->first();

    expect($result['state'])->toBe('restored');
    expect($after->id)->toBe(17);
    expect($after->logo_principal)->toBe(RestoreIncidentLogo::REPLACEMENT_PATH);
    expect($after->logo_secundario)->toBe($before->logo_secundario);
    expect($after->logo_tres)->toBe($before->logo_tres);
    expect(Storage::disk('public')->get(RestoreIncidentLogo::REPLACEMENT_PATH))->toBe($this->originalBytes);
    expect(Storage::disk('public')->get('logos/keep-footer.png'))->toBe('legitimate footer');
    expect(Storage::disk('public')->get('logos/keep-scroll.png'))->toBe('legitimate scroll');
    Storage::disk('public')->assertMissing(RestoreIncidentLogo::MEDIA_PATH);

    $directory = $result['evidence_directory'];
    expect(fileperms($directory) & 0777)->toBe(0700);
    foreach (['evidence-copy.png', 'quarantined-original.png', 'manifest.json'] as $name) {
        expect(fileperms($directory.'/'.$name) & 0777)->toBe(0600);
    }
    expect(file_get_contents($directory.'/evidence-copy.png'))->toBe($this->incidentBytes);
    expect(file_get_contents($directory.'/quarantined-original.png'))->toBe($this->incidentBytes);
    $manifest = json_decode(file_get_contents($directory.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    expect($manifest['plan']['row'])->toEqual((array) $before);
    expect($this->logoRow->fresh()->logo_principal)->toEndWith('/storage/'.RestoreIncidentLogo::REPLACEMENT_PATH);
});

test('logo restoration works independently of an already removed Nosotros banner', function () {
    NosotrosBanner::create(['media' => null]);
    expect($this->logoRestoration->apply()['state'])->toBe('restored');
    expect(DB::table('nosotros_banners')->value('media'))->toBeNull();
});

test('logo restoration is idempotent after verified replacement and quarantine', function () {
    $this->logoRestoration->apply();
    $before = DB::table('logos')->first();
    $evidenceRuns = glob($this->logoPrivateParent.'/evidence/logo-*');
    unlink($this->logoOriginalPath);

    expect($this->logoRestoration->apply()['state'])->toBe('already_restored');
    expect(DB::table('logos')->first())->toEqual($before);
    expect(glob($this->logoPrivateParent.'/evidence/logo-*'))->toBe($evidenceRuns);
});

test('logo restoration refuses changed incident original or destination bytes', function (string $which) {
    $path = match ($which) {
        'incident' => Storage::disk('public')->path(RestoreIncidentLogo::MEDIA_PATH),
        'original' => $this->logoOriginalPath,
        'destination' => Storage::disk('public')->path(RestoreIncidentLogo::REPLACEMENT_PATH),
    };
    file_put_contents($path, 'different content that must not be overwritten');
    $before = DB::table('logos')->first();

    expect(fn () => $this->logoRestoration->apply())->toThrow(RuntimeException::class);

    expect(DB::table('logos')->first())->toEqual($before);
    expect(file_get_contents($path))->toBe('different content that must not be overwritten');
    expect(is_dir($this->logoPrivateParent.'/evidence'))->toBeFalse();
})->with(['incident', 'original', 'destination']);

test('logo restoration accepts an existing verified replacement without overwriting it', function () {
    Storage::disk('public')->put(RestoreIncidentLogo::REPLACEMENT_PATH, $this->originalBytes);
    $path = Storage::disk('public')->path(RestoreIncidentLogo::REPLACEMENT_PATH);
    $inode = fileinode($path);

    expect($this->logoRestoration->apply()['state'])->toBe('restored');
    expect(fileinode($path))->toBe($inode);
});

test('logo restoration refuses other references to the same known filename', function (string $reference) {
    match ($reference) {
        'footer' => DB::table('logos')->where('id', 17)->update(['logo_secundario' => RestoreIncidentLogo::MEDIA_PATH]),
        'another primary' => Logos::create(['logo_principal' => RestoreIncidentLogo::MEDIA_PATH]),
        'banner' => NosotrosBanner::create(['media' => RestoreIncidentLogo::MEDIA_PATH]),
    };
    $before = DB::table('logos')->get();

    expect(fn () => $this->logoRestoration->apply())->toThrow(RuntimeException::class);

    expect(DB::table('logos')->get())->toEqual($before);
    expect(Storage::disk('public')->get(RestoreIncidentLogo::MEDIA_PATH))->toBe($this->incidentBytes);
    expect(is_dir($this->logoPrivateParent.'/evidence'))->toBeFalse();
})->with(['footer', 'another primary', 'banner']);

test('logo restoration refuses to overwrite a primary image already replaced by the operator', function () {
    DB::table('logos')->where('id', 17)->update(['logo_principal' => 'logos/operator-restored.png']);

    expect(fn () => $this->logoRestoration->apply())->toThrow(RuntimeException::class);
    expect(DB::table('logos')->value('logo_principal'))->toBe('logos/operator-restored.png');
    Storage::disk('public')->assertExists(RestoreIncidentLogo::MEDIA_PATH);
});

test('logo installation failure happens before database changes and retains evidence', function () {
    $service = new class(...$this->logoServiceArgs) extends RestoreIncidentLogo
    {
        protected function installReplacement(string $source, string $destination): void
        {
            throw new RuntimeException('Synthetic image copy failure');
        }
    };
    $before = DB::table('logos')->first();

    expect(fn () => $service->apply())->toThrow(RuntimeException::class, 'Synthetic image copy failure');

    expect(DB::table('logos')->first())->toEqual($before);
    Storage::disk('public')->assertMissing(RestoreIncidentLogo::REPLACEMENT_PATH);
    Storage::disk('public')->assertExists(RestoreIncidentLogo::MEDIA_PATH);
    $directories = glob($this->logoPrivateParent.'/evidence/logo-*');
    expect($directories)->toHaveCount(1);
    expect(file_get_contents($directories[0].'/evidence-copy.png'))->toBe($this->incidentBytes);
});

test('logo restoration refuses concurrent changes to a different field in the same row', function () {
    $service = new class(...$this->logoServiceArgs) extends RestoreIncidentLogo
    {
        protected function installReplacement(string $source, string $destination): void
        {
            parent::installReplacement($source, $destination);
            DB::table('logos')->where('id', 17)->update(['logo_tres' => 'logos/operator-scroll.png']);
        }
    };

    expect(fn () => $service->apply())->toThrow(RuntimeException::class, 'Los logos cambiaron');
    expect(DB::table('logos')->value('logo_principal'))->toBe(RestoreIncidentLogo::MEDIA_PATH);
    expect(DB::table('logos')->value('logo_tres'))->toBe('logos/operator-scroll.png');
    Storage::disk('public')->assertExists(RestoreIncidentLogo::MEDIA_PATH);
});

test('logo evidence must remain outside published directories', function () {
    $arguments = $this->logoServiceArgs;
    $arguments[1] = rtrim($this->logoPublicRoot, '/').'/evidence';
    $service = new RestoreIncidentLogo(...$arguments);

    expect(fn () => $service->apply())->toThrow(RuntimeException::class);
    expect(DB::table('logos')->value('logo_principal'))->toBe(RestoreIncidentLogo::MEDIA_PATH);
    Storage::disk('public')->assertMissing(RestoreIncidentLogo::REPLACEMENT_PATH);
});

test('logo restoration refuses a symbolic destination even with matching bytes', function () {
    symlink($this->logoOriginalPath, Storage::disk('public')->path(RestoreIncidentLogo::REPLACEMENT_PATH));

    expect(fn () => $this->logoRestoration->apply())->toThrow(RuntimeException::class);
    expect(DB::table('logos')->value('logo_principal'))->toBe(RestoreIncidentLogo::MEDIA_PATH);
    expect(file_get_contents($this->logoOriginalPath))->toBe($this->originalBytes);
});
