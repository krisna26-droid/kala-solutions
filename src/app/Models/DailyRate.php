<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class DailyRate extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'room_type_id',
        'stay_date',
        'rate_minor',
        'currency_code',
    ];

    protected $casts = [
        'stay_date' => 'date',
        'rate_minor' => 'integer',
    ];
}
