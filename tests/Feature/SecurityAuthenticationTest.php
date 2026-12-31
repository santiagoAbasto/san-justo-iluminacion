<?php

use App\Models\Admin;
use App\Models\User;
use App\Support\SecurityAudit;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    expect(config('database.default'))->toBe('sqlite');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');
    Mail::fake();
    Notification::fake();
    Log::spy();
    Log::shouldReceive('build')->andReturnSelf()->byDefault();
});

test('admin and customer credentials authenticate only their explicit guards', function () {
    $admin = Admin::create(['name' => 'Shared Login', 'password' => 'valid-password']);
    $client = User::factory()->create([
        'id' => $admin->id, 'name' => $admin->name, 'password' => 'valid-password', 'autorizado' => true,
    ]);

    $this->post('/login', ['usuario' => $client->name, 'password' => 'valid-password'])->assertRedirect('/privada/productos');
    $this->assertAuthenticatedAs($client, 'web');
    $this->assertGuest('admin');

    $this->post('/adm', ['name' => $admin->name, 'password' => 'valid-password'])->assertRedirect('/admin/dashboard');
    $this->assertAuthenticatedAs($admin, 'admin');
    $this->assertAuthenticatedAs($client, 'web');
    $this->get('/admin/administradores')->assertOk();

    Log::shouldHaveReceived('notice')->with('security.audit', Mockery::on(
        fn ($entry) => $entry['event'] === 'admin.login.succeeded' && $entry['admin_id'] === $admin->id,
    ))->once();
});

test('an authenticated customer cannot access admin editors', function () {
    $client = User::factory()->create(['autorizado' => true]);

    $this->actingAs($client, 'web')->get('/admin/administradores')->assertRedirect();

    $this->assertGuest('admin');
    $this->assertAuthenticatedAs($client, 'web');
});

test('login rejects non string credentials before authenticating', function (string $path, string $field) {
    $this->postJson($path, [$field => ['unexpected-array'], 'password' => ['unexpected-array']])
        ->assertUnprocessable()->assertJsonValidationErrors([$field, 'password']);

    $this->assertGuest('admin');
    $this->assertGuest('web');
})->with([
    'admin' => ['/adm', 'name'],
    'legacy username' => ['/login', 'usuario'],
    'legacy name' => ['/login', 'name'],
    'legacy email' => ['/login', 'email'],
]);

test('admin login limits failed attempts by account and IP', function () {
    $admin = Admin::create(['name' => 'Limited Admin', 'password' => 'valid-password']);
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.22'])
            ->post('/adm', ['name' => $admin->name, 'password' => 'wrong-password'])
            ->assertSessionHasErrors('name');
    }

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.22'])
        ->post('/adm', ['name' => $admin->name, 'password' => 'valid-password'])
        ->assertTooManyRequests()->assertHeader('Retry-After');
    $this->assertGuest('admin');

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.23'])
        ->post('/adm', ['name' => $admin->name, 'password' => 'valid-password'])
        ->assertRedirect('/admin/dashboard');
    $this->assertAuthenticatedAs($admin, 'admin');

    Log::shouldHaveReceived('notice')->with('security.audit', Mockery::on(
        fn ($entry) => $entry['event'] === 'admin.login.failed' && ! array_key_exists('name', $entry),
    ))->times(5);
});

test('legacy user login limits attempts across supported field aliases', function () {
    $user = User::factory()->unverified()->create(['autorizado' => true]);
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $field = $attempt % 2 === 0 ? 'usuario' : 'email';
        $this->post('/login', [$field => $user->email, 'password' => 'wrong-password'])
            ->assertSessionHasErrors('login');
    }

    $this->post('/login', ['name' => $user->email, 'password' => 'password'])
        ->assertTooManyRequests();
    $this->assertGuest('web');

    $other = User::factory()->unverified()->create(['autorizado' => true]);
    $this->post('/login', ['usuario' => $other->name, 'password' => 'password'])
        ->assertRedirect('/privada/productos');
    $this->assertAuthenticatedAs($other, 'web');
});

test('public registration ignores authorization and commercial privileges without changing existing clients', function () {
    $legacy = User::factory()->create([
        'autorizado' => true, 'rol' => 'vendedor', 'descuento_uno' => 30,
    ]);
    $legacyAttributes = $legacy->fresh()->getRawOriginal();

    $this->post('/register', [
        'name' => 'New Client', 'email' => 'new-client@example.test',
        'password' => 'valid-password', 'password_confirmation' => 'valid-password',
        'cuit' => '20-12345678-9', 'rol' => 'vendedor', 'autorizado' => true,
        'descuento_uno' => 90, 'descuento_dos' => 80, 'descuento_tres' => 70,
        'lista_de_precios_id' => 99999, 'vendedor_id' => $legacy->id, 'sucursales' => [99999],
    ])->assertRedirect('/')->assertSessionHasNoErrors();

    $new = User::where('email', 'new-client@example.test')->firstOrFail();
    expect($new->rol)->toBe('cliente');
    expect((bool) $new->autorizado)->toBeFalse();
    expect([(int) $new->descuento_uno, (int) $new->descuento_dos, (int) $new->descuento_tres])->toBe([0, 0, 0]);
    expect($new->vendedor_id)->toBeNull();
    expect($new->lista_de_precios_id)->toBeNull();
    expect($legacy->fresh()->getRawOriginal())->toBe($legacyAttributes);
    $this->assertGuest('web');
    $this->assertGuest('admin');
    Mail::assertNothingSent();
    Notification::assertNothingSent();
});

test('admin updates keep the existing route id and update only the intended account', function () {
    $actor = Admin::create(['name' => 'Acting Admin', 'password' => 'original-password']);
    $target = Admin::create(['name' => 'Target Admin', 'password' => 'original-password']);
    $actorHash = $actor->getAuthPassword();
    $uri = route('admin.update', ['id' => $target->id], false);

    expect($uri)->toBe('/admin/update/'.$target->id);
    $this->actingAs($actor, 'admin')->withSession(['password_hash_admin' => $actorHash])
        ->from('/admin/administradores')->put($uri, [
            'name' => 'Updated Admin', 'password' => 'replacement-password',
        ])->assertRedirect('/admin/administradores')->assertSessionHasNoErrors();

    expect($target->fresh()->name)->toBe('Updated Admin');
    expect(Hash::check('replacement-password', $target->fresh()->password))->toBeTrue();
    expect($actor->fresh()->password)->toBe($actorHash);
    Log::shouldHaveReceived('notice')->with('security.audit', Mockery::on(
        fn ($entry) => $entry['event'] === 'admin.password.changed'
            && $entry['admin_id'] === $actor->id && $entry['target_id'] === (string) $target->id,
    ))->once();
});

test('rotated admin passwords revoke only the admin side of a mixed session', function () {
    $admin = Admin::create(['name' => 'Mixed Admin', 'password' => 'old-password']);
    $client = User::factory()->create(['id' => $admin->id, 'autorizado' => true]);
    $adminKey = Auth::guard('admin')->getName();
    $webKey = Auth::guard('web')->getName();
    $this->withSession([
        $adminKey => $admin->id, $webKey => $client->id,
        'password_hash_admin' => $admin->getAuthPassword(),
        'password_hash_web' => $client->getAuthPassword(),
        'client-cart' => ['product' => 42], '_token' => 'csrf-before-rotation',
    ]);
    $admin->update(['password' => 'new-password']);
    Auth::forgetGuards();

    $this->get('/admin/administradores')->assertRedirect('/adm')
        ->assertSessionMissing('password_hash_admin')->assertSessionMissing($adminKey)
        ->assertSessionHas($webKey, $client->id)->assertSessionHas('client-cart', ['product' => 42]);

    $this->assertGuest('admin');
    $this->assertAuthenticatedAs($client, 'web');
    expect(session()->token())->not->toBe('csrf-before-rotation');
});

test('admin session middleware compares the admin hash rather than the web guard hash', function () {
    $admin = Admin::create(['name' => 'Guard Admin', 'password' => 'valid-password']);
    $client = User::factory()->create(['id' => $admin->id, 'autorizado' => true]);
    $this->withSession([
        Auth::guard('admin')->getName() => $admin->id,
        Auth::guard('web')->getName() => $client->id,
        'password_hash_admin' => $admin->getAuthPassword(),
        'password_hash_web' => 'deliberately-unrelated-client-hash',
    ]);
    Auth::forgetGuards();

    $this->get('/admin/administradores')->assertOk();

    $this->assertAuthenticatedAs($admin, 'admin');
    $this->assertAuthenticatedAs($client, 'web');
});

test('legacy admin sessions with missing or invalid hashes must log in again without losing the customer cart', function ($invalidHash) {
    $admin = Admin::create(['name' => 'Legacy Admin', 'password' => 'valid-password']);
    $client = User::factory()->create(['id' => $admin->id, 'autorizado' => true]);
    $adminKey = Auth::guard('admin')->getName();
    $webKey = Auth::guard('web')->getName();
    $this->withSession([
        $adminKey => $admin->id, $webKey => $client->id,
        'password_hash_admin' => $invalidHash,
        'client-cart' => ['product' => 42],
    ]);
    Auth::forgetGuards();

    $this->get('/admin/administradores')->assertRedirect('/adm')
        ->assertSessionMissing($adminKey)->assertSessionMissing('password_hash_admin')
        ->assertSessionHas($webKey, $client->id)->assertSessionHas('client-cart', ['product' => 42]);

    $this->assertGuest('admin');
    $this->assertAuthenticatedAs($client, 'web');
})->with(['missing hash' => null, 'empty hash' => '', 'array hash' => [['invalid']], 'integer hash' => 17]);

test('admin logout rotates the session and CSRF token while preserving customer and cart', function () {
    $admin = Admin::create(['name' => 'Logout Admin', 'password' => 'valid-password']);
    $client = User::factory()->create(['id' => $admin->id, 'autorizado' => true]);
    $adminKey = Auth::guard('admin')->getName();
    $webKey = Auth::guard('web')->getName();
    $this->withSession([
        $adminKey => $admin->id, $webKey => $client->id,
        'password_hash_admin' => $admin->getAuthPassword(),
        'client-cart' => ['product' => 42], '_token' => 'csrf-before-logout',
    ]);
    $previousId = session()->getId();
    Auth::forgetGuards();

    $this->post('/admin-logout')->assertRedirect('/adm')
        ->assertSessionMissing($adminKey)->assertSessionMissing('password_hash_admin')
        ->assertSessionHas($webKey, $client->id)->assertSessionHas('client-cart', ['product' => 42]);

    $this->assertGuest('admin');
    $this->assertAuthenticatedAs($client, 'web');
    expect(session()->getId())->not->toBe($previousId);
    expect(session()->token())->not->toBe('csrf-before-logout');
});

test('customer logout invalidates session contents and replaces its CSRF token', function () {
    $client = User::factory()->create(['autorizado' => true]);
    $this->actingAs($client, 'web')->withSession(['private-marker' => 'remove-me', '_token' => 'csrf-before-logout']);
    $previousId = session()->getId();

    $this->post('/logout')->assertRedirect('/')->assertSessionMissing('private-marker');

    $this->assertGuest('web');
    expect(session()->getId())->not->toBe($previousId);
    expect(session()->token())->not->toBe('csrf-before-logout');
});

test('security audit logs only approved metadata and never request credentials or payload', function () {
    $actor = Admin::create(['name' => 'PRIVATE-ADMIN-NAME', 'password' => 'PRIVATE-PASSWORD']);
    $this->actingAs($actor, 'admin');
    $request = Request::create('/admin?secret=QUERY-CANARY', 'POST', ['password' => 'PASSWORD-CANARY'],
        ['session' => 'COOKIE-CANARY'], [], ['REMOTE_ADDR' => '198.51.100.22']);

    SecurityAudit::record('banner.updated', $request, [
        'target_type' => 'nosotros_banner', 'target_id' => 7, 'outcome' => 'success',
        'changed_fields' => ['media', "invalid\nfield", 'media'],
        'name' => 'NAME-CANARY', 'password' => 'PASSWORD-CANARY',
        'token' => 'TOKEN-CANARY', 'payload' => ['private' => 'PAYLOAD-CANARY'],
    ]);

    Log::shouldHaveReceived('notice')->with('security.audit', Mockery::on(function ($entry) use ($actor) {
        expect($entry['admin_id'])->toBe($actor->id);
        expect($entry['target_id'])->toBe('7');
        expect($entry['changed_fields'])->toBe(['media']);
        expect($entry['ip'])->toBe('198.51.100.22');
        $encoded = json_encode($entry);
        foreach (['PRIVATE-ADMIN-NAME', 'PRIVATE-PASSWORD', 'QUERY-CANARY', 'COOKIE-CANARY', 'NAME-CANARY', 'PASSWORD-CANARY', 'TOKEN-CANARY', 'PAYLOAD-CANARY'] as $secret) {
            expect($encoded)->not->toContain($secret);
        }

        return true;
    }))->once();
    Log::shouldHaveReceived('build')->with(Mockery::on(fn ($config) => $config['driver'] === 'daily' && $config['name'] === 'security'
        && $config['path'] === storage_path('logs/security.log')
        && $config['level'] === 'notice' && $config['days'] === 30
        && $config['permission'] === 0600 && $config['locking'] === true,
    ))->once();
});

test('security notice audit persists privately even when the application only logs errors', function () {
    $originalStorage = $this->app->storagePath();
    $temporaryStorage = sys_get_temp_dir().'/sanjusto-security-log-'.bin2hex(random_bytes(8));
    mkdir($temporaryStorage.'/logs', 0700, true);
    $this->app->useStoragePath($temporaryStorage);
    config(['logging.channels.single.level' => 'error', 'logging.default' => 'single']);
    $manager = new LogManager($this->app);
    Log::swap($manager);

    try {
        SecurityAudit::record('admin.login.failed', Request::create('/adm'), ['outcome' => 'failure']);

        $files = glob($temporaryStorage.'/logs/security-*.log');
        expect($files)->toHaveCount(1);
        clearstatcache(true, $files[0]);
        expect(fileperms($files[0]) & 0777)->toBe(0600);
        expect(file_get_contents($files[0]))->toContain('security.audit', 'admin.login.failed');
        expect(is_file($temporaryStorage.'/logs/laravel.log'))->toBeFalse();
    } finally {
        $channel = $manager->getChannels()['ondemand'] ?? null;
        if ($channel) {
            $channel->getLogger()->close();
        }
        foreach (glob($temporaryStorage.'/logs/*') as $file) {
            unlink($file);
        }
        rmdir($temporaryStorage.'/logs');
        rmdir($temporaryStorage);
        $this->app->useStoragePath($originalStorage);
    }
});

test('an unavailable audit logger does not fail an otherwise successful password change', function () {
    $temporaryLogRoot = sys_get_temp_dir().'/sanjusto-audit-fallback-'.bin2hex(random_bytes(8));
    mkdir($temporaryLogRoot, 0700);
    $fallback = $temporaryLogRoot.'/php-error.log';
    $previousErrorLog = ini_get('error_log');
    ini_set('error_log', $fallback);
    Log::shouldReceive('build')->andThrow(new RuntimeException('PRIVATE-EXCEPTION-CANARY'));
    $actor = Admin::create(['name' => 'Logger Admin', 'password' => 'old-password']);
    $target = Admin::create(['name' => 'Logger Target', 'password' => 'old-password']);

    try {
        $this->actingAs($actor, 'admin')->withSession(['password_hash_admin' => $actor->getAuthPassword()])
            ->from('/admin/administradores')->put(route('admin.update', ['id' => $target->id]), [
                'name' => $target->name, 'password' => 'replacement-password',
            ])->assertRedirect('/admin/administradores')->assertSessionHasNoErrors();

        expect(Hash::check('replacement-password', $target->fresh()->password))->toBeTrue();
        expect(file_get_contents($fallback))->toContain('SECURITY_AUDIT_WRITE_FAILED');
        expect(file_get_contents($fallback))->not->toContain('PRIVATE-EXCEPTION-CANARY', 'replacement-password', $actor->name, $target->name);
    } finally {
        ini_set('error_log', $previousErrorLog);
        if (is_file($fallback)) {
            unlink($fallback);
        }
        rmdir($temporaryLogRoot);
    }
});
