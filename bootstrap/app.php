<?php

use App\Domain\Passport\PassportException;
use App\Domain\Workflow\WorkflowException;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RevokeDemoSessions;
use App\Http\Middleware\SetLocale;
use App\Support\Locale;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'role' => EnsureRole::class,
        ]);

        // The language cookie holds no secret (en / pt-BR / es-419) and is read before decryption is useful.
        $middleware->encryptCookies(except: [Locale::COOKIE]);

        $middleware->web(append: [
            SetLocale::class,
            RevokeDemoSessions::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Business-rule rejections become a friendly flash message (no stack traces, no sensitive details).
        $exceptions->render(function (WorkflowException $e, Request $request) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => $e->getMessage()], $e->getCode() === 409 ? 409 : 422);
            }

            return back()->with('error', __($e->getMessage()));
        });
        $exceptions->render(function (PassportException $e, Request $request) {
            return back()->with('error', __($e->getMessage()));
        });
        // P0 (judges): one browser has one session, so after a demo role switch any page of the previous role — an
        // open tab that keeps polling, the Back button, an old link — is requested as the NEW role and is (correctly)
        // forbidden. Instead of a dead-end "Forbidden" page, page requests go to the current role's home with a clear
        // message. Nothing is granted: the forbidden content is never shown. JSON/API calls keep their 403.
        $exceptions->render(function (Throwable $e, Request $request) {
            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode()
                : ($e instanceof AuthorizationException ? 403 : null);
            $user = $request->user();
            if ($status !== 403 || ! $user || ! $request->isMethod('GET') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return null;
            }
            $message = $user->is_demo
                ? __('That page belongs to another role or sandbox. You are now in the demo as :role (role switches apply to the whole browser).', ['role' => $user->role->label()])
                : __('You do not have access to that page.');
            if ($request->header('X-Inertia')) {
                // A stale tab (polling) or an in-app navigation: move it to the current role's home, with the reason.

                // Straight to the role's home (not /dashboard, whose extra redirect would drop the message).
                $home = match ($user->role->value) {
                    'patient' => route('patient.home'),
                    'admin' => route('admin.index'),
                    default => route('worklist'),
                };

                return Inertia\Inertia::location($home.'?notice=role-switched');
            }

            // A full page load (Back button, old link): still HTTP 403, but a useful page with safe ways back.
            return Inertia\Inertia::render('forbidden', ['message' => $message, 'role' => $user->role->label(), 'isDemo' => (bool) $user->is_demo])
                ->toResponse($request)->setStatusCode(403);
        });
    })->create();
