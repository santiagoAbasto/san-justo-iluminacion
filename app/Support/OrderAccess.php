<?php

namespace App\Support;

use App\Models\Pedido;
use App\Models\User;
use Gloudemans\Shoppingcart\Facades\Cart;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class OrderAccess
{
    public static function actor(Request $request): User
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && (bool) $actor->autorizado, 403);

        return $actor;
    }

    public static function customer(Request $request, int $id): User
    {
        $actor = self::actor($request);
        $customer = User::findOrFail($id);

        abort_unless(self::allows($actor, $customer), 403);

        return $customer;
    }

    public static function currentCustomer(Request $request): User
    {
        $actor = self::actor($request);
        $selected = $request->session()->get('cliente_seleccionado');

        if ($selected === null) {
            return $actor;
        }

        // La sesión puede contener un modelo antiguo: nunca confiar en sus
        // permisos, vendedor o descuentos sin consultar nuevamente el usuario.
        $id = data_get($selected, 'id');
        $customer = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            ? User::find((int) $id)
            : null;

        if (!$customer || !self::allows($actor, $customer)) {
            $request->session()->forget('cliente_seleccionado');

            return $actor;
        }

        $request->session()->put('cliente_seleccionado', $customer);

        return $customer;
    }

    public static function cartCustomer(Request $request): User
    {
        $customer = self::currentCustomer($request);

        // restore() mezcla el contenido actual con el guardado. Un cambio de
        // cliente no debe llevar productos de la sesión anterior al nuevo.
        if ((int) $request->session()->get('cart_customer_id') !== (int) $customer->id) {
            Cart::destroy();
            $request->session()->put('cart_customer_id', $customer->id);
        }

        return $customer;
    }

    private static function allows(User $actor, User $customer): bool
    {
        return (int) $actor->id === (int) $customer->id
            || ($actor->rol === 'vendedor'
                && $customer->rol === 'cliente'
                && (int) $customer->vendedor_id === (int) $actor->id);
    }

    public static function order(Request $request, int $id): Pedido
    {
        $order = Pedido::findOrFail($id);
        self::customer($request, (int) $order->user_id);

        return $order;
    }

    public static function orders(Request $request): Builder
    {
        $actor = self::actor($request);

        return Pedido::query()->where(function (Builder $query) use ($actor) {
            $query->where('user_id', $actor->id);

            if ($actor->rol === 'vendedor') {
                $query->orWhereHas('user', function (Builder $users) use ($actor) {
                    $users->where('rol', 'cliente')->where('vendedor_id', $actor->id);
                });
            }
        });
    }
}
