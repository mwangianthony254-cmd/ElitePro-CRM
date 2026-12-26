<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureAccountReady
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (! $user->active) {
            Auth::guard('web')->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
            }

            return response()->json(['message' => 'This account has been deactivated.'], 401);
        }

        if ($user->mustSetUpTwoFactor()) {
            return response()->json(['message' => 'Set up two-factor authentication to continue.', 'code' => 'two_factor_setup'], 403);
        }

        return $next($request);
    }
}
