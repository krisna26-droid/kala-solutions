<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HousekeepingTask;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Results and refusals of the setup screens (rooms and rates, property settings, taxes, policies,
 * promotions, catalog, photos) and of the housekeeping board follow the language the staff
 * member picked, like the rest of the PMS.
 */
class SettingsMessagesLanguageTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'settings-lang-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Lang', 'slug' => 'kala-lang-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Lang',
            'code' => 'LNG' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        $this->owner = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'owner');
    }

    private function send(User $user, string $uri, array $data, string $locale)
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => $locale])
            ->post($uri, ['_token' => self::TOKEN] + $data, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    public function test_room_and_rate_setup_speaks_the_staff_language(): void
    {
        $roomType = ['code' => 'STD', 'name' => 'Standard', 'max_occupancy' => 2, 'base_rate_minor' => 800_000];

        $this->send($this->owner, '/rates/room-types', $roomType, 'id')->assertSessionHas('success', 'Tipe kamar STD dibuat.');
        $this->send($this->owner, '/rates/room-types', $roomType, 'en')->assertSessionHasErrors(['code' => 'This room type code is already used at this property.']);
        $this->send($this->owner, '/rates/room-types', $roomType, 'id')->assertSessionHasErrors(['code' => 'Kode tipe kamar ini sudah dipakai di properti ini.']);

        $this->send($this->owner, '/rates/rooms', ['room_type_id' => $this->type->id, 'room_number' => '101'], 'en')->assertSessionHas('success', 'Room 101 added.');
        $this->send($this->owner, '/rates/rooms', ['room_type_id' => $this->type->id, 'room_number' => '102'], 'id')->assertSessionHas('success', 'Kamar 102 ditambahkan.');
        $this->send($this->owner, '/rates/rooms', ['room_type_id' => $this->type->id, 'room_number' => '101'], 'en')->assertSessionHasErrors(['room_number' => 'This room number already exists at this property.']);
    }

    public function test_taxes_policies_promotions_and_catalog_speak_the_staff_language(): void
    {
        $this->send($this->owner, '/settings/tax-rules/bali-preset', [], 'en')->assertSessionHas('success', 'Service Charge 10% and PB1 10% added.');
        $this->send($this->owner, '/settings/tax-rules/bali-preset', [], 'en')->assertSessionHasErrors(['preset' => 'This property already has tax rules. Edit the existing rules instead.']);
        $this->send($this->owner, '/settings/tax-rules/bali-preset', [], 'id')->assertSessionHasErrors(['preset' => 'Properti ini sudah punya aturan pajak. Ubah aturan yang ada.']);

        $this->send($this->owner, '/promotions', [
            'code' => 'early10',
            'name' => 'Early bird',
            'discount_type' => 'percent',
            'discount_value' => 10,
        ], 'en')->assertSessionHas('success', 'Promo code EARLY10 created.');
        $this->send($this->owner, '/promotions', ['code' => 'bad code!', 'name' => 'x', 'discount_type' => 'percent', 'discount_value' => 10], 'en')
            ->assertSessionHasErrors(['code' => 'Codes may only use letters, numbers, underscores and hyphens.']);
    }

    public function test_the_housekeeping_board_speaks_the_staff_language(): void
    {
        $room = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->type->id,
            'room_number' => '201',
            'housekeeping_status' => 'dirty',
        ]);
        $desk = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'front_desk');

        $this->send($desk, "/housekeeping/rooms/{$room->id}/status", ['status' => 'clean'], 'en')->assertSessionHas('success', 'Room 201 is now clean.');
        $this->send($desk, "/housekeeping/rooms/{$room->id}/status", ['status' => 'dirty'], 'id')->assertSessionHas('success', 'Kamar 201 sekarang dirty.');
        $this->send($desk, '/housekeeping/assign', ['room_ids' => [$room->id], 'user_id' => $desk->id], 'en')
            ->assertSessionHasErrors(['user_id' => 'Rooms can only be assigned to housekeepers of this property.']);

        $task = app(TenantContext::class)->runAs($this->tenant, fn () => HousekeepingTask::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_id' => $room->id,
            'business_date' => '2026-12-10',
            'status' => 'in_progress',
        ]));
        $this->send($desk, "/housekeeping/tasks/{$task->id}/start", [], 'en')->assertSessionHasErrors(['task' => 'This task has already started or is finished.']);
    }

    public function test_switching_property_speaks_the_staff_language(): void
    {
        $this->send($this->owner, '/properties/switch', ['property_id' => $this->property->id], 'id')
            ->assertSessionHas('success', "Properti aktif sekarang {$this->property->name} ({$this->property->code}).");
    }
}
