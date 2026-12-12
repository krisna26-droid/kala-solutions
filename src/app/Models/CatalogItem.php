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

    protected $fillable = [
        'tenant_id',
        'property_id',
        'code',
        'name',
        'category',
        'price_minor',
        'apply_taxes',
        'is_active',
    ];

    protected $casts = [
        'price_minor' => 'integer',
        'apply_taxes' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected $attributes = [
        'apply_taxes' => true,
        'is_active' => true,
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
