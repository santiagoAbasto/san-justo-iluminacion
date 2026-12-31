<?php

use App\Models\Admin;
use App\Models\Ambiente;
use App\Models\Espacio;
use App\Models\Novedades;
use App\Models\Uso;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the old search address leads to the catalog', function (string $url, array $params) {
    $this->get($url)->assertRedirect(route('productos', $params));
})->with([
    'code' => ['/buscar?q=4791', ['code' => '4791']],
    'empty' => ['/buscar', []],
    'array' => ['/buscar?q[]=a', []],
]);

test('admin lists search by the visible name', function (string $path, string $prop, string $search) {
    $admin = Admin::create(['name' => 'Admin', 'password' => 'valid-password']);
    $espacio = Espacio::create(['order' => 'a', 'name_es' => 'Pared', 'name_en' => 'Wall']);
    Espacio::create(['order' => 'b', 'name_es' => 'Techo', 'name_en' => 'Ceiling']);
    Uso::create(['order' => 'a', 'name_es' => 'Pared', 'name_en' => 'Wall', 'espacio_id' => $espacio->id]);
    Uso::create(['order' => 'b', 'name_es' => 'Techo', 'name_en' => 'Ceiling', 'espacio_id' => $espacio->id]);
    Ambiente::create(['order' => 'a', 'name_es' => 'Pared', 'name_en' => 'Wall']);
    Ambiente::create(['order' => 'b', 'name_es' => 'Techo', 'name_en' => 'Ceiling']);
    foreach (['Pared', 'Techo'] as $title) {
        Novedades::create(['order' => 'a', 'title' => $title, 'type' => 'x', 'text' => 'x', 'image' => 'x.png']);
    }

    $this->actingAs($admin, 'admin')->withSession(['password_hash_admin' => $admin->getAuthPassword()])
        ->get($path.'?search='.$search)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has($prop.'.data', 1));
})->with([
    'usos' => ['/admin/usos', 'usos', 'pared'],
    'usos en inglés' => ['/admin/usos', 'usos', 'wall'],
    'espacios' => ['/admin/espacios', 'espacios', 'pared'],
    'ambientes' => ['/admin/ambientes', 'ambientes', 'pared'],
    'novedades' => ['/admin/novedades', 'novedades', 'pared'],
]);
