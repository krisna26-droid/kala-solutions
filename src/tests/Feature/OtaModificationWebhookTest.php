<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\ChannelConnection;
use App\Models\ChannelRoomMapping;
use App\Models\ChannelSyncLog;
use App\Models\Guest;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * When a guest changed their stay on the channel (new dates, corrected contact details, a new
 * price), the OTA's update was skipped as "already ingested": the stay kept its old nights, the
 * new nights were not held, and the price and guest details went stale. A signed booking event
 * with "status": "modified" now moves the stay to the new dates (only if they are free), updates
 * the guest and the channel's total, and is safe to replay. A change of room type is left to
 * staff and refused without touching the stay.
 */
class OtaModificationWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'ota-modify-secret-2026';

    private Property $property;

    private RoomType $suite;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);

        $tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala OTA Modify', 'slug' => 'kala-ota-modify-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Jimbaran',
            'code' => 'OM' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $connection = ChannelConnection::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'property_id' => $this->property->id,
            'channel_code' => 'booking_com',
            'name' => 'Booking.com Jimbaran',
            'webhook_secret_encrypted' => self::SECRET,
            'is_active' => true,
        ]);

        // One suite (a single unit) and one villa, each mapped to its own OTA room.
        foreach (['STE' => 'BDC-STE', 'VIL' => 'BDC-VIL'] as $code => $externalRoom) {
            $type = RoomType::create([
                'tenant_id' => $tenant->id,
                'property_id' => $this->property->id,
                'code' => $code,
                'name' => $code === 'STE' ? 'Ocean Suite' : 'Garden Villa',
                'max_occupancy' => 2,
                'base_rate_minor' => 2_000_000,
            ]);
            Room::create([
                'tenant_id' => $tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $type->id,
                'room_number' => $code . '1',
            ]);
            $plan = RatePlan::create([
                'tenant_id' => $tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $type->id,
                // Rate plan codes are unique per property.
                'code' => "BAR-{$code}",
                'name' => 'Best Available Rate',
                'meal_plan' => 'RO',
                'base_rate_minor' => 2_000_000,
                'base_occupancy' => 2,
                'extra_person_rate_minor' => 0,
                'is_active' => true,
            ]);
            ChannelRoomMapping::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'property_id' => $this->property->id,
                'channel_connection_id' => $connection->id,
                'room_type_id' => $type->id,
                'rate_plan_id' => $plan->id,
                'external_room_id' => $externalRoom,
                'external_rate_id' => 'BDC-BAR',
                'is_active' => true,
            ]);
            if ($code === 'STE') {
                $this->suite = $type;
            }
        }
    }

    /** @param  array<string, mixed>  $payload */
    private function sendToWebhook(array $payload): TestResponse
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', "/webhooks/ota/booking_com/{$this->property->code}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_KALA_OTA_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $json, self::SECRET),
        ], $json);
    }

    /** @param  array<string, mixed>  $overrides */
    private function booking(array $overrides = []): array
    {
        return array_replace_recursive([
            'external_booking_id' => 'BDC-88001',
            'external_room_id' => 'BDC-STE',
            'external_rate_id' => 'BDC-BAR',
            'check_in' => '2026-12-10',
            'check_out' => '2026-12-12',
            'currency' => 'IDR',
            'total_minor' => 4_000_000,
            'guest' => ['first_name' => 'Sofia', 'last_name' => 'Marquez', 'email' => 'sofia@example.com'],
        ], $overrides);
    }

    private function ingest(array $overrides = []): Reservation
    {
        $this->sendToWebhook($this->booking($overrides))->assertCreated();

        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->latest('id')->firstOrFail();
    }

    private function fresh(Reservation $reservation): Reservation
    {
        return Reservation::withoutGlobalScopes()->findOrFail($reservation->id);
    }

    private function suiteBooked(string $date): int
    {
        return (int) RoomTypeDailyInventory::withoutGlobalScopes()
            ->where('room_type_id', $this->suite->id)
            ->where('stay_date', $date)
            ->value('booked_count');
    }

    public function test_new_dates_from_the_channel_move_the_stay(): void
    {
        $reservation = $this->ingest();

        $this->sendToWebhook($this->booking(['status' => 'modified', 'check_in' => '2026-12-14', 'check_out' => '2026-12-17', 'total_minor' => 6_000_000]))
            ->assertOk()
            ->assertJson(['status' => 'modified', 'confirmation_code' => $reservation->confirmation_code]);

        $stay = $this->fresh($reservation);
        $this->assertSame('2026-12-14', $stay->check_in_date->toDateString());
        $this->assertSame('2026-12-17', $stay->check_out_date->toDateString());
        $this->assertSame(6_000_000, (int) $stay->estimated_total_minor);
        $this->assertSame(3, RoomNight::withoutGlobalScopes()->count());
        // Old nights released, new nights held.
        $this->assertSame(0, $this->suiteBooked('2026-12-10'));
        $this->assertSame(0, $this->suiteBooked('2026-12-11'));
        $this->assertSame(1, $this->suiteBooked('2026-12-14'));
        $this->assertSame(1, $this->suiteBooked('2026-12-16'));
    }

    public function test_a_replayed_modification_is_applied_once(): void
    {
        $this->ingest();
        $change = $this->booking(['status' => 'modified', 'check_in' => '2026-12-14', 'check_out' => '2026-12-16']);

        $this->sendToWebhook($change)->assertOk()->assertJson(['status' => 'modified']);
        $this->sendToWebhook($change)->assertOk()->assertJson(['status' => 'already_applied']);

        $this->assertSame(1, ChannelSyncLog::withoutGlobalScopes()->where('direction', 'modify_reservation')->count());
    }

    public function test_corrected_guest_details_reach_the_guest_profile(): void
    {
        $reservation = $this->ingest();

        $this->sendToWebhook($this->booking(['status' => 'modified', 'guest' => ['last_name' => 'Marquez-Lopez', 'email' => 'sofia.ml@example.com', 'phone' => '+34600111222']]))
            ->assertOk();

        $guest = Guest::withoutGlobalScopes()->findOrFail($reservation->primary_guest_id);
        $this->assertSame('Marquez-Lopez', $guest->last_name);
        $this->assertSame('sofia.ml@example.com', $guest->email);
        $this->assertSame('+34600111222', $guest->phone);
        $this->assertSame('2026-12-10', $this->fresh($reservation)->check_in_date->toDateString());
    }

    public function test_moving_onto_nights_that_are_sold_out_changes_nothing(): void
    {
        $reservation = $this->ingest();
        // The only suite is sold to another channel guest on the 14th and 15th.
        $this->ingest(['external_booking_id' => 'BDC-88002', 'check_in' => '2026-12-14', 'check_out' => '2026-12-16', 'guest' => ['first_name' => 'Other']]);

        $this->sendToWebhook($this->booking(['status' => 'modified', 'check_in' => '2026-12-14', 'check_out' => '2026-12-16']))
            ->assertStatus(409);

        $stay = $this->fresh($reservation);
        $this->assertSame('2026-12-10', $stay->check_in_date->toDateString());
        $this->assertSame(1, $this->suiteBooked('2026-12-10'));
        $this->assertSame(1, $this->suiteBooked('2026-12-14'));
        $this->assertSame(0, ChannelSyncLog::withoutGlobalScopes()->where('direction', 'modify_reservation')->count());
    }

    public function test_a_change_of_room_type_is_left_to_staff(): void
    {
        $reservation = $this->ingest();

        $this->sendToWebhook($this->booking(['status' => 'modified', 'external_room_id' => 'BDC-VIL']))
            ->assertStatus(409);

        $this->assertSame((int) $this->suite->id, (int) $this->fresh($reservation)->reservationRooms()->withoutGlobalScopes()->value('room_type_id'));
    }

    public function test_a_cancelled_stay_is_not_modified(): void
    {
        $reservation = $this->ingest();
        $this->sendToWebhook(['external_booking_id' => 'BDC-88001', 'status' => 'cancelled'])->assertOk();

        $this->sendToWebhook($this->booking(['status' => 'modified', 'check_in' => '2026-12-14', 'check_out' => '2026-12-16']))
            ->assertStatus(409);

        $this->assertSame('cancelled', $this->fresh($reservation)->status);
        $this->assertSame(0, $this->suiteBooked('2026-12-14'));
    }

    public function test_modifying_an_unknown_booking_is_refused(): void
    {
        $this->sendToWebhook($this->booking(['status' => 'modified', 'external_booking_id' => 'BDC-NEVER-SEEN']))
            ->assertNotFound();

        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
    }
}
