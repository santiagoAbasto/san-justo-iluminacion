<?php

namespace App\Http\Controllers;

use App\Models\Producto;
use App\Models\User;
use App\Support\OrderAccess;
use Gloudemans\Shoppingcart\Facades\Cart;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;


class CartController extends Controller
{

    private function startCart(Request $request): User
    {
        // Los controladores pueden construirse antes de ejecutar auth.
        $customer = OrderAccess::cartCustomer($request);
        Cart::restore($customer->id);

        return $customer;
    }

    public function index(Request $request)
    {
        $this->startCart($request);
        $cartItems = Cart::content();
        $cartTotal = Cart::total();
        $cartCount = Cart::count();

        return view('cart.index', compact('cartItems', 'cartTotal', 'cartCount'));
    }
    public function addtocart(Request $request)
    {
        $customer = $this->startCart($request);
        $request->validate([
            'id' => 'required|integer|exists:productos,id',
            'name' => 'required|string',
            'qty' => 'required|integer|min:1',
            'price' => 'required|numeric|min:0',
        ]);
        $producto = Producto::with('precio')->findOrFail($request->id);

        Cart::add(
            $request->id,
            $request->name,
            $request->qty,
            $producto->precio->precio, // Asegurarse de que el precio sea correcto
            0
        );


        // Guardar en base de datos si hay usuario logueado
        Cart::store($customer->id);
    }

    public function update(Request $request)
    {
        $customer = $this->startCart($request);
        $request->validate([
            'qty' => 'required|integer|min:1'
        ]);
        if ($request->rowId) {
            Cart::update($request->rowId, $request->qty);
        }



        // Guardar cambios en base de datos
        Cart::store($customer->id);

        return redirect()->back()->with('success', 'Carrito actualizado correctamente');
    }

    public function remove(Request $request)
    {
        $customer = $this->startCart($request);
        Cart::remove($request->rowId);

        // Guardar cambios en base de datos
        Cart::store($customer->id);

        return redirect()->back()->with('success', 'Producto eliminado del carrito');
    }

    public function destroy(Request $request)
    {
        $customer = $this->startCart($request);
        Cart::destroy();

        // Eliminar de base de datos
        Cart::erase($customer->id);

        return redirect()->back()->with('success', 'Carrito vaciado completamente');
    }

    public function saveCart(Request $request)
    {
        $customer = $this->startCart($request);
        Cart::store($customer->id);

        return response()->json(['success' => true, 'message' => 'Carrito guardado']);
    }



    public function compraRapida(Request $request)
    {
        $customer = $this->startCart($request);
        $request->validate(['code' => 'required|string|max:255', 'qty' => 'required|integer|min:1']);
        $producto = Producto::where('code', $request->code)->with('precio')->firstOrFail();

        $tieneOfertaVigente = $producto->ofertas()
            ->where('user_id', Auth::id())
            ->where('fecha_fin', '>', now())
            ->exists();



        Cart::add(
            $producto->id,
            $producto->name,
            $request->qty,
            $tieneOfertaVigente ? $producto->precio->precio * (1 - $producto->descuento_oferta / 100) : $producto->precio->precio, // Asegurarse de que el precio sea correcto
            0
        );

        // Guardar en base de datos si hay usuario logueado
        Cart::store($customer->id);
    }
}
