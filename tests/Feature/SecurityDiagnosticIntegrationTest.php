<?php

use App\Models\Admin;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use SanJusto\Diagnostics\SecurityDiagnostic;

require_once __DIR__.'/../../tools/security-diagnostic.php';

beforeEach(function () {
    // Refuse fixture writes unless this application is using the isolated DB.
    expect(config('database.default'))->toBe('sqlite');
    expect(config('database.connections.sqlite.database'))->toBe(':memory:');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');

    Storage::fake('public');
    config(['filesystems.disks.public.root' => Storage::disk('public')->path('')]);
});

test('diagnostic correlates the admin guard without exposing or modifying stored sessions', function () {
    config([
        'session.driver' => 'database',
        'session.connection' => 'sqlite',
        'session.table' => 'sessions',
        'session.encrypt' => false,
        'session.serialization' => 'php',
    ]);
    $admin = Admin::create(['name' => 'ADMIN-NAME-CANARY', 'password' => 'ADMIN-PASSWORD-CANARY']);
    $client = User::factory()->create([
        'id' => $admin->id,
        'name' => 'CLIENT-NAME-CANARY',
        'email' => 'CLIENT-EMAIL-CANARY@example.test',
    ]);
    $adminKey = Auth::guard('admin')->getName();
    $webKey = Auth::guard('web')->getName();
    $ip = '198.51.100.20';
    $lastActivity = time() - 60;
    $payloads = [
        'ADMIN-SESSION-ID-CANARY' => [
            $adminKey => $admin->id,
            '_token' => 'TOKEN-CANARY',
            'cookie' => 'COOKIE-CANARY',
        ],
        'CLIENT-SESSION-ID-CANARY' => [
            $webKey => $client->id,
            '_token' => 'CLIENT-TOKEN-CANARY',
        ],
        'OVERSIZED-SESSION-ID-CANARY' => [
            $adminKey => $admin->id,
            'oversized' => str_repeat('OVERSIZED-CANARY', 5000),
        ],
    ];
    foreach ($payloads as $id => $data) {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $admin->id,
            'ip_address' => $ip,
            'user_agent' => 'USER-AGENT-CANARY',
            'payload' => base64_encode(serialize($data)),
            'last_activity' => $lastActivity,
        ]);
    }
    $before = DB::table('sessions')->orderBy('id')->get()->toArray();
    $method = new ReflectionMethod(SecurityDiagnostic::class, 'sessions');

    $report = $method->invoke(null, $this->app, 'integration-salt', $ip, false);

    expect($report['examined'])->toBe(3);
    expect($report['oversized_or_null_payloads_omitted_in_window'])->toBe(1);
    expect($report['admin_sessions'])->toHaveCount(1);
    expect($report['admin_sessions'][0]['admin_id'])->toBe((string) $admin->id);
    expect($report['admin_sessions'][0]['ip_ref'])->toBe(substr(hash_hmac('sha256', $ip, 'integration-salt'), 0, 16));
    expect($report['admin_sessions'][0]['last_activity_utc'])->toBe(gmdate('Y-m-d\TH:i:s\Z', $lastActivity));
    expect($report['admin_sessions'][0]['matches_incident_ip'])->toBeTrue();
    expect($report['admin_sessions'][0])->not->toHaveKey('admin_name');

    $namedReport = $method->invoke(null, $this->app, 'integration-salt', $ip, true);

    expect($namedReport['admin_sessions'][0]['admin_name'])->toBe('ADMIN-NAME-CANARY');
    expect(DB::table('sessions')->orderBy('id')->get()->toArray())->toEqual($before);
    $output = json_encode([$report, $namedReport], JSON_THROW_ON_ERROR);
    foreach ([
        $ip, $adminKey, $webKey, 'TOKEN-CANARY', 'COOKIE-CANARY', 'USER-AGENT-CANARY',
        'ADMIN-SESSION-ID-CANARY', 'CLIENT-SESSION-ID-CANARY', 'OVERSIZED-SESSION-ID-CANARY',
        'OVERSIZED-CANARY', 'CLIENT-NAME-CANARY', 'CLIENT-EMAIL-CANARY', 'ADMIN-PASSWORD-CANARY',
        $admin->getAuthPassword(),
    ] as $secret) {
        expect($output)->not->toContain($secret);
    }
    expect(json_encode($report, JSON_THROW_ON_ERROR))->not->toContain('ADMIN-NAME-CANARY');
});

test('diagnostic reports selected banner metadata while redacting traversal and avoiding outside files', function () {
    $contents = "\x89PNG\r\n\x1a\nDIAGNOSTIC-FIXTURE-PNG";
    Storage::disk('public')->put('images/banner.png', $contents);
    Storage::fake('diagnostic-private');
    Storage::disk('diagnostic-private')->put('outside.png', 'PRIVATE-FILE-CONTENT-CANARY');
    $outside = Storage::disk('diagnostic-private')->path('outside.png');
    $link = Storage::disk('public')->path('images/escaping.png');
    symlink($outside, $link);

    try {
        $timestamps = ['created_at' => '2026-12-02 16:00:00', 'updated_at' => '2026-12-02 16:34:24'];
        DB::table('nosotros_banners')->insert([
            'id' => 1, 'media' => 'images/banner.png', ...$timestamps,
        ]);
        DB::table('banner_portadas')->insert([
            'id' => 1,
            'image_banner' => 'images/escaping.png',
            'title_banner_es' => 'PRIVATE-HOME-TITLE-CANARY',
            'text_banner_es' => 'PRIVATE-HOME-TEXT-CANARY',
            ...$timestamps,
        ]);
        DB::table('comercio_exteriors')->insert([
            'id' => 1,
            'image_seccion_dos' => '../.env',
            'title_seccion_uno_es' => 'PRIVATE-COMMERCE-TITLE-CANARY',
            'text_seccion_uno_es' => 'PRIVATE-COMMERCE-TEXT-CANARY',
            ...$timestamps,
        ]);
        $tables = ['nosotros_banners', 'banner_portadas', 'comercio_exteriors'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toArray();
        }
        $method = new ReflectionMethod(SecurityDiagnostic::class, 'banners');

        $report = $method->invoke(null);

        $banner = $report['nosotros_banners']['rows'][0];
        expect(array_keys($banner))->toEqualCanonicalizing(['id', 'created_at', 'updated_at', 'media']);
        expect($banner['media']['relative_path'])->toBe('images/banner.png');
        expect($banner['media']['file']['available'])->toBeTrue();
        expect($banner['media']['file']['bytes'])->toBe(strlen($contents));
        expect($banner['media']['file']['sha256'])->toBe(hash('sha256', $contents));
        expect($report['banner_portadas']['rows'][0]['image_banner']['file'])->toBe(['available' => false]);
        expect($report['comercio_exteriors']['rows'][0]['image_seccion_dos'])->toBe(['unexpected_path_redacted' => true]);

        $output = json_encode($report, JSON_THROW_ON_ERROR);
        foreach ([
            '../.env', $outside, 'PRIVATE-FILE-CONTENT-CANARY', hash_file('sha256', $outside),
            'PRIVATE-HOME-TITLE-CANARY', 'PRIVATE-HOME-TEXT-CANARY',
            'PRIVATE-COMMERCE-TITLE-CANARY', 'PRIVATE-COMMERCE-TEXT-CANARY',
        ] as $secret) {
            expect($output)->not->toContain($secret);
        }
        foreach ($tables as $table) {
            expect(DB::table($table)->orderBy('id')->get()->toArray())->toEqual($before[$table]);
        }
    } finally {
        if (is_link($link)) {
            unlink($link);
        }
    }
});

test('diagnostic includes all three logo files without unrelated columns or database changes', function () {
    Schema::table('logos', function (Blueprint $table) {
        $table->string('private_note')->nullable();
    });
    $fields = ['logo_principal', 'logo_secundario', 'logo_tres'];
    $row = ['id' => 1, 'created_at' => '2026-12-02 16:00:00', 'updated_at' => '2026-12-02 16:34:24',
        'private_note' => 'PRIVATE-LOGO-NOTE-CANARY'];
    foreach ($fields as $field) {
        $row[$field] = 'logos/'.$field.'.png';
        Storage::disk('public')->put($row[$field], 'SYNTHETIC-LOGO-'.$field);
    }
    DB::table('logos')->insert($row);
    $before = DB::table('logos')->get()->toArray();

    $report = (new ReflectionMethod(SecurityDiagnostic::class, 'banners'))->invoke(null);

    $expectedColumns = ['id', 'created_at', 'updated_at', ...$fields];
    expect($report['logos']['columns'])->toEqualCanonicalizing($expectedColumns);
    expect($report['logos']['rows'])->toHaveCount(1);
    $logo = $report['logos']['rows'][0];
    expect(array_keys($logo))->toEqualCanonicalizing($expectedColumns);
    foreach ($fields as $field) {
        expect($logo[$field]['relative_path'])->toBe($row[$field]);
        expect($logo[$field]['file']['available'])->toBeTrue();
        expect($logo[$field]['file']['bytes'])->toBe(strlen('SYNTHETIC-LOGO-'.$field));
        expect($logo[$field]['file']['sha256'])->toBe(hash('sha256', 'SYNTHETIC-LOGO-'.$field));
    }
    expect(json_encode($report, JSON_THROW_ON_ERROR))->not->toContain('PRIVATE-LOGO-NOTE-CANARY', 'private_note', 'SYNTHETIC-LOGO-');
    expect(DB::table('logos')->get()->toArray())->toEqual($before);
});
