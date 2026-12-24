<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Auth\TwoFactorAuthenticationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\EnablesTwoFactor;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

class TwoFactorAuthenticationTest extends TestCase
{
    use EnablesTwoFactor, GrantsRoles, RefreshDatabase;

    private const TOKEN = 'test-token';

    private const PASSWORD = 'Password123!';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala 2FA Group',
            'slug' => 'kala-2fa-' . Str::random(5),
        ]);
    }

    private function makeUser(bool $platformAdmin = false): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $platformAdmin ? null : $this->tenant->id,
            'name' => $platformAdmin ? 'Platform Admin' : 'Front Office',
            'email' => Str::lower(Str::random(8)) . '@kala.test',
            'password' => Hash::make(self::PASSWORD),
            'is_platform_admin' => $platformAdmin,
        ])->save();

        return $platformAdmin ? $user : $this->grantRole($user);
    }

    private function postForm(string $uri, array $data = [])
    {
        return $this->withSession(['_token' => self::TOKEN])
            ->post($uri, ['_token' => self::TOKEN] + $data, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function submitPassword(User $user)
    {
        return $this->postForm('/login', ['email' => $user->email, 'password' => self::PASSWORD]);
    }

    private function wrongCode(string $valid): string
    {
        return str_pad((string) (((int) $valid + 500000) % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public function test_user_without_two_factor_logs_in_with_password_only(): void
    {
        $user = $this->makeUser();

        $this->submitPassword($user)->assertRedirect(route('dashboard.index'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_password_alone_does_not_authenticate_user_with_two_factor(): void
    {
        $user = $this->makeUser();
        $this->enableTwoFactor($user);

        $this->submitPassword($user)->assertRedirect(route('two-factor.challenge'));
        $this->assertGuest();
    }

    public function test_valid_totp_code_completes_login(): void
    {
        $user = $this->makeUser();
        $secret = $this->enableTwoFactor($user);

        $this->submitPassword($user);
        $this->postForm('/login/two-factor', ['code' => $this->currentTotp($secret)])
            ->assertRedirect(route('dashboard.index'));

        $this->assertAuthenticatedAs($user);
    }

    public function test_invalid_code_keeps_user_signed_out(): void
    {
        $user = $this->makeUser();
        $secret = $this->enableTwoFactor($user);

        $this->submitPassword($user);
        $this->postForm('/login/two-factor', ['code' => $this->wrongCode($this->currentTotp($secret))])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    public function test_totp_code_cannot_be_replayed(): void
    {
        $user = $this->makeUser();
        $secret = $this->enableTwoFactor($user);
        $code = $this->currentTotp($secret);

        $this->submitPassword($user);
        $this->postForm('/login/two-factor', ['code' => $code]);
        $this->assertAuthenticatedAs($user);

        $this->postForm('/logout');
        $this->assertGuest();

        $this->submitPassword($user);
        $this->postForm('/login/two-factor', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_recovery_code_logs_in_exactly_once(): void
    {
        $user = $this->makeUser();
        $this->enableTwoFactor($user);
        $codes = app(TwoFactorAuthenticationService::class)->regenerateRecoveryCodes($user);

        $this->submitPassword($user);
        $this->postForm('/login/two-factor', ['recovery_code' => strtolower($codes[0])])
            ->assertRedirect(route('dashboard.index'));
        $this->assertAuthenticatedAs($user);
        $this->assertSame(count($codes) - 1, app(TwoFactorAuthenticationService::class)->remainingRecoveryCodes($user->fresh()));

        $this->postForm('/logout');
        $this->submitPassword($user);
        $this->postForm('/login/two-factor', ['recovery_code' => $codes[0]])->assertSessionHasErrors('recovery_code');
        $this->assertGuest();
    }

    public function test_challenge_is_throttled_per_account(): void
    {
        $user = $this->makeUser();
        $secret = $this->enableTwoFactor($user);
        $maxAttempts = (int) config('kala.two_factor.max_attempts', 5);

        $this->submitPassword($user);
        for ($i = 0; $i < $maxAttempts; $i++) {
            $this->postForm('/login/two-factor', ['code' => $this->wrongCode($this->currentTotp($secret))]);
        }

        // Restarting the password step must not reset the second-factor throttle.
        $this->submitPassword($user);
        $response = $this->postForm('/login/two-factor', ['code' => $this->currentTotp($secret)]);

        $response->assertSessionHasErrors('code');
        $this->assertStringContainsString('Too many code attempts', (string) session('errors')->first('code'));
        $this->assertGuest();
    }

    public function test_challenge_requires_a_fresh_password_step(): void
    {
        $user = $this->makeUser();
        $secret = $this->enableTwoFactor($user);

        $this->postForm('/login/two-factor', ['code' => $this->currentTotp($secret)])->assertRedirect(route('login'));
        $this->assertGuest();

        $this->submitPassword($user);
        $this->travel(10)->minutes();
        $this->postForm('/login/two-factor', ['code' => $this->currentTotp($secret)])->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_user_can_enroll_with_qr_code_and_gets_recovery_codes_once(): void
    {
        $this->withoutVite();
        $user = $this->makeUser();
        $rememberToken = $user->remember_token;

        $this->actingAs($user);
        $this->postForm('/account/two-factor')->assertRedirect(route('account.security'));
        $secret = (string) session('two_factor.setup_secret');
        $this->assertNotSame('', $secret);

        $this->get('/account/security')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Account/Security')
            ->where('twoFactor.enabled', false)
            ->where('setup.secret', $secret)
            ->where('setup.qr_svg', fn ($svg) => str_contains((string) $svg, '<svg')));

        $this->postForm('/account/two-factor/confirm', ['code' => $this->currentTotp($secret)])
            ->assertRedirect(route('account.security'));

        $user->refresh();
        $this->assertTrue($user->hasTwoFactorEnabled());
        $this->assertCount((int) config('kala.two_factor.recovery_codes'), (array) session('two_factor_recovery_codes'));
        $this->assertNotSame($rememberToken, $user->remember_token);

        $stored = DB::table('users')->where('id', $user->id)->first(['two_factor_secret', 'two_factor_recovery_codes']);
        $this->assertStringNotContainsString($secret, (string) $stored->two_factor_secret);
        $this->assertStringNotContainsString(session('two_factor_recovery_codes')[0], (string) $stored->two_factor_recovery_codes);

        // Shown on the page right after confirming...
        $this->get('/account/security')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('twoFactor.enabled', true)
                ->has('recoveryCodes', (int) config('kala.two_factor.recovery_codes')));

        // ...and never again; the secret is never sent back to the browser.
        $this->get('/account/security')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('twoFactor.enabled', true)
                ->where('setup', null)
                ->where('recoveryCodes', null))
            ->assertDontSee($secret, false);
    }

    public function test_enrollment_rejects_a_wrong_code(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user);
        $this->postForm('/account/two-factor');
        $secret = (string) session('two_factor.setup_secret');

        $this->postForm('/account/two-factor/confirm', ['code' => $this->wrongCode($this->currentTotp($secret))])
            ->assertSessionHasErrors('code');

        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_disabling_requires_password_and_code(): void
    {
        $user = $this->makeUser();
        $secret = $this->enableTwoFactor($user);
        $this->actingAs($user);

        $this->postForm('/account/two-factor/disable', ['password' => 'wrong-password', 'code' => $this->currentTotp($secret)])
            ->assertSessionHasErrors('password');
        $this->postForm('/account/two-factor/disable', ['password' => self::PASSWORD, 'code' => $this->wrongCode($this->currentTotp($secret))])
            ->assertSessionHasErrors('code');
        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());

        $this->postForm('/account/two-factor/disable', ['password' => self::PASSWORD, 'code' => $this->currentTotp($secret)])
            ->assertSessionHasNoErrors();
        $this->assertFalse($user->fresh()->hasTwoFactorEnabled());
    }

    public function test_platform_admin_without_two_factor_is_sent_to_setup(): void
    {
        $admin = $this->makeUser(platformAdmin: true);

        $this->actingAs($admin)->get('/admin')->assertRedirect(route('account.security'));
        $this->actingAs($admin)->getJson('/admin')->assertForbidden();

        $this->withoutVite();
        $this->actingAs($admin)->get('/account/security')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('twoFactor.required', true));
    }

    public function test_platform_admin_with_two_factor_reaches_portal_and_cannot_disable_it(): void
    {
        $this->withoutVite();
        $admin = $this->makeUser(platformAdmin: true);
        $secret = $this->enableTwoFactor($admin);

        $this->actingAs($admin)->get('/admin')->assertOk();

        $this->actingAs($admin);
        $this->postForm('/account/two-factor/disable', ['password' => self::PASSWORD, 'code' => $this->currentTotp($secret)]);
        $this->assertTrue($admin->fresh()->hasTwoFactorEnabled());
    }
}
