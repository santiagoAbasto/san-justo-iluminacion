<?php

namespace App\Http\Controllers;

use App\Mail\InformacionDePagoMail;
use App\Mail\PedidoMail;
use App\Models\Categoria;
use App\Models\Contacto;
use App\Models\InformacionImportante;
use App\Models\Pedido;
use App\Models\PedidoProducto;
use App\Models\Producto;
use App\Models\SubCategoria;
use App\Support\OrderAccess;
use Gloudemans\Shoppingcart\Facades\Cart;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;


class   PrivadaController extends Controller
{
    public function carrito(Request $request)
    {
        $customer = OrderAccess::cartCustomer($request);
        $contacto = Contacto::first();
        $informacion = InformacionImportante::first();
        $carrito = Cart::content();


        // Extraer los IDs de los productos del carrito
        $productosIds = $carrito->pluck('id')->toArray();

        // Traer todos los productos con esos IDs
        $productos = Producto::whereIn('id', $productosIds)->with(['imagenes', 'marca', 'modelo', 'precio', 'categoria'])->get();

        $productosConRowId = $productos->map(function ($producto) use ($carrito) {
            // Buscar el item del carrito que corresponde a este producto
            $itemCarrito = $carrito->where('id', $producto->id)->first();

            $tieneOfertaVigente = $producto->ofertas()
                ->where('user_id', Auth::id())
                ->where('fecha_fin', '>', now())
                ->exists();


            // Agregar el rowId al producto
            $producto->rowId = $itemCarrito ? $itemCarrito->rowId : null;
            $producto->qty = $itemCarrito ? $itemCarrito->qty : null;
            $producto->subtotal = $tieneOfertaVigente ? $producto->precio->precio * (1 - $producto->descuento_oferta / 100) * ($itemCarrito->qty ?? 1) : $producto->precio->precio * ($itemCarrito->qty ?? 1);

            if ($tieneOfertaVigente) {
                $producto->oferta = true;
            }

            return $producto;
        });

        // Calcular el subtotal total del carrito
        $subtotalTotal = $productosConRowId->sum('subtotal');

        // Obtener los descuentos del usuario logueado
        $descuento_uno = $customer->descuento_uno ?? 0;
        $descuento_dos = $customer->descuento_dos ?? 0;
        $descuento_tres = $customer->descuento_tres ?? 0;



        // Calcular subtotal con descuentos aplicados en orden
        $subtotal_descuento = $subtotalTotal;

        // Aplicar descuento_uno si es mayor a 0
        if ($descuento_uno > 0) {
            $subtotal_descuento = $subtotal_descuento * (1 - ($descuento_uno / 100));
        }

        // Aplicar descuento_dos si es mayor a 0
        if ($descuento_dos > 0) {
            $subtotal_descuento = $subtotal_descuento * (1 - ($descuento_dos / 100));
        }

        // Aplicar descuento_tres si es mayor a 0
        if ($descuento_tres > 0) {
            $subtotal_descuento = $subtotal_descuento * (1 - ($descuento_tres / 100));
        }

        // Calcular el IVA (21% del subtotal con descuentos)
        $iva = $subtotal_descuento * 0.21;

        $total = $subtotal_descuento + $iva;

        $descuento = $subtotalTotal - $subtotal_descuento;

        $categorias = Categoria::orderBy('order', 'asc')->get();
        $subcategorias = SubCategoria::orderBy('order', 'asc')->get();



        return inertia('privada/carrito', [
            'informacion' => $informacion,
            'contacto' => $contacto,
            'carrito' => $carrito,
            'productos' => $productosConRowId,
            'subtotal' => $subtotalTotal,
            'descuento_uno' => $descuento_uno,
            'descuento_dos' => $descuento_dos,
            'descuento_tres' => $descuento_tres,
            'subtotal_descuento' => $subtotal_descuento,
            'iva' => $iva,
            'categorias' => $categorias,
            'subcategorias' => $subcategorias,
            'total' => $total,
            'descuento' => $descuento,
        ]);
    }

    public function borrarCliente(Request $request)
    {
        OrderAccess::actor($request);
        $request->session()->forget('cliente_seleccionado');
        OrderAccess::cartCustomer($request);
        return redirect('/privada/productos');
    }

    // Cuando el vendedor selecciona el cliente
    public function seleccionarCliente(Request $request)
    {
        $data = $request->validate(['cliente_id' => 'required|integer']);
        $cliente = OrderAccess::customer($request, (int) $data['cliente_id']);

        $request->session()->put('cliente_seleccionado', $cliente);
        OrderAccess::cartCustomer($request);
    }

    public function hacerPedido(Request $request)
    {
        OrderAccess::actor($request);
        $request->validate([
            'tipo_entrega' => 'nullable|string|max:255',
            'forma_pago' => 'nullable|string|max:255',
            'mensaje' => 'nullable|string|max:10000',
            'descuento' => 'nullable|numeric|min:0',
            'subtotal' => 'nullable|numeric|min:0',
            'iva' => 'nullable|numeric|min:0',
            'total' => 'nullable|numeric|min:0',
            'archivo' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp|extensions:pdf,jpg,jpeg,png,webp|max:10240',
        ]);

        // La validación se completa antes de tocar el carrito.
        $customer = OrderAccess::cartCustomer($request);
        $cartItems = Cart::content();

        if ($cartItems->isEmpty()) {
            throw ValidationException::withMessages([
                'carrito' => 'El carrito está vacío. Volvé al carrito y revisá los productos antes de enviar el pedido.',
            ]);
        }

        $pedido = Pedido::create(
            [
                'user_id' => $customer->id,
                'tipo_entrega' => $request->tipo_entrega,
                'descuento' => $request->descuento,
                'mensaje' => $request->mensaje,
                'forma_pago' => $request->forma_pago,
                'subtotal' => $request->subtotal,
                'iva' => $request->iva,
                'total' => $request->total,
            ]
        );

        foreach ($cartItems as $item) {
            PedidoProducto::create([
                'pedido_id' => $pedido->id,
                'producto_id' => $item->id,
                'cantidad' => $item->qty,
                'precio_unitario' => $item->price,
            ]);
        }



        // Enviar correo al administrador (o a la dirección que desees)
        Mail::to(Contacto::first()->mail_pedidos)->send(new PedidoMail($pedido, $request->file('archivo')));

        Cart::destroy();

        // Devolver mensaje de éxito al usuario
        $request->session()->put('pedido_id', $pedido->id);
    }

    public function sendInformacion(Request $request)
    {
        OrderAccess::currentCustomer($request);
        $data = $request->validate([
            'fecha' => 'nullable|string|max:255',
            'importe' => 'nullable|string|max:255',
            'banco' => 'nullable|string|max:255',
            'sucursal' => 'nullable|string|max:255',
            'facturas' => 'nullable|string|max:2000',
            'observaciones' => 'nullable|string|max:10000',
            'archivo' => 'nullable|file|mimes:pdf,jpg,jpeg,png,webp|extensions:pdf,jpg,jpeg,png,webp|max:10240',
        ]);

        // Enviar correo al administrador (o a la dirección que desees)
        Mail::to(Contacto::first()->mail_info)->send(new InformacionDePagoMail($data, $request->file('archivo')));

        // Devolver mensaje de éxito al usuario
        return redirect()->back()->with('success', 'Tu mensaje ha sido enviado con éxito.');
    }


    public function carritoAdmin()
    {

        $informacion = InformacionImportante::first();

        return inertia('admin/carritoAdmin', [
            'informacion' => $informacion,
        ]);
    }
}
