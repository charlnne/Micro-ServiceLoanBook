<?php

use App\Http\Middleware\AuthenticateUser;
use App\Http\Middleware\EnsureInternalServiceToken;
use App\Http\Middleware\IdentifyUser;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            // Unified auth (Bearer token via user-service OR gateway headers).
            'auth.user' => AuthenticateUser::class,
            // Legacy / explicit single-purpose middlewares (still available).
            'internal.token' => EnsureInternalServiceToken::class,
            'identify.user' => IdentifyUser::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('health'),
        );
    })->create();
