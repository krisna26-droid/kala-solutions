<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RoomType;
use App\Models\RoomTypePhoto;
use App\Models\Tenant;
use App\Services\Media\RoomPhotoProcessor;
use App\Services\Media\UnusablePhoto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * C8.3: the gallery of each room type. Staff who manage rates add, caption, order and remove
 * photos; guests load them from the property's booking engine.
 */
class RoomTypePhotoController extends Controller
{
    public function store(Request $request, int $roomType, RoomPhotoProcessor $processor): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = $this->roomType($property, $roomType);

        $request->validate([
            'photo' => ['required', 'file', 'mimes:jpeg,png', 'max:10240', 'dimensions:min_width=400,min_height=300'],
            'caption' => ['nullable', 'string', 'max:150'],
        ], [
            'photo.mimes' => 'Upload a JPEG or PNG photo.',
            'photo.max' => 'The photo must be 10 MB or smaller.',
            'photo.dimensions' => 'The photo must be at least 400 × 300 pixels.',
        ]);

        if ($this->photos($model)->count() >= RoomTypePhoto::MAX_PER_ROOM_TYPE) {
            return back()->withErrors(['photo' => 'A room type holds at most ' . RoomTypePhoto::MAX_PER_ROOM_TYPE . ' photos. Remove one first.']);
        }

        $uuid = (string) Str::uuid();
        try {
            $stored = $processor->store($request->file('photo'), "room-photos/{$property->tenant_id}/{$property->id}/{$uuid}.jpg");
        } catch (UnusablePhoto $e) {
            return back()->withErrors(['photo' => $e->getMessage()]);
        }

        $photo = DB::transaction(function () use ($property, $model, $uuid, $stored, $request): ?RoomTypePhoto {
            // Lock the room type so two uploads at once cannot pass the limit together.
            RoomType::query()->whereKey($model->id)->lockForUpdate()->first();
            $existing = $this->photos($model);
            if ($existing->count() >= RoomTypePhoto::MAX_PER_ROOM_TYPE) {
                return null;
            }

            return RoomTypePhoto::create([
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'room_type_id' => $model->id,
                'uuid' => $uuid,
                'path' => $stored['path'],
                'width' => $stored['width'],
                'height' => $stored['height'],
                'bytes' => $stored['bytes'],
                'sort_order' => ((int) $existing->max('sort_order')) + 1,
                'caption' => self::caption($request->input('caption')),
            ]);
        });

        if ($photo === null) {
            Storage::disk(RoomPhotoProcessor::DISK)->delete($stored['path']);

            return back()->withErrors(['photo' => 'A room type holds at most ' . RoomTypePhoto::MAX_PER_ROOM_TYPE . ' photos. Remove one first.']);
        }

        $this->audit($property, $model, 'room_type.photo_added', $photo);

        return back()->with('success', "Foto ditambahkan ke {$model->code}.");
    }

    public function update(Request $request, int $roomType, int $photo): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = $this->roomType($property, $roomType);
        $item = $this->photo($model, $photo);

        $data = $request->validate(['caption' => ['nullable', 'string', 'max:150']]);
        $item->update(['caption' => self::caption($data['caption'] ?? null)]);

        return back()->with('success', 'Keterangan foto disimpan.');
    }

    /** Swaps the photo with its neighbour; the first photo is the one guests see first. */
    public function move(Request $request, int $roomType, int $photo): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = $this->roomType($property, $roomType);
        $item = $this->photo($model, $photo);

        $data = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]]);

        DB::transaction(function () use ($model, $item, $data): void {
            $ordered = $this->photos($model)->values();
            $index = $ordered->search(fn (RoomTypePhoto $p): bool => $p->id === $item->id);
            if ($index === false) {
                return;
            }
            $neighbourIndex = $data['direction'] === 'up' ? $index - 1 : $index + 1;
            if ($neighbourIndex < 0 || $neighbourIndex >= $ordered->count()) {
                return;
            }

            // Renumber the whole gallery so equal sort orders can never leave a move without effect.
            $ids = $ordered->pluck('id')->all();
            [$ids[$index], $ids[$neighbourIndex]] = [$ids[$neighbourIndex], $ids[$index]];
            foreach ($ids as $position => $id) {
                RoomTypePhoto::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });

        return back();
    }

    public function destroy(int $roomType, int $photo): RedirectResponse
    {
        $property = Property::activeOrFail();
        $model = $this->roomType($property, $roomType);
        $item = $this->photo($model, $photo);

        $item->delete();
        Storage::disk(RoomPhotoProcessor::DISK)->delete($item->path);
        $this->audit($property, $model, 'room_type.photo_removed', $item);

        return back()->with('success', "Foto dihapus dari {$model->code}.");
    }

    /** Public: a guest's browser loading a gallery photo. Photos never change, so they cache for a year. */
    public function show(string $propertyCode, string $uuid): StreamedResponse
    {
        $property = Property::findByPublicCode($propertyCode);
        abort_if(! $property, 404);
        abort_unless(Tenant::query()->whereKey($property->tenant_id)->where('status', 'active')->exists(), 404);

        $photo = RoomTypePhoto::withoutGlobalScopes()
            ->where('property_id', $property->id)
            ->where('uuid', $uuid)
            ->first();
        abort_if(! $photo || ! Storage::disk(RoomPhotoProcessor::DISK)->exists($photo->path), 404);

        return Storage::disk(RoomPhotoProcessor::DISK)->response($photo->path, "{$photo->uuid}.jpg", [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    private function roomType(Property $property, int $roomType): RoomType
    {
        return RoomType::query()->where('property_id', $property->id)->findOrFail($roomType);
    }

    private function photo(RoomType $roomType, int $photo): RoomTypePhoto
    {
        return RoomTypePhoto::query()->where('room_type_id', $roomType->id)->findOrFail($photo);
    }

    /** @return \Illuminate\Support\Collection<int, RoomTypePhoto> */
    private function photos(RoomType $roomType)
    {
        return RoomTypePhoto::query()
            ->where('room_type_id', $roomType->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    private static function caption(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }

    private function audit(Property $property, RoomType $roomType, string $action, RoomTypePhoto $photo): void
    {
        AuditLog::create([
            'tenant_id' => $property->tenant_id,
            'actor_id' => auth()->id(),
            'action' => $action,
            'auditable_type' => RoomType::class,
            'auditable_id' => $roomType->id,
            'metadata' => [
                'code' => $roomType->code,
                'photo' => ['uuid' => $photo->uuid, 'width' => $photo->width, 'height' => $photo->height, 'caption' => $photo->caption],
            ],
        ]);
    }
}
