<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression: login, the public booking engine and webhooks had no rate limiting,
 * allowing password brute force and anonymous booking spam that drains inventory.
 */
class RateLimitingTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-token';

    private const PASSWORD = 'CorrectHorse123';

    private Property $property;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Throttle Group',
            'slug' => 'kala-throttle-' . Str::random(5),
        ]);

        $this->property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Uluwatu',
            'code' => 'KUL-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);

        $this->user = new User;
        $this->user->forceFill([
            'tenant_id' => $tenant->id,
            'name' => 'Front Desk',
            'email' => 'frontdesk.' . Str::random(5) . '@kala.test',
            'password' => Hash::make(self::PASSWORD),
            'email_verified_at' => now(),
        ])->save();
    }

    private function attemptLogin(string $email, string $password)
    {
        return $this->withSession(['_token' => self::TOKEN])->post('/login', [
            '_token' => self::TOKEN,
            'email' => $email,
            'password' => $password,
        ], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function postCheckout()
    {
        return $this->withSession(['_token' => self::TOKEN])->post("/book/{$this->property->code}/checkout", [
            '_token' => self::TOKEN,
        ], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    // ------------------------------------------------------------------ login

    public function test_login_locks_the_account_after_five_failed_attempts(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->attemptLogin($this->user->email, 'wrong-password')->assertSessionHasErrors('email');
        }

        // Even the correct password is refused while the lock is active.
        $response = $this->attemptLogin($this->user->email, self::PASSWORD);

        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('Terlalu banyak percobaan login', session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_successful_login_after_a_few_failures_still_works(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->attemptLogin($this->user->email, 'wrong-password');
        }

        $this->attemptLogin($this->user->email, self::PASSWORD)->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->user);
    }

    public function test_login_endpoint_is_throttled_per_ip_across_accounts(): void
    {
        config(['kala.rate_limits.login_per_ip_per_minute' => 3]);

        for ($i = 0; $i < 3; $i++) {
            $this->attemptLogin("unknown{$i}@kala.test", 'whatever')->assertStatus(302);
        }

        $this->attemptLogin('unknown-final@kala.test', 'whatever')->assertStatus(429);
    }

    // ------------------------------------------------------------------ public booking engine

    public function test_public_booking_search_is_throttled_per_ip(): void
    {
        $this->withoutVite();
        config(['kala.rate_limits.public_booking_per_minute' => 2]);

        $this->get("/book/{$this->property->code}")->assertOk();
        $this->get("/book/{$this->property->code}")->assertOk();
        $this->get("/book/{$this->property->code}")->assertStatus(429);
    }

    public function test_public_checkout_is_throttled_per_ip_with_a_friendly_error(): void
    {
        config(['kala.rate_limits.public_checkout_per_10_minutes' => 2]);

        $this->postCheckout();
        $this->postCheckout();
        $response = $this->postCheckout();

        $response->assertRedirect();
        $this->assertStringContainsString('Terlalu banyak percobaan booking', (string) session('error'));
    }

    // ------------------------------------------------------------------ webhooks

    public function test_payment_webhook_is_throttled_per_ip(): void
    {
        config(['kala.rate_limits.webhooks_per_minute' => 2]);

        $this->postJson('/webhooks/payments/xendit', ['external_reference' => 'X'])->assertStatus(401);
        $this->postJson('/webhooks/payments/xendit', ['external_reference' => 'X'])->assertStatus(401);
        $this->postJson('/webhooks/payments/xendit', ['external_reference' => 'X'])->assertStatus(429);
    }

    public function test_ota_webhook_is_throttled_per_ip(): void
    {
        config(['kala.rate_limits.webhooks_per_minute' => 2]);

        $uri = "/webhooks/ota/agoda/{$this->property->code}";
        $this->postJson($uri, [])->assertStatus(401);
        $this->postJson($uri, [])->assertStatus(401);
        $this->postJson($uri, [])->assertStatus(429);
    }
}
