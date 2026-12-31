<?php

namespace App\Http\Controllers;

use App\Support\SecurityAudit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;

class AdminAuthController extends Controller
{
    public function login()
    {

        if (Auth::guard('admin')->check()) {
            return redirect('/admin/dashboard');
        }

        return Inertia::render('admin/login');
    }

    public function authenticate(Request $request)
    {
        $credentials = $request->validate([
            'name' => 'required|string|max:255',
            'password' => 'required|string',
        ]);

        $key = 'login:admin:'.hash('sha256', Str::lower(trim($credentials['name'])).'|'.$request->ip());
        if (RateLimiter::tooManyAttempts($key, 5)) {
            SecurityAudit::record('admin.login.throttled', $request, ['outcome' => 'blocked', 'reason' => 'rate_limited']);
            abort(429, 'Demasiados intentos. Inténtalo de nuevo más tarde.', ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        if (Auth::guard('admin')->attempt($credentials)) {
            RateLimiter::clear($key);
            $request->session()->regenerate();
            $request->session()->put('password_hash_admin', Auth::guard('admin')->hashPasswordForCookie(Auth::guard('admin')->user()->getAuthPassword()));
            SecurityAudit::record('admin.login.succeeded', $request, ['outcome' => 'success']);

            return redirect()->intended('/admin/dashboard');
        }

        RateLimiter::hit($key, 60);
        SecurityAudit::record('admin.login.failed', $request, ['outcome' => 'failure', 'reason' => 'invalid_credentials']);

        return back()->withErrors([
            'name' => 'Las credenciales proporcionadas no son correctas.',
        ]);
    }

    public function logout(Request $request)
    {
        SecurityAudit::record('admin.logout', $request, ['outcome' => 'success']);
        Auth::guard('admin')->logoutCurrentDevice();
        $request->session()->forget('password_hash_admin');
        $request->session()->regenerate(true);

        return redirect('/adm')->with('success', 'Has cerrado sesión correctamente.');
    }
}
