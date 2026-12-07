<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP (RFC 6238) second factor plus single-use recovery codes.
 *
 * Verification runs under a row lock so a code (or recovery code) can be consumed at most once,
 * even by concurrent requests.
 */
final class TwoFactorAuthenticationService
{
    private const STEP_SECONDS = 30;

    public function __construct(private readonly Google2FA $google2fa) {}

    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    public function otpauthUrl(User $user, string $secret): string
    {
        return $this->google2fa->getQRCodeUrl((string) config('kala.two_factor.issuer'), $user->email, $secret);
    }

    public function qrCodeSvg(User $user, string $secret): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd));

        return $writer->writeString($this->otpauthUrl($user, $secret));
    }

    /**
     * Checks a code against a secret that is not stored yet (enrollment).
     * Returns the matching time-step, or null.
     */
    public function matchCode(string $secret, string $code, ?int $afterStep = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if (! preg_match('/^\d{6}$/', $code)) {
            return null;
        }

        $current = intdiv(time(), self::STEP_SECONDS);
        $window = max(0, (int) config('kala.two_factor.window', 1));

        for ($step = $current - $window; $step <= $current + $window; $step++) {
            if ($afterStep !== null && $step <= $afterStep) {
                continue;
            }

            if (hash_equals($this->google2fa->oathTotp($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    /** Verifies a TOTP code for an enrolled user and burns its time-step. */
    public function verifyCode(User $user, string $code): bool
    {
        return DB::transaction(function () use ($user, $code): bool {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->hasTwoFactorEnabled()) {
                return false;
            }

            $step = $this->matchCode((string) $locked->two_factor_secret, $code, $locked->two_factor_last_used_step);

            if ($step === null) {
                return false;
            }

            $locked->forceFill(['two_factor_last_used_step' => $step])->save();
            $user->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    /** Verifies and consumes a single-use recovery code. */
    public function useRecoveryCode(User $user, string $code): bool
    {
        $hash = $this->hashRecoveryCode($code);

        if ($hash === null) {
            return false;
        }

        return DB::transaction(function () use ($user, $hash): bool {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->hasTwoFactorEnabled()) {
                return false;
            }

            $remaining = (array) ($locked->two_factor_recovery_codes ?? []);
            $matched = false;

            foreach ($remaining as $index => $stored) {
                if (is_string($stored) && hash_equals($stored, $hash)) {
                    unset($remaining[$index]);
                    $matched = true;
                    break;
                }
            }

            if (! $matched) {
                return false;
            }

            $locked->forceFill(['two_factor_recovery_codes' => array_values($remaining)])->save();
            $user->setRawAttributes($locked->getAttributes(), true);

            return true;
        });
    }

    /**
     * Stores a confirmed secret with fresh recovery codes, and rotates the remember-me token so
     * "remember me" cookies issued before 2FA was enabled stop working.
     *
     * @return list<string> plain recovery codes, to be shown once
     */
    public function enable(User $user, string $secret, int $confirmedStep): array
    {
        $codes = $this->generateRecoveryCodes();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $this->hashRecoveryCodes($codes),
            'two_factor_confirmed_at' => now(),
            'two_factor_last_used_step' => $confirmedStep,
            'remember_token' => Str::random(60),
        ])->save();

        return $codes;
    }

    public function disable(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_last_used_step' => null,
            'remember_token' => Str::random(60),
        ])->save();
    }

    /** @return list<string> */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = $this->generateRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $this->hashRecoveryCodes($codes)])->save();

        return $codes;
    }

    public function remainingRecoveryCodes(User $user): int
    {
        return count((array) ($user->two_factor_recovery_codes ?? []));
    }

    /** @return list<string> */
    private function generateRecoveryCodes(): array
    {
        $count = max(1, (int) config('kala.two_factor.recovery_codes', 8));
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $codes = [];

        while (count($codes) < $count) {
            $raw = '';
            for ($i = 0; $i < 10; $i++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5);
            $codes = array_values(array_unique($codes));
        }

        return $codes;
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private function hashRecoveryCodes(array $codes): array
    {
        return array_values(array_filter(array_map(fn (string $code) => $this->hashRecoveryCode($code), $codes)));
    }

    private function hashRecoveryCode(string $code): ?string
    {
        $normalized = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));

        if (strlen($normalized) !== 10) {
            return null;
        }

        return hash('sha256', $normalized);
    }
}
