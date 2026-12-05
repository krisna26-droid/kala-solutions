<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionProxyHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_application_trusts_reverse_proxy_https_headers_for_urls_and_health(): void
    {
        $response = $this->get('/health/kala', [
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'app.kalasolution.io',
            'X-Forwarded-Port' => '443',
        ]);

        $response->assertOk();
        $this->assertTrue(request()->isSecure());
        $this->assertSame('https://app.kalasolution.io/book/PSV', url('/book/PSV'));
    }
}
