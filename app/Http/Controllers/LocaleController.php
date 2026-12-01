<?php

namespace App\Http\Controllers;

use App\Support\Locale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\Rule;

class LocaleController extends Controller
{
    /**
     * Per-browser cookie for everyone (also before sign-in, kept across demo role switches). A real account
     * also saves it; shared demo identities never do, so one visitor's language never changes another's.
     */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'locale' => ['required', 'string', Rule::in(array_keys(Locale::SUPPORTED))],
            'redirect' => ['nullable', 'string', 'max:500'],
        ]);
        $user = $request->user();
        if ($user && ! $user->is_demo) {
            $user->forceFill(['locale' => $data['locale']])->save();
        }
        Cookie::queue(Cookie::make(Locale::COOKIE, $data['locale'], 60 * 24 * 365, httpOnly: false, sameSite: 'lax'));

        // Back to the page the visitor was on (sent by the client), never to another host: only a same-site path.
        $to = (string) ($data['redirect'] ?? '');
        if ($to !== '' && str_starts_with($to, '/') && ! str_starts_with($to, '//') && ! str_contains($to, '\\') && ! preg_match('/[\r\n]/', $to)) {
            return redirect($to);
        }

        return back();
    }
}
