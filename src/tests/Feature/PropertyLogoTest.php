<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * The staff screens carry the hotel's own logo (the one uploaded for its invoices), so every
 * hotel on the platform sees its own brand. The logo is served only for the property the user is
 * working in.
 */
class PropertyLogoTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->tenant = $this->tenant('Kala Logo');
        $this->property = $this->property($this->tenant, 'KLG');
    }

    private function tenant(string $name): Tenant
    {
        return Tenant::create(['uuid' => (string) Str::uuid(), 'name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4), 'status' => 'active']);
    }

    private function property(Tenant $tenant, string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala ' . $prefix,
            'code' => $prefix . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'current_business_date' => '2026-12-10',
            'night_audit_hour' => 2,
        ]);
    }

    private function as(string $role, Tenant $tenant, Property $property): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $property->id]);
    }

    private function withLogo(Property $property): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        Storage::disk('local')->put("logos/{$property->id}.png", $png);
        $property->forceFill(['logo_path' => "logos/{$property->id}.png"])->save();
    }

    public function test_every_staff_member_sees_the_hotel_logo_of_the_property_they_work_in(): void
    {
        $this->withoutVite();
        $this->withLogo($this->property);

        $this->as('housekeeping', $this->tenant, $this->property)->get('/dashboard')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('activeProperty.logo_url', fn (?string $url): bool => $url !== null && str_starts_with($url, '/property/logo?v=')));

        $response = $this->as('housekeeping', $this->tenant, $this->property)->get('/property/logo');
        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    public function test_a_property_without_a_logo_shows_none(): void
    {
        $this->withoutVite();

        $this->as('front_desk', $this->tenant, $this->property)->get('/dashboard')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('activeProperty.logo_url', null));
        $this->as('front_desk', $this->tenant, $this->property)->get('/property/logo')->assertNotFound();
    }

    public function test_another_hotels_logo_is_never_served(): void
    {
        $this->withLogo($this->property);
        // Signed-out visitors are sent to the sign-in page.
        $this->get('/property/logo')->assertRedirect();

        $other = $this->tenant('Other Hotel');
        $otherProperty = $this->property($other, 'OTH');

        // The address takes no property: it always serves the one the user works in.
        $this->as('owner', $other, $otherProperty)->get('/property/logo')->assertNotFound();
        $this->as('owner', $other, $otherProperty)->get('/property/logo?property=' . $this->property->id)->assertNotFound();
    }
}
