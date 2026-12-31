<?php

namespace ThirtyFourML\DbGate\Http;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use ThirtyFourML\DbGate\Identity;
use ThirtyFourML\DbGate\Investigations;

/** Accepts a real Sanctum bearer token with the "db-gate" ability. Cookies and browser sessions never count. */
class AuthenticateAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('db-gate.enabled'), 404);

        $limiter = 'db-gate:auth:'.$request->ip();
        if (RateLimiter::tooManyAttempts($limiter, 20)) {
            return $this->refuse('rate_limited', 'Too many failed attempts. Wait a minute.', 429);
        }

        $bearer = $request->bearerToken();
        $token = $bearer === null ? null : (Sanctum::$personalAccessTokenModel)::findToken($bearer);

        if ($token === null || ! Investigations::isAgentToken($token) || ! $token->tokenable instanceof Authenticatable) {
            RateLimiter::hit($limiter);

            return $this->refuse('unauthenticated', 'Send an active DB Gate agent token as a bearer token.', 401);
        }

        $token->forceFill(['last_used_at' => now()])->save();
        $request->attributes->set('db-gate.identity', new Identity(
            $token, $token->tokenable, $request->ip(), $request->userAgent(), $request->header('X-DbGate-Investigation'),
        ));

        return $next($request);
    }

    private function refuse(string $error, string $hint, int $status): Response
    {
        return response()->json(['error' => $error, 'hint' => $hint], $status);
    }
}
