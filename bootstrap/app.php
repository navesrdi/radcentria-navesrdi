<?php

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureRole::class,
        ]);

        // The language cookie holds no secret (en / pt-BR / es-419) and is read before decryption is useful.
        $middleware->encryptCookies(except: [\App\Support\Locale::COOKIE]);

        $middleware->web(append: [
            \App\Http\Middleware\SetLocale::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Business-rule rejections become a friendly flash message (no stack traces, no sensitive details).
        $exceptions->render(function (\App\Domain\Workflow\WorkflowException $e, \Illuminate\Http\Request $request) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $e->getMessage()], $e->getCode() === 409 ? 409 : 422);
            }

            return back()->with('error', __($e->getMessage()));
        });
        $exceptions->render(function (\App\Domain\Passport\PassportException $e, \Illuminate\Http\Request $request) {
            return back()->with('error', __($e->getMessage()));
        });
    })->create();
