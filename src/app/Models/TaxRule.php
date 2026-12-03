<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class TaxRule extends Model
{
    use BelongsToTenant;

    protected $attributes = [
        'calculation_order' => 1,
        'is_compound' => false,
        'is_inclusive' => false,
        'is_active' => true,
    ];

    protected $fillable = [
        'tenant_id',
        'property_id',
        'code',
        'name',
        'rate_bps',
        'calculation_order',
        'is_compound',
        'is_inclusive',
        'is_active',
    ];

    protected $casts = [
        'rate_bps' => 'integer',
        'calculation_order' => 'integer',
        'is_compound' => 'boolean',
        'is_inclusive' => 'boolean',
        'is_active' => 'boolean',
    ];
}
