<?php

use App\Http\Middleware\CanAny;
use App\Http\Middleware\EnsureAccountReady;
use App\Http\Middleware\NeverStore;
use App\Http\Middleware\ReceiveDirectUploads;
use App\Http\Middleware\TrustHost;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->replace(TrustProxies::class, TrustHost::class);
        $middleware->statefulApi();
        $middleware->prependToGroup('api', NeverStore::class);
        $middleware->appendToGroup('api', ReceiveDirectUploads::class);
        $middleware->alias(['ready' => EnsureAccountReady::class, 'can_any' => CanAny::class]);
        $middleware->redirectGuestsTo(fn (Request $r) => $r->is('api/*') ? null : '/login');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
