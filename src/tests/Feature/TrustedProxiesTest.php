<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Regression: trustProxies('*') trusted whichever host called the app directly, so a caller
 * that bypasses the reverse proxy could forge X-Forwarded-For (dodging per-IP rate limits)
 * and X-Forwarded-Host/Proto (poisoning generated URLs such as password-reset links).
 * Only configured proxy networks may set forwarded headers.
 */
class TrustedProxiesTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-token';

    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/_test/client-info', fn (Request $request) => response()->json([
            'ip' => $request->ip(),
            'host' => $request->getHost(),
            'secure' => $request->isSecure(),
        ]));
    }

    public function test_direct_public_caller_cannot_spoof_client_ip(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->getJson('/_test/client-info', ['X-Forwarded-For' => '1.2.3.4'])
            ->assertJsonPath('ip', '203.0.113.9');
    }

    public function test_direct_public_caller_cannot_spoof_host_or_scheme(): void
    {
        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->getJson('/_test/client-info', [
                'X-Forwarded-Host' => 'evil.test',
                'X-Forwarded-Proto' => 'https',
            ]);

        $this->assertNotSame('evil.test', $response->json('host'));
        $this->assertFalse($response->json('secure'));
    }

    public function test_request_through_private_network_proxy_keeps_real_client_ip(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.7'])
            ->getJson('/_test/client-info', [
                'X-Forwarded-For' => '1.2.3.4, 198.51.100.20',
                'X-Forwarded-Proto' => 'https',
            ])
            ->assertJsonPath('ip', '198.51.100.20')
            ->assertJsonPath('secure', true);
    }

    public function test_trusted_proxies_can_be_narrowed_by_configuration(): void
    {
        config(['trustedproxy.proxies' => ['10.0.1.0/24']]);

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.1'])
            ->getJson('/_test/client-info', ['X-Forwarded-For' => '1.2.3.4'])
            ->assertJsonPath('ip', '172.18.0.1');
    }

    public function test_login_lockout_cannot_be_bypassed_by_rotating_forwarded_for(): void
    {
        $maxAttempts = (int) config('kala.rate_limits.login_attempts_per_account', 5);
        $response = null;

        for ($i = 1; $i <= $maxAttempts + 1; $i++) {
            $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
                ->withSession(['_token' => self::TOKEN])
                ->post('/login', [
                    '_token' => self::TOKEN,
                    'email' => 'victim@kala.test',
                    'password' => 'wrong-password-' . $i,
                ], [
                    'X-CSRF-TOKEN' => self::TOKEN,
                    'X-Forwarded-For' => "198.51.100.{$i}",
                ]);
        }

        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('Too many sign-in attempts', (string) session('errors')->first('email'));
    }
}
