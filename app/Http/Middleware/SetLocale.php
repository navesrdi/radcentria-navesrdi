<?php

namespace App\Http\Middleware;

use App\Support\Locale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve the UI language: the visitor's cookie (survives role switches and logins), then a real account's
 * saved preference, then the default (en). Changing language never touches clinical data or workflow state.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $code = $request->cookie(Locale::COOKIE);
        if (! Locale::isSupported($code)) {
            $user = $request->user();
            $code = $user && ! $user->is_demo && Locale::isSupported($user->locale) ? $user->locale : 'en';
        }
        app()->setLocale(Locale::SUPPORTED[$code]);

        return $next($request);
    }
}
