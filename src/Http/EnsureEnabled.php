<?php

namespace ThirtyFourML\DbGate\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('db-gate.enabled'), 404);

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }
}
