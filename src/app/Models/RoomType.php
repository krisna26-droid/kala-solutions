<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RoomType extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'code',
        'name',
        'description',
        'max_occupancy',
        'base_rate_minor',
        'currency_code',
        'is_active',
    ];

    protected $casts = [
        'max_occupancy' => 'integer',
        'base_rate_minor' => 'integer',
        'is_active' => 'boolean',
    ];

    protected $attributes = [
        'is_active' => true,
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function rooms(): HasMany
    {
        return $this->hasMany(Room::class);
    }

    /** C8.3: gallery, first photo first. */
    public function photos(): HasMany
    {
        return $this->hasMany(RoomTypePhoto::class)->orderBy('sort_order')->orderBy('id');
    }
}
