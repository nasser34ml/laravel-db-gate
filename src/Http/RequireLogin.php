<?php

namespace ThirtyFourML\DbGate\Http;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Used instead of "auth" when the package shows its own sign-in page. */
class RequireLogin
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = config('db-gate.routes.login_guard') ?? config('auth.defaults.guard');

        if (! Auth::guard($guard)->check()) {
            return redirect()->guest(route('db-gate.login'));
        }
        Auth::shouldUse($guard);

        return $next($request);
    }
}
