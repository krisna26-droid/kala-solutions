<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payments\PaymentGatewayService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Regression: payment link & webhook settlement must never touch a folio
 * outside the property (and tenant) that owns the payment transaction.
 */
class PaymentFolioTenantIsolationTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private function createTenantWithProperty(string $label): array
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => "Kala {$label} Group",
            'slug' => 'kala-' . strtolower($label) . '-' . Str::random(5),
        ]);

        $property = $this->createProperty($tenant, $label);

        return [$tenant, $property];
    }

    private function createProperty(Tenant $tenant, string $label): Property
    {
        return Property::create([
            'tenant_id' => $tenant->id,
            'name' => "Kala {$label}",
            'code' => strtoupper(substr($label, 0, 3)) . '-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function createStaff(Tenant $tenant): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Staff',
            'email' => 'staff.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);
        $user->save();

        return $this->grantRole($user);
    }

    private function createFolioWithBalance(Property $property, int $balanceMinor = 1_000_000): Folio
    {
        $guest = Guest::create([
            'tenant_id' => $property->tenant_id,
            'first_name' => 'Victim',
            'last_name' => 'Guest',
        ]);

        $code = 'RES-' . Str::upper(Str::random(6));

        $reservation = Reservation::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'confirmation_code' => $code,
            'primary_guest_id' => $guest->id,
            'status' => 'checked_in',
            'check_in_date' => '2026-12-10',
            'check_out_date' => '2026-12-12',
            'currency_code' => 'IDR',
            'estimated_total_minor' => $balanceMinor,
            'source' => 'direct',
        ]);

        $folio = Folio::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'reservation_id' => $reservation->id,
            'folio_number' => 'FOL-' . $code,
            'currency_code' => 'IDR',
            'status' => 'open',
        ]);

        FolioEntry::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'folio_id' => $folio->id,
            'business_date' => '2026-12-10',
            'entry_type' => 'room_charge',
            'description' => 'Room Charge',
            'amount_minor' => $balanceMinor,
            'currency_code' => 'IDR',
        ]);

        return $folio;
    }

    /**
     * Authenticated staff request with a valid CSRF token (same pattern as the existing suite).
     *
     * @param  array<string, mixed>  $session
     */
    private function asStaff(User $user, array $session = []): static
    {
        return $this->actingAs($user)
            ->withSession(array_merge(['_token' => 'test-token'], $session))
            ->withHeader('X-CSRF-TOKEN', 'test-token');
    }

    private function folioBalance(Folio $folio): int
    {
        return (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->sum('amount_minor');
    }

    public function test_staff_cannot_create_payment_link_for_folio_of_another_tenant(): void
    {
        [$tenantA] = $this->createTenantWithProperty('Attacker');
        [, $propertyB] = $this->createTenantWithProperty('Victim');
        $victimFolio = $this->createFolioWithBalance($propertyB);
        $attacker = $this->createStaff($tenantA);

        $response = $this->asStaff($attacker)->postJson('/operations/payments', [
            'provider' => 'xendit',
            'amount_minor' => 1_000,
            'currency' => 'IDR',
            'folio_id' => $victimFolio->id,
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['folio_id']);
        $this->assertSame(0, PaymentTransaction::withoutGlobalScopes()->count());
    }

    public function test_staff_cannot_create_payment_link_for_folio_of_another_property_in_same_tenant(): void
    {
        [$tenant, $activeProperty] = $this->createTenantWithProperty('Main');
        $otherBranch = $this->createProperty($tenant, 'Branch');
        $branchFolio = $this->createFolioWithBalance($otherBranch);
        $staff = $this->createStaff($tenant);

        $response = $this->asStaff($staff, ['active_property_id' => $activeProperty->id])
            ->postJson('/operations/payments', [
                'provider' => 'xendit',
                'amount_minor' => 1_000,
                'currency' => 'IDR',
                'folio_id' => $branchFolio->id,
            ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['folio_id']);
        $this->assertSame(0, PaymentTransaction::withoutGlobalScopes()->count());
    }

    public function test_staff_can_still_create_payment_link_for_folio_of_active_property(): void
    {
        [$tenant, $property] = $this->createTenantWithProperty('Main');
        $folio = $this->createFolioWithBalance($property);
        $staff = $this->createStaff($tenant);

        $response = $this->asStaff($staff)->postJson('/operations/payments', [
            'provider' => 'xendit',
            'amount_minor' => 1_000_000,
            'currency' => 'IDR',
            'folio_id' => $folio->id,
        ]);

        $response->assertCreated()->assertJsonPath('transaction.folio_id', $folio->id);
    }

    public function test_service_rejects_invoice_for_folio_outside_property(): void
    {
        [, $propertyA] = $this->createTenantWithProperty('Attacker');
        [, $propertyB] = $this->createTenantWithProperty('Victim');
        $victimFolio = $this->createFolioWithBalance($propertyB);

        $this->expectException(DomainException::class);

        app(PaymentGatewayService::class)->createInvoice(
            property: $propertyA,
            provider: 'xendit',
            amountMinor: 1_000,
            currency: 'IDR',
            folioId: $victimFolio->id,
        );
    }

    public function test_webhook_never_posts_payment_into_folio_of_another_property(): void
    {
        [, $propertyA] = $this->createTenantWithProperty('Attacker');
        [, $propertyB] = $this->createTenantWithProperty('Victim');
        $victimFolio = $this->createFolioWithBalance($propertyB, 1_000_000);

        // Simulates a transaction linked to a foreign folio before the validation existed.
        $tx = PaymentTransaction::create([
            'tenant_id' => $propertyA->tenant_id,
            'property_id' => $propertyA->id,
            'folio_id' => $victimFolio->id,
            'provider' => 'xendit',
            'external_reference' => 'LEGACY-' . Str::upper(Str::random(8)),
            'amount_minor' => 1_000,
            'currency' => 'IDR',
            'status' => 'pending',
        ]);

        $response = $this->postJson('/webhooks/payments/xendit', [
            'event_id' => 'evt_cross_tenant_001',
            'external_reference' => $tx->external_reference,
            'status' => 'paid',
            'paid_amount' => 1_000_000,
        ], ['X-Callback-Token' => 'kala-xendit-dev-token']);

        $response->assertOk()
            ->assertJsonPath('status', 'paid')
            ->assertJsonPath('folio_entry_id', null);

        $this->assertSame(1_000_000, $this->folioBalance($victimFolio));
        $this->assertSame('open', Folio::withoutGlobalScopes()->findOrFail($victimFolio->id)->status);

        $freshTx = PaymentTransaction::withoutGlobalScopes()->findOrFail($tx->id);
        $this->assertSame('property_mismatch', $freshTx->metadata['folio_settlement_blocked'] ?? null);
    }
}
