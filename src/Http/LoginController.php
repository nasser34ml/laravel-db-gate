<?php

namespace ThirtyFourML\DbGate\Http;

use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use ThirtyFourML\DbGate\TwoFactor\TwoFactorVerifier;

/** A small sign-in page for apps that have none where /db-gate lives. */
class LoginController
{
    public function show(): View
    {
        return view('db-gate::login');
    }

    public function login(Request $request, TwoFactorVerifier $twoFactor): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|string|max:255', 'password' => 'required|string|max:255', 'code' => 'nullable|string|max:10']);
        $limiters = ['db-gate:login:'.$request->ip(), 'db-gate:login:'.hash('sha256', Str::lower($data['email']))];

        foreach ($limiters as $limiter) {
            if (RateLimiter::tooManyAttempts($limiter, 5)) {
                throw ValidationException::withMessages(['email' => 'Too many attempts. Wait a minute and try again.']);
            }
            RateLimiter::hit($limiter);
        }

        $guard = $this->guard();
        $person = $guard->getProvider()->retrieveByCredentials(['email' => $data['email']]);
        $isValid = $person !== null && $guard->getProvider()->validateCredentials($person, ['password' => $data['password']])
            // Someone who uses 2FA must not get around it here.
            && (! $twoFactor->isEnrolled($person) || $twoFactor->verify($person, (string) ($data['code'] ?? '')));

        if (! $isValid) {
            throw ValidationException::withMessages(['email' => 'The email, password or 2FA code is wrong.']);
        }

        array_map(RateLimiter::clear(...), $limiters);
        $guard->login($person);
        $request->session()->regenerate();

        return redirect()->intended(route('db-gate.console'));
    }

    public function logout(Request $request): RedirectResponse
    {
        $this->guard()->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return to_route('db-gate.login');
    }

    private function guard(): StatefulGuard
    {
        return Auth::guard(config('db-gate.routes.login_guard') ?? config('auth.defaults.guard'));
    }
}
