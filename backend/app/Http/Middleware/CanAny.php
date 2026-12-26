<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Lets a request through when the person holds at least one of the permissions. */
class CanAny
{
    public function handle(Request $request, Closure $next, string ...$permissions)
    {
        abort_unless($request->user()?->canAny($permissions), 403);

        return $next($request);
    }
}
