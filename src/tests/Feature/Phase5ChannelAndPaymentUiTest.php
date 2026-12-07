<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ChannelConnection;
use App\Models\ChannelSyncLog;
use App\Models\Folio;
use App\Models\Guest;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

class Phase5ChannelAndPaymentUiTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    public function test_staff_can_push_ari_from_channel_manager_and_create_xendit_payment_link(): void
    {
        $tenant = Tenant::create(['name' => 'Kala Phase 5', 'slug' => 'kala-p5']);
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Uluwatu',
            'code' => 'KUL',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-04',
        ]);

        $conn = ChannelConnection::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'channel_code' => 'booking_com',
            'name' => 'Booking.com',
            'name' => 'Booking.com',
            'is_active' => true,
        ]);

        $guest = Guest::create([
            'tenant_id' => $tenant->id,
            'first_name' => 'Made',
            'last_name' => 'Wijaya',
            'email' => 'made@example.com',
        ]);

        $res = Reservation::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'confirmation_code' => 'KUL-P5TEST',
            'primary_guest_id' => $guest->id,
            'status' => 'checked_in',
            'check_in_date' => '2026-12-04',
            'check_out_date' => '2026-12-06',
            'currency_code' => 'IDR',
            'estimated_total_minor' => 1500000,
            'source' => 'direct',
        ]);

        $folio = Folio::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'reservation_id' => $res->id,
            'folio_number' => 'FOL-KUL-P5TEST',
            'currency_code' => 'IDR',
            'status' => 'open',
        ]);

        $user = $this->grantRole(User::factory()->create(['tenant_id' => $tenant->id]));
        $token = 'p5-token';
        $headers = ['X-CSRF-TOKEN' => $token];

        // 1. Channel Manager Dashboard & Push ARI
        $this->actingAs($user)
            ->get('/channels')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Channels/Index')
                ->has('connections', 1)
            );

        $this->actingAs($user)->withSession(['_token' => $token])
            ->post("/channels/{$conn->id}/push-ari", [
                '_token' => $token,
                'days' => 14,
            ], $headers)
            ->assertRedirect();

        $this->assertSame(1, ChannelSyncLog::withoutGlobalScopes()->where('channel_connection_id', $conn->id)->count());

        // 2. Create Xendit Payment Link from Folio
        $this->actingAs($user)->withSession(['_token' => $token])
            ->post("/folios/{$folio->id}/payment-links", [
                '_token' => $token,
                'provider' => 'xendit',
                'amount_minor' => 1500000,
            ], $headers)
            ->assertRedirect();

        $tx = PaymentTransaction::withoutGlobalScopes()->where('folio_id', $folio->id)->firstOrFail();
        $this->assertSame('xendit', $tx->provider);
        $this->assertSame(1500000, $tx->amount_minor);
        $this->assertNotEmpty($tx->checkout_url);
    }
}