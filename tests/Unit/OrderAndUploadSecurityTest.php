<?php

use App\Http\Controllers\CartController;
use App\Http\Controllers\PedidoController;
use App\Http\Controllers\PedidoProductoController;
use App\Http\Controllers\PrivadaController;
use App\Http\Controllers\SendPedidoController;
use App\Http\Controllers\TrabajaConNosotrosController;
use App\Http\Middleware\PrivadaMiddleware;
use App\Mail\PedidoMail;
use App\Mail\TrabajaConNosotrosMail;
use App\Models\Contacto;
use App\Models\Pedido;
use App\Models\PedidoProducto;
use App\Models\SubProducto;
use App\Models\TrabajaConNosotros;
use App\Models\User;
use App\Support\OrderAccess;
use Gloudemans\Shoppingcart\Facades\Cart;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(Tests\TestCase::class);

beforeEach(function () {
    // No RefreshDatabase ni migraciones sobre una conexión heredada de .env.
    config([
        'database.default' => 'order_security_memory',
        'database.connections.order_security_memory' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            'foreign_key_constraints' => false,
        ],
        'mail.default' => 'array',
        'session.driver' => 'array',
        'cache.default' => 'array',
        'cart.database.connection' => 'order_security_memory',
    ]);
    DB::purge('order_security_memory');
    expect(DB::connection()->getDriverName())->toBe('sqlite');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');

    Schema::create('users', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('rol')->default('cliente');
        $table->unsignedBigInteger('vendedor_id')->nullable();
        $table->boolean('autorizado')->default(true);
        $table->unsignedInteger('descuento_uno')->default(0);
        $table->timestamps();
    });
    Schema::create('pedidos', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('user_id');
        foreach (['tipo_entrega', 'forma_pago', 'mensaje', 'archivo'] as $column) {
            $table->string($column)->nullable();
        }
        foreach (['subtotal', 'descuento', 'iva', 'iibb', 'total'] as $column) {
            $table->decimal($column)->nullable();
        }
        $table->boolean('entregado')->default(false);
        $table->timestamps();
    });
    Schema::create('pedido_productos', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('pedido_id');
        $table->unsignedBigInteger('subproducto_id')->nullable();
        $table->unsignedBigInteger('producto_id')->nullable();
        $table->decimal('cantidad');
        $table->decimal('subtotal_prod')->nullable();
        $table->decimal('precio_unitario')->nullable();
        $table->timestamps();
    });
    Schema::create('sub_productos', function (Blueprint $table) {
        $table->id();
        $table->timestamps();
    });
    Schema::create('contactos', function (Blueprint $table) {
        $table->id();
        $table->string('mail');
        $table->string('mail_pedidos');
        $table->string('mail_info');
        $table->timestamps();
    });
    Schema::create('trabaja_con_nosotros', function (Blueprint $table) {
        $table->id();
        $table->string('email');
        $table->timestamps();
    });
    Schema::create('shoppingcart', function (Blueprint $table) {
        $table->string('identifier');
        $table->string('instance');
        $table->text('content');
        $table->timestamps();
        $table->primary(['identifier', 'instance']);
    });
    Contacto::create([
        'mail' => 'security-test@example.invalid',
        'mail_pedidos' => 'security-test@example.invalid',
        'mail_info' => 'security-test@example.invalid',
    ]);
    TrabajaConNosotros::create(['email' => 'security-test@example.invalid']);
    Mail::fake();
    Storage::fake('public');
    $this->customer = User::create(['name' => 'Customer A', 'autorizado' => true]);
    $this->other = User::create(['name' => 'Customer B', 'autorizado' => true]);
    $this->seller = User::create(['name' => 'Seller A', 'rol' => 'vendedor', 'autorizado' => true]);
    $this->assigned = User::create([
        'name' => 'Assigned customer', 'vendedor_id' => $this->seller->id, 'autorizado' => true,
    ]);
});

afterEach(function () {
    DB::disconnect('order_security_memory');
});

function orderSecurityRequest(?User $actor, array $input = [], array $files = [], ?User $selected = null): Request
{
    $request = Request::create('/', 'POST', $input, [], $files);
    $session = new Store('order-security', new ArraySessionHandler(120));
    $session->start();
    if ($selected) {
        $session->put('cliente_seleccionado', $selected);
    }
    $request->setLaravelSession($session);
    app()->instance('request', $request);
    app()->instance('session.store', $session);
    $request->setUserResolver(fn () => $actor);

    return $request;
}

test('customers cannot create orders for another account', function () {
    $request = orderSecurityRequest($this->customer, ['user_id' => $this->other->id]);
    expect(fn () => (new PedidoController)->store($request))->toThrow(HttpException::class);
    expect(Pedido::count())->toBe(0);
});

test('owners and assigned sellers can create orders but cannot mark delivery', function () {
    foreach ([[$this->customer, $this->customer], [$this->seller, $this->assigned]] as [$actor, $owner]) {
        (new PedidoController)->store(orderSecurityRequest($actor, ['user_id' => $owner->id, 'entregado' => true]));
        expect(Pedido::latest('id')->first()->user_id)->toBe($owner->id);
        expect((bool) Pedido::latest('id')->first()->entregado)->toBeFalse();
    }
});

test('order line items require ownership or a real seller assignment', function () {
    $order = Pedido::create(['user_id' => $this->assigned->id]);
    $subproduct = SubProducto::create();
    $input = ['pedido_id' => $order->id, 'subproducto_id' => $subproduct->id, 'cantidad' => 1, 'subtotal_prod' => 10];
    expect(fn () => (new PedidoProductoController)->store(orderSecurityRequest($this->customer, $input)))
        ->toThrow(HttpException::class);
    expect(PedidoProducto::count())->toBe(0);
    (new PedidoProductoController)->store(orderSecurityRequest($this->seller, $input));
    expect(PedidoProducto::count())->toBe(1);
});

test('reordering rejects another customer before reading or changing their cart', function () {
    $order = Pedido::create(['user_id' => $this->other->id]);
    Cart::shouldReceive('add')->never();
    expect(fn () => (new PedidoController)->recomprar(orderSecurityRequest($this->customer, ['pedido_id' => $order->id])))
        ->toThrow(HttpException::class);
});

test('order visibility includes only self and genuinely assigned customers', function () {
    $self = Pedido::create(['user_id' => $this->seller->id]);
    $assigned = Pedido::create(['user_id' => $this->assigned->id]);
    $other = Pedido::create(['user_id' => $this->other->id]);
    expect(OrderAccess::orders(orderSecurityRequest($this->seller))->orderBy('id')->pluck('id')->all())
        ->toBe([$self->id, $assigned->id]);
    expect(OrderAccess::orders(orderSecurityRequest($this->other))->pluck('id')->all())->toBe([$other->id]);
});

test('selection rejects unrelated customers and permits assigned customers', function () {
    expect(fn () => (new PrivadaController)->seleccionarCliente(orderSecurityRequest($this->seller, ['cliente_id' => $this->other->id])))
        ->toThrow(HttpException::class);
    $request = orderSecurityRequest($this->seller, ['cliente_id' => $this->assigned->id]);
    (new PrivadaController)->seleccionarCliente($request);
    expect($request->session()->get('cliente_seleccionado')->id)->toBe($this->assigned->id);
});

test('session selections are refreshed and cleared after reassignment', function () {
    $request = orderSecurityRequest($this->seller, selected: $this->assigned);
    User::whereKey($this->assigned->id)->update(['descuento_uno' => 12]);
    expect(OrderAccess::currentCustomer($request)->descuento_uno)->toBe(12);
    User::whereKey($this->assigned->id)->update(['vendedor_id' => null]);
    expect(OrderAccess::currentCustomer($request)->id)->toBe($this->seller->id);
    expect($request->session()->has('cliente_seleccionado'))->toBeFalse();
});

test('cart construction has no effects and stale customer selections use only the owner cart', function () {
    Cart::shouldReceive('restore')->once()->with($this->customer->id);
    Cart::shouldReceive('destroy')->twice();
    Cart::shouldReceive('erase')->once()->with($this->customer->id);
    $controller = new CartController;
    $request = orderSecurityRequest($this->customer, selected: $this->other);
    $controller->destroy($request);
    expect($request->session()->has('cliente_seleccionado'))->toBeFalse();
});

test('assigned seller cart remains scoped to the selected client', function () {
    Cart::shouldReceive('destroy')->once();
    Cart::shouldReceive('restore')->once()->with($this->assigned->id);
    Cart::shouldReceive('store')->once()->with($this->assigned->id);
    (new CartController)->saveCart(orderSecurityRequest($this->seller, selected: $this->assigned));
});

test('revoked customers cannot operate carts or create orders', function () {
    $this->customer->autorizado = false;
    Cart::shouldReceive('restore')->never();
    expect(fn () => (new CartController)->destroy(orderSecurityRequest($this->customer)))->toThrow(HttpException::class);
    expect(fn () => (new PedidoController)->store(orderSecurityRequest($this->customer)))->toThrow(HttpException::class);
});

test('checkout ignores forged request ownership and keeps the assigned customer', function () {
    Cart::shouldReceive('content')->once()->andReturn(collect([
        (object) ['id' => 1, 'qty' => 2, 'price' => 10],
    ]));
    Cart::shouldReceive('destroy')->once();
    $request = orderSecurityRequest($this->seller, ['user_id' => $this->other->id], selected: $this->assigned);
    $request->session()->put('cart_customer_id', $this->assigned->id);
    (new PrivadaController)->hacerPedido($request);
    expect(Pedido::sole()->user_id)->toBe($this->assigned->id);
    expect(PedidoProducto::sole()->pedido_id)->toBe(Pedido::sole()->id);
    Mail::assertSent(PedidoMail::class);
});

test('checkout rejects an empty current cart before creating orders or sending email', function () {
    $request = orderSecurityRequest($this->customer, ['total' => 20]);
    $request->session()->put('cart_customer_id', $this->customer->id);

    try {
        (new PrivadaController)->hacerPedido($request);
        $this->fail('An empty cart must not create an order.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['carrito'][0])->toContain('Volvé al carrito');
    }

    expect(Pedido::count())->toBe(0);
    expect(PedidoProducto::count())->toBe(0);
    Mail::assertNothingSent();
});

test('checkout rejects an unowned legacy cart after clearing it without creating an empty order', function () {
    $request = orderSecurityRequest($this->customer, ['total' => 20]);
    Cart::add('foreign', 'Legacy foreign product', 1, 20);

    try {
        (new PrivadaController)->hacerPedido($request);
        $this->fail('An unowned legacy cart must not create an empty order.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['carrito'][0])->toContain('Volvé al carrito');
    }

    expect(Cart::content())->toBeEmpty();
    expect(Pedido::count())->toBe(0);
    expect(PedidoProducto::count())->toBe(0);
    Mail::assertNothingSent();
});

test('order uploads reject disallowed types mismatched extensions and excessive size', function (string $name, string $mime, int $size) {
    $file = UploadedFile::fake()->create($name, $size, $mime);
    expect(fn () => (new PedidoController)->store(orderSecurityRequest($this->customer, [], ['archivo' => $file])))
        ->toThrow(ValidationException::class);
    expect(Pedido::count())->toBe(0);
    expect(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    ['payload.html', 'text/html', 1],
    ['payload.svg', 'image/svg+xml', 1],
    ['payload.php', 'application/x-httpd-php', 1],
    ['document.php', 'application/pdf', 1],
    ['document.pdf', 'application/pdf', 10241],
]);

test('allowed order documents retain the existing public storage flow', function () {
    $file = UploadedFile::fake()->create('order.pdf', 20, 'application/pdf');
    (new PedidoController)->store(orderSecurityRequest($this->customer, [], ['archivo' => $file]));
    Storage::disk('public')->assertExists(Pedido::sole()->archivo);
});

test('public CV rejects active files and accepts a bounded PDF without real mail', function () {
    $fields = ['nombre' => 'Test', 'apellido' => 'Candidate', 'telefono' => '123', 'email' => 'candidate@example.invalid'];
    $controller = new TrabajaConNosotrosController;
    $bad = $controller->mandarMail(orderSecurityRequest(null, $fields, ['archivo' => UploadedFile::fake()->create('cv.html', 1, 'text/html')]));
    expect($bad->getStatusCode())->toBe(422);
    Mail::assertNothingSent();
    $good = $controller->mandarMail(orderSecurityRequest(null, $fields, ['archivo' => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')]));
    expect($good->getStatusCode())->toBe(200);
    Mail::assertSent(TrabajaConNosotrosMail::class);
});

test('email attachments are validated without altering legitimate business HTML', function () {
    $html = '<table><tr><td>Pedido &amp; condiciones comerciales</td></tr></table>';
    $request = orderSecurityRequest($this->customer, ['html' => $html], [
        'attachments' => [UploadedFile::fake()->create('order.pdf', 10, 'application/pdf')],
    ]);
    Mail::shouldReceive('send')->once()->with([], [], Mockery::on(function ($callback) use ($html) {
        $email = new Symfony\Component\Mime\Email;
        $callback(new Illuminate\Mail\Message($email));

        return $email->getHtmlBody() === $html && count($email->getAttachments()) === 1;
    }));
    expect((new SendPedidoController)->sendReactEmail($request)->getStatusCode())->toBe(200);
});

test('checkout and payment mail reject unsafe attachments before side effects', function (string $method) {
    Cart::shouldReceive('content')->never();
    $request = orderSecurityRequest($this->customer, [], ['archivo' => UploadedFile::fake()->create('document.svg', 1, 'image/svg+xml')]);
    expect(fn () => (new PrivadaController)->{$method}($request))->toThrow(ValidationException::class);
    Mail::assertNothingSent();
    expect(Pedido::count())->toBe(0);
})->with(['hacerPedido', 'sendInformacion']);

test('a stale customer session never merges foreign cart contents into the authorized cart', function () {
    $request = orderSecurityRequest($this->customer, selected: $this->other);
    Cart::add('a', 'Own product', 1, 10);
    Cart::store($this->customer->id);
    Cart::destroy();
    Cart::add('b', 'Foreign product', 1, 20);
    Cart::store($this->other->id);
    $request->session()->put('cart_customer_id', $this->other->id);

    (new CartController)->saveCart($request);

    expect(Cart::content()->pluck('id')->values()->all())->toBe(['a']);
    expect($request->session()->get('cart_customer_id'))->toBe($this->customer->id);
    expect(DB::table('shoppingcart')->where('identifier', $this->other->id)->exists())->toBeTrue();
});

test('private middleware clears cart memory after a seller loses the selected customer', function () {
    $request = orderSecurityRequest($this->seller, selected: $this->assigned);
    $request->session()->put('cart_customer_id', $this->assigned->id);
    Cart::add('foreign', 'Assigned product', 1, 10);
    User::whereKey($this->assigned->id)->update(['vendedor_id' => null]);
    Auth::shouldReceive('check')->once()->andReturnTrue();

    (new PrivadaMiddleware)->handle($request, fn () => response('ok'));

    expect(Cart::content())->toBeEmpty();
    expect($request->session()->has('cliente_seleccionado'))->toBeFalse();
    expect($request->session()->get('cart_customer_id'))->toBe($this->seller->id);
});

test('private middleware preserves a verified current customer cart', function () {
    $request = orderSecurityRequest($this->seller, selected: $this->assigned);
    $request->session()->put('cart_customer_id', $this->assigned->id);
    Cart::add('valid', 'Assigned product', 1, 10);
    Auth::shouldReceive('check')->once()->andReturnTrue();

    (new PrivadaMiddleware)->handle($request, fn () => response('ok'));

    expect(Cart::content()->pluck('id')->values()->all())->toBe(['valid']);
});

test('an unmarked legacy session cannot prove cart ownership even without a selected customer', function () {
    $request = orderSecurityRequest($this->customer);
    Cart::add('own', 'Saved own product', 1, 10);
    Cart::store($this->customer->id);
    Cart::destroy();
    // Antes del parche, borrarCliente quitaba la selección y conservaba este
    // contenido: ausencia de selección no demuestra quién creó el carrito.
    Cart::add('foreign', 'Legacy foreign product', 1, 20);
    Cart::store($this->other->id);

    OrderAccess::cartCustomer($request);

    expect(Cart::content())->toBeEmpty();
    expect(DB::table('shoppingcart')->count())->toBe(2);
    expect($request->session()->get('cart_customer_id'))->toBe($this->customer->id);

    (new CartController)->saveCart($request);
    expect(Cart::content()->pluck('id')->values()->all())->toBe(['own']);
    expect(DB::table('shoppingcart')->count())->toBe(2);
});

test('email rejects invalid HTML and oversized attachment collections before sending', function (array $fields, array $files) {
    $request = orderSecurityRequest($this->customer, $fields, $files);
    expect(fn () => (new SendPedidoController)->sendReactEmail($request))->toThrow(ValidationException::class);
    Mail::assertNothingSent();
})->with([
    'missing HTML' => [[], []],
    'nontext HTML' => [['html' => ['invalid']], []],
    'too much HTML' => [['html' => str_repeat('x', 200001)], []],
    'too many attachments' => fn () => [['html' => '<p>Pedido</p>'], [
        'attachments' => array_map(fn ($index) => UploadedFile::fake()->create("file{$index}.pdf", 1, 'application/pdf'), range(1, 6)),
    ]],
]);
