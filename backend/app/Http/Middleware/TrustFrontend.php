<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * When the screens are hosted elsewhere (for example on Vercel), that host forwards each request and names
 * the real visitor. The name is believed only when the request also carries the shared key, so nobody can
 * call the server directly and pretend to have another address.
 */
class TrustFrontend
{
    public function handle(Request $request, Closure $next)
    {
        $key = (string) config('sak.proxy_key');
        $known = $key !== '' && hash_equals($key, (string) $request->headers->get('X-Sak-Proxy-Key'));
        $request->headers->remove('X-Sak-Proxy-Key');
        Request::setTrustedProxies($known ? [$request->server->get('REMOTE_ADDR')] : [], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);

        return $next($request);
    }
}
