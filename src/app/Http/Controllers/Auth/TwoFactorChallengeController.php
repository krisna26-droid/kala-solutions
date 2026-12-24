<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\TwoFactorAuthenticationService;
use App\Services\Security\SignInAudit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

/** Second step of login for users with 2FA enabled (password already verified by LoginController). */
class TwoFactorChallengeController extends Controller
{
    public const PENDING_KEY = 'login.two_factor';

    public function __construct(private readonly TwoFactorAuthenticationService $twoFactor) {}

    public function show(Request $request): Response|RedirectResponse
    {
        if ($this->pendingUser($request) === null) {
            return redirect()->route('login');
        }

        return Inertia::render('Auth/TwoFactorChallenge');
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->pendingUser($request);

        if ($user === null) {
            return redirect()->route('login')
                ->withErrors(['email' => __('errors.two_factor_session_expired')]);
        }

        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:16'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ]);

        // Per-account throttle: restarting the password step does not reset it.
        $throttleKey = 'two-factor|' . $user->id;
        $maxAttempts = max(1, (int) config('kala.two_factor.max_attempts', 5));

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return back()->withErrors(['code' => __('errors.two_factor_throttled', ['seconds' => $seconds])]);
        }

        $usedRecoveryCode = filled($data['recovery_code'] ?? null);
        $valid = $usedRecoveryCode
            ? $this->twoFactor->useRecoveryCode($user, (string) $data['recovery_code'])
            : filled($data['code'] ?? null) && $this->twoFactor->verifyCode($user, (string) $data['code']);

        if (! $valid) {
            RateLimiter::hit($throttleKey, max(1, (int) config('kala.two_factor.lockout_seconds', 300)));

            return back()->withErrors([
                $usedRecoveryCode ? 'recovery_code' : 'code' => __('errors.two_factor_invalid'),
            ]);
        }

        RateLimiter::clear($throttleKey);
        $remember = (bool) ($request->session()->get(self::PENDING_KEY)['remember'] ?? false);
        $request->session()->forget(self::PENDING_KEY);

        Auth::login($user, $remember);
        $request->session()->regenerate();
        SignInAudit::record($user, 'auth.signed_in', $request, ['two_factor' => true, 'recovery_code' => $usedRecoveryCode]);

        if ($usedRecoveryCode) {
            Log::notice('User signed in with a 2FA recovery code.', [
                'user_id' => $user->id,
                'remaining' => $this->twoFactor->remainingRecoveryCodes($user),
            ]);
        }

        return redirect()->intended(route('dashboard.index'));
    }

    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get(self::PENDING_KEY);

        if (! is_array($pending) || ! isset($pending['user_id'], $pending['expires_at'])) {
            return null;
        }

        if ((int) $pending['expires_at'] < now()->getTimestamp()) {
            $request->session()->forget(self::PENDING_KEY);

            return null;
        }

        $user = User::query()->find((int) $pending['user_id']);

        return $user !== null && $user->hasTwoFactorEnabled() ? $user : null;
    }
}
