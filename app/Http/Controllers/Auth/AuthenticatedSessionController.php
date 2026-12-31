<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;

class AuthenticatedSessionController extends Controller
{
    /**
     * Show the login page.
     */
    public function create(Request $request)
    {
        if (Auth::check()) {
            return redirect('/privada/productos');
        }

        return view('auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(Request $request)
    {
        $request->validate([
            'usuario' => 'nullable|required_without_all:name,email|string|max:255',
            'name' => 'nullable|required_without_all:usuario,email|string|max:255',
            'email' => 'nullable|required_without_all:usuario,name|string|email|max:255',
            'password' => 'required|string',
        ]);

        $login = $request->input('usuario') ?? $request->input('name') ?? $request->input('email');
        $password = $request->input('password');
        $key = 'login:web:'.hash('sha256', Str::lower(trim($login)).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            abort(429, 'Demasiados intentos. Inténtalo de nuevo más tarde.', ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        // Determinar si es email o name
        $fieldType = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'name';

        $credentials = [
            $fieldType => $login,
            'password' => $password,
            'autorizado' => true, // Solo usuarios autorizados pueden entrar
        ];

        if (Auth::guard('web')->attempt($credentials)) {
            RateLimiter::clear($key);
            $request->session()->regenerate();

            return redirect()->intended('/privada/productos');
        }

        RateLimiter::hit($key, 60);

        return back()->withErrors([
            'login' => 'Las credenciales proporcionadas no son correctas o la cuenta no está autorizada.',
        ]);
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request)
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Inertia::location('/');
    }
}
