<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypePhoto;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * C8.3 step 2: guests choosing a room on the booking engine see what they are buying: the room
 * type's description and its photo gallery, cover first, in the order staff set on the Rates page.
 */
class BookingEngineRoomGalleryTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Gallery', 'slug' => 'kala-gl-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Kala Gallery Villas', 'code' => 'GL' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar', 'currency_code' => 'IDR', 'current_business_date' => '2026-12-05',
        ]);
    }

    private function roomType(string $code, string $name, int $rate, ?string $description): RoomType
    {
        $type = RoomType::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'code' => $code, 'name' => $name,
            'description' => $description, 'max_occupancy' => 3, 'base_rate_minor' => $rate, 'currency_code' => 'IDR',
        ]);
        Room::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'room_type_id' => $type->id, 'room_number' => $code . '1', 'is_active' => true,
        ]);

        return $type;
    }

    private function photo(RoomType $type, int $order, ?string $caption): RoomTypePhoto
    {
        $uuid = (string) Str::uuid();

        return RoomTypePhoto::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $type->id,
            'uuid' => $uuid, 'path' => "room-photos/{$this->tenant->id}/{$this->property->id}/{$uuid}.jpg",
            'width' => 2000, 'height' => 1333, 'bytes' => 120_000, 'sort_order' => $order, 'caption' => $caption,
        ]);
    }

    public function test_each_room_shows_its_description_and_gallery_cover_first(): void
    {
        $garden = $this->roomType('GDN', 'Garden Room', 800_000, null);
        $villa = $this->roomType('VIL', 'Pool Villa', 2_000_000, "Private pool, outdoor shower.\nTen minutes walk to Bingin beach.");

        $bathroom = $this->photo($villa, 2, 'Outdoor shower');
        $pool = $this->photo($villa, 1, 'Private pool at sunset');
        $bedroom = $this->photo($villa, 3, null);

        $this->get("/book/{$this->property->code}?check_in=2026-12-10&check_out=2026-12-12&adults=2")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/Book')
                ->where('offers.0.code', 'GDN')
                ->where('offers.0.description', null)
                ->where('offers.0.photos', [])
                ->where('offers.1.code', 'VIL')
                ->where('offers.1.description', "Private pool, outdoor shower.\nTen minutes walk to Bingin beach.")
                ->has('offers.1.photos', 3)
                ->where('offers.1.photos.0.id', $pool->id)
                ->where('offers.1.photos.0.url', "/book/{$this->property->code}/photos/{$pool->uuid}.jpg")
                ->where('offers.1.photos.0.caption', 'Private pool at sunset')
                ->where('offers.1.photos.0.width', 2000)
                ->where('offers.1.photos.0.height', 1333)
                ->where('offers.1.photos.1.id', $bathroom->id)
                ->where('offers.1.photos.2.id', $bedroom->id)
                ->where('offers.1.photos.2.caption', null));
    }

    public function test_a_gallery_never_shows_another_room_types_photos(): void
    {
        $garden = $this->roomType('GDN', 'Garden Room', 800_000, 'Garden view.');
        $villa = $this->roomType('VIL', 'Pool Villa', 2_000_000, 'Pool.');
        $this->photo($villa, 1, 'Pool');
        $gardenPhoto = $this->photo($garden, 1, 'Garden');

        $this->get("/book/{$this->property->code}?check_in=2026-12-10&check_out=2026-12-12&adults=2")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('offers.0.photos', 1)
                ->where('offers.0.photos.0.id', $gardenPhoto->id)
                ->where('offers.0.description', 'Garden view.')
                ->has('offers.1.photos', 1)
                ->where('offers.1.photos.0.caption', 'Pool'));
    }
}
