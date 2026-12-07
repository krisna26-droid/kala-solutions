<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Regression: payment webhooks must fail closed when no secret is configured.
 * The code used to fall back to publicly known dev secrets
 * ('kala-xendit-dev-token' / 'kala-flywire-dev-secret'), so a deployment that
 * forgot an env var accepted forged "paid" webhooks signed with those strings.
 */
class WebhookSecretsFailClosedTest extends TestCase
{
    use RefreshDatabase;

    private const LEAKED_XENDIT_TOKEN = 'kala-xendit-dev-token';

    private const LEAKED_FLYWIRE_SECRET = 'kala-flywire-dev-secret';

    /**
     * Evaluate config/services.php as a deployment would see it with the given env vars absent.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private function servicesConfigWithoutEnv(array $names): array
    {
        $saved = [];
        foreach ($names as $name) {
            $saved[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }

        try {
            return require config_path('services.php');
        } finally {
            foreach ($saved as $name => [$env, $envArr, $server]) {
                if ($env !== false) {
                    putenv("{$name}={$env}");
                }
                if ($envArr !== null) {
                    $_ENV[$name] = $envArr;
                }
                if ($server !== null) {
                    $_SERVER[$name] = $server;
                }
            }
        }
    }

    private function pendingTransaction(string $provider): PaymentTransaction
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Webhook Group',
            'slug' => 'kala-wh-' . Str::random(5),
        ]);

        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Canggu',
            'code' => 'KCG-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);

        return PaymentTransaction::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'provider' => $provider,
            'external_reference' => 'REF-' . Str::upper(Str::random(8)),
            'amount_minor' => 1_000_000,
            'currency' => 'IDR',
            'status' => 'pending',
        ]);
    }

    public function test_config_has_no_default_webhook_secrets_when_env_is_missing(): void
    {
        $services = $this->servicesConfigWithoutEnv(['XENDIT_WEBHOOK_TOKEN', 'FLYWIRE_WEBHOOK_SECRET']);

        $this->assertEmpty($services['xendit']['webhook_token']);
        $this->assertEmpty($services['flywire']['webhook_secret']);
    }

    public function test_forged_xendit_webhook_with_leaked_dev_token_is_rejected_when_unconfigured(): void
    {
        $services = $this->servicesConfigWithoutEnv(['XENDIT_WEBHOOK_TOKEN']);
        config(['services.xendit.webhook_token' => $services['xendit']['webhook_token']]);
        $tx = $this->pendingTransaction('xendit');

        $this->postJson('/webhooks/payments/xendit', [
            'event_id' => 'evt_forged_xnd',
            'external_reference' => $tx->external_reference,
            'status' => 'paid',
        ], ['X-Callback-Token' => self::LEAKED_XENDIT_TOKEN])->assertStatus(401);

        $this->assertSame('pending', $tx->fresh()->status);
    }

    public function test_forged_flywire_webhook_with_leaked_dev_secret_is_rejected_when_unconfigured(): void
    {
        $services = $this->servicesConfigWithoutEnv(['FLYWIRE_WEBHOOK_SECRET']);
        config(['services.flywire.webhook_secret' => $services['flywire']['webhook_secret']]);
        $tx = $this->pendingTransaction('flywire');

        $payload = ['event_id' => 'evt_forged_fw', 'external_reference' => $tx->external_reference, 'status' => 'paid'];
        $signature = hash_hmac('sha256', json_encode($payload), self::LEAKED_FLYWIRE_SECRET);

        $this->call('POST', '/webhooks/payments/flywire', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_FLYWIRE_SIGNATURE' => $signature,
        ], json_encode($payload))->assertStatus(401);

        $this->assertSame('pending', $tx->fresh()->status);
    }

    public function test_adapters_do_not_fall_back_to_dev_secrets_when_config_keys_are_absent(): void
    {
        // Simulates a config cache built from a services.php without these keys.
        config(['services.xendit' => ['base_url' => 'https://api.xendit.co']]);
        config(['services.flywire' => ['base_url' => 'https://payment-api.flywire.com']]);

        $xendit = $this->pendingTransaction('xendit');
        $this->postJson('/webhooks/payments/xendit', [
            'event_id' => 'evt_forged_xnd_2',
            'external_reference' => $xendit->external_reference,
            'status' => 'paid',
        ], ['X-Callback-Token' => self::LEAKED_XENDIT_TOKEN])->assertStatus(401);

        $flywire = $this->pendingTransaction('flywire');
        $payload = ['event_id' => 'evt_forged_fw_2', 'external_reference' => $flywire->external_reference, 'status' => 'paid'];
        $this->call('POST', '/webhooks/payments/flywire', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_FLYWIRE_SIGNATURE' => hash_hmac('sha256', json_encode($payload), self::LEAKED_FLYWIRE_SECRET),
        ], json_encode($payload))->assertStatus(401);

        $this->assertSame('pending', $xendit->fresh()->status);
        $this->assertSame('pending', $flywire->fresh()->status);
    }

    public function test_configured_secrets_are_still_accepted(): void
    {
        config([
            'services.xendit.webhook_token' => 'prod-xendit-callback-token',
            'services.flywire.webhook_secret' => 'prod-flywire-hmac-secret',
        ]);

        $xendit = $this->pendingTransaction('xendit');
        $this->postJson('/webhooks/payments/xendit', [
            'event_id' => 'evt_ok_xnd',
            'external_reference' => $xendit->external_reference,
            'status' => 'paid',
        ], ['X-Callback-Token' => 'prod-xendit-callback-token'])->assertOk();

        $flywire = $this->pendingTransaction('flywire');
        $payload = ['event_id' => 'evt_ok_fw', 'external_reference' => $flywire->external_reference, 'status' => 'paid'];
        $this->call('POST', '/webhooks/payments/flywire', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_FLYWIRE_SIGNATURE' => hash_hmac('sha256', json_encode($payload), 'prod-flywire-hmac-secret'),
        ], json_encode($payload))->assertOk();

        $this->assertSame('paid', $xendit->fresh()->status);
        $this->assertSame('paid', $flywire->fresh()->status);
    }
}
