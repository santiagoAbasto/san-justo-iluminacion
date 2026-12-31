<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class RegisteredUserController extends Controller
{
    /**
     * Show the registration page.
     */
    public function create()
    {
        return redirect('/');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request)
    {

        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'sometimes|nullable|string|email|max:255|unique:users,email',
            'email_dos' => 'nullable|sometimes|string|email|max:255',
            'email_tres' => 'nullable|sometimes|string|email|max:255',
            'email_cuatro' => 'nullable|sometimes|string|email|max:255',
            'password' => 'required|confirmed|string|min:8',
            'cuit' => 'required|string|max:20',
            'razon_social' => 'nullable|sometimes|string|max:255',
            'direccion' => 'nullable|string|max:255',
            'provincia' => 'nullable|string|max:255',
            'localidad' => 'nullable|string|max:255',
            'telefono' => 'nullable|string|max:20',
        ]);

        $user = User::create([
            ...$data,
            'descuento_uno' => 0,
            'descuento_dos' => 0,
            'descuento_tres' => 0,
            'rol' => 'cliente',
            'vendedor_id' => null,
            'autorizado' => false,
            'lista_de_precios_id' => null,
            'password' => Hash::make($data['password']),
        ]);

        event(new Registered($user));

        return redirect('/')->with('status', 'Registro recibido. La cuenta quedará disponible cuando sea autorizada.');
    }
}
