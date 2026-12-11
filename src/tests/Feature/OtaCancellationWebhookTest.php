<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\ChannelConnection;
use App\Models\ChannelRoomMapping;
use App\Models\ChannelSyncLog;
use App\Models\FolioEntry;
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
 * The OTA webhook could only create bookings. When a guest cancelled on the channel, a replay
 * of the booking was skipped as already ingested and the stay stayed confirmed here: the room
 * stayed blocked (the unit could not be resold) and the front desk expected a guest who would
 * never come. A signed {"external_booking_id", "status": "cancelled"} event now cancels the
 * stay, frees its room and inventory, and is safe to replay.
 */
class OtaCancellationWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'ota-cancel-secret-2026';

    private Property $property;

    private RoomType $roomType;

    private ChannelConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);

        $tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala OTA Cancel', 'slug' => 'kala-ota-cancel-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Uluwatu',
            'code' => 'OC' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $this->roomType = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $this->property->id,
            'code' => 'CLF',
            'name' => 'Cliff Suite',
            'max_occupancy' => 2,
            'base_rate_minor' => 2_000_000,
        ]);
        Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'room_number' => 'C1',
        ]);
        $ratePlan = RatePlan::create([
            'tenant_id' => $tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'code' => 'BAR',
            'name' => 'Best Available Rate',
            'meal_plan' => 'RO',
            'base_rate_minor' => 2_000_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'is_active' => true,
        ]);
        $this->connection = ChannelConnection::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'property_id' => $this->property->id,
            'channel_code' => 'booking_com',
            'name' => 'Booking.com Uluwatu',
            'webhook_secret_encrypted' => self::SECRET,
            'is_active' => true,
        ]);
        ChannelRoomMapping::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'property_id' => $this->property->id,
            'channel_connection_id' => $this->connection->id,
            'room_type_id' => $this->roomType->id,
            'rate_plan_id' => $ratePlan->id,
            'external_room_id' => 'BDC-CLF',
            'external_rate_id' => 'BDC-BAR',
            'is_active' => true,
        ]);
    }

    /** @param  array<string, mixed>  $payload */
    private function sendToWebhook(array $payload, ?string $secret = self::SECRET): TestResponse
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', "/webhooks/ota/booking_com/{$this->property->code}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_KALA_OTA_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $json, (string) $secret),
        ], $json);
    }

    private function ingestBooking(string $externalId = 'BDC-77001'): Reservation
    {
        $this->sendToWebhook([
            'external_booking_id' => $externalId,
            'external_room_id' => 'BDC-CLF',
            'external_rate_id' => 'BDC-BAR',
            'check_in' => '2026-12-10',
            'check_out' => '2026-12-12',
            'currency' => 'IDR',
            'total_minor' => 4_000_000,
            'guest' => ['first_name' => 'Lena', 'last_name' => 'Hartmann', 'email' => 'lena@example.com'],
        ])->assertCreated();

        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->latest('id')->firstOrFail();
    }

    private function bookedUnits(): int
    {
        return (int) RoomTypeDailyInventory::withoutGlobalScopes()
            ->where('room_type_id', $this->roomType->id)
            ->whereIn('stay_date', ['2026-12-10', '2026-12-11'])
            ->sum('booked_count');
    }

    public function test_a_channel_cancellation_cancels_the_stay_and_frees_the_room(): void
    {
        $reservation = $this->ingestBooking();
        $this->assertSame(2, $this->bookedUnits());

        $this->sendToWebhook(['external_booking_id' => 'BDC-77001', 'status' => 'cancelled'])
            ->assertOk()
            ->assertJson(['status' => 'cancelled', 'confirmation_code' => $reservation->confirmation_code]);

        $this->assertSame('cancelled', Reservation::withoutGlobalScopes()->whereKey($reservation->id)->value('status'));
        $this->assertSame(0, RoomNight::withoutGlobalScopes()->count());
        $this->assertSame(0, $this->bookedUnits());
        // Channel bookings carry no property policy: nothing is charged here for the cancellation.
        $this->assertSame(0, FolioEntry::withoutGlobalScopes()->count());

        // The freed unit can be sold again on the same nights.
        $this->ingestBooking('BDC-77002');
        $this->assertSame(2, $this->bookedUnits());
    }

    public function test_a_replayed_cancellation_is_acknowledged_without_doing_it_twice(): void
    {
        $this->ingestBooking();
        $this->sendToWebhook(['external_booking_id' => 'BDC-77001', 'status' => 'cancelled'])->assertOk();

        $this->sendToWebhook(['external_booking_id' => 'BDC-77001', 'status' => 'cancelled'])
            ->assertOk()
            ->assertJson(['status' => 'already_cancelled']);

        $this->assertSame(1, ChannelSyncLog::withoutGlobalScopes()->where('direction', 'cancel_reservation')->count());
    }

    public function test_cancelling_an_unknown_booking_is_refused(): void
    {
        $this->sendToWebhook(['external_booking_id' => 'BDC-NEVER-SEEN', 'status' => 'cancelled'])
            ->assertNotFound();
    }

    public function test_a_guest_already_in_house_is_not_cancelled_by_the_channel(): void
    {
        $reservation = $this->ingestBooking();
        Reservation::withoutGlobalScopes()->whereKey($reservation->id)->update(['status' => 'checked_in']);

        $this->sendToWebhook(['external_booking_id' => 'BDC-77001', 'status' => 'cancelled'])
            ->assertStatus(409);

        $this->assertSame('checked_in', Reservation::withoutGlobalScopes()->whereKey($reservation->id)->value('status'));
        $this->assertSame(2, $this->bookedUnits());
    }

    public function test_a_booking_ingested_before_this_change_is_still_found(): void
    {
        $reservation = $this->ingestBooking();
        // Older ingest logs only kept the channel's own payload.
        $log = ChannelSyncLog::withoutGlobalScopes()->where('direction', 'pull_reservation')->firstOrFail();
        $snapshot = $log->payload_snapshot;
        unset($snapshot['kala_reservation_id']);
        $log->forceFill(['payload_snapshot' => $snapshot])->save();

        $this->sendToWebhook(['external_booking_id' => 'BDC-77001', 'status' => 'cancelled'])->assertOk();

        $this->assertSame('cancelled', Reservation::withoutGlobalScopes()->whereKey($reservation->id)->value('status'));
    }

    public function test_an_unsigned_cancellation_is_rejected(): void
    {
        $reservation = $this->ingestBooking();

        $this->sendToWebhook(['external_booking_id' => 'BDC-77001', 'status' => 'cancelled'], 'wrong-secret')
            ->assertStatus(401);

        $this->assertSame('confirmed', Reservation::withoutGlobalScopes()->whereKey($reservation->id)->value('status'));
    }
}
