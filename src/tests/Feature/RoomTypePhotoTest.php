<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RoomType;
use App\Models\RoomTypePhoto;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C8.3 step 1: staff give each room type a photo gallery for the booking engine. Every upload is
 * re-encoded on the server as a JPEG no larger than 2000 px, which strips camera metadata such as
 * GPS location, and is kept on the private disk. Guests fetch photos through a booking engine URL
 * that only serves photos of that property.
 */
class RoomTypePhotoTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'room-photo-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $villa;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Photos', 'slug' => 'kala-ph-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->makeProperty('PH');
        $this->villa = $this->makeRoomType($this->property, 'VIL', 'Pool Villa');
        $this->manager = $this->staff('manager');
    }

    private function makeProperty(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id, 'name' => "Kala {$prefix}", 'code' => $prefix . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar', 'currency_code' => 'IDR', 'current_business_date' => '2026-12-10',
        ]);
    }

    private function makeRoomType(Property $property, string $code, string $name): RoomType
    {
        return RoomType::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'code' => $code, 'name' => $name,
            'max_occupancy' => 2, 'base_rate_minor' => 1_000_000, 'currency_code' => 'IDR',
        ]);
    }

    private function staff(string $role): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst($role),
            'email' => $role . '.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();

        return $this->grantRole($user, $role);
    }

    private function postForm(string $uri, array $payload = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->manager)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function upload(UploadedFile $file, string $caption = '', ?User $user = null)
    {
        return $this->postForm("/rates/room-types/{$this->villa->id}/photos", ['photo' => $file, 'caption' => $caption], $user);
    }

    /** @return \Illuminate\Support\Collection<int, RoomTypePhoto> */
    private function photos(?RoomType $roomType = null)
    {
        return RoomTypePhoto::withoutGlobalScopes()
            ->where('room_type_id', ($roomType ?? $this->villa)->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public function test_an_upload_is_reencoded_as_a_bounded_jpeg_and_listed_on_the_rates_page(): void
    {
        $this->upload(UploadedFile::fake()->image('villa.jpg', 3000, 2000), '  Private pool at sunset  ')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $photo = $this->photos()->sole();
        $this->assertSame(2000, (int) $photo->width);
        $this->assertSame(1333, (int) $photo->height);
        $this->assertSame('Private pool at sunset', $photo->caption);
        $this->assertTrue(Str::isUuid($photo->uuid));
        Storage::disk('local')->assertExists($photo->path);
        $bytes = Storage::disk('local')->get($photo->path);
        $this->assertSame("\xFF\xD8", substr($bytes, 0, 2), 'stored as JPEG');
        $this->assertSame(strlen($bytes), (int) $photo->bytes);
        $this->assertStringStartsWith("room-photos/{$this->tenant->id}/{$this->property->id}/", $photo->path);

        // A PNG is converted too, and a photo already small enough keeps its size.
        $this->upload(UploadedFile::fake()->image('bathroom.png', 800, 600))->assertSessionHasNoErrors();
        $second = $this->photos()->last();
        $this->assertSame([800, 600], [(int) $second->width, (int) $second->height]);
        $this->assertSame("\xFF\xD8", substr(Storage::disk('local')->get($second->path), 0, 2));
        $this->assertNull($second->caption);
        $this->assertGreaterThan((int) $photo->sort_order, (int) $second->sort_order);

        $this->assertSame(2, AuditLog::withoutGlobalScopes()->where('action', 'room_type.photo_added')->count());

        $this->actingAs($this->manager)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/rates')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Rates/Index')
                ->has('roomTypes.0.photos', 2)
                ->where('roomTypes.0.photos.0.id', $photo->id)
                ->where('roomTypes.0.photos.0.url', "/book/{$this->property->code}/photos/{$photo->uuid}.jpg")
                ->where('roomTypes.0.photos.0.caption', 'Private pool at sunset')
                ->where('roomTypes.0.photos.1.id', $second->id));

        // Galleries are a selling decision: front desk cannot add to them.
        $this->upload(UploadedFile::fake()->image('desk.jpg', 800, 600), '', $this->staff('front_desk'))->assertForbidden();
        $this->assertCount(2, $this->photos());
    }

    public function test_files_that_are_not_usable_photos_are_refused(): void
    {
        $this->upload(UploadedFile::fake()->create('menu.pdf', 100, 'application/pdf'))->assertSessionHasErrors('photo');
        $this->upload(UploadedFile::fake()->create('logo.svg', 5, 'image/svg+xml'))->assertSessionHasErrors('photo');
        $this->upload(UploadedFile::fake()->image('thumb.jpg', 300, 200))->assertSessionHasErrors('photo');
        $this->upload(UploadedFile::fake()->image('huge.jpg', 800, 600)->size(12_000))->assertSessionHasErrors('photo');
        $this->upload(UploadedFile::fake()->image('ok.jpg', 800, 600), str_repeat('c', 151))->assertSessionHasErrors('caption');

        $this->assertCount(0, $this->photos());
        $this->assertSame([], Storage::disk('local')->allFiles());

        // Ten photos per room type at most.
        for ($i = 1; $i <= 10; $i++) {
            $this->upload(UploadedFile::fake()->image("p{$i}.jpg", 640, 480))->assertSessionHasNoErrors();
        }
        $this->upload(UploadedFile::fake()->image('p11.jpg', 640, 480))->assertSessionHasErrors('photo');
        $this->assertCount(10, $this->photos());
        $this->assertCount(10, Storage::disk('local')->allFiles());
    }

    public function test_photos_are_reordered_captioned_and_deleted(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $this->upload(UploadedFile::fake()->image("{$name}.jpg", 640, 480), strtoupper($name))->assertSessionHasNoErrors();
        }
        [$a, $b, $c] = $this->photos()->all();

        $this->postForm("/rates/room-types/{$this->villa->id}/photos/{$c->id}/move", ['direction' => 'up'])->assertSessionHasNoErrors();
        $this->assertSame(['A', 'C', 'B'], $this->photos()->pluck('caption')->all());

        // Moving the first photo up, or the last down, changes nothing.
        $this->postForm("/rates/room-types/{$this->villa->id}/photos/{$a->id}/move", ['direction' => 'up'])->assertSessionHasNoErrors();
        $this->postForm("/rates/room-types/{$this->villa->id}/photos/{$b->id}/move", ['direction' => 'down'])->assertSessionHasNoErrors();
        $this->assertSame(['A', 'C', 'B'], $this->photos()->pluck('caption')->all());

        $this->postForm("/rates/room-types/{$this->villa->id}/photos/{$a->id}/move", ['direction' => 'down'])->assertSessionHasNoErrors();
        $this->assertSame(['C', 'A', 'B'], $this->photos()->pluck('caption')->all());
        $this->postForm("/rates/room-types/{$this->villa->id}/photos/{$a->id}/move", ['direction' => 'sideways'])->assertSessionHasErrors('direction');

        $this->postForm("/rates/room-types/{$this->villa->id}/photos/{$b->id}", ['caption' => 'Rain shower'])->assertSessionHasNoErrors();
        $this->assertSame('Rain shower', $b->fresh()->caption);
        $this->postForm("/rates/room-types/{$this->villa->id}/photos/{$b->id}", ['caption' => ''])->assertSessionHasNoErrors();
        $this->assertNull($b->fresh()->caption);

        $this->postForm("/rates/room-types/{$this->villa->id}/photos/{$c->id}/delete")->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([$a->id, $b->id], $this->photos()->pluck('id')->all());
        Storage::disk('local')->assertMissing($c->path);
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'room_type.photo_removed')->count());

        // A photo is only reachable through its own room type of the active property.
        $suite = $this->makeRoomType($this->property, 'STE', 'Suite');
        $this->postForm("/rates/room-types/{$suite->id}/photos/{$a->id}/delete")->assertNotFound();
        $elsewhere = $this->makeRoomType($this->makeProperty('OT'), 'VIL', 'Other villa');
        $this->postForm("/rates/room-types/{$elsewhere->id}/photos", ['photo' => UploadedFile::fake()->image('x.jpg', 640, 480)])->assertNotFound();
        $this->assertCount(2, $this->photos());
    }

    public function test_guests_fetch_photos_only_through_their_own_property(): void
    {
        $this->upload(UploadedFile::fake()->image('villa.jpg', 640, 480))->assertSessionHasNoErrors();
        $photo = $this->photos()->sole();

        $response = $this->get("/book/{$this->property->code}/photos/{$photo->uuid}.jpg");
        $response->assertOk();
        $response->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('max-age=31536000', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('immutable', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(Storage::disk('local')->get($photo->path), $response->streamedContent());

        $other = $this->makeProperty('OT');
        $this->get("/book/{$other->code}/photos/{$photo->uuid}.jpg")->assertNotFound();
        $this->get("/book/{$this->property->code}/photos/" . Str::uuid() . '.jpg')->assertNotFound();
        $this->get("/book/{$this->property->code}/photos/not-a-uuid.jpg")->assertNotFound();
    }
}
