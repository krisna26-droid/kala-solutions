<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** C8.3: one photo of a room type's gallery, stored on the private disk as a re-encoded JPEG. */
class RoomTypePhoto extends Model
{
    use BelongsToTenant;

    /** Photos a room type can hold. */
    public const MAX_PER_ROOM_TYPE = 10;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'room_type_id',
        'uuid',
        'path',
        'width',
        'height',
        'bytes',
        'sort_order',
        'caption',
    ];

    protected $casts = [
        'width' => 'integer',
        'height' => 'integer',
        'bytes' => 'integer',
        'sort_order' => 'integer',
    ];

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }

    /** Where guests (and staff previews) load the photo: the property's booking engine. */
    public function publicUrl(Property $property): string
    {
        return "/book/{$property->code}/photos/{$this->uuid}.jpg";
    }

    /** @return array{id: int, url: string, caption: ?string, width: int, height: int} */
    public function toGallery(Property $property): array
    {
        return [
            'id' => (int) $this->id,
            'url' => $this->publicUrl($property),
            'caption' => $this->caption,
            'width' => (int) $this->width,
            'height' => (int) $this->height,
        ];
    }
}
