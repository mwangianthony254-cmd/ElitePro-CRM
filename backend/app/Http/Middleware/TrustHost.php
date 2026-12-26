<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Behind a host such as Vercel every request arrives from that host, which names the real visitor in a header.
 * Turn SAK_BEHIND_PROXY on only where nobody can reach this application except through such a host.
 */
class TrustHost
{
    public function handle(Request $request, Closure $next)
    {
        Request::setTrustedProxies(config('sak.behind_proxy') ? [$request->server->get('REMOTE_ADDR')] : [], Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);

        return $next($request);
    }
}
