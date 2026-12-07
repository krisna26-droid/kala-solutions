<?php

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\TwoFactorAuthenticationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Self-service 2FA enrollment, recovery codes and disabling, for any signed-in user. */
class AccountSecurityController extends Controller
{
    private const SETUP_SECRET_KEY = 'two_factor.setup_secret';

    private const RECOVERY_CODES_FLASH = 'two_factor_recovery_codes';

    public function __construct(private readonly TwoFactorAuthenticationService $twoFactor) {}

    public function show(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $setupSecret = $user->hasTwoFactorEnabled() ? null : $request->session()->get(self::SETUP_SECRET_KEY);
        $impersonating = $request->session()->has('impersonating_tenant_id');

        return Inertia::render('Account/Security', [
            'twoFactor' => [
                'enabled' => $user->hasTwoFactorEnabled(),
                'confirmed_at' => $user->two_factor_confirmed_at?->toIso8601String(),
                'required' => $user->requiresTwoFactor(),
                'recovery_codes_remaining' => $user->hasTwoFactorEnabled() ? $this->twoFactor->remainingRecoveryCodes($user) : 0,
            ],
            'setup' => is_string($setupSecret) ? [
                'secret' => $setupSecret,
                'qr_svg' => $this->twoFactor->qrCodeSvg($user, $setupSecret),
            ] : null,
            'recoveryCodes' => $request->session()->get(self::RECOVERY_CODES_FLASH),
            'homeUrl' => $user->is_platform_admin && ! $impersonating ? '/admin' : '/dashboard',
        ]);
    }

    public function start(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasTwoFactorEnabled()) {
            return redirect()->route('account.security')->with('error', '2FA sudah aktif.');
        }

        $request->session()->put(self::SETUP_SECRET_KEY, $this->twoFactor->generateSecret());

        return redirect()->route('account.security');
    }

    public function confirm(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate(['code' => ['required', 'string', 'max:16']]);
        $secret = $request->session()->get(self::SETUP_SECRET_KEY);

        if ($user->hasTwoFactorEnabled() || ! is_string($secret)) {
            return redirect()->route('account.security')->with('error', 'Mulai ulang pengaturan 2FA.');
        }

        $step = $this->twoFactor->matchCode($secret, $data['code']);

        if ($step === null) {
            return back()->withErrors(['code' => 'Kode verifikasi tidak valid. Periksa jam perangkat Anda dan coba lagi.']);
        }

        $codes = $this->twoFactor->enable($user, $secret, $step);
        $request->session()->forget(self::SETUP_SECRET_KEY);

        return redirect()->route('account.security')
            ->with(self::RECOVERY_CODES_FLASH, $codes)
            ->with('success', '2FA berhasil diaktifkan. Simpan recovery code Anda sekarang.');
    }

    public function disable(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->requiresTwoFactor()) {
            return back()->with('error', '2FA wajib untuk akun platform admin dan tidak dapat dinonaktifkan.');
        }

        $data = $request->validate([
            'password' => ['required', 'current_password'],
            'code' => ['required', 'string', 'max:32'],
        ]);

        if (! $user->hasTwoFactorEnabled()) {
            return redirect()->route('account.security');
        }

        if (! $this->twoFactor->verifyCode($user, $data['code']) && ! $this->twoFactor->useRecoveryCode($user, $data['code'])) {
            return back()->withErrors(['code' => 'Kode verifikasi tidak valid.']);
        }

        $this->twoFactor->disable($user);

        return redirect()->route('account.security')->with('success', '2FA dinonaktifkan.');
    }

    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $request->validate(['password' => ['required', 'current_password']]);

        if (! $user->hasTwoFactorEnabled()) {
            return redirect()->route('account.security');
        }

        $codes = $this->twoFactor->regenerateRecoveryCodes($user);

        return redirect()->route('account.security')
            ->with(self::RECOVERY_CODES_FLASH, $codes)
            ->with('success', 'Recovery code baru dibuat. Code lama tidak berlaku lagi.');
    }
}
