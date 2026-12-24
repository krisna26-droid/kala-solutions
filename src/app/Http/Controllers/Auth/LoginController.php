<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Security\SignInAudit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        // Per-account lockout (email + IP): only failed attempts count; success resets it.
        $throttleKey = 'login|' . Str::transliterate(Str::lower($credentials['email'])) . '|' . $request->ip();
        $maxAttempts = max(1, (int) config('kala.rate_limits.login_attempts_per_account', 5));

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()
                ->withErrors(['email' => __('errors.login_throttled', ['seconds' => $seconds])])
                ->onlyInput('email');
        }

        // Validate the password without logging in: users with 2FA must pass the second factor first.
        if (! Auth::validate($credentials)) {
            RateLimiter::hit($throttleKey, max(1, (int) config('kala.rate_limits.login_lockout_seconds', 60)));

            return back()->withErrors(['email' => __('errors.login_failed')])->onlyInput('email');
        }

        /** @var User $user */
        $user = Auth::getLastAttempted();

        // A switched-off account is told so only after the right password, so emails cannot be probed.
        if (! $user->isActive()) {
            return back()->withErrors(['email' => __('errors.account_deactivated')])->onlyInput('email');
        }

        Auth::getProvider()->rehashPasswordIfRequired($user, $credentials);
        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();

        if ($user->hasTwoFactorEnabled()) {
            $request->session()->put(TwoFactorChallengeController::PENDING_KEY, [
                'user_id' => $user->id,
                'remember' => true,
                'expires_at' => now()->addSeconds(max(30, (int) config('kala.two_factor.pending_login_ttl_seconds', 300)))->getTimestamp(),
            ]);

            return redirect()->route('two-factor.challenge');
        }

        Auth::login($user, true);
        SignInAudit::record($user, 'auth.signed_in', $request, ['two_factor' => false]);

        // Every role has view_dashboard; the calendar needs manage_operations (403 for housekeeping/finance).
        return redirect()->intended(route('dashboard.index'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user !== null) {
            SignInAudit::record($user, 'auth.signed_out', $request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
