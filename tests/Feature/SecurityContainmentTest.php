<?php

use App\Models\Admin;
use App\Models\Contacto;
use App\Models\Logos;
use App\Models\NosotrosBanner;
use App\Support\IncidentContainment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');
    Storage::fake('public');
    $this->publicRoot = Storage::disk('public')->path('');
    $this->privateParent = sys_get_temp_dir().'/sanjusto-containment-test-'.bin2hex(random_bytes(8));
    mkdir($this->privateParent, 0700);
    $this->safeBytes = 'harmless synthetic incident fixture';
    Storage::disk('public')->put(IncidentContainment::MEDIA_PATH, $this->safeBytes);
    NosotrosBanner::create(['media' => IncidentContainment::MEDIA_PATH]);
    $this->containment = new IncidentContainment($this->publicRoot, $this->privateParent.'/evidence', hash('sha256', $this->safeBytes));
});

afterEach(function () {
    File::deleteDirectory($this->privateParent);
});

test('containment planning makes no database or file changes', function () {
    $before = DB::table('nosotros_banners')->first();

    expect($this->containment->plan()['state'])->toBe('ready');

    expect(DB::table('nosotros_banners')->first())->toEqual($before);
    expect(Storage::disk('public')->get(IncidentContainment::MEDIA_PATH))->toBe($this->safeBytes);
    expect(is_dir($this->privateParent.'/evidence'))->toBeFalse();
});

test('containment hides only the identified banner and preserves private evidence', function () {
    Storage::disk('public')->put('images/keep-original.png', 'keep this unrelated file');
    Logos::create(['logo_principal' => 'images/keep-original.png']);
    $logosBefore = DB::table('logos')->first();

    $result = $this->containment->apply();

    expect($result['state'])->toBe('contained');
    expect($result['public_file_removed'])->toBeTrue();
    expect(DB::table('nosotros_banners')->value('media'))->toBeNull();
    expect(Storage::disk('public')->exists(IncidentContainment::MEDIA_PATH))->toBeFalse();
    expect(Storage::disk('public')->get('images/keep-original.png'))->toBe('keep this unrelated file');
    expect(DB::table('logos')->first())->toEqual($logosBefore);
    $directory = $result['evidence_directory'];
    expect(file_get_contents($directory.'/evidence-copy.png'))->toBe($this->safeBytes);
    expect(file_get_contents($directory.'/quarantined-original.png'))->toBe($this->safeBytes);
    expect(fileperms($directory) & 0777)->toBe(0700);
    expect(fileperms($directory.'/manifest.json') & 0777)->toBe(0600);
    $manifest = json_decode(file_get_contents($directory.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    expect($manifest['plan']['row']['media'])->toBe(IncidentContainment::MEDIA_PATH);
    expect($this->containment->apply()['state'])->toBe('already_absent');
});

test('containment refuses mismatched content without changing anything', function () {
    Storage::disk('public')->put(IncidentContainment::MEDIA_PATH, 'already replaced with different content');

    expect(fn () => $this->containment->apply())->toThrow(RuntimeException::class);

    expect(DB::table('nosotros_banners')->value('media'))->toBe(IncidentContainment::MEDIA_PATH);
    expect(is_dir($this->privateParent.'/evidence'))->toBeFalse();
});

test('containment never stores evidence in the published disk', function () {
    $service = new IncidentContainment($this->publicRoot, rtrim($this->publicRoot, '/').'/unsafe-evidence', hash('sha256', $this->safeBytes));

    expect(fn () => $service->apply())->toThrow(RuntimeException::class);

    expect(DB::table('nosotros_banners')->value('media'))->toBe(IncidentContainment::MEDIA_PATH);
    expect(Storage::disk('public')->exists(IncidentContainment::MEDIA_PATH))->toBeTrue();
});

test('containment refuses unexpected references instead of breaking other images', function () {
    Logos::create(['logo_principal' => IncidentContainment::MEDIA_PATH]);

    expect(fn () => $this->containment->apply())->toThrow(RuntimeException::class);

    expect(DB::table('nosotros_banners')->value('media'))->toBe(IncidentContainment::MEDIA_PATH);
});

test('containment does not overwrite a replacement banner supplied by the owner', function () {
    DB::table('nosotros_banners')->update(['media' => 'images/restored-brand.png']);

    expect($this->containment->apply()['state'])->toBe('contained');
    expect(DB::table('nosotros_banners')->value('media'))->toBe('images/restored-brand.png');
});

test('nosotros continues to render without a banner after containment', function () {
    Logos::create(['logo_principal' => 'logos/principal.png', 'logo_secundario' => 'logos/secundario.png']);
    Contacto::create();
    $this->containment->apply();

    $response = $this->get('/nosotros?lang=es');

    $response->assertOk();
    $response->assertDontSee(IncidentContainment::MEDIA_PATH, false);
    $response->assertSee('Cómo hacemos las cosas');
});

test('banner updates reject active content and keep the previous media', function (string $filename, string $mime) {
    $admin = Admin::create(['name' => 'banner-security-test', 'password' => 'test-password']);
    $file = UploadedFile::fake()->createWithContent($filename, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

    $this->actingAs($admin, 'admin')->withSession(['password_hash_admin' => $admin->getAuthPassword()])
        ->post('/admin/updateNosotrosBanner', ['media' => $file])
        ->assertSessionHasErrors('media');

    expect(DB::table('nosotros_banners')->value('media'))->toBe(IncidentContainment::MEDIA_PATH);
})->with([['test.svg', 'image/svg+xml'], ['test.php', 'text/x-php'], ['test.html', 'text/html']]);

test('banner updates continue to accept valid images without deleting unrelated files', function () {
    $admin = Admin::create(['name' => 'banner-image-test', 'password' => 'test-password']);
    $this->actingAs($admin, 'admin')->withSession(['password_hash_admin' => $admin->getAuthPassword()])
        ->post('/admin/updateNosotrosBanner', ['media' => UploadedFile::fake()->image('banner.png')])
        ->assertSessionHasNoErrors();

    $newPath = DB::table('nosotros_banners')->value('media');
    expect($newPath)->not->toBe(IncidentContainment::MEDIA_PATH);
    Storage::disk('public')->assertExists($newPath);
    Storage::disk('public')->assertExists(IncidentContainment::MEDIA_PATH);
});

test('legacy mutating utilities no longer execute through HTTP', function (string $uri) {
    $before = DB::table('imagen_productos')->count();

    $this->get($uri)->assertNotFound();
    $this->post($uri)->assertNotFound();

    expect(DB::table('imagen_productos')->count())->toBe($before);
})->with(['/fix-images', '/imagenes-prod', '/agregar-marca']);
