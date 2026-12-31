<?php

namespace ThirtyFourML\DbGate\TwoFactor;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use PragmaRX\Google2FA\Google2FA;
use ThirtyFourML\DbGate\Models\TwoFactorSecret;
use Throwable;

/** Uses the secret the person already has from Filament Breezy or Laravel Fortify, or else the one from db-gate:two-factor. */
class TotpVerifier implements TwoFactorVerifier
{
    public function __construct(private readonly Google2FA $google2fa) {}

    public function isEnrolled(Authenticatable $user): bool
    {
        return $this->secret($user) !== null;
    }

    public function verify(Authenticatable $user, string $code): bool
    {
        $secret = $this->secret($user);
        $code = str_replace(' ', '', $code);

        if ($secret === null || ! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $key = 'db-gate:totp:'.hash('sha256', $user::class.'|'.$user->getAuthIdentifier());

        return (bool) Cache::lock("{$key}:lock", 5)->get(function () use ($secret, $code, $key): bool {
            $used = $this->google2fa->verifyKeyNewer($secret, $code, Cache::get($key, 0), 1);

            if (! is_int($used)) {
                return false;
            }
            Cache::put($key, $used, now()->addMinutes(10));

            return true;
        });
    }

    private function secret(Authenticatable $user): ?string
    {
        return $this->appSecret($user) ?? ($user instanceof Model ? TwoFactorSecret::for($user)?->secret : null);
    }

    private function appSecret(Authenticatable $user): ?string
    {
        if (method_exists($user, 'breezySessions') || method_exists($user, 'breezySession')) {
            $session = $user->breezySession;

            return $session?->two_factor_confirmed_at === null ? null : $session->two_factor_secret;
        }

        $secret = $user->two_factor_secret ?? null;
        if (blank($secret) || (array_key_exists('two_factor_confirmed_at', $user->getAttributes()) && $user->two_factor_confirmed_at === null)) {
            return null;
        }

        try {
            return Crypt::decrypt($secret); // Fortify stores it encrypted
        } catch (Throwable) {
            return preg_match('/^[A-Z2-7]{16,}$/', $secret) ? $secret : null; // an "encrypted" cast already opened it
        }
    }
}
