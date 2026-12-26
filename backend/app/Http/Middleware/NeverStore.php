<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Answers hold personal data, so no browser or host in between may keep a copy. */
class NeverStore
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
