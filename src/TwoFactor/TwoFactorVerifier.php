<?php

namespace ThirtyFourML\DbGate\TwoFactor;

use Illuminate\Contracts\Auth\Authenticatable;

interface TwoFactorVerifier
{
    public function isEnrolled(Authenticatable $user): bool;

    /** Must refuse a code that was already used. */
    public function verify(Authenticatable $user, string $code): bool;
}
