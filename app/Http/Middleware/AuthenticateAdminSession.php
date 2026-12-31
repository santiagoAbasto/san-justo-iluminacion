<?php

namespace App\Http\Middleware;

use App\Support\SecurityAudit;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;

class AuthenticateAdminSession extends AuthenticateSession
{
    public function handle($request, Closure $next)
    {
        $hash = $request->hasSession() ? $request->session()->get('password_hash_admin') : null;
        if ($request->hasSession() && Auth::guard('admin')->check()
            && (! is_string($hash) || $hash === '')) {
            $this->logout($request);
        }

        return parent::handle($request, $next);
    }

    protected function logout($request)
    {
        $hash = $request->session()->get('password_hash_admin');
        SecurityAudit::record('admin.session.revoked', $request, [
            'reason' => $hash === null ? 'missing_session_hash'
                : ((! is_string($hash) || $hash === '') ? 'invalid_session_hash' : 'password_changed'),
            'outcome' => 'revoked',
        ]);
        Auth::guard('admin')->logoutCurrentDevice();
        $request->session()->forget('password_hash_admin');
        $request->session()->regenerate(true);

        throw new AuthenticationException('Unauthenticated.', ['admin'], route('admin.login'));
    }
}
