<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\Guest;
use App\Models\NightAuditRun;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Support\FolioInvoiceData;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Bugs found while testing the first full stay on production (Kala QA tenant, 2026-12-09).
 */
class ProductionQaFixesTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'prod-qa-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private Room $room;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala QA Co', 'slug' => 'kala-qa-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala QA Hotel',
            'code' => 'KQ' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-09',
        ]);
        $this->deluxe = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 500_000,
        ]);
        $this->room = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->deluxe->id,
            'room_number' => '101',
        ]);
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2));

        $this->owner = new User;
        $this->owner->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'QA Owner',
            'email' => 'owner.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($this->owner, 'owner');
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function submit(string $uri, array $payload = [])
    {
        return $this->actingAs($this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function businessDate(): string
    {
        return Property::withoutGlobalScopes()->findOrFail($this->property->id)->current_business_date->toDateString();
    }

    public function test_dashboard_shows_the_business_date_without_a_time(): void
    {
        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Dashboard/Index')
                ->where('businessDate', '2026-12-09'));
    }

    public function test_night_audit_only_runs_for_the_business_date_the_user_confirmed(): void
    {
        $this->submit('/night-audit/run')->assertSessionHasErrors('business_date');
        $this->submit('/night-audit/run', ['business_date' => '2026-12-08'])->assertSessionHasErrors('business_date');

        $this->assertSame('2026-12-09', $this->businessDate());
        $this->assertSame(0, NightAuditRun::withoutGlobalScopes()->where('property_id', $this->property->id)->count());

        $this->submit('/night-audit/run', ['business_date' => '2026-12-09'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-10', $this->businessDate());

        // A double click re-sends the old date: it must not audit the next day as well.
        $this->submit('/night-audit/run', ['business_date' => '2026-12-09'])->assertSessionHasErrors('business_date');
        $this->assertSame('2026-12-10', $this->businessDate());
    }

    public function test_cash_audit_page_gives_the_current_business_date_to_confirm(): void
    {
        $this->actingAs($this->owner)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/cash-audit')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Operations/CashAndAudit')
                ->where('businessDate', '2026-12-09'));
    }

    public function test_receipt_lists_folio_entries_in_date_order(): void
    {
        $folio = $this->asTenant(function (): Folio {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Budi', 'last_name' => 'Tester']);
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse('2026-12-09'),
                CarbonImmutable::parse('2026-12-11'),
                [['room_type_id' => $this->deluxe->id, 'room_id' => $this->room->id]],
            );
            $folio = app(FolioService::class)->getOrCreatePrimaryFolio($reservation);

            // Posted out of order, as on production: the 9th's room charge only arrives
            // with the night audit, after a charge dated the 10th.
            app(FolioService::class)->postAddonCharge($folio, 'Late snack', 50_000, '2026-12-10', false);
            app(FolioService::class)->postAddonCharge($folio, 'Room charge (2026-12-09)', 500_000, '2026-12-09', false);

            return $folio;
        });

        $dates = $this->asTenant(fn (): array => collect(FolioInvoiceData::for($folio->fresh())['doc']['lines'])
            ->map(fn (array $line): string => CarbonImmutable::createFromFormat('d/m/Y', $line['date'])->toDateString())
            ->values()
            ->all());

        $this->assertSame(['2026-12-09', '2026-12-10'], $dates);
    }
}
