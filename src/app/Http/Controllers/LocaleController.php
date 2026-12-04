<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetAppLocale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;

class LocaleController extends Controller
{
    public function update(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'locale' => ['required', 'string', 'in:' . implode(',', SetAppLocale::SUPPORTED_LOCALES)],
            'redirect' => ['nullable', 'string', 'max:500'],
        ]);

        $locale = $validated['locale'];
        $request->session()->put('locale', $locale);
        $request->session()->save();
        App::setLocale($locale);

        $cookie = cookie('kala_locale', $locale, 60 * 24 * 365);

        if (! $request->header('X-Inertia') && $request->wantsJson()) {
            return response()->json([
                'locale' => $locale,
                'message' => __('locale.switched'),
            ])->withCookie($cookie);
        }

        $redirect = $validated['redirect'] ?? null;
        if (is_string($redirect) && str_starts_with($redirect, '/') && ! str_starts_with($redirect, '//')) {
            return redirect($redirect, 303)->withCookie($cookie);
        }

        return redirect()->back(303)->withCookie($cookie);
    }
}
