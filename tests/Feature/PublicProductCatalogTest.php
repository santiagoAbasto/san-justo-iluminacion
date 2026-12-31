<?php

use App\Models\Ambiente;
use App\Models\Contacto;
use App\Models\Espacio;
use App\Models\Linea;
use App\Models\Logos;
use App\Models\Producto;
use App\Models\Uso;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    Logos::create([
        'logo_principal' => 'logos/principal.png',
        'logo_secundario' => 'logos/secundario.png',
    ]);
    Contacto::create();
});

function productCatalogSelectOptions(string $html, string $select): array
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
    $options = (new DOMXPath($document))->query('//select[@id="'.$select.'"]/option');
    $result = [];

    foreach ($options as $option) {
        $result[] = [
            'value' => $option->getAttribute('value'),
            'label' => trim($option->textContent),
            'selected' => $option->hasAttribute('selected'),
        ];
    }

    return $result;
}

function createUnorderedProductCatalogFilters(): array
{
    $names = [
        'laguna' => [
            'espacio' => ['Jardín', 'Garden'],
            'uso' => ['Pie', 'Floor'],
            'linea' => ['LAGUNA', 'Birch'],
            'ambiente' => ['Terraza', 'Terrace'],
        ],
        'jacaranda' => [
            'espacio' => ['interior', 'Interior'],
            'uso' => ['colgantes', 'Pendant'],
            'linea' => ['JACARANDÁ', 'Cedar'],
            'ambiente' => ['living', 'Lounge'],
        ],
        'halo' => [
            'espacio' => [' Ático ', ' Attic '],
            'uso' => [' Ápliques ', ' Wall '],
            'linea' => [' HALO ', ' Elm '],
            'ambiente' => [' Áreas comunes ', ' Shared areas '],
        ],
        'geo_rodeo' => [
            'espacio' => ['Balcón', 'Balcony'],
            'uso' => ['Bañadores', 'Flood'],
            'linea' => ['GEO RODEO', 'Fir'],
            'ambiente' => ['Balcón', 'Balcony'],
        ],
        'calafate' => [
            'espacio' => ['Exterior', 'Outside'],
            'uso' => ['Faroles', 'Lantern'],
            'linea' => ['CALAFATE', 'Oak'],
            'ambiente' => ['Oficina', 'Office'],
        ],
        'alamo' => [
            'espacio' => ['galería', 'Arcade'],
            'uso' => ['embutidos', 'Recessed'],
            'linea' => ['ÁLAMO', ' Willow '],
            'ambiente' => ['entrada', 'Entrance'],
        ],
        'bambu' => [
            'espacio' => ['Zaguán', 'Hall'],
            'uso' => ['Zócalos', 'Plinth'],
            'linea' => ['bambú', 'Ásh'],
            'ambiente' => ['Zaguán', 'Hall'],
        ],
    ];
    $fixtures = [];

    // Neither insertion order nor the administrator's order matches the labels.
    foreach (['halo', 'calafate', 'bambu', 'jacaranda', 'alamo', 'laguna', 'geo_rodeo'] as $index => $key) {
        $attributes = fn (string $filter) => [
            'order' => (string) (7 - $index),
            'name_es' => $names[$key][$filter][0],
            'name_en' => $names[$key][$filter][1],
        ];

        $fixtures['espacio'][$key] = Espacio::create($attributes('espacio'));
        $fixtures['uso'][$key] = Uso::create([
            ...$attributes('uso'),
            'espacio_id' => $fixtures['espacio'][$key]->id,
        ]);
        $fixtures['linea'][$key] = Linea::create($attributes('linea'));
        $fixtures['ambiente'][$key] = Ambiente::create($attributes('ambiente'));

        $producto = Producto::create([
            'order' => (string) (array_search($key, array_keys($names), true) + 1),
            'name' => 'Producto '.$key,
            'code' => 'CAT-'.$key,
            'espacio_id' => $fixtures['espacio'][$key]->id,
            'uso_id' => $fixtures['uso'][$key]->id,
            'linea_id' => $fixtures['linea'][$key]->id,
        ]);
        $producto->ambientes()->attach($fixtures['ambiente'][$key]);
        $fixtures['productos'][$key] = $producto;
    }

    return $fixtures;
}

test('public product filters are alphabetized by their visible labels', function (array $query, string $language, array $expectedOrder) {
    $fixtures = createUnorderedProductCatalogFilters();

    $response = $this->get(route('productos', $query));

    $response->assertOk();

    foreach ($expectedOrder as $select => $keys) {
        $options = productCatalogSelectOptions($response->getContent(), $select);
        $expectedIds = array_map(fn ($key) => (string) $fixtures[$select][$key]->id, $keys);
        $expectedLabels = array_map(fn ($key) => trim($fixtures[$select][$key]->{'name_'.$language}), $keys);

        expect(array_column($options, 'value'))->toBe(['', ...$expectedIds]);
        expect(array_column(array_slice($options, 1), 'label'))->toBe($expectedLabels);
    }

    $expectedProductIds = array_map(
        fn ($key) => $fixtures['productos'][$key]->id,
        ['laguna', 'jacaranda', 'halo', 'geo_rodeo', 'calafate', 'alamo', 'bambu'],
    );
    $response->assertViewHas('productos', fn ($productos) => $productos->getCollection()->modelKeys() === $expectedProductIds);
})->with([
    'Spanish by default, ignoring accents, case and surrounding spaces' => [[], 'es', [
        'espacio' => ['halo', 'geo_rodeo', 'calafate', 'alamo', 'jacaranda', 'laguna', 'bambu'],
        'uso' => ['halo', 'geo_rodeo', 'jacaranda', 'alamo', 'calafate', 'laguna', 'bambu'],
        'linea' => ['alamo', 'bambu', 'calafate', 'geo_rodeo', 'halo', 'jacaranda', 'laguna'],
        'ambiente' => ['halo', 'geo_rodeo', 'alamo', 'jacaranda', 'calafate', 'laguna', 'bambu'],
    ]],
    'English labels determine their own order' => [['lang' => 'en'], 'en', [
        'espacio' => ['alamo', 'halo', 'geo_rodeo', 'laguna', 'bambu', 'jacaranda', 'calafate'],
        'uso' => ['geo_rodeo', 'laguna', 'calafate', 'jacaranda', 'bambu', 'alamo', 'halo'],
        'linea' => ['bambu', 'laguna', 'jacaranda', 'halo', 'geo_rodeo', 'calafate', 'alamo'],
        'ambiente' => ['geo_rodeo', 'alamo', 'bambu', 'jacaranda', 'calafate', 'halo', 'laguna'],
    ]],
]);

test('alphabetized public filters preserve the selection and compatible options', function () {
    $fixtures = createUnorderedProductCatalogFilters();
    $selectedSpace = $fixtures['espacio']['calafate'];

    $response = $this->get(route('productos', ['espacio' => $selectedSpace->id]));

    $response->assertOk();
    $spaceOptions = productCatalogSelectOptions($response->getContent(), 'espacio');
    $expectedSpaceIds = array_map(
        fn ($key) => (string) $fixtures['espacio'][$key]->id,
        ['halo', 'geo_rodeo', 'calafate', 'alamo', 'jacaranda', 'laguna', 'bambu'],
    );
    expect(array_column($spaceOptions, 'value'))->toBe(['', ...$expectedSpaceIds]);
    expect(array_values(array_filter($spaceOptions, fn ($option) => $option['selected'])))->toBe([
        ['value' => (string) $selectedSpace->id, 'label' => 'Exterior', 'selected' => true],
    ]);

    foreach (['uso', 'linea', 'ambiente'] as $select) {
        $options = productCatalogSelectOptions($response->getContent(), $select);
        expect(array_column($options, 'value'))->toBe(['', (string) $fixtures[$select]['calafate']->id]);
    }

    $expectedProductId = $fixtures['productos']['calafate']->id;
    $response->assertViewHas('productos', fn ($productos) => $productos->getCollection()->modelKeys() === [$expectedProductId]);
});

test('public filter ordering respects the language alphabet for n and ñ', function (string $language, array $expectedNames) {
    foreach (['Ñandú', 'Óvalo', 'Nube'] as $index => $name) {
        $linea = Linea::create(['order' => (string) $index, 'name_es' => $name, 'name_en' => $name]);
        Producto::create(['code' => 'ALPHABET-'.$index, 'name' => $name, 'linea_id' => $linea->id]);
    }

    $response = $this->get(route('productos', ['lang' => $language]));

    $response->assertOk();
    $options = productCatalogSelectOptions($response->getContent(), 'linea');
    expect(array_column(array_slice($options, 1), 'label'))->toBe($expectedNames);
})->with([
    'Spanish places ñ after n' => ['es', ['Nube', 'Ñandú', 'Óvalo']],
    'English treats ñ as n' => ['en', ['Ñandú', 'Nube', 'Óvalo']],
]);

test('product filters only offer combinations that still have results', function () {
    $exterior = Espacio::create(['order' => '1', 'name_es' => 'Exterior']);
    $interior = Espacio::create(['order' => '2', 'name_es' => 'Interior']);

    $faroles = Uso::create(['order' => '1', 'name_es' => 'Faroles', 'espacio_id' => $exterior->id]);
    $colgantes = Uso::create(['order' => '2', 'name_es' => 'Colgantes', 'espacio_id' => $interior->id]);

    $ecoGonnet = Linea::create(['order' => '1', 'name_es' => 'Eco Gonnet']);
    $oficina = Linea::create(['order' => '2', 'name_es' => 'Oficina']);

    $jardin = Ambiente::create(['order' => '1', 'name_es' => 'Jardín']);
    $living = Ambiente::create(['order' => '2', 'name_es' => 'Living']);

    $productoExterior = Producto::create([
        'order' => '1',
        'name' => 'Farol Eco Gonnet',
        'code' => '7611',
        'espacio_id' => $exterior->id,
        'uso_id' => $faroles->id,
        'linea_id' => $ecoGonnet->id,
    ]);
    $productoExterior->ambientes()->attach($jardin);

    $productoInterior = Producto::create([
        'order' => '2',
        'name' => 'Colgante de oficina',
        'code' => '9000',
        'espacio_id' => $interior->id,
        'uso_id' => $colgantes->id,
        'linea_id' => $oficina->id,
    ]);
    $productoInterior->ambientes()->attach($living);

    $response = $this->get(route('productos', [
        'espacio' => $exterior->id,
        'uso' => $faroles->id,
    ]));

    $response->assertOk();
    $response->assertViewHas('productos', fn ($productos) => $productos->getCollection()->modelKeys() === [$productoExterior->id]);
    $response->assertViewHas('lineas', fn ($lineas) => $lineas->modelKeys() === [$ecoGonnet->id]);
    $response->assertViewHas('ambientes', fn ($ambientes) => $ambientes->modelKeys() === [$jardin->id]);
    $response->assertViewHas('usos', fn ($usos) => $usos->modelKeys() === [$faroles->id]);
    $response->assertViewHas('espaciosDisponibles', fn ($espacios) => $espacios->modelKeys() === [$exterior->id]);

    // Validar el select renderizado: el composer global también comparte espacios.
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
    $options = (new DOMXPath($document))->query('//select[@id="espacio"]/option');
    $spaceValues = [];
    foreach ($options as $option) {
        $spaceValues[] = $option->getAttribute('value');
    }
    expect($spaceValues)->toBe(['', (string) $exterior->id]);
    $response->assertSee(route('producto.show.exact', [
        'id' => $productoExterior->code,
        'productoId' => $productoExterior->id,
    ]), false);
    $response->assertDontSee('Oficina');
    $response->assertDontSee('Living');
});

test('equivalent public uses appear once and include products linked to either space', function () {
    $interior = Espacio::create(['order' => '1', 'name_es' => 'Interior', 'name_en' => 'Interior']);
    $exterior = Espacio::create(['order' => '2', 'name_es' => 'Exterior', 'name_en' => 'Exterior']);
    $paredExterior = Uso::create([
        'order' => '1', 'name_es' => 'De aplicar en pared', 'name_en' => 'To apply on the wall',
        'espacio_id' => $exterior->id,
    ]);
    $paredInterior = Uso::create([
        'order' => '2', 'name_es' => 'De aplicar en pared', 'name_en' => 'To apply on the wall',
        'espacio_id' => $interior->id,
    ]);
    $techo = Uso::create([
        'order' => '3', 'name_es' => 'De aplicar en techo', 'name_en' => 'To apply on the ceiling',
        'espacio_id' => $interior->id,
    ]);
    $lineaUno = Linea::create(['order' => '1', 'name_es' => 'Línea uno']);
    $lineaDos = Linea::create(['order' => '2', 'name_es' => 'Línea dos']);
    $living = Ambiente::create(['order' => '1', 'name_es' => 'Living']);
    $patio = Ambiente::create(['order' => '2', 'name_es' => 'Patio']);

    $crearProducto = function (string $codigo, Espacio $espacio, Uso $uso, Linea $linea, Ambiente $ambiente) {
        $producto = Producto::create([
            'order' => $codigo,
            'name' => 'Producto '.$codigo,
            'code' => $codigo,
            'espacio_id' => $espacio->id,
            'uso_id' => $uso->id,
            'linea_id' => $linea->id,
        ]);
        $producto->ambientes()->attach($ambiente);

        return $producto;
    };

    $heredado = $crearProducto('1', $interior, $paredExterior, $lineaUno, $living);
    $actual = $crearProducto('2', $interior, $paredInterior, $lineaDos, $patio);
    $afuera = $crearProducto('3', $exterior, $paredExterior, $lineaDos, $patio);
    $otro = $crearProducto('4', $interior, $techo, $lineaDos, $living);

    $sinFiltros = $this->get(route('productos'));
    $sinFiltros->assertOk();
    expect(array_column(productCatalogSelectOptions($sinFiltros->getContent(), 'uso'), 'value'))
        ->toContain((string) $paredExterior->id)
        ->not->toContain((string) $paredInterior->id);
    $sinFiltros->assertViewHas('productos', fn ($productos) => $productos->getCollection()->modelKeys() === [
        $heredado->id, $actual->id, $afuera->id, $otro->id,
    ]);

    $soloInterior = $this->get(route('productos', ['espacio' => $interior->id]));
    $soloInterior->assertOk();
    expect(array_column(productCatalogSelectOptions($soloInterior->getContent(), 'uso'), 'value'))
        ->toBe(['', (string) $paredInterior->id, (string) $techo->id]);

    foreach ([$paredInterior->id, $paredExterior->id] as $usoId) {
        $filtrado = $this->get(route('productos', ['espacio' => $interior->id, 'uso' => $usoId]));
        $filtrado->assertOk();
        $filtrado->assertViewHas('productos', fn ($productos) => $productos->getCollection()->modelKeys() === [
            $heredado->id, $actual->id,
        ]);
        $seleccionadas = array_values(array_filter(
            productCatalogSelectOptions($filtrado->getContent(), 'uso'),
            fn ($opcion) => $opcion['selected'],
        ));
        expect(array_column($seleccionadas, 'value'))->toBe([(string) $paredInterior->id]);
    }

    $soloExterior = $this->get(route('productos', ['espacio' => $exterior->id, 'uso' => $paredExterior->id]));
    $soloExterior->assertOk();
    $soloExterior->assertViewHas('productos', fn ($productos) => $productos->getCollection()->modelKeys() === [$afuera->id]);
    expect(array_column(productCatalogSelectOptions($soloExterior->getContent(), 'uso'), 'value'))
        ->toBe(['', (string) $paredExterior->id]);

    $combinado = $this->get(route('productos', [
        'espacio' => $interior->id, 'uso' => $paredInterior->id,
        'linea' => $lineaUno->id, 'ambiente' => $living->id,
    ]));
    $combinado->assertOk();
    $combinado->assertViewHas('productos', fn ($productos) => $productos->getCollection()->modelKeys() === [$heredado->id]);
    $combinado->assertViewHas('ambientes', fn ($ambientes) => $ambientes->modelKeys() === [$living->id]);

    $ingles = $this->get(route('productos', ['espacio' => $interior->id, 'lang' => 'en']));
    $ingles->assertOk();
    expect(array_column(productCatalogSelectOptions($ingles->getContent(), 'uso'), 'label'))
        ->toBe(['Choose use', 'To apply on the ceiling', 'To apply on the wall']);
});

test('an interior use remains selectable when only a legacy exterior use is linked to its products', function () {
    $interior = Espacio::create(['name_es' => 'Interior']);
    $exterior = Espacio::create(['name_es' => 'Exterior']);
    $paredExterior = Uso::create([
        'name_es' => 'De aplicar en pared', 'name_en' => 'To apply on the wall',
        'espacio_id' => $exterior->id,
    ]);
    $paredInterior = Uso::create([
        'name_es' => 'De aplicar en pared', 'name_en' => 'To apply on the wall',
        'espacio_id' => $interior->id,
    ]);
    $producto = Producto::create([
        'name' => 'Aplique heredado', 'code' => 'LEGACY-WALL',
        'espacio_id' => $interior->id, 'uso_id' => $paredExterior->id,
    ]);

    $catalogo = $this->get(route('productos', ['espacio' => $interior->id]));
    $catalogo->assertOk();
    expect(array_column(productCatalogSelectOptions($catalogo->getContent(), 'uso'), 'value'))
        ->toBe(['', (string) $paredInterior->id]);

    $filtrado = $this->get(route('productos', ['espacio' => $interior->id, 'uso' => $paredInterior->id]));
    $filtrado->assertOk();
    $filtrado->assertViewHas('productos', fn ($productos) => $productos->getCollection()->modelKeys() === [$producto->id]);
});

test('a product card opens the exact product even when legacy codes are duplicated', function () {
    $linea = Linea::create(['order' => '1', 'name_es' => 'Eco Gonnet']);

    Producto::create([
        'order' => '1',
        'name' => 'Versión anterior',
        'code' => '7611',
        'linea_id' => $linea->id,
    ]);

    $productoCorrecto = Producto::create([
        'order' => '2',
        'name' => 'Versión blanca correcta',
        'code' => '7611',
        'linea_id' => $linea->id,
    ]);

    $response = $this->get(route('producto.show.exact', [
        'id' => '7611',
        'productoId' => $productoCorrecto->id,
    ]));

    $response->assertOk();
    $response->assertViewHas('producto', fn ($producto) => $producto->is($productoCorrecto));
    $response->assertSee('Versión blanca correcta');
});

test('array values in catalog filters are ignored instead of failing', function (string $filter) {
    createUnorderedProductCatalogFilters();

    $response = $this->get('/productos?'.$filter.'[]=1');

    $response->assertOk();
    $response->assertViewHas('productos', fn ($productos) => $productos->total() === Producto::count());
})->with(['espacio', 'uso', 'linea', 'ambiente', 'code', 'lang']);

test('an array filter does not discard the valid ones', function () {
    $filters = createUnorderedProductCatalogFilters();

    $response = $this->get('/productos?uso[]=1&linea='.$filters['linea']['halo']->id);

    $response->assertOk();
    $response->assertViewHas('productos', fn ($productos) => $productos->pluck('code')->all() === ['CAT-halo']);
});

test('dependent filter endpoints ignore array values', function (string $url, string $model) {
    createUnorderedProductCatalogFilters();

    $this->get($url)->assertOk()->assertJsonCount($model::count());
})->with([
    'usos' => ['/api/usos-by-espacio?espacio_id[]=1', Uso::class],
    'ambientes' => ['/api/ambientes-by-linea?linea_id[]=1', Ambiente::class],
]);

test('a product without a line still shows its page', function (string $lang) {
    Producto::create(['order' => '1', 'name' => 'Farol suelto', 'code' => 'SIN-LINEA']);

    $response = $this->get('/productos/SIN-LINEA?lang='.$lang);

    $response->assertOk();
    $response->assertSee('Farol suelto');
    $response->assertDontSee('h-[651px]', false);
})->with(['es', 'en']);
