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
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Folio pages and actions act on the active property only. Before, staff working in one property
 * of a multi-property tenant could open, charge, pay, split, reverse, transfer, invoice and create
 * payment links on another property's folio just by its id.
 */
class FolioPropertyScopeTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'folio-scope-token';

    private Tenant $tenant;

    private Property $main;

    private Property $branch;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Two Props', 'slug' => 'kala-two-' . Str::random(4), 'status' => 'active']);
        $this->main = $this->property('Kala Main', 'FM');
        $this->branch = $this->property('Kala Branch', 'FB');

        $this->owner = new User;
        $this->owner->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'email' => 'owner.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($this->owner, 'owner');
    }

    private function property(string $name, string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => $name,
            'code' => $prefix . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    /** @return array{0: Folio, 1: FolioEntry} a folio of the given property with one charge on it */
    private function folioWithCharge(Property $property): array
    {
        return app(TenantContext::class)->runAs($this->tenant, function () use ($property): array {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Ketut', 'last_name' => 'Scope', 'email' => 'ketut@guest.test']);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $property->id,
                'confirmation_code' => $property->code . '-' . Str::upper(Str::random(6)),
                'primary_guest_id' => $guest->id,
                'status' => 'checked_in',
                'check_in_date' => '2026-12-09',
                'check_out_date' => '2026-12-12',
                'currency_code' => 'IDR',
                'estimated_total_minor' => 2_400_000,
                'source' => 'direct',
            ]);
            $service = app(FolioService::class);
            $folio = $service->getOrCreatePrimaryFolio($reservation);
            $entry = $service->postAddonCharge($folio, 'Minibar', 200_000, '2026-12-10', false)[0] ?? FolioEntry::query()->where('folio_id', $folio->id)->firstOrFail();

            return [$folio, $entry];
        });
    }

    private function submit(string $uri, array $payload = [])
    {
        return $this->actingAs($this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->main->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function open(string $uri)
    {
        return $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->main->id])
            ->get($uri);
    }

    private function entryCount(Folio $folio): int
    {
        return FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->count();
    }

    public function test_another_propertys_folio_cannot_be_viewed_or_invoiced(): void
    {
        [$branchFolio] = $this->folioWithCharge($this->branch);

        $this->open("/folios/{$branchFolio->id}")->assertNotFound();
        $this->open("/folios/{$branchFolio->id}/invoice")->assertNotFound();
    }

    public function test_another_propertys_folio_cannot_be_charged_paid_or_split(): void
    {
        [$branchFolio] = $this->folioWithCharge($this->branch);

        $this->submit("/folios/{$branchFolio->id}/charges", ['description' => 'Spa', 'amount_minor' => 100_000])->assertNotFound();
        $this->submit("/folios/{$branchFolio->id}/payments", ['method' => 'edc', 'amount_minor' => 100_000])->assertNotFound();
        $this->submit("/folios/{$branchFolio->id}/split")->assertNotFound();
        $this->submit("/folios/{$branchFolio->id}/payment-links", ['provider' => 'xendit', 'amount_minor' => 100_000])->assertNotFound();

        $this->assertSame(1, $this->entryCount($branchFolio));
        $this->assertSame(1, Folio::withoutGlobalScopes()->where('reservation_id', $branchFolio->reservation_id)->count());
        $this->assertSame(0, PaymentTransaction::withoutGlobalScopes()->count());
    }

    public function test_another_propertys_entries_cannot_be_reversed_or_transferred(): void
    {
        [$branchFolio, $branchEntry] = $this->folioWithCharge($this->branch);
        [$mainFolio] = $this->folioWithCharge($this->main);

        $this->submit("/folio-entries/{$branchEntry->id}/reverse", ['reason' => 'Wrong guest'])->assertNotFound();
        $this->submit("/folios/entries/{$branchEntry->id}/transfer", ['target_folio_id' => $mainFolio->id])->assertNotFound();

        $this->assertSame(1, $this->entryCount($branchFolio));
        $this->assertSame(1, $this->entryCount($mainFolio));
    }

    public function test_the_active_propertys_folio_still_works(): void
    {
        [$mainFolio, $mainEntry] = $this->folioWithCharge($this->main);

        $this->open("/folios/{$mainFolio->id}")->assertOk();
        $this->open("/folios/{$mainFolio->id}/invoice")->assertOk();
        $this->submit("/folios/{$mainFolio->id}/charges", ['description' => 'Spa', 'amount_minor' => 100_000, 'apply_taxes' => false])->assertSessionHas('success');
        $this->submit("/folio-entries/{$mainEntry->id}/reverse", ['reason' => 'Charged twice'])->assertSessionHas('success');

        $this->assertSame(3, $this->entryCount($mainFolio));
    }
}
