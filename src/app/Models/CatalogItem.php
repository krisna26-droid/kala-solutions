<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** C4.1: something a property sells at a fixed price (minibar, F&B, laundry, transport, ...). */
class CatalogItem extends Model
{
    use BelongsToTenant;

    public const CATEGORIES = ['food_beverage', 'minibar', 'laundry', 'transport', 'spa', 'activity', 'other'];

    /** C8.2c: how the booking engine counts an item the guest adds to a stay. */
    public const ONLINE_PRICINGS = ['per_stay', 'per_night', 'per_guest', 'per_guest_per_night'];

    protected $fillable = [
        'tenant_id',
        'property_id',
        'code',
        'sku',
        'name',
        'category',
        'group_name',
        'price_minor',
        'apply_taxes',
        'is_active',
        'sold_online',
        'online_pricing',
        'description',
    ];

    protected $casts = [
        'price_minor' => 'integer',
        'apply_taxes' => 'boolean',
        'is_active' => 'boolean',
        'sold_online' => 'boolean',
    ];

    protected $attributes = [
        'apply_taxes' => true,
        'is_active' => true,
        'sold_online' => false,
        'online_pricing' => 'per_stay',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
